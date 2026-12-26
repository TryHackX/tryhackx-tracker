<?php

const IDX_COMPACT_MIN_ROWS = 1000000;
const IDX_COMPACT_CHUNK = 5000;
const IDX_COMPACT_TICK_SECONDS = 40;
const IDX_COMPACT_FREE_FLOOR = 4294967296;
const IDX_COMPACT_LOCK_WAIT = 20;
const IDX_COMPACT_POLL_WAIT = 300;
const IDX_COMPACT_ID_GAP = 1000000;
const IDX_COMPACT_SPAN = 100000;
const IDX_COMPACT_PHASES = ['files', 'check', 'swap', 'hashes'];
final class IndexCompactAbort extends \RuntimeException {}
function indexCompactLockFile(): string { return __DIR__ . '/../../config/index_compact.lock'; }

function indexCompactDefaults(): array {
    return ['phase' => '', 'started_at' => 0, 'updated_at' => 0, 'finished_at' => 0, 'cursor' => 0, 'top' => 0, 'copied' => 0,
            'checked' => 0, 'fixed' => 0, 'since' => '', 'gap' => 0, 'stop' => false, 'error' => null, 'before' => null, 'after' => null];
}

function indexCompactState(): array {
    $s = indexStateRead()['compact'] ?? null;
    return array_merge(indexCompactDefaults(), is_array($s) ? $s : []);
}

function indexCompactSave(array $set): array {
    $s = indexStateUpdate(function (array &$st) use ($set) {
        $cur = is_array($st['compact'] ?? null) ? $st['compact'] : [];
        $st['compact'] = array_merge(indexCompactDefaults(), $cur, $set, ['updated_at' => time()]);
        return true;
    });
    return $s['compact'];
}

function indexCompactActive(?array $c = null): bool {
    $c = $c ?? indexCompactState();
    return in_array($c['phase'], IDX_COMPACT_PHASES, true);
}

function indexCompactTwinOn(): bool {
    return in_array(indexCompactState()['phase'], ['files', 'check', 'swap'], true);
}

function indexCompactLocked(): bool {
    $h = @fopen(indexCompactLockFile(), 'c');
    if (!$h) return false;
    $free = @flock($h, LOCK_EX | LOCK_NB);
    if ($free) @flock($h, LOCK_UN);
    @fclose($h);
    return !$free;
}

function indexCompactRebuilding(): bool {
    return indexCompactState()['phase'] === 'hashes' && indexCompactLocked();
}

function indexCompactTables(PDO $db): array {
    $out = [];
    $st = $db->query("SELECT TABLE_NAME AS t, TABLE_ROWS AS r, DATA_LENGTH AS d, INDEX_LENGTH AS i, CREATE_OPTIONS AS o FROM information_schema.TABLES
                       WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME IN ('index_files', 'index_files_new', 'index_files_old', 'index_hashes')");
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $out[$r['t']] = ['rows' => (int)$r['r'], 'bytes' => (int)$r['d'] + (int)$r['i'],
                         'compressed' => preg_match("/page_compressed`?\\s*=\\s*'?(1|on|yes)/i", (string)$r['o']) === 1];
    }
    return $out;
}

function indexCompactDataDir(PDO $db): string {
    try { return (string)$db->query('SELECT @@datadir')->fetchColumn(); } catch (\Throwable $e) { return ''; }
}

function indexCompactFree(PDO $db, array $opt = []): ?int {
    if (isset($opt['free'])) { $f = ($opt['free'])(); return $f === null ? null : (int)$f; }
    $dir = indexCompactDataDir($db);
    $f = $dir !== '' ? @disk_free_space($dir) : false;
    return $f === false ? null : (int)$f;
}

