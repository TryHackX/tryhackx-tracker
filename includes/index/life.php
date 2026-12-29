<?php

const IDX_PRUNE_EVERY = 3600;
const IDX_ALIVE_SQL = 'last_seen >= NOW() - INTERVAL 1 DAY';

function indexKeepSavedClause(array $cfg, string $expiryCol): string
{
    $mode = indexKeepSavedMode($cfg);
    if ($mode === 'off') return '';
    $kept = "(EXISTS (SELECT 1 FROM user_favourites kf WHERE kf.info_hash = index_hashes.info_hash)
           OR EXISTS (SELECT 1 FROM user_list_items kl WHERE kl.info_hash = index_hashes.info_hash)
           OR EXISTS (SELECT 1 FROM hash_comments kc WHERE kc.info_hash = index_hashes.info_hash AND kc.status = 'visible'))";
    if ($mode === 'forever') return " AND NOT $kept";
    $days = indexKeepSavedDays($cfg);
    return " AND (NOT $kept OR $expiryCol < NOW() - INTERVAL $days DAY)";
}

function indexRowsBy(PDO $db, string $index, string $col, string $where, string $more = '1'): Generator {
    [$at, $hash] = ['1970-01-01 00:00:00', ''];
    do {
        $st = $db->prepare("SELECT info_hash, $col AS at, $more AS more FROM index_hashes FORCE INDEX ($index)
                             WHERE $col >= ? AND NOT ($col = ? AND info_hash <= ?) AND $where ORDER BY $col, info_hash LIMIT 5000");
        $st->execute([$at, $at, $hash]);
        $rows = $st->fetchAll(PDO::FETCH_ASSOC);
        if (!$rows) return;
        ['at' => $at, 'info_hash' => $hash] = $rows[count($rows) - 1];
        yield $rows;
    } while (count($rows) === 5000);
}

function indexDeleteFilesFor(PDO $db, array $hashes): int {
    $n = 0;
    $twin = $hashes && indexCompactTwinOn();
    foreach (array_chunk(array_values($hashes), 2000) as $chunk) {
        $in = implode(',', array_fill(0, count($chunk), '?'));
        $d = $db->prepare("DELETE FROM index_files WHERE info_hash IN ($in)");
        $d->execute($chunk);
        $n += $d->rowCount();
        if (!$twin) continue;
        try { $db->prepare("DELETE FROM index_files_new WHERE info_hash IN ($in)")->execute($chunk); }
        catch (\Throwable $e) { $twin = false; }
    }
    return $n;
}

function indexDropRows(PDO $db, array $hashes, string $cond): array {
    $n = $files = 0;
    foreach (array_chunk($hashes, 1000) as $chunk) {
        $in = implode(',', array_fill(0, count($chunk), '?'));
        $st = $db->prepare("DELETE FROM index_hashes WHERE info_hash IN ($in) AND $cond RETURNING info_hash");
        $st->execute($chunk);
        $gone = $st->fetchAll(PDO::FETCH_COLUMN);
        $n += count($gone);
        indexCatalogForget($db, $gone);
        $files += indexDeleteFilesFor($db, $gone);
    }
    return [$n, $files];
}

function indexPruneExpired(PDO $db, array $cfg): array {
    $expired = $alive = $files = 0;
    $drop = function (array $hashes, string $cond) use ($db, &$expired, &$files): void {
        [$n, $f] = indexDropRows($db, $hashes, $cond);
        $expired += $n;
        $files += $f;
    };
    $over = "meta_status = 'done' AND protected_until < NOW()" . indexKeepSavedClause($cfg, 'protected_until');
    foreach (indexRowsBy($db, 'idx_index_protected', 'protected_until', $over) as $rows) $drop(array_column($rows, 'info_hash'), $over);
    $over = "meta_status <> 'done' AND grace_until < NOW()";
    foreach (indexRowsBy($db, 'idx_index_grace', 'grace_until', $over, IDX_ALIVE_SQL) as $rows) {
        $live = $dead = [];
        foreach ($rows as $r) if ((int)$r['more'] === 1) $live[] = $r['info_hash']; else $dead[] = $r['info_hash'];
        foreach (array_chunk($live, 1000) as $chunk) {
            $in = implode(',', array_fill(0, count($chunk), '?'));
            $st = $db->prepare("UPDATE index_hashes SET grace_until = NOW() + INTERVAL " . indexGraceDays($cfg) . " DAY,
                                       meta_error = IF(meta_status = 'failed', NULL, meta_error), meta_status = IF(meta_status = 'failed', 'none', meta_status)
                                 WHERE info_hash IN ($in) AND $over");
            $st->execute($chunk);
            $alive += $st->rowCount();
        }
        $drop($dead, $over . ' AND NOT (' . IDX_ALIVE_SQL . ')' . indexKeepSavedClause($cfg, 'grace_until'));
    }
    return [$expired, $alive, $files];
}

function indexKeepResolved(PDO $db): int {
    return (int)$db->exec("UPDATE index_hashes SET meta_status = 'done', grace_until = NULL
                           WHERE meta_status = 'failed' AND meta_fetched_at >= NOW() - INTERVAL 1 DAY AND name IS NOT NULL AND total_size IS NOT NULL");
}

function indexTidy(PDO $db, array $cfg, float $seconds = 5.0): bool {
    $state = indexStateRead();
    $at = (string)$state['tidy_cursor'];
    $peers = $state['fed_tags'] ? [] : $db->query('SELECT id, name FROM fed_peers ORDER BY id DESC')->fetchAll(PDO::FETCH_KEY_PAIR);
    if ($at === 'done') {
        if (!$peers) return true;
        $at = '';
    }
    $named = "meta_status = 'failed' AND name IS NOT NULL AND total_size IS NOT NULL";
    $tags = [];
    foreach ($peers as $id => $name) $tags['fed:' . mb_substr($name, 0, 20)] = 'fed:#' . $id;
    $retag = $tags ? ', meta_source = CASE meta_source' . str_repeat(' WHEN ? THEN ?', count($tags)) . ' ELSE meta_source END' : '';
    $tagged = $tags ? ' OR ' . indexIn('meta_source', array_keys($tags))[0] : '';
    $pairs = [];
    foreach ($tags as $old => $new) array_push($pairs, $old, $new);
    $until = microtime(true) + $seconds;
    $end = $db->prepare("SELECT info_hash FROM index_hashes WHERE info_hash > ? ORDER BY info_hash LIMIT 1 OFFSET 4999");
    do {
        $end->execute([$at]);
        $to = (string)($end->fetchColumn() ?: str_repeat('f', 40));
        $db->prepare("UPDATE index_hashes
                         SET protected_until = IF($named, GREATEST(COALESCE(protected_until, NOW()), NOW() + INTERVAL " . indexProtectDays($cfg) . " DAY), protected_until),
                             grace_until = IF(meta_status = 'done' OR ($named), NULL, grace_until), meta_status = IF($named, 'done', meta_status)$retag
                       WHERE info_hash > ? AND info_hash <= ? AND ((meta_status = 'done' AND grace_until IS NOT NULL) OR ($named)$tagged)")
           ->execute(array_merge($pairs, [$at, $to], array_keys($tags)));
        $at = $to === str_repeat('f', 40) ? 'done' : $to;
        indexStateUpdate(function (array &$s) use ($at) { $s['tidy_cursor'] = $at; $s['fed_tags'] = $at === 'done'; return true; });
    } while ($at !== 'done' && microtime(true) < $until);
    return $at === 'done';
}

function indexPrune(PDO $db, array $cfg, ?int $now = null, bool $force = false): ?array {
    $now = $now ?? time();
    $st = indexStateRead();
    if (!$force && $now - (int)$st['last_prune_at'] < IDX_PRUNE_EVERY) return null;
    $lockH = @fopen(indexPruneLockFile(), 'c');
    if (!$lockH || !@flock($lockH, LOCK_EX | LOCK_NB)) { if ($lockH) @fclose($lockH); return null; }
    try {
    $res = ['expired' => 0, 'alive' => 0, 'capped' => 0, 'orphan_files' => 0, 'protected_backfill' => 0];
    indexKeepResolved($db);
    $since = max(1, (int)($st['protect_backfill_at'] ?? 0) - 86400);
    $bf = $db->prepare("UPDATE index_hashes SET protected_until = COALESCE(protected_until, DATE_ADD(NOW(), INTERVAL " . indexProtectDays($cfg) . " DAY)), grace_until = NULL
                        WHERE meta_status = 'done' AND (protected_until IS NULL OR grace_until IS NOT NULL)
                          AND (meta_fetched_at IS NULL OR meta_fetched_at >= FROM_UNIXTIME(?))");
    $bf->execute([$since]);
    $res['protected_backfill'] = $bf->rowCount();
    [$res['expired'], $res['alive'], $res['orphan_files']] = indexPruneExpired($db, $cfg);
    $max = indexMaxRows($cfg);
    $total = (int)$db->query("SELECT COUNT(*) FROM index_hashes")->fetchColumn();
    if ($total > $max && (int)indexStateRead()['poll_skip'] === 0) {
        $excess = $total - $max;
        $free = '(protected_until IS NULL OR protected_until < NOW())' . indexKeepSavedClause($cfg, 'protected_until');
        foreach (indexRowsBy($db, 'idx_index_last_seen', 'last_seen', $free) as $rows) {
            [$n, $f] = indexDropRows($db, array_slice(array_column($rows, 'info_hash'), 0, $excess), $free);
            $res['capped'] += $n;
            $res['orphan_files'] += $f;
            $excess -= $n;
            if ($excess <= 0) break;
        }
    }
    $sweep = $now - (int)($st['orphan_sweep_at'] ?? 0) >= 86400;
    if ($sweep) {
        do {
            $orphans = $db->query("SELECT f.info_hash FROM index_files f LEFT JOIN index_hashes h ON h.info_hash = f.info_hash
                                    WHERE h.info_hash IS NULL LIMIT 2000")->fetchAll(PDO::FETCH_COLUMN);
            if (!$orphans) break;
            $res['orphan_files'] += indexDeleteFilesFor($db, $orphans);
        } while (count($orphans) === 2000);
    }
    $idle = ($force && $res['capped'] === 0 && $res['expired'] === 0) ? $now + IDX_PRUNE_EVERY : 0;
    indexStateUpdate(function (array &$s) use ($now, $res, $idle, $sweep) {
        $s['last_prune_at'] = $now; $s['last_prune'] = $res; $s['protect_backfill_at'] = $now;
        if ($idle) $s['force_idle_until'] = $idle;
        if ($sweep) $s['orphan_sweep_at'] = $now;
        return true;
    });
    if ($res['expired'] > 0 || $res['capped'] > 0) { indexTotalCacheDrop(); indexStatusCacheDrop(); }
    return $res;
    } finally {
        @flock($lockH, LOCK_UN); @fclose($lockH);
    }
}

function indexTick(PDO $db, array $cfg, ?callable $fetcher = null, ?int $now = null, ?string $tmpDir = null): array {
    $now = $now ?? time();
    $out = ['enabled' => indexEnabled($cfg), 'polled' => false, 'poll' => null, 'meta_queued' => 0, 'prune' => null, 'error' => null];
    if (!$out['enabled']) return $out;
    try {
        $state = indexStateRead();
        if (indexPollDue($state, $cfg, $now)) {
            $out['poll'] = indexPoll($db, $cfg, $fetcher, $now, $tmpDir);
            $out['polled'] = $out['poll']['ok'];
            if ($out['poll']['error'] !== null) $out['error'] = $out['poll']['error'];
        }
        indexTidy($db, $cfg);
        $out['meta_queued'] = (indexMetaAutoQueue($cfg) ? indexQueueMetaAuto($db) : indexQueueMetaBudget($db, $cfg, $now)) + indexRetryFailed($db, $cfg, $now);
        $post = indexStateRead();
        $maxRows = indexMaxRows($cfg);
        $mayHaveGrown = (int)$post['last_poll_at'] >= (int)$post['last_tick_at']
                     || (int)($post['max_rows_seen'] ?? 0) !== $maxRows;
        $force = $now >= (int)($post['force_idle_until'] ?? 0)
              && $mayHaveGrown
              && indexRowsCount($db) > (int)($maxRows * 1.05);
        $out['prune'] = indexPrune($db, $cfg, $now, $force);
        indexStateUpdate(function (array &$s) use ($now, $maxRows) {
            $s['last_tick_at'] = $now; $s['max_rows_seen'] = $maxRows; return true;
        });
    } catch (\Throwable $e) {
        $out['error'] = $e->getMessage();
        error_log('[index tick] ' . $e->getMessage());
    }
    return $out;
}

function indexPromote(PDO $db, array $cfg, array $hashes): array {
    $out = ['promoted' => 0, 'summary' => null, 'error' => null];
    $clean = [];
    foreach ($hashes as $h) { $h = strtolower(trim((string)$h)); if (isValidInfoHash($h)) $clean[$h] = true; }
    $clean = array_keys($clean);
    if (!$clean) { $out['error'] = __('api.index.no_valid_hashes'); return $out; }
    $in = implode(',', array_fill(0, count($clean), '?'));
    $rows = $db->prepare("SELECT info_hash, name FROM index_hashes WHERE info_hash IN ($in)");
    $rows->execute($clean);
    $items = [];
    foreach ($rows->fetchAll(PDO::FETCH_ASSOC) as $r) $items[] = ['hash' => $r['info_hash'], 'name' => $r['name'], 'input' => $r['info_hash']];
    if (!$items) { $out['error'] = __('api.index.no_matching_rows'); return $out; }
    $res = whitelistAddHashes($db, $cfg, $items, ['source' => 'admin', 'ip' => '', 'auto_meta' => true]);
    $out['summary'] = $res['summary'] ?? null;
    $there = array_values(array_unique(array_column(array_filter($res['results'], fn($r) => in_array($r['status'], ['added', 'exists'], true)), 'hash')));
    if ($there) {
        $in = implode(',', array_fill(0, count($there), '?'));
        $db->prepare("UPDATE index_hashes SET promoted_at = NOW() WHERE info_hash IN ($in)")->execute($there);
    }
    $out['promoted'] = count($there);
    indexStatusCacheDrop();
    return $out;
}

function indexDelete(PDO $db, array $hashes): int {
    $clean = [];
    foreach ($hashes as $h) { $h = strtolower(trim((string)$h)); if (isValidInfoHash($h)) $clean[$h] = true; }
    $clean = array_keys($clean);
    if (!$clean) return 0;
    $n = 0;
    foreach (array_chunk($clean, 5000) as $chunk) {
        $in = implode(',', array_fill(0, count($chunk), '?'));
        $d = $db->prepare("DELETE FROM index_hashes WHERE info_hash IN ($in)");
        $d->execute($chunk);
        $n += $d->rowCount();
        indexCatalogForget($db, $chunk);
        indexDeleteFilesFor($db, $chunk);
    }
    if ($n > 0) { indexTotalCacheDrop(); indexStatusCacheDrop(); }
    return $n;
}
