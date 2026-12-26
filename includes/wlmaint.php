<?php
const WL_DEAD_BATCH  = 2000;
const WL_DEAD_WARMUP = 3600;

function wlMaintRefreshHours(array $cfg): int {
    return max(0, min(8760, (int)($cfg['wl_scrape_every_hours'] ?? 0)));
}
function wlMaintBatch(array $cfg): int {
    return max(1, min(2000, (int)($cfg['wl_scrape_batch'] ?? 200) ?: 200));
}
function wlMaintDeadDays(array $cfg): int {
    return max(0, min(3650, (int)($cfg['wl_dead_after_days'] ?? 0)));
}
function wlMaintDeadAction(array $cfg): string {
    $a = (string)($cfg['wl_dead_action'] ?? 'mark');
    return in_array($a, ['none', 'mark', 'delete'], true) ? $a : 'mark';
}
function wlMaintDeadEveryDays(array $cfg): int {
    return max(1, min(365, (int)($cfg['wl_dead_every_days'] ?? 30) ?: 30));
}

function wlMaintState(): array {
    $s = netlimitStateRead();
    return is_array($s['wlmaint'] ?? null) ? $s['wlmaint'] : [];
}
function wlMaintStateSet(array $sub): void {
    netlimitStateUpdate(function (array &$s) use ($sub) { $s['wlmaint'] = $sub; return true; });
}

function wlMaintDeadCount(PDO $db, array $cfg): int {
    return wlMaintDeadDays($cfg) > 0 ? (int)$db->query("SELECT COUNT(*) FROM whitelist WHERE " . wlMaintDeadSql($cfg))->fetchColumn() : 0;
}

function wlMaintDeadSql(array $cfg): string {
    return "banned = 0 AND empty_since < DATE_SUB(NOW(), INTERVAL " . wlMaintDeadDays($cfg) . " DAY)";
}

function wlMaintTrackerUptime(array $cfg): ?int {
    $s = readTrackerStatsCache();
    $at = (int)($s['fetched_at'] ?? 0);
    if (time() - $at > 600) {
        if (trim((string)($cfg['tracker_stats_url'] ?? '')) === '') return null;
        $got = trackerStatsRefresh($cfg, 10, $at);
        $s = $got['new'] ? $got['copy'] : null;
    }
    return (int)($s['uptime_seconds'] ?? 0) ?: null;
}

function wlMaintRefreshTick(PDO $db, array $cfg): array {
    $out = ['ran' => false, 'scraped' => 0, 'failed' => 0, 'due' => 0];
    if (PHP_SAPI !== 'cli') return $out;
    $hours = wlMaintRefreshHours($cfg);
    $watch = wlMaintDeadDays($cfg) > 0;
    if ($hours <= 0 && !$watch) return $out;

    $limit = wlMaintBatch($cfg);
    $st = $db->prepare(
        "SELECT id, info_hash
           FROM whitelist
          WHERE banned = 0 AND ((? > 0 AND (scraped_at IS NULL OR scraped_at < DATE_SUB(NOW(), INTERVAL ? HOUR)))
                                OR (? = 1 AND empty_since IS NOT NULL AND scraped_at < DATE_SUB(NOW(), INTERVAL 1 DAY)))
          ORDER BY scraped_at IS NOT NULL, scraped_at ASC
          LIMIT $limit");
    $st->execute([$hours, $hours, $watch ? 1 : 0]);
    $rows = $st->fetchAll();
    if (!$rows) return $out;

    $out['ran'] = true;
    $out['due'] = count($rows);
    $r = scrapeOpenTrackerMany($db, $cfg, $rows);
    $out['scraped'] = (int)($r['scraped'] ?? 0);
    $out['failed'] = (int)($r['failed'] ?? 0);

    $state = wlMaintState();
    $state['last_refresh_at'] = time();
    $state['last_refresh'] = $out;
    wlMaintStateSet($state);
    return $out;
}

function wlMaintDeadTick(PDO $db, array $cfg): array {
    $out = ['ran' => false, 'action' => wlMaintDeadAction($cfg), 'matched' => 0, 'marked' => 0, 'deleted' => 0, 'waits' => null];
    if (PHP_SAPI !== 'cli' || wlMaintDeadDays($cfg) <= 0 || $out['action'] === 'none') return $out;

    $state = wlMaintState();
    $every = wlMaintDeadEveryDays($cfg) * 86400;
    if (time() - (int)($state['last_dead_at'] ?? 0) < $every || time() < (int)($state['dead_waits_until'] ?? 0)) return $out;

    $more = false;
    $uptime = wlMaintTrackerUptime($cfg);
    if ($uptime === null || $uptime < WL_DEAD_WARMUP) {
        $out['waits'] = $uptime === null ? 'uptime' : 'started';
    } else {
        $out['ran'] = true;
        $out['matched'] = wlMaintDeadCount($db, $cfg);
        $mark = $out['action'] === 'mark';
        $rows = $db->query("SELECT id, info_hash FROM whitelist WHERE " . wlMaintDeadSql($cfg) . ($mark ? " AND dead_since IS NULL" : "")
                         . " ORDER BY empty_since, id LIMIT " . WL_DEAD_BATCH)->fetchAll();
        if ($rows) {
            $from = $db->query("SELECT NOW()")->fetchColumn();
            $r = scrapeOpenTrackerMany($db, $cfg, $rows);
            $still = $db->prepare("SELECT id FROM whitelist WHERE " . wlMaintDeadSql($cfg) . " AND scraped_at >= ? AND id BETWEEN ? AND ?");
            $ids = array_map('intval', array_column($rows, 'id'));
            $still->execute([$from, min($ids), max($ids)]);
            $dead = array_values(array_intersect($ids, array_map('intval', $still->fetchAll(PDO::FETCH_COLUMN))));
            if ($mark) {
                foreach (array_chunk($dead, 500) as $chunk) {
                    $st = $db->prepare("UPDATE whitelist SET dead_since = NOW() WHERE dead_since IS NULL AND id IN (" . implode(',', array_fill(0, count($chunk), '?')) . ")");
                    $st->execute($chunk);
                    $out['marked'] += $st->rowCount();
                }
            } else {
                $out['deleted'] = whitelistDeleteRows($db, $dead);
                if ($out['deleted'] > 0) whitelistRewrite($db, $cfg);
            }
            if ($r['failed'] > 0) $out['waits'] = 'answer';
            $more = $r['truncated'] || count($rows) === WL_DEAD_BATCH;
        }
    }

    if ($out['waits'] !== null) $state['dead_waits_until'] = time() + 3600;
    elseif (!$more) $state['last_dead_at'] = time();
    $state['last_dead'] = $out + ['at' => time()];
    wlMaintStateSet($state);
    return $out;
}

function wlMaintTick(PDO $db, array $cfg): array {
    $out = ['refresh' => null, 'dead' => null, 'error' => null];
    if (PHP_SAPI !== 'cli') return $out;
    try { $out['refresh'] = wlMaintRefreshTick($db, $cfg); }
    catch (\Throwable $e) { $out['error'] = $e->getMessage(); }
    try { $out['dead'] = wlMaintDeadTick($db, $cfg); }
    catch (\Throwable $e) { $out['error'] = ($out['error'] ? $out['error'] . '; ' : '') . $e->getMessage(); }
    return $out;
}