function indexCompactPlan(PDO $db, array $opt = []): array {
    $t = indexCompactTables($db);
    $none = ['rows' => 0, 'bytes' => 0, 'compressed' => false];
    $f = $t['index_files'] ?? $none;
    $h = $t['index_hashes'] ?? $none;
    $st = indexStateRead();
    $f['todo'] = !$f['compressed'] && $f['rows'] >= (int)($opt['min_rows'] ?? IDX_COMPACT_MIN_ROWS);
    $f['needs'] = (int)($f['bytes'] * 0.6);
    $h['todo'] = $h['rows'] >= (int)($opt['min_rows'] ?? IDX_COUNTS_INLINE_ROWS) && (int)$st['names_dropped_at'] > 0 && (int)$st['names_rebuilt_at'] < (int)$st['names_dropped_at'];
    $h['needs'] = $h['bytes'];
    return ['files' => $f, 'hashes' => $h, 'free' => indexCompactFree($db, $opt), 'floor' => (int)($opt['floor'] ?? IDX_COMPACT_FREE_FLOOR),
            'leftover' => isset($t['index_files_old'])];
}

function indexCompactStart(PDO $db, array $opt = []): array {
    $h = @fopen(indexCompactLockFile(), 'c');
    if (!$h || !@flock($h, LOCK_EX | LOCK_NB)) { if ($h) @fclose($h); return ['ok' => false, 'error' => 'running']; }
    try { return indexCompactBegin($db, $opt); }
    finally { @flock($h, LOCK_UN); @fclose($h); }
}

function indexCompactBegin(PDO $db, array $opt): array {
    if (indexCompactActive()) return ['ok' => false, 'error' => 'running'];
    $p = indexCompactPlan($db, $opt);
    if ($p['leftover']) return ['ok' => false, 'error' => 'leftover'];
    if (!$p['files']['todo'] && !$p['hashes']['todo']) return ['ok' => false, 'error' => 'nothing'];
    $need = ($p['files']['todo'] ? $p['files']['needs'] : $p['hashes']['needs']) + $p['floor'];
    if ($p['free'] !== null && $p['free'] < $need) return ['ok' => false, 'error' => 'disk', 'need' => $need, 'free' => $p['free']];
    $top = 0;
    if ($p['files']['todo']) {
        $db->exec('DROP TABLE IF EXISTS index_files_new');
        $db->exec('CREATE TABLE index_files_new LIKE index_files');
        $db->exec('ALTER TABLE index_files_new PAGE_COMPRESSED=1, FORCE');
        $top = (int)$db->query('SELECT COALESCE(MAX(id), 0) FROM index_files')->fetchColumn();
    }
    $since = (string)$db->query('SELECT NOW() - INTERVAL 1 HOUR')->fetchColumn();
    indexCompactSave(array_merge(indexCompactDefaults(), [
        'phase' => $p['files']['todo'] ? 'files' : 'hashes', 'started_at' => time(), 'top' => $top, 'since' => $since,
        'before' => ['files' => $p['files']['bytes'], 'hashes' => $p['hashes']['bytes'], 'free' => $p['free']],
    ]));
    return ['ok' => true, 'error' => null];
}

function indexCompactStop(PDO $db): array {
    $c = indexCompactState();
    if (!indexCompactActive($c)) return ['ok' => false, 'error' => 'idle'];
    if ($c['phase'] === 'hashes' && indexCompactLocked()) return ['ok' => false, 'error' => 'late'];
    indexCompactSave(['stop' => true]);
    $h = @fopen(indexCompactLockFile(), 'c');
    if ($h && @flock($h, LOCK_EX | LOCK_NB)) {
        try { indexCompactClear($db, null); } finally { @flock($h, LOCK_UN); }
    }
    if ($h) @fclose($h);
    return ['ok' => true, 'error' => null];
}

function indexCompactClear(PDO $db, ?string $error): array {
    $t = indexCompactTables($db);
    if (isset($t['index_files'])) $db->exec('DROP TABLE IF EXISTS index_files_new');
    return indexCompactSave(['phase' => '', 'stop' => false, 'error' => $error, 'finished_at' => time()]);
}

function indexCompactGuard(PDO $db, array $opt): void {
    $c = indexCompactState();
    if ($c['stop'] || !indexCompactActive($c)) throw new IndexCompactAbort('');
    $free = indexCompactFree($db, $opt);
    if ($free !== null && $free < (int)($opt['floor'] ?? IDX_COMPACT_FREE_FLOOR)) throw new IndexCompactAbort('disk');
}

function indexCompactIsLockWait(\Throwable $e): bool {
    $code = $e instanceof PDOException ? (int)($e->errorInfo[1] ?? 0) : 0;
    return in_array($code, [1205, 1213], true);
}

