<?php
const IDX_CATALOG_MEMBER = "(meta_status = 'done' OR (name IS NOT NULL AND name <> ''))";
const IDX_CATALOG_FROM_HASHES = "info_hash, COALESCE(name, '') AS name, last_seeders AS eff_seeders, last_leechers AS eff_leechers, total_size, files_count, last_seen";
const IDX_CATALOG_COLS = ['info_hash', 'name', 'eff_seeders', 'eff_leechers', 'total_size', 'files_count', 'last_seen'];
const IDX_CATALOG_CHUNK = 5000;
const IDX_CATALOG_FILL_SECONDS = 20;
const IDX_CATALOG_KEEP_ROWS = 10000;

const IDX_CATALOG_RECENT_MARGIN_MIN = 75;

function indexCatalogExists(PDO $db, bool $fresh = false): bool {
    static $known = null;
    if ($known === null || $fresh) {
        try { $known = schemaTableExists($db, 'index_catalog'); }
        catch (\Throwable $e) { $known = false; }
    }
    return $known;
}

function indexCatalogBuilding(PDO $db): bool {
    return (int)indexStateRead()['catalog_pass_at'] === 0 && (bool)$db->query('SELECT 1 FROM index_hashes LIMIT 1')->fetchColumn();
}

function indexCatalogUpsertRows(PDO $db, array $rows, bool $names = false): int {
    $n = 0;
    foreach (array_chunk($rows, 1000) as $chunk) {
        $args = [];
        foreach ($chunk as $r) foreach (IDX_CATALOG_COLS as $c) $args[] = $r[$c] ?? null;
        $tuple = '(' . implode(',', array_fill(0, count(IDX_CATALOG_COLS), '?')) . ')';
        if ($names && factsMode($GLOBALS['cfg'] ?? []) === 'desc_name') factsNameStore($db, $chunk);
        $st = $db->prepare("INSERT INTO index_catalog (" . implode(', ', IDX_CATALOG_COLS) . ") VALUES "
                         . implode(',', array_fill(0, count($chunk), $tuple))
                         . " ON DUPLICATE KEY UPDATE name = VALUES(name), eff_seeders = VALUES(eff_seeders),
                             eff_leechers = VALUES(eff_leechers), total_size = VALUES(total_size),
                             files_count = VALUES(files_count), last_seen = VALUES(last_seen)");
        $st->execute($args);
        $n += count($chunk);
    }
    return $n;
}

function indexCatalogSync(PDO $db, array $hashes, bool $mayLeave = true): void {
    if (!$hashes || !indexCatalogExists($db)) return;
    foreach (array_chunk(array_values(array_unique(array_map('strval', $hashes))), 2000) as $chunk) {
        $in = implode(',', array_fill(0, count($chunk), '?'));
        $st = $db->prepare("SELECT " . IDX_CATALOG_FROM_HASHES . " FROM index_hashes WHERE info_hash IN ($in) AND " . IDX_CATALOG_MEMBER);
        $st->execute($chunk);
        [$rows, $hid] = indexBlockSplit($db, $st->fetchAll(PDO::FETCH_ASSOC));
        if ($rows) indexCatalogUpsertRows($db, $rows);
        if ($mayLeave) {
            $keep = array_flip(array_column($rows, 'info_hash'));
            $gone = array_values(array_filter($chunk, fn($h) => !isset($keep[$h])));
            if ($gone) indexCatalogForget($db, $gone);
        } elseif ($hid) {
            indexCatalogForget($db, $hid);
        }
    }
}

function indexCatalogForget(PDO $db, array $hashes): void {
    if (!$hashes || !indexCatalogExists($db)) return;
    foreach (array_chunk(array_values($hashes), 2000) as $chunk) {
        $db->prepare("DELETE FROM index_catalog WHERE info_hash IN (" . implode(',', array_fill(0, count($chunk), '?')) . ")")
           ->execute($chunk);
        if (schemaReady($db)) {
            $db->prepare("DELETE FROM name_facts WHERE info_hash IN (" . implode(',', array_fill(0, count($chunk), '?')) . ")")->execute($chunk);
        }
    }
}

function indexCatalogSyncRecent(PDO $db): int {
    if (!indexCatalogExists($db)) return 0;
    $since = (string)(indexStateRead()['catalog_recent_from'] ?? '');
    $nowDb = (string)$db->query("SELECT NOW()")->fetchColumn();
    $n = 0;
    if ($since !== '') {
        $st = $db->prepare("SELECT " . IDX_CATALOG_FROM_HASHES . " FROM index_hashes
                             WHERE meta_status = 'done' AND meta_fetched_at >= ? - INTERVAL " . IDX_CATALOG_RECENT_MARGIN_MIN . " MINUTE
                               AND " . IDX_CATALOG_MEMBER);
        $st->execute([$since]);
        [$rows, $hid] = indexBlockSplit($db, $st->fetchAll(PDO::FETCH_ASSOC));
        if ($hid) indexCatalogForget($db, $hid);
        if ($rows) $n = indexCatalogUpsertRows($db, $rows, true);
    }
    indexStateUpdate(function (array &$s) use ($nowDb) { $s['catalog_recent_from'] = $nowDb; return true; });
    return $n;
}

function indexCatalogWalk(PDO $db, ?float $seconds = null, ?int $maxRows = null): array {
    $out = ['rows' => 0, 'written' => 0, 'removed' => 0, 'passed' => false, 'ms' => 0];
    if (!indexCatalogExists($db)) return $out;
    $t0 = microtime(true);
    $state = indexStateRead();
    $first = (int)$state['catalog_pass_at'] === 0;
    $filling = $first || !empty($state['catalog_hurry']);
    $seconds = $seconds ?? ($filling ? (float)IDX_CATALOG_FILL_SECONDS : 3600.0);
    $maxRows = $maxRows ?? ($filling ? PHP_INT_MAX : IDX_CATALOG_KEEP_ROWS);
    $cursor = (string)$state['catalog_cursor'];
    $sel = $db->prepare("SELECT info_hash, " . IDX_CATALOG_MEMBER . " AS m,
                                IF(" . IDX_CATALOG_MEMBER . ", COALESCE(name, ''), NULL) AS name,
                                IF(" . IDX_CATALOG_MEMBER . ", last_seeders, NULL) AS eff_seeders,
                                IF(" . IDX_CATALOG_MEMBER . ", last_leechers, NULL) AS eff_leechers,
                                IF(" . IDX_CATALOG_MEMBER . ", total_size, NULL) AS total_size,
                                IF(" . IDX_CATALOG_MEMBER . ", files_count, NULL) AS files_count,
                                IF(" . IDX_CATALOG_MEMBER . ", last_seen, NULL) AS last_seen
                           FROM index_hashes WHERE info_hash > ? ORDER BY info_hash LIMIT " . (int)IDX_CATALOG_CHUNK);
    do {
        $sel->execute([$cursor]);
        $rows = $sel->fetchAll(PDO::FETCH_ASSOC);
        $sel->closeCursor();
        $out['passed'] = count($rows) < IDX_CATALOG_CHUNK;
        [$members, $hid] = indexBlockSplit($db, array_values(array_filter($rows, fn($r) => (int)$r['m'] === 1)));
        if ($hid) indexCatalogForget($db, $hid);
        if ($members) $out['written'] += indexCatalogUpsertRows($db, $members, $first);
        $keys = array_column($members, 'info_hash');
        $to = $out['passed'] ? [] : [(string)$rows[count($rows) - 1]['info_hash']];
        $del = $db->prepare('DELETE FROM index_catalog WHERE info_hash > ?' . ($to ? ' AND info_hash <= ?' : '') . ($keys ? ' AND NOT ' . indexIn('info_hash', $keys)[0] : ''));
        $del->execute(array_merge([$cursor], $to, $keys));
        $out['removed'] += $del->rowCount();
        $out['rows'] += count($rows);
        $cursor = $to[0] ?? '';
    } while (!$out['passed'] && $out['rows'] < $maxRows && microtime(true) - $t0 < $seconds);
    indexStateUpdate(function (array &$s) use ($cursor, $out) {
        $s['catalog_cursor'] = $cursor;
        if ($out['passed']) [$s['catalog_pass_at'], $s['catalog_hurry']] = [time(), false];
        return true;
    });
    $out['ms'] = (int)round((microtime(true) - $t0) * 1000);
    return $out;
}

function indexCatalogTick(PDO $db): array {
    $out = ['recent' => 0, 'walk' => null, 'error' => null];
    if (!indexCatalogExists($db)) return $out;
    try {
        indexBlockedRefresh($db, $GLOBALS['cfg'] ?? []);
        $out['recent'] = indexCatalogSyncRecent($db);
        $out['walk'] = indexCatalogWalk($db);
        if (!empty($out['walk']['passed'])) indexBlockedTick($db);
    } catch (\Throwable $e) {
        $out['error'] = $e->getMessage();
        error_log('[index catalogue] ' . $e->getMessage());
    }
    return $out;
}

function indexNamesFromCatalog(PDO $db, array $cfg, float $seconds = 40.0): bool {
    if (!indexCatalogExists($db)) return false;
    $cursor = indexStateRead()['names_back_from'];
    $keep = static fn(?string $at): array => indexStateUpdate(static function (array &$s) use ($at): bool { $s['names_back_from'] = $at; return true; });
    if ($cursor === null) {
        if ($db->query('SELECT 1 FROM index_hashes LIMIT 1')->fetchColumn() || !$db->query('SELECT 1 FROM index_catalog LIMIT 1')->fetchColumn()) return false;
        $keep($cursor = '');
    }
    $until = microtime(true) + $seconds;
    $ahead = $db->prepare('SELECT MAX(info_hash) FROM (SELECT info_hash FROM index_catalog WHERE info_hash > ? ORDER BY info_hash LIMIT ' . (int)IDX_CATALOG_CHUNK . ') ahead');
    $copy = $db->prepare("INSERT IGNORE INTO index_hashes (info_hash, name, total_size, files_count, last_seeders, last_leechers, first_seen, last_seen, meta_status, meta_fetched_at, protected_until)
                          SELECT info_hash, NULLIF(name, ''), total_size, files_count, eff_seeders, eff_leechers, last_seen, last_seen, 'done', NOW(), DATE_ADD(NOW(), INTERVAL ? DAY)
                            FROM index_catalog WHERE info_hash > ? AND info_hash <= ?");
    do {
        $ahead->execute([$cursor]);
        $to = (string)$ahead->fetchColumn();
        if ($to === '') { $keep(null); indexStatusCacheDrop(); return false; }
        $copy->execute([indexProtectDays($cfg), $cursor, $to]);
        $keep($cursor = $to);
    } while (microtime(true) < $until);
    return true;
}
