<?php
const LOADS_ITSELF = true;
require_once __DIR__ . '/_lib.php';
$real = dirname(__DIR__);

$src = fn(string $f): string => (string)@file_get_contents($real . '/' . $f);

$root = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'compact_' . bin2hex(random_bytes(4));
$copy = function (string $from, string $to) use (&$copy): void {
    @mkdir($to, 0700, true);
    foreach (scandir($from) ?: [] as $f) {
        if ($f === '.' || $f === '..') continue;
        if (is_dir("$from/$f")) $copy("$from/$f", "$to/$f"); else copy("$from/$f", "$to/$f");
    }
};
$copy($real . '/includes', $root . '/includes');
$copy($real . '/lang', $root . '/lang');
@mkdir($root . '/config', 0700, true);
foreach (['app.php', 'database.php'] as $f) if (is_file("$real/config/$f")) copy("$real/config/$f", "$root/config/$f");
require_once $root . '/includes/bootstrap.php';
foreach (SITE_PARTS as $f) require_once "$root/includes/$f.php";
$wipe = function (string $d) use (&$wipe): void {
    foreach (scandir($d) ?: [] as $f) { if ($f === '.' || $f === '..') continue; is_dir("$d/$f") ? $wipe("$d/$f") : @unlink("$d/$f"); }
    @rmdir($d);
};

$db = testScratch(false);

$one = fn(string $sql, array $p = []) => (function () use ($db, $sql, $p) { $s = $db->prepare($sql); $s->execute($p); return $s->fetchColumn(); })();
$has = fn(string $t): bool => (bool)$one('SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ?', [$t]);
$apart = fn(string $a, string $b): int => (int)$one("SELECT COUNT(*) FROM `$a` a LEFT JOIN `$b` b ON b.id = a.id AND b.info_hash = a.info_hash AND b.path = a.path AND b.size = a.size WHERE b.id IS NULL")
                                        + (int)$one("SELECT COUNT(*) FROM `$b` a LEFT JOIN `$a` b ON b.id = a.id AND b.info_hash = a.info_hash WHERE b.id IS NULL");
$hash = fn(int $i): string => 'c0a1000' . sprintf('%033x', $i);
$plenty = ['free' => fn() => 900 * 1073741824, 'min_rows' => 100, 'chunk' => 100, 'span' => 90];