function indexCompactSessionVar(PDO $db, array $names): array {
    $in = implode(',', array_fill(0, count($names), '?'));
    $st = $db->prepare("SHOW SESSION VARIABLES WHERE Variable_name IN ($in)");
    $st->execute($names);
    $r = $st->fetch(PDO::FETCH_NUM);
    return $r ? [(string)$r[0], (string)$r[1]] : ['', ''];
}

function indexCompactStep(PDO $db, array $opt = []): array {
    $c = indexCompactState();
    if (!indexCompactActive($c)) return $c + ['busy' => false];
    $h = @fopen(indexCompactLockFile(), 'c');
    if (!$h || !@flock($h, LOCK_EX | LOCK_NB)) { if ($h) @fclose($h); return $c + ['busy' => true]; }
    [, $iso] = indexCompactSessionVar($db, ['transaction_isolation', 'tx_isolation']);
    [, $wait] = indexCompactSessionVar($db, ['lock_wait_timeout']);
    try {
        $db->exec('SET SESSION TRANSACTION ISOLATION LEVEL READ COMMITTED');
        $db->exec('SET SESSION lock_wait_timeout = ' . IDX_COMPACT_LOCK_WAIT);
        $deadline = microtime(true) + (float)($opt['seconds'] ?? IDX_COMPACT_TICK_SECONDS);
        $c = indexCompactState();
        if ($c['phase'] === 'files') $c = indexCompactCopy($db, $c, $deadline, $opt);
        if ($c['phase'] === 'check' && microtime(true) < $deadline) $c = indexCompactCheck($db, $c, $deadline, $opt);
        if ($c['phase'] === 'swap') $c = indexCompactSwap($db, $c, $opt);
        if ($c['phase'] === 'hashes' && microtime(true) < $deadline) $c = indexCompactRebuild($db, $c, $opt);
    } catch (IndexCompactAbort $e) {
        $c = indexCompactClear($db, $e->getMessage() !== '' ? $e->getMessage() : null);
    } catch (\Throwable $e) {
        error_log('[index compact] ' . $e->getMessage());
        $why = indexCompactIsLockWait($e) ? 'lock' : 'sql: ' . mb_substr($e->getMessage(), 0, 300);
        $keep = $why === 'lock' || (indexCompactState()['phase'] === 'swap' && isset(indexCompactTables($db)['index_files_old']));
        $c = $keep ? indexCompactSave(['error' => $why]) : indexCompactClear($db, $why);
    } finally {
        try {
            if ($iso !== '') $db->exec('SET SESSION TRANSACTION ISOLATION LEVEL ' . preg_replace('/[^A-Z ]/', '', strtoupper(str_replace('-', ' ', $iso))));
            if ($wait !== '') $db->exec('SET SESSION lock_wait_timeout = ' . (int)$wait);
        } catch (\Throwable $e) { error_log('[index compact] ' . $e->getMessage()); }
        @flock($h, LOCK_UN);
        @fclose($h);
    }
    return $c + ['busy' => false];
}

function indexCompactCopy(PDO $db, array $c, ?float $deadline, array $opt): array {
    $chunk = max(1, (int)($opt['chunk'] ?? IDX_COMPACT_CHUNK));
    $edge = $db->prepare("SELECT MAX(id) FROM (SELECT id FROM index_files WHERE id > ? ORDER BY id LIMIT $chunk) x");
    $copy = $db->prepare('INSERT IGNORE INTO index_files_new (id, info_hash, path, size) SELECT id, info_hash, path, size FROM index_files WHERE id > ? AND id <= ?');
    $i = 0;
    while (true) {
        if ($i % 20 === 0) {
            indexCompactGuard($db, $opt);
            if ($i > 0) indexCompactSave(['cursor' => $c['cursor'], 'copied' => $c['copied'], 'error' => null]);
        }
        $edge->execute([$c['cursor']]);
        $to = (int)$edge->fetchColumn();
        $edge->closeCursor();
        if ($to <= 0) {
            return indexCompactSave(['cursor' => $c['cursor'], 'copied' => $c['copied'], 'error' => null] + ($c['phase'] === 'files' ? ['phase' => 'check'] : []));
        }
        $copy->execute([$c['cursor'], $to]);
        $c['copied'] += $copy->rowCount();
        $c['cursor'] = $to;
        $i++;
        if ($deadline !== null && microtime(true) >= $deadline) break;
    }
    return indexCompactSave(['cursor' => $c['cursor'], 'copied' => $c['copied'], 'error' => null]);
}

