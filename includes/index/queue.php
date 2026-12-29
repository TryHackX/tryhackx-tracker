<?php

const IDX_RETRY_SEEDERS = 5;

function indexQueueRows(PDO $db, array $hashes, string $from, int $spread): int {
    $n = 0;
    foreach (array_chunk($hashes, 1000) as $chunk) {
        $in = implode(',', array_fill(0, count($chunk), '?'));
        $st = $db->prepare("UPDATE index_hashes SET meta_status = 'pending', meta_priority = -1,
                                meta_requested_at = NOW() + INTERVAL FLOOR(RAND() * " . $spread . ") SECOND, meta_error = NULL, meta_claim = NULL
                            WHERE info_hash IN ($in) AND meta_status = ?");
        $st->execute(array_merge($chunk, [$from]));
        $n += $st->rowCount();
    }
    return $n;
}

function indexMostShared(PDO $db, string $status, int $limit, string $and = ''): array {
    $st = $db->prepare("SELECT info_hash FROM index_hashes FORCE INDEX (idx_index_meta_seed) WHERE meta_status = ? $and
                        ORDER BY last_seeders DESC, last_seen DESC LIMIT " . $limit);
    $st->execute([$status]);
    return $st->fetchAll(PDO::FETCH_COLUMN);
}

function indexQueueMetaBudget(PDO $db, array $cfg, ?int $now = null): int {
    $budget = indexMetaDailyBudget($cfg);
    if ($budget <= 0) return 0;
    $today = date('Y-m-d', $now ?? time());
    $s = indexStateRead();
    $left = $budget - (($s['meta_budget_day'] ?? '') === $today ? (int)$s['meta_budget_used'] : 0);
    if ($left <= 0) return 0;
    $queued = indexQueueRows($db, indexMostShared($db, 'none', min($left, 5000)), 'none', 86400);
    if ($queued > 0) {
        indexStateUpdate(function (array &$s) use ($today, $queued) {
            $s['meta_budget_used'] = (($s['meta_budget_day'] ?? '') === $today ? (int)$s['meta_budget_used'] : 0) + $queued;
            $s['meta_budget_day'] = $today;
            return true;
        });
    }
    return $queued;
}

function indexQueueMetaAuto(PDO $db): int {
    return indexQueueRows($db, indexMostShared($db, 'none', 5000), 'none', 3600);
}

function indexRetryFailed(PDO $db, array $cfg, ?int $now = null): int {
    $limit = indexMetaRetryDaily($cfg);
    $today = date('Y-m-d', $now ?? time());
    if ($limit === 0 || (indexStateRead()['meta_retry_day'] ?? '') === $today) return 0;
    $old = "AND last_seeders >= " . IDX_RETRY_SEEDERS . " AND (meta_fetched_at IS NULL OR meta_fetched_at < NOW() - INTERVAL 7 DAY)";
    $queued = indexQueueRows($db, indexMostShared($db, 'failed', $limit, $old), 'failed', 86400);
    indexStateUpdate(function (array &$s) use ($today) { $s['meta_retry_day'] = $today; return true; });
    return $queued;
}

function indexRefetchGraceSql(array $cfg): string {
    $g = indexGraceDays($cfg);
    return "grace_until = IF(meta_status = 'done',
                             GREATEST(COALESCE(grace_until, NOW()), COALESCE(protected_until, NOW()), NOW() + INTERVAL $g DAY),
                             grace_until)";
}

function indexRequestMeta(PDO $db, array $hashes, int $priority = 0, ?array $cfg = null): int {
    $clean = [];
    foreach ($hashes as $h) { $h = strtolower(trim((string)$h)); if (isValidInfoHash($h)) $clean[$h] = true; }
    $clean = array_keys($clean);
    if (!$clean) return 0;
    $in = implode(',', array_fill(0, count($clean), '?'));
    $grace = indexRefetchGraceSql($cfg ?? ($GLOBALS['cfg'] ?? []));
    $st = $db->prepare("UPDATE index_hashes SET {$grace},
                               meta_status = 'pending', meta_priority = ?, meta_requested_at = NOW(), meta_error = NULL, meta_claim = NULL
                        WHERE info_hash IN ($in) AND meta_status NOT IN ('fetching')");
    $st->execute(array_merge([$priority], $clean));
    indexStatusCacheDrop();
    return $st->rowCount();
}

const INDEX_META_STATES = ['none', 'pending', 'fetching', 'done', 'failed'];
const INDEX_META_RESOLVED = 'name IS NOT NULL AND total_size IS NOT NULL';

const INDEX_META_SCOPES = [
    'missing'        => "meta_status = 'none'",
    'failed'         => "meta_status = 'failed'",
    'missing_failed' => "meta_status IN ('none','failed')",
    'date'           => "meta_status IN ('none','failed') AND first_seen >= ? AND first_seen <= ?",
    'all'            => "meta_status NOT IN ('pending','fetching')",
    'cancel'         => "meta_status = 'pending'",
    'restore'        => "meta_status IN ('none','pending','failed') AND " . INDEX_META_RESOLVED,
];

function indexKeyPct(string $hash): int { return (int)(hexdec(substr($hash, 0, 4)) / 655.36); }

function indexMetaStep(PDO $db, array $cfg, string $scope, string $after = '', array $range = [], float $budget = 8.0): ?array {
    if (!isset(INDEX_META_SCOPES[$scope])) return null;
    $done = "grace_until = NULL, meta_status = 'done', meta_requested_at = NULL, meta_priority = -1";
    $jobs = match ($scope) {
        'cancel'  => [[$done, INDEX_META_SCOPES['cancel'] . ' AND ' . INDEX_META_RESOLVED, true],
                      ["meta_status = 'none', meta_requested_at = NULL, meta_priority = -1", INDEX_META_SCOPES['cancel'], false]],
        'restore' => [[$done . ', meta_error = NULL', INDEX_META_SCOPES['restore'], true]],
        default   => [[($scope === 'all' ? indexRefetchGraceSql($cfg) . ', ' : '')
                      . "meta_status = 'pending', meta_priority = 0, meta_requested_at = NOW(), meta_error = NULL, meta_claim = NULL", INDEX_META_SCOPES[$scope], false]],
    };
    $out = ['n' => 0, 'restored' => 0, 'next' => $after];
    $until = microtime(true) + $budget;
    $size = 5000;
    do {
        $st = $db->prepare("SELECT info_hash FROM index_hashes WHERE info_hash > ? ORDER BY info_hash LIMIT 1 OFFSET " . ($size - 1));
        $st->execute([$out['next']]);
        $to = $st->fetchColumn();
        $t0 = microtime(true);
        foreach ($jobs as [$set, $where, $back]) {
            $st = $db->prepare("UPDATE index_hashes SET $set WHERE info_hash > ?" . ($to !== false ? ' AND info_hash <= ?' : '') . " AND $where");
            $st->execute(array_merge([$out['next']], $to !== false ? [$to] : [], $scope === 'date' ? $range : []));
            $out['n'] += $st->rowCount();
            if ($back) $out['restored'] += $st->rowCount();
        }
        $took = microtime(true) - $t0;
        $size = $took > 2 ? max(500, intdiv($size, 2)) : ($took < 0.5 ? min(20000, $size * 2) : $size);
        $out['next'] = $to === false ? null : (string)$to;
    } while ($out['next'] !== null && microtime(true) < $until);
    indexStatusCacheDrop();
    return $out;
}

function indexMetaBulkTurn(string $page, string $scope, bool $over = false): bool {
    $mine = true;
    indexStateUpdate(function (array &$s) use ($page, $scope, $over, &$mine) {
        $now = $s['meta_bulk'] ?? null;
        $mine = $now === null || $now['page'] === $page || time() - (int)$now['at'] > 30;
        if (!$mine) return false;
        $s['meta_bulk'] = $over ? null : ['page' => $page, 'scope' => $scope, 'at' => time()];
        return true;
    });
    return $mine;
}