try {
    foreach (trackerSchemaStatements() as $s) {
        if (is_string($s) && preg_match('/CREATE TABLE IF NOT EXISTS `(index_hashes|index_files|index_catalog|whitelist|banned_hashes)`/', $s)) $db->exec($s);
    }
    $db->exec('ALTER TABLE index_hashes ADD COLUMN scrape_seeders INT UNSIGNED DEFAULT NULL, ADD COLUMN scrape_leechers INT UNSIGNED DEFAULT NULL, ADD COLUMN scrape_completed INT UNSIGNED DEFAULT NULL, ADD COLUMN scraped_at DATETIME DEFAULT NULL');
    $db->exec('ALTER TABLE index_hashes ADD COLUMN eff_seeders INT UNSIGNED GENERATED ALWAYS AS (COALESCE(scrape_seeders, last_seeders)) VIRTUAL, ADD KEY idx_index_eff_seed (eff_seeders, info_hash), ADD FULLTEXT KEY ft_index_name (name)');
    $db->exec("CREATE TABLE IF NOT EXISTS `settings` (`key` VARCHAR(64) NOT NULL PRIMARY KEY, `value` TEXT) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4");
    $row = $db->prepare("INSERT INTO index_hashes (info_hash, name, meta_status, meta_fetched_at, meta_source, last_seeders, files_count) VALUES (?, ?, 'done', NOW() - INTERVAL 5 HOUR, ?, ?, ?)");
    $file = $db->prepare('INSERT INTO index_files (id, info_hash, path, size) VALUES (?, ?, ?, ?)');
    $id = 0;
    $fill = function () use ($db, $row, $file, $hash, &$id): void {
        foreach (['index_hashes', 'index_files', 'index_catalog'] as $t) $db->exec("DELETE FROM `$t`");
        $id = 0;
        $db->beginTransaction();
        for ($i = 1; $i <= 240; $i++) {
            $row->execute([$hash($i), "Some Show $i 1080p", $i === 30 ? fedSource(7) : null, $i, $i % 17 + 1]);
            for ($k = 0; $k <= $i % 17; $k++) {
                $id++;
                if ($id === 50) $id = 60;
                $file->execute([$id, $hash($i), "Show $i/episode $k part.mkv", 1000 + $k]);
            }
        }
        $db->commit();
        $db->query('ANALYZE TABLE index_files, index_hashes')->fetchAll();
    };
    $fill();
    $rows = (int)$one('SELECT COUNT(*) FROM index_files');

    $p = indexCompactPlan($db, ['free' => fn() => null]);
    check('a small index has nothing to shrink', !$p['files']['todo'] && !$p['hashes']['todo'] && indexCompactStart($db)['error'] === 'nothing');
    $r = indexCompactStart($db, ['free' => fn() => 1000] + $plenty);
    check('without room the work does not start', $r['ok'] === false && $r['error'] === 'disk' && $r['free'] === 1000 && !$has('index_files_new'), json_encode($r));

    $r = indexCompactStart($db, $plenty);
    $ddl = $has('index_files_new') ? (string)$db->query('SHOW CREATE TABLE index_files_new')->fetch(PDO::FETCH_NUM)[1] : '';
    check('the new table is made compressed, with the same keys', $r['ok'] && stripos($ddl, 'PAGE_COMPRESSED') !== false && str_contains($ddl, 'ft_if_path') && str_contains($ddl, 'idx_if_hash'), $ddl);
    check('a second start is refused while one runs', indexCompactStart($db, $plenty)['error'] === 'running');
    $c = indexCompactStep($db, ['seconds' => 0] + $plenty);
    check('a step with no time left copies one portion', $c['phase'] === 'files' && $c['copied'] === 100 && (int)$one('SELECT COUNT(*) FROM index_files_new') === 100, json_encode($c));
    $c = indexCompactStep($db, ['seconds' => 0] + $plenty);
    check('the next step goes on from there', $c['copied'] === 200, json_encode($c));
    check('… and the share done is told', indexCompactStatus($db, $plenty)['run']['percent'] > 0);

    $a = $hash(5); $b = $hash(6); $peer = $hash(30); $late = $hash(9001);
    check('the torrents to be changed are copied already', (int)$one('SELECT COUNT(*) FROM index_files_new WHERE info_hash IN (?, ?)', [$a, $b]) === 13);
    $db->prepare('DELETE FROM index_files WHERE info_hash = ?')->execute([$a]);
    foreach (['new one', 'new two'] as $x) $db->prepare('INSERT INTO index_files (info_hash, path, size) VALUES (?, ?, 7)')->execute([$a, "resolved again/$x.bin"]);
    $db->prepare('UPDATE index_hashes SET meta_fetched_at = NOW() WHERE info_hash = ?')->execute([$a]);
    indexDelete($db, [$b]);
    check('a torrent deleted meanwhile leaves the new table at once', (int)$one('SELECT COUNT(*) FROM index_files_new WHERE info_hash = ?', [$b]) === 0
          && (int)$one('SELECT COUNT(*) FROM index_files WHERE info_hash = ?', [$b]) === 0);
    fedPurgeStep($db, [], 7);
    check('… and so does one a peer is purged of', (int)$one('SELECT COUNT(*) FROM index_files_new WHERE info_hash = ?', [$peer]) === 0);
    $row->execute([$late, 'Committed Late', null, 1, 3]);
    $db->prepare('UPDATE index_hashes SET meta_fetched_at = NOW() WHERE info_hash = ?')->execute([$late]);
    foreach ([51, 52, 53] as $x) $file->execute([$x, $late, "late/$x.bin", $x]);

    $held = fopen(indexCompactLockFile(), 'c'); flock($held, LOCK_EX);
    $c = indexCompactStep($db, $plenty);
    check('only one process works at a time', $c['busy'] === true && $c['copied'] === 200, json_encode($c));
    flock($held, LOCK_UN); fclose($held);

    $extra = $hash(9002); $again = $hash(7); $seen = [];
    $opt = $plenty + [
        'before_rename' => function () use ($db, $apart, $one, $late, $extra, $row, &$seen): void {
            $seen['apart'] = $apart('index_files', 'index_files_new');
            $seen['late'] = (int)$one('SELECT COUNT(*) FROM index_files_new WHERE info_hash = ?', [$late]);
            $row->execute([$extra, 'Written At The Last Moment', null, 1, 2]);
            $db->prepare('UPDATE index_hashes SET meta_fetched_at = NOW() WHERE info_hash = ?')->execute([$extra]);
            foreach (['x', 'y'] as $x) $db->prepare('INSERT INTO index_files (info_hash, path, size) VALUES (?, ?, 5)')->execute([$extra, "last/$x.bin"]);
        },
        'after_rename' => function () use ($db, $again): void {
            $db->prepare('DELETE FROM index_files WHERE info_hash = ?')->execute([$again]);
            $db->prepare('INSERT INTO index_files (info_hash, path, size) VALUES (?, ?, 5)')->execute([$again, 'after the switch.bin']);
            $db->prepare('UPDATE index_hashes SET meta_fetched_at = NOW() WHERE info_hash = ?')->execute([$again]);
        },
    ];
    $iso = $db->query("SHOW SESSION VARIABLES WHERE Variable_name IN ('tx_isolation', 'transaction_isolation', 'lock_wait_timeout')")->fetchAll(PDO::FETCH_KEY_PAIR);
    for ($i = 0; $i < 60 && indexCompactActive(); $i++) $c = indexCompactStep($db, $opt);
    check('the work ends by itself', !indexCompactActive() && $c['error'] === null && $c['finished_at'] > 0 && is_array($c['after']), json_encode($c));
    check('right before the switch both tables held the same rows', ($seen['apart'] ?? -1) === 0, json_encode($seen));
    check('… and the comparison had put some right', $c['fixed'] > 0, json_encode($c));
    check('… rows committed late with older numbers among them', ($seen['late'] ?? 0) === 3, json_encode($seen));
    check('the list written at the last moment is there', (int)$one('SELECT COUNT(*) FROM index_files WHERE info_hash = ?', [$extra]) === 2);
    check('a list written after the switch is left alone', $one('SELECT GROUP_CONCAT(path) FROM index_files WHERE info_hash = ?', [$again]) === 'after the switch.bin');
    check('a torrent resolved again has only its new list', $one('SELECT GROUP_CONCAT(path ORDER BY id) FROM index_files WHERE info_hash = ?', [$a]) === 'resolved again/new one.bin,resolved again/new two.bin');
    $want = $rows - 6 - 7 - 14 + 2 + 3 + 2 - 8 + 1;
    check('nothing else came or went', (int)$one('SELECT COUNT(*) FROM index_files') === $want, $one('SELECT COUNT(*) FROM index_files') . ' of ' . $want);
    check('the old and the unfinished tables are gone', !$has('index_files_old') && !$has('index_files_new'));
    check('the table in use is compressed', indexCompactTables($db)['index_files']['compressed']);
    check('the search inside file names finds the same', (int)$one("SELECT COUNT(*) FROM index_files WHERE MATCH(path) AGAINST('+episode*' IN BOOLEAN MODE)") === (int)$one("SELECT COUNT(*) FROM index_files WHERE path LIKE '%episode%'"));
    check('new rows are numbered past the old ones', (int)$one('SELECT MIN(id) FROM index_files WHERE info_hash = ?', [$again]) >= IDX_COMPACT_ID_GAP);
    check('the connection gets its settings back', $db->query("SHOW SESSION VARIABLES WHERE Variable_name IN ('tx_isolation', 'transaction_isolation', 'lock_wait_timeout')")->fetchAll(PDO::FETCH_KEY_PAIR) === $iso);
    check('a compressed index has nothing more to shrink', indexCompactStart($db, $plenty)['error'] === 'nothing');

    $db->exec('ALTER TABLE index_files PAGE_COMPRESSED=0, FORCE');
    $fill();
    indexCompactStart($db, $plenty);
    indexCompactStep($db, ['seconds' => 0] + $plenty);
    $r = indexCompactStop($db);
    check('stopping drops the unfinished table and keeps the old one', $r['ok'] && !$has('index_files_new') && (int)$one('SELECT COUNT(*) FROM index_files') === $rows
          && indexCompactState()['phase'] === '' && indexCompactState()['error'] === null && indexCompactStop($db)['error'] === 'idle');

    indexCompactStart($db, $plenty);
    $held = fopen(indexCompactLockFile(), 'c'); flock($held, LOCK_EX);
    indexCompactStop($db);
    check('a stop asked for in the middle of a step waits for that step', $has('index_files_new') && indexCompactState()['stop'] === true);
    flock($held, LOCK_UN); fclose($held);
    indexCompactStep($db, $plenty);
    check('… which then cleans up', !$has('index_files_new') && !indexCompactActive() && indexCompactState()['stop'] === false);

    indexCompactStart($db, $plenty);
    indexCompactStep($db, ['seconds' => 0] + $plenty);
    $c = indexCompactStep($db, ['free' => fn() => 1000] + $plenty);
    check('a disk that fills up ends the work and frees its space', $c['phase'] === '' && $c['error'] === 'disk' && !$has('index_files_new') && (int)$one('SELECT COUNT(*) FROM index_files') === $rows, json_encode($c));

    indexCompactStart($db, $plenty);
    indexCompactStep($db, ['seconds' => 0] + $plenty);
    indexCompactStep($db, ['seconds' => 0] + $plenty);
    indexCompactSave(['cursor' => 0]);
    $seen = [];
    $o = $plenty + ['before_rename' => function () use ($apart, &$seen): void { $seen['apart'] = $apart('index_files', 'index_files_new'); }];
    for ($i = 0; $i < 60 && indexCompactActive(); $i++) $c = indexCompactStep($db, $o);
    check('a run that lost its place starts over the copied rows without doubling them', ($seen['apart'] ?? -1) === 0 && (int)$one('SELECT COUNT(*) FROM index_files') === $rows, json_encode($seen));

    $db->exec('ALTER TABLE index_files PAGE_COMPRESSED=0, FORCE');
    $db->query('ANALYZE TABLE index_files')->fetchAll();
    indexCompactStart($db, $plenty);
    $c = indexCompactState();
    while ($c['phase'] === 'files') $c = indexCompactStep($db, ['seconds' => 0] + $plenty);
    check('after the copy every row is compared', $c['phase'] === 'check' && $c['checked'] === 0, json_encode($c));
    $db->exec("UPDATE index_files_new SET path = CONCAT(path, 'x') WHERE id = 77");
    $c = indexCompactStep($db, $plenty);
    check('a row that reads differently ends the work and the old table stays', $c['phase'] === '' && $c['error'] === 'mismatch' && !$has('index_files_new') && (int)$one('SELECT COUNT(*) FROM index_files') === $rows, json_encode($c));
    indexCompactStart($db, $plenty);
    $c = indexCompactState();
    while ($c['phase'] === 'files') $c = indexCompactStep($db, ['seconds' => 0] + $plenty);
    $db->exec('DELETE FROM index_files_new WHERE id BETWEEN 200 AND 260');
    try { indexCompactStep($db, $plenty + ['after_rename' => function (): void { throw new RuntimeException('killed'); }]); } catch (\Throwable $e) {}
    check('a failure right after the switch keeps the work open', $has('index_files_old') && indexCompactState()['phase'] === 'swap', json_encode(indexCompactState()));
    $c = indexCompactStep($db, $plenty);
    check('… and the next step finishes it', !$has('index_files_old') && $c['phase'] === '' && $c['error'] === null && (int)$one('SELECT COUNT(*) FROM index_files') === $rows, json_encode($c));

    $db->exec('CREATE TABLE index_files_old LIKE index_files');
    check('a table left behind stops a new start', indexCompactStart($db, $plenty)['error'] === 'leftover' && indexCompactStatus($db, $plenty)['why'] === 'leftover');
    $db->exec('DROP TABLE index_files_old');

    $old = fn(): array => array_values(array_filter(['ft_index_name', 'idx_index_eff_seed', 'eff_seeders', 'scrape_seeders', 'scraped_at'],
                                                    fn($x) => schemaIndexExists($db, 'index_hashes', $x) || schemaColumnExists($db, 'index_hashes', $x)));
    $cache = "$root/config/index_listcount_0123456789abcdef_cache.json";
    foreach ([$cache, "$root/config/index_cat_total_1_wl_any_cache.json", "$root/config/index_counts_cache.json"] as $f) file_put_contents($f, '{}');
    $gone = indexOldWayTick($db);
    check('what only the older way of searching read is dropped', $gone === ['ft_index_name', 'idx_index_eff_seed', 'eff_seeders'] && $old() === ['scrape_seeders', 'scraped_at'], json_encode([$gone, $old()]));
    check('… with its counts, and nobody else\'s', !is_file($cache) && count(glob("$root/config/*_cache.json")) === 1, implode(', ', glob("$root/config/*_cache.json")));
    check('… once', indexOldWayTick($db) === [] && indexStateRead()['names_dropped_at'] > 0);
    check('the columns the version before still writes stay for two weeks', indexOldWayTick($db, ['now' => time() + 13 * 86400]) === [] && count($old()) === 2);
    check('… and then go as well', indexOldWayTick($db, ['now' => time() + 15 * 86400]) === ['scrape_seeders'] && $old() === [] && indexStateRead()['old_way_gone'] === true, implode(', ', $old()));
    testCatalogue($db);
    $names = array_column(indexSearchCatalogue($db, ['search_count_common_words' => '1'], ['search' => 'show 12', 'per_page' => 50, 'sort' => 'seeders:desc'])['rows'], 'name');
    check('the names are found as before', in_array('Some Show 12 1080p', $names, true), implode(', ', $names));

    $st = indexCompactStatus($db, $plenty);
    check('the rebuild is offered after the index is gone', $st['names'] === 'dropped' && $st['can_start'] === true, json_encode($st));
    $r = indexCompactStart($db, $plenty);
    check('with the lists compressed it goes straight to the main table', $r['ok'] && indexCompactState()['phase'] === 'hashes');
    check('… and does not say how far it is before it has begun', indexCompactStatus($db, $plenty)['run']['percent'] === null);
    check('nobody rebuilds yet, so the poll goes on', !indexCompactRebuilding());
    $held = fopen(indexCompactLockFile(), 'c'); flock($held, LOCK_EX);
    check('while the table is rebuilt the poll waits', indexCompactRebuilding() && indexCompactStop($db)['error'] === 'late');
    flock($held, LOCK_UN); fclose($held);
    $before = (int)$one('SELECT COUNT(*) FROM index_hashes');
    $busy = null;
    $c = indexCompactStep($db, $plenty + ['before_rebuild' => function () use (&$busy): void {
        $busy = 0;
        foreach ([indexPollLockFile(), indexPruneLockFile()] as $f) { $h = fopen($f, 'c'); if (!flock($h, LOCK_EX | LOCK_NB)) $busy++; fclose($h); }
    }]);
    $h = fopen(indexPollLockFile(), 'c');
    check('no poll and no prune can start during the rebuild, and both can after it', $busy === 2 && flock($h, LOCK_EX | LOCK_NB), json_encode($busy));
    fclose($h);
    $st = indexCompactStatus($db, $plenty);
    check('the main table is rebuilt', $c['phase'] === '' && $c['error'] === null && $st['names'] === 'rebuilt' && $st['why'] === 'nothing' && (int)$one('SELECT COUNT(*) FROM index_hashes') === $before, json_encode($c));
    check('an online rebuild is chosen only with room for its temporary files', count(indexCompactRebuildSql($db, PHP_INT_MAX >> 8)) === 1
          && (version_compare((string)$db->query('SELECT VERSION()')->fetchColumn(), '11.2', '<') || str_contains(indexCompactRebuildSql($db, 1)[0], 'LOCK=NONE')));
    indexStateUpdate(function (array &$s) { $s['names_rebuilt_at'] = 0; return true; });
    indexCompactStart($db, $plenty);
    $c = indexCompactStep($db, $plenty + ['rebuild' => ['ALTER TABLE index_hashes FORCE, ALGORITHM=NOSUCH', 'ALTER TABLE index_hashes FORCE']]);
    check('when the online way is refused the plain one is used', $c['error'] === null && indexStateRead()['names_rebuilt_at'] > 0, json_encode($c));

    indexStateUpdate(function (array &$s) { foreach (['names_dropped_at', 'names_rebuilt_at', 'names_try_at', 'old_way_from'] as $k) $s[$k] = 0; $s['old_way_gone'] = false; return true; });
    check('a new install has nothing to drop and nothing to rebuild', indexOldWayTick($db) === [] && indexStateRead()['old_way_gone'] === true && indexStateRead()['names_dropped_at'] === 0
          && indexCompactStatus($db, $plenty)['names'] === '');

    putenv('TRACKER_DB=' . $one('SELECT DATABASE()'));
    exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($real . '/tools/index_compact.php') . ' status 2>&1', $out, $code);
    check('the command line tool tells the state', $code === 0 && str_starts_with($out[0] ?? '', 'index_files:'), implode(' | ', $out));
} finally {
    $db = null;
    $wipe($root);
}

check('the route is there and only the owner may use it', apiKnows('admin/index_disk') && adminEndpointPermission('admin/index_disk') === null);
check('what the owner does is logged', auditEndpointAction('admin/index_disk') === 'index.compact');
$jan = $src('tools/janitor.php');
check('the janitor works on it last and holds the poll during a rebuild', str_contains($jan, "\$on = !\$hold && indexEnabled(\$cfg);") && str_contains($jan, "if (!\$hold) jobRun('compact'") && inOrder($jan, 'imagesRemoteTick($db, $cfg)', 'indexCompactTick($db)'));
$page = $src('templates/admin/index_page.php');
check('the card is drawn for the owner', substr_count($page, "adminPageAllowed(\$db, \$cfg, 'settings')") === 2 && str_contains($page, 'id="idx-disk-card"') && str_contains($page, 'admin-index-disk.js'));

finish();