function indexCompactSums(PDO $db, string $table, array $hashes): array {
    $t = $table === 'index_files_old' ? 'index_files_old' : ($table === 'index_files_new' ? 'index_files_new' : 'index_files');
    $in = implode(',', array_fill(0, count($hashes), '?'));
    $st = $db->prepare("SELECT info_hash, COUNT(*) AS n, SUM(id) AS s, MAX(id) AS m FROM `$t` WHERE info_hash IN ($in) GROUP BY info_hash");
    $st->execute($hashes);
    $out = [];
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) $out[$r['info_hash']] = ['key' => $r['n'] . '/' . $r['s'] . '/' . $r['m'], 'max' => (int)$r['m']];
    return $out;
}

function indexCompactLevel(PDO $db, array $hashes, string $from, string $to, int $above = 0): int {
    $src = $from === 'index_files_old' ? 'index_files_old' : 'index_files';
    $dst = $to === 'index_files_new' ? 'index_files_new' : 'index_files';
    $n = 0;
    foreach (array_chunk(array_values(array_unique($hashes)), 200) as $chunk) {
        $a = indexCompactSums($db, $src, $chunk);
        $b = indexCompactSums($db, $dst, $chunk);
        $off = [];
        foreach ($chunk as $h) {
            if (($a[$h]['key'] ?? '') === ($b[$h]['key'] ?? '')) continue;
            if ($above > 0 && ($b[$h]['max'] ?? 0) >= $above) continue;
            $off[] = $h;
        }
        if (!$off) continue;
        $in = implode(',', array_fill(0, count($off), '?'));
        $db->beginTransaction();
        try {
            $db->prepare("DELETE FROM `$dst` WHERE info_hash IN ($in)")->execute($off);
            $db->prepare("INSERT INTO `$dst` (id, info_hash, path, size) SELECT id, info_hash, path, size FROM `$src` WHERE info_hash IN ($in)")->execute($off);
            $db->commit();
        } catch (\Throwable $e) { if ($db->inTransaction()) $db->rollBack(); throw $e; }
        $n += count($off);
    }
    return $n;
}

function indexCompactTouched(PDO $db, string $since): array {
    $st = $db->prepare('SELECT info_hash FROM index_hashes WHERE meta_fetched_at >= ?');
    $st->execute([$since]);
    return $st->fetchAll(PDO::FETCH_COLUMN);
}

function indexCompactMark(PDO $db): string {
    return (string)$db->query('SELECT NOW() - INTERVAL 2 MINUTE')->fetchColumn();
}

function indexCompactRangeHashes(PDO $db, int $from, int $to): array {
    $st = $db->prepare('SELECT o.info_hash FROM index_files o LEFT JOIN index_files_new n
                            ON n.id = o.id AND n.info_hash = o.info_hash AND n.size = o.size AND BINARY n.path = BINARY o.path
                         WHERE o.id > ? AND o.id <= ? AND n.id IS NULL
                         UNION
                        SELECT n.info_hash FROM index_files_new n LEFT JOIN index_files o ON o.id = n.id AND o.info_hash = n.info_hash
                         WHERE n.id > ? AND n.id <= ? AND o.id IS NULL');
    $st->execute([$from, $to, $from, $to]);
    return $st->fetchAll(PDO::FETCH_COLUMN);
}

function indexCompactCheck(PDO $db, array $c, ?float $deadline, array $opt): array {
    $span = max(1, (int)($opt['span'] ?? IDX_COMPACT_SPAN));
    $sum = [];
    foreach (['index_files', 'index_files_new'] as $t) {
        $sum[] = $db->prepare("SELECT COUNT(*), SUM(id), SUM(size), BIT_XOR(CRC32(CONCAT(info_hash, path))) FROM `$t` WHERE id > ? AND id <= ?");
    }
    $i = 0;
    while ($c['checked'] < $c['cursor']) {
        if ($i % 10 === 0) {
            indexCompactGuard($db, $opt);
            if ($i > 0) indexCompactSave(['checked' => $c['checked'], 'fixed' => $c['fixed'], 'error' => null]);
        }
        $to = $c['checked'] + $span;
        for ($try = 0; $try < 20; $try++) {
            $got = [];
            foreach ($sum as $st) { $st->execute([$c['checked'], $to]); $got[] = $st->fetch(PDO::FETCH_NUM); $st->closeCursor(); }
            if ($got[0] === $got[1]) break;
            $off = indexCompactRangeHashes($db, $c['checked'], $to);
            $n = $off ? indexCompactLevel($db, $off, 'index_files', 'index_files_new') : 0;
            $c['fixed'] += $n;
            if ($off && $n === 0 && $try >= 5) {
                error_log('[index compact] the rows ' . $c['checked'] . '-' . $to . ' differ: ' . json_encode($got));
                throw new IndexCompactAbort('mismatch');
            }
        }
        $c['checked'] = $to;
        $i++;
        if ($deadline !== null && microtime(true) >= $deadline) break;
    }
    $c = indexCompactSave(['checked' => $c['checked'], 'fixed' => $c['fixed'], 'error' => null]);
    return $c['checked'] >= $c['cursor'] ? indexCompactSave(['phase' => 'swap']) : $c;
}

function indexCompactSwap(PDO $db, array $c, array $opt): array {
    $t = indexCompactTables($db);
    if (isset($t['index_files_old']) && !isset($t['index_files_new'])) return indexCompactSettle($db, $c, $opt);
    for ($i = 0; $i < 8; $i++) {
        $mark = indexCompactMark($db);
        $off = indexCompactLevel($db, indexCompactTouched($db, $c['since']), 'index_files', 'index_files_new');
        $before = $c['copied'];
        $c = indexCompactCopy($db, $c, null, $opt);
        $c = indexCompactSave(['since' => $mark]);
        if ($off === 0 && $c['copied'] - $before < IDX_COMPACT_CHUNK) break;
    }
    $gap = (int)$db->query('SELECT COALESCE(MAX(id), 0) FROM index_files')->fetchColumn() + IDX_COMPACT_ID_GAP;
    $db->exec('ALTER TABLE index_files_new AUTO_INCREMENT = ' . $gap);
    $c = indexCompactSave(['gap' => $gap]);
    if (isset($opt['before_rename'])) ($opt['before_rename'])();
    indexCompactGuard($db, $opt);
    $db->exec('RENAME TABLE index_files TO index_files_old, index_files_new TO index_files');
    if (isset($opt['after_rename'])) ($opt['after_rename'])();
    return indexCompactSettle($db, $c, $opt);
}

function indexCompactSettle(PDO $db, array $c, array $opt): array {
    $st = $db->prepare('SELECT DISTINCT info_hash FROM index_files_old WHERE id > ?');
    $st->execute([$c['cursor']]);
    $late = $st->fetchAll(PDO::FETCH_COLUMN);
    indexCompactLevel($db, array_merge($late, indexCompactTouched($db, $c['since'])), 'index_files_old', 'index_files', (int)$c['gap']);
    $db->exec('DROP TABLE index_files_old');
    $p = indexCompactPlan($db, $opt);
    return $p['hashes']['todo'] ? indexCompactSave(['phase' => 'hashes', 'error' => null]) : indexCompactDone($db, $opt);
}

function indexCompactDone(PDO $db, array $opt): array {
    $t = indexCompactTables($db);
    indexStatusCacheDrop();
    return indexCompactSave(['phase' => '', 'stop' => false, 'error' => null, 'finished_at' => time(),
        'after' => ['files' => $t['index_files']['bytes'] ?? 0, 'hashes' => $t['index_hashes']['bytes'] ?? 0, 'free' => indexCompactFree($db, $opt)]]);
}

function indexCompactRebuildSql(PDO $db, int $bytes): array {
    $plain = 'ALTER TABLE index_hashes FORCE';
    $v = (string)$db->query('SELECT VERSION()')->fetchColumn();
    if (stripos($v, 'mariadb') === false || version_compare($v, '11.2', '<')) return [$plain];
    try { $dir = trim((string)$db->query('SELECT @@tmpdir')->fetchColumn()); } catch (\Throwable $e) { $dir = ''; }
    $room = $dir !== '' ? @disk_free_space(explode(PATH_SEPARATOR, $dir)[0]) : false;
    if ($room === false || $room < 2.2 * $bytes) return [$plain];
    return ['ALTER TABLE index_hashes FORCE, ALGORITHM=COPY, LOCK=NONE', $plain];
}

function indexCompactHold(array $files, int $seconds): array {
    $held = [];
    $until = microtime(true) + $seconds;
    foreach ($files as $f) {
        $h = @fopen($f, 'c');
        if (!$h) continue;
        while (!@flock($h, LOCK_EX | LOCK_NB) && microtime(true) < $until) usleep(500000);
        $held[] = $h;
    }
    return $held;
}

function indexCompactRebuild(PDO $db, array $c, array $opt): array {
    $p = indexCompactPlan($db, $opt);
    if (!$p['hashes']['todo']) return indexCompactDone($db, $opt);
    if ($c['stop']) throw new IndexCompactAbort('');
    if ($p['free'] !== null && $p['free'] < $p['hashes']['needs'] + $p['floor']) throw new IndexCompactAbort('disk');
    indexCompactSave(['error' => null]);
    $held = indexCompactHold([indexPollLockFile(), indexPruneLockFile()], IDX_COMPACT_POLL_WAIT);
    try {
        if (isset($opt['before_rebuild'])) ($opt['before_rebuild'])();
        $db->exec('SET SESSION lock_wait_timeout = 120');
        $sqls = $opt['rebuild'] ?? indexCompactRebuildSql($db, $p['hashes']['bytes']);
        foreach ($sqls as $k => $sql) {
            try { $db->exec($sql); break; }
            catch (\Throwable $e) {
                if ($k === array_key_last($sqls) || indexCompactIsLockWait($e)) throw $e;
                error_log('[index compact] ' . $e->getMessage());
            }
        }
    } finally {
        foreach ($held as $h) { @flock($h, LOCK_UN); @fclose($h); }
    }
    indexStateUpdate(function (array &$s) { $s['names_rebuilt_at'] = time(); return true; });
    return indexCompactDone($db, $opt);
}

const IDX_NAMES_RETRY = 3600;
const IDX_OLD_WAY_DAYS = 14;

const IDX_OLD_WAY = [
    ['schemaIndexExists', 'ft_index_name', 'DROP INDEX ft_index_name', 0],
    ['schemaIndexExists', 'idx_index_eff_seed', 'DROP INDEX idx_index_eff_seed', 0],
    ['schemaColumnExists', 'eff_seeders', 'DROP COLUMN eff_seeders', 0],
    ['schemaColumnExists', 'scrape_seeders', 'DROP COLUMN scrape_seeders, DROP COLUMN scrape_leechers, DROP COLUMN scrape_completed, DROP COLUMN scraped_at', IDX_OLD_WAY_DAYS],
];

function indexOldWayDrop(PDO $db, string $sql, bool $column): bool {
    try {
        $db->exec("ALTER TABLE index_hashes $sql" . ($column ? ', ALGORITHM=INSTANT' : ''));
        return true;
    } catch (\PDOException $e) {
        $copy = $column && in_array((int)($e->errorInfo[1] ?? 0), [1845, 1846], true);
        if ($copy && indexRowsEstimate($db) < IDX_COUNTS_INLINE_ROWS) { $db->exec("ALTER TABLE index_hashes $sql"); return true; }
        if (!$copy) error_log('[index] ' . $e->getMessage());
        return false;
    }
}

function indexOldWayTick(PDO $db, array $opt = []): array {
    $s = indexStateRead();
    $now = (int)($opt['now'] ?? time());
    if ($s['old_way_gone'] || $now - (int)$s['names_try_at'] < IDX_NAMES_RETRY) return [];
    $from = (int)$s['old_way_from'] ?: $now;
    if (!$s['old_way_from']) foreach (['listcount_*', 'cat*'] as $f) array_map('unlink', glob(__DIR__ . "/../../config/index_{$f}_cache.json") ?: []);
    indexStateUpdate(function (array &$st) use ($now, $from) { [$st['names_try_at'], $st['old_way_from']] = [$now, $from]; return true; });
    [, $wait] = indexCompactSessionVar($db, ['lock_wait_timeout']);
    $gone = [];
    $all = true;
    try {
        $db->exec('SET SESSION lock_wait_timeout = 5');
        foreach (IDX_OLD_WAY as [$exists, $name, $sql, $days]) {
            if (!$exists($db, 'index_hashes', $name)) continue;
            if ($now - $from < $days * 86400 || !indexOldWayDrop($db, $sql, str_starts_with($sql, 'DROP COLUMN'))) { $all = false; break; }
            $gone[] = $name;
        }
    } finally {
        if ($wait !== '') $db->exec('SET SESSION lock_wait_timeout = ' . (int)$wait);
    }
    indexStateUpdate(function (array &$st) use ($gone, $now, $all) {
        if (in_array('ft_index_name', $gone, true)) $st['names_dropped_at'] = $now;
        $st['old_way_gone'] = $all;
        return true;
    });
    return $gone;
}

function indexCompactTick(PDO $db, array $opt = []): array {
    $out = ['dropped' => [], 'phase' => '', 'state' => null];
    try {
        $out['dropped'] = indexOldWayTick($db, $opt);
        $c = indexCompactState();
        if (indexCompactActive($c)) { $out['phase'] = $c['phase']; $out['state'] = indexCompactStep($db, $opt); }
    } catch (\Throwable $e) {
        error_log('[index compact tick] ' . $e->getMessage());
    }
    return $out;
}

function indexCompactProgress(PDO $db): ?int {
    try {
        $r = $db->query("SELECT STAGE, MAX_STAGE, PROGRESS FROM information_schema.PROCESSLIST WHERE INFO LIKE 'ALTER TABLE index_hashes FORCE%' LIMIT 1")->fetch(PDO::FETCH_NUM);
    } catch (\Throwable $e) { return null; }
    if (!$r || (int)$r[1] <= 0) return null;
    return max(0, min(99, (int)floor((max(0, (int)$r[0] - 1) * 100 + (float)$r[2]) / (int)$r[1])));
}

function indexCompactStatus(PDO $db, array $opt = []): array {
    $p = indexCompactPlan($db, $opt);
    $c = indexCompactState();
    $s = indexStateRead();
    $active = indexCompactActive($c);
    $dir = indexCompactDataDir($db);
    $total = $dir !== '' ? @disk_total_space($dir) : false;
    $need = ($p['files']['todo'] ? $p['files']['needs'] : $p['hashes']['needs']) + $p['floor'];
    $why = null;
    if ($p['leftover'] && !$active) $why = 'leftover';
    elseif (!$p['files']['todo'] && !$p['hashes']['todo']) $why = 'nothing';
    elseif ($p['free'] !== null && $p['free'] < $need) $why = 'disk';
    $done = $c['phase'] === 'files' && $c['top'] > 0 ? min(99, (int)floor(100 * $c['cursor'] / $c['top'])) : null;
    if ($c['phase'] === 'check' && $c['cursor'] > 0) $done = min(99, (int)floor(100 * $c['checked'] / $c['cursor']));
    if ($c['phase'] === 'hashes') $done = indexCompactProgress($db);
    return [
        'files' => $p['files'], 'hashes' => $p['hashes'], 'free' => $p['free'], 'total' => $total === false ? null : (int)$total, 'need' => $need,
        'names' => (int)$s['names_dropped_at'] === 0 ? '' : ((int)$s['names_rebuilt_at'] >= (int)$s['names_dropped_at'] ? 'rebuilt' : 'dropped'),
        'run' => ['active' => $active, 'phase' => $c['phase'], 'percent' => $done, 'copied' => $c['copied'], 'started_at' => $c['started_at'],
                  'updated_at' => $c['updated_at'], 'finished_at' => $c['finished_at'], 'stopping' => (bool)$c['stop'],
                  'error' => $c['error'] === null ? null : (str_starts_with((string)$c['error'], 'sql: ') ? 'sql' : $c['error']),
                  'detail' => str_starts_with((string)$c['error'], 'sql: ') ? substr((string)$c['error'], 5) : null,
                  'before' => $c['before'], 'after' => $c['after']],
        'can_start' => !$active && $why === null, 'why' => $active ? null : $why, 'now' => time(),
    ];
}
