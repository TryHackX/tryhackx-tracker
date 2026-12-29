<?php
require_once __DIR__ . '/_lib.php';
$root = dirname(__DIR__);

$db = getDb(); $cfg = getSettings($db); ensureSchema($db, $cfg);
$cfg = getSettings($db, true);
foreach (['index_hashes', 'index_files', 'whitelist', 'whitelist_files', 'banned_hashes'] as $t) $db->exec("TRUNCATE TABLE `$t`");
@unlink(indexStateFile());
indexTotalCacheDrop(); indexStatusCacheDrop();
$tmp = sys_get_temp_dir();

function makeScrape(array $entries, bool $gzip, string $path): void {
    $body = 'd5:filesd';
    foreach ($entries as $e) {
        $body .= '20:' . hex2bin($e[0]) . 'd8:completei' . $e[1] . 'e10:downloadedi' . ($e[3] ?? 0) . 'e10:incompletei' . ($e[2] ?? 0) . 'ee';
    }
    $body .= 'ee';
    if ($gzip) { $fh = gzopen($path, 'wb1'); gzwrite($fh, $body); gzclose($fh); }
    else file_put_contents($path, $body);
}
function h(int $i): string { return substr(sprintf('%040x', $i * 0x9E3779B1 + 1), -40); }

$cfg['index_enabled'] = '1';
$cfg['index_min_seeders'] = '1';
$cfg['index_grace_days'] = '3';
$cfg['index_protect_days'] = '10';
$cfg['index_max_rows'] = '200000';
$cfg['index_poll_budget'] = '30';
$cfg['index_meta_daily_budget'] = '5';

$entries = [];
for ($i = 1; $i <= 100; $i++) $entries[] = [h($i), $i <= 60 ? ($i % 4) : ($i), $i, $i * 2];
$expectKept = 0; foreach ($entries as $e) if ($e[1] >= 1) $expectKept++;
$file = $tmp . '/idx_test.gz'; makeScrape($entries, true, $file);
$p = indexPoll($db, $cfg, function () use ($file) { return ['file' => $file, 'gzip' => true]; }, 1000000);
check('poll ok', $p['ok'] && $p['error'] === null, json_encode($p));
check('poll parsed all 100 entries', $p['entries'] === 100, (string)$p['entries']);
check('poll kept only complete>=1', $p['kept'] === $expectKept, $p['kept'] . ' vs ' . $expectKept);
$rows = (int)$db->query("SELECT COUNT(*) FROM index_hashes")->fetchColumn();
check('rows inserted = kept', $rows === $expectKept, (string)$rows);
$row = $db->query("SELECT * FROM index_hashes WHERE info_hash = '" . h(2) . "'")->fetch(PDO::FETCH_ASSOC);
check('row has grace_until, meta none, seen_count 1', $row && $row['meta_status'] === 'none' && (int)$row['seen_count'] === 1 && $row['grace_until'] !== null, json_encode($row));
$r1 = $db->query("SELECT last_seeders, peak_seeders, last_leechers FROM index_hashes WHERE info_hash = '" . h(1) . "'")->fetch(PDO::FETCH_ASSOC);
check('kept row seeders/peak/leechers', (int)$r1['last_seeders'] === 1 && (int)$r1['peak_seeders'] === 1 && (int)$r1['last_leechers'] === 1, json_encode($r1));

$db->exec("UPDATE index_hashes SET last_seen = NOW() - INTERVAL 7 HOUR WHERE info_hash = '" . h(1) . "'");
$entries2 = [[h(1), 5, 2, 10], [h(2), 0, 3, 4]];
$file2 = $tmp . '/idx_test2.gz'; makeScrape($entries2, true, $file2);
$p2 = indexPoll($db, $cfg, function () use ($file2) { return ['file' => $file2, 'gzip' => true]; }, 1000100);
$r1b = $db->query("SELECT seen_count, last_seeders, peak_seeders, last_seen FROM index_hashes WHERE info_hash = '" . h(1) . "'")->fetch(PDO::FETCH_ASSOC);
check('second poll: seen_count incremented, peak=max(1,5)=5', (int)$r1b['seen_count'] === 2 && (int)$r1b['last_seeders'] === 5 && (int)$r1b['peak_seeders'] === 5, json_encode($r1b));
check('second poll: last_seen stamped now (the window had passed)', strtotime((string)$r1b['last_seen']) > time() - 120, (string)$r1b['last_seen']);
$file2b = $tmp . '/idx_test2b.gz'; makeScrape([[h(1), 7, 1, 11], [h(2), 3, 3, 4]], true, $file2b);
$p2b = indexPoll($db, $cfg, function () use ($file2b) { return ['file' => $file2b, 'gzip' => true]; }, 1000150);
$r1c = $db->query("SELECT seen_count, last_seeders, last_leechers, peak_seeders, last_seen FROM index_hashes WHERE info_hash = '" . h(1) . "'")->fetch(PDO::FETCH_ASSOC);
check('inside the window: seeders/leechers/peak updated', (int)$r1c['last_seeders'] === 7 && (int)$r1c['last_leechers'] === 1 && (int)$r1c['peak_seeders'] === 7, json_encode($r1c));
check('inside the window: seen_count and last_seen untouched', (int)$r1c['seen_count'] === 2 && $r1c['last_seen'] === $r1b['last_seen'], json_encode([$r1c['seen_count'], $r1c['last_seen'], $r1b['last_seen']]));
check('inside the window: the poll still counts the row as kept', $p2b['kept'] === 2, json_encode($p2b));

$db->exec("INSERT INTO whitelist (info_hash, source) VALUES ('" . h(1) . "', 'admin')");
$db->exec("INSERT INTO banned_hashes (info_hash) VALUES ('" . h(3) . "')");
$file3 = $tmp . '/idx_test3.gz'; makeScrape([[h(1), 2, 0, 0], [h(3), 2, 0, 0], [h(5), 2, 0, 0]], true, $file3);
$p3 = indexPoll($db, $cfg, function () use ($file3) { return ['file' => $file3, 'gzip' => true]; }, 1000200);
check('poll removes whitelisted + banned', $p3['removed_wl'] === 1 && $p3['removed_ban'] === 1, json_encode([$p3['removed_wl'], $p3['removed_ban']]));
check('whitelisted hash gone from index', (int)$db->query("SELECT COUNT(*) FROM index_hashes WHERE info_hash = '" . h(1) . "'")->fetchColumn() === 0);
check('banned hash gone from index', (int)$db->query("SELECT COUNT(*) FROM index_hashes WHERE info_hash = '" . h(3) . "'")->fetchColumn() === 0);

$filePlain = $tmp . '/idx_plain.bin'; makeScrape([[h(500), 3, 1, 0], [h(501), 0, 1, 0]], false, $filePlain);
$pp = indexPoll($db, $cfg, function () use ($filePlain) { return ['file' => $filePlain, 'gzip' => false]; }, 1000300);
check('plain scrape parsed, kept 1 (complete>=1)', $pp['entries'] === 2 && $pp['kept'] === 1, json_encode($pp));

$big = []; for ($i = 1000; $i < 6000; $i++) $big[] = [h($i), 2, 0, 0];
$fileBig = $tmp . '/idx_big.gz'; makeScrape($big, true, $fileBig);
$parsed = indexParseScrapeFile($fileBig, true, 1, function ($rows) {}, microtime(true) - 1);
check('parser respects an already-passed deadline (truncated, few entries)', $parsed['truncated'] === true, json_encode($parsed));

$db->exec("TRUNCATE TABLE index_hashes"); @unlink(indexStateFile());
$htmlFile = $tmp . '/idx_html.bin'; file_put_contents($htmlFile, "<html><body>proxy error</body></html>");
$ph = indexPoll($db, $cfg, function () use ($htmlFile) { return ['file' => $htmlFile, 'gzip' => false]; }, 1000350);
check('non-scrape HTTP body rejected (error, not empty success)', !$ph['ok'] && str_contains((string)$ph['error'], 'scrape reply') && $ph['kept'] === 0, json_encode($ph));
check('rejected poll records the error in state', str_contains((string)indexStateRead()['last_error'], 'scrape reply'));

$db->exec("TRUNCATE TABLE index_hashes"); @unlink(indexStateFile());
$e5 = []; for ($i = 1; $i <= 10; $i++) $e5[] = [h(5000 + $i), 3, 0, 0];
$file5 = $tmp . '/idx_resume.gz'; makeScrape($e5, true, $file5);
$parsedA = indexParseScrapeFile($file5, true, 1, function ($rows) {}, microtime(true) + 5, 4);
check('parser skips the first N entries (resume)', $parsedA['entries'] === 10 && $parsedA['kept'] === 6, json_encode($parsedA));
indexStateUpdate(function (&$s) { $s['poll_skip'] = 3; return true; });
$got = [];
indexParseScrapeFile($file5, true, 1, function ($rows) use (&$got) { foreach ($rows as $r) $got[] = $r[0]; }, microtime(true) + 5, (int)indexStateRead()['poll_skip']);
check('resume pass processes only entries after the cursor', count($got) === 7);

$db->exec("TRUNCATE TABLE index_hashes"); @unlink(indexStateFile());
$long = []; for ($i = 1; $i <= 20; $i++) $long[] = [h(6000 + $i), 4, 0, 0];
$short = array_slice($long, 0, 8);
$fileLong  = $tmp . '/idx_part_long.gz';  makeScrape($long, true, $fileLong);
$fileShort = $tmp . '/idx_part_short.gz'; makeScrape($short, true, $fileShort);

$pa = indexPoll($db, $cfg, function () use ($fileLong) {
    return ['file' => $fileLong, 'gzip' => true, 'partial' => 'the transfer ended early'];
}, 1000700);
check('partial poll keeps what arrived', $pa['ok'] && $pa['kept'] === 20, json_encode($pa));
check('partial poll is marked truncated', $pa['truncated'] === true);
check('…and leaves a resume cursor', (int)indexStateRead()['poll_skip'] === 20, (string)indexStateRead()['poll_skip']);

$pb = indexPoll($db, $cfg, function () use ($fileShort) {
    return ['file' => $fileShort, 'gzip' => true, 'partial' => 'the transfer ended early'];
}, 1000710);
check('a SHORTER partial file is read from the start, not skipped past',
      $pb['kept'] === 8, json_encode($pb));
check('…and the cursor does not walk backwards',
      (int)indexStateRead()['poll_skip'] === 20, (string)indexStateRead()['poll_skip']);

$pc = indexPoll($db, $cfg, function () use ($fileLong) {
    return ['file' => $fileLong, 'gzip' => true];
}, 1000720);
check('a complete file still honours the cursor', $pc['entries'] === 20 && $pc['kept'] === 0, json_encode($pc));
check('…and a complete pass clears the cursor', (int)indexStateRead()['poll_skip'] === 0);

$lh = fopen(indexPollLockFile(), 'c'); flock($lh, LOCK_EX);
$blocked = indexPoll($db, $cfg, function () use ($file5) { return ['file' => $file5, 'gzip' => true]; }, 1000360);
check('poll lock: second poll says so', !$blocked['ok'] && str_contains($blocked['error'], 'polled already') && $blocked['entries'] === 0, json_encode($blocked));
flock($lh, LOCK_UN); fclose($lh);
indexStateUpdate(function (&$s) { $s['poll_skip'] = 0; return true; });
$after = indexPoll($db, $cfg, function () use ($file5) { return ['file' => $file5, 'gzip' => true]; }, 1000370);
check('poll works once the lock is released', $after['ok'] && $after['kept'] === 10, json_encode($after));
check('poll_skip resets to 0 after a complete (non-truncated) poll', (int)indexStateRead()['poll_skip'] === 0);

foreach (['index_hashes'] as $t) $db->exec("TRUNCATE TABLE `$t`");
@unlink(indexStateFile());
$e6 = []; for ($i = 1; $i <= 20; $i++) $e6[] = [h(2000 + $i), $i, 0, 0];
$file6 = $tmp . '/idx6.gz'; makeScrape($e6, true, $file6);
indexPoll($db, $cfg, function () use ($file6) { return ['file' => $file6, 'gzip' => true]; }, 1000400);
$q1 = indexQueueMetaBudget($db, $cfg, 1000400);
check('meta budget queues up to daily budget (5)', $q1 === 5, (string)$q1);
$pendingSeeders = $db->query("SELECT last_seeders FROM index_hashes WHERE meta_status = 'pending' ORDER BY last_seeders DESC")->fetchAll(PDO::FETCH_COLUMN);
check('meta budget picks highest seeders first', $pendingSeeders === ['20', '19', '18', '17', '16'] || array_map('intval', $pendingSeeders) === [20, 19, 18, 17, 16], json_encode($pendingSeeders));
$future = (int)$db->query("SELECT COUNT(*) FROM index_hashes WHERE meta_status='pending' AND meta_requested_at > NOW()")->fetchColumn();
check('meta requested_at spread into the future', $future >= 1, (string)$future);
$q2 = indexQueueMetaBudget($db, $cfg, 1000500);
check('same-day budget exhausted → 0 more', $q2 === 0, (string)$q2);
$q3 = indexQueueMetaBudget($db, $cfg, 1000400 + 86400 + 10);
check('next day → budget resets, queues more', $q3 === 5, (string)$q3);

$remainingNone = (int)$db->query("SELECT COUNT(*) FROM index_hashes WHERE meta_status = 'none'")->fetchColumn();
check('auto-queue precondition: some rows still none', $remainingNone === 10, (string)$remainingNone);
$cfgAuto = $cfg; $cfgAuto['index_meta_auto_queue'] = '1';
check('indexMetaAutoQueue accessor', indexMetaAutoQueue($cfgAuto) && !indexMetaAutoQueue($cfg));
$noneHashes = $db->query("SELECT info_hash FROM index_hashes WHERE meta_status = 'none'")->fetchAll(PDO::FETCH_COLUMN);
$qa = indexQueueMetaAuto($db);
check('auto-queue queues ALL remaining none rows (no budget)', $qa === 10, (string)$qa);
check('auto-queue leaves no none rows', (int)$db->query("SELECT COUNT(*) FROM index_hashes WHERE meta_status = 'none'")->fetchColumn() === 0);
$inNone = "'" . implode("','", $noneHashes) . "'";
$badSpread = (int)$db->query("SELECT COUNT(*) FROM index_hashes WHERE info_hash IN ($inNone) AND meta_requested_at > NOW() + INTERVAL 3601 SECOND")->fetchColumn();
check('auto-queue spread stays within ~1 h', $badSpread === 0, (string)$badSpread);
check('auto-queue rows carry janitor priority -1', (int)$db->query("SELECT COUNT(*) FROM index_hashes WHERE info_hash IN ($inNone) AND (meta_status <> 'pending' OR meta_priority <> -1)")->fetchColumn() === 0);
check('auto-queue idempotent → 0 when nothing is none', indexQueueMetaAuto($db) === 0);
$db->exec("INSERT INTO index_hashes (info_hash, first_seen, last_seen, seen_count, grace_until) VALUES ('" . h(9001) . "', NOW(), NOW(), 1, NOW() + INTERVAL 3 DAY)");
$tk = indexTick($db, $cfgAuto, function () { return ['file' => null, 'error' => 'no poll in this test']; }, 1000500);
check('indexTick (auto mode) queues the new none row', $tk['meta_queued'] === 1, json_encode($tk));

$db->exec("UPDATE index_hashes SET meta_status='done', protected_until=NOW() + INTERVAL 1 DAY WHERE info_hash='" . h(2001) . "'");
$before = $db->query("SELECT protected_until FROM index_hashes WHERE info_hash='" . h(2001) . "'")->fetchColumn();
$file7 = $tmp . '/idx7.gz'; makeScrape([[h(2001), 3, 0, 0]], true, $file7);
indexPoll($db, $cfg, function () use ($file7) { return ['file' => $file7, 'gzip' => true]; }, 1000600);
$after = $db->query("SELECT protected_until FROM index_hashes WHERE info_hash='" . h(2001) . "'")->fetchColumn();
check('done row with seeders → protection extended', strtotime($after) > strtotime($before), $before . ' -> ' . $after);

$db->exec("TRUNCATE TABLE index_hashes"); $db->exec("TRUNCATE TABLE index_files"); @unlink(indexStateFile());
$db->exec("INSERT INTO index_hashes (info_hash, last_seen, grace_until, meta_status) VALUES ('" . h(1) . "', NOW() - INTERVAL 2 DAY, NOW() - INTERVAL 1 DAY, 'none')");
$db->exec("INSERT INTO index_hashes (info_hash, last_seen, grace_until, protected_until, meta_status) VALUES ('" . h(2) . "', NOW(), NOW() - INTERVAL 5 DAY, NOW() - INTERVAL 1 DAY, 'done')");
$db->exec("INSERT INTO index_hashes (info_hash, last_seen, grace_until, meta_status) VALUES ('" . h(3) . "', NOW(), NOW() + INTERVAL 2 DAY, 'none')");
$db->exec("INSERT INTO index_hashes (info_hash, last_seen, grace_until, protected_until, meta_status) VALUES ('" . h(4) . "', NOW(), NOW() - INTERVAL 5 DAY, NOW() + INTERVAL 5 DAY, 'done')");
$db->exec("INSERT INTO index_files (info_hash, path, size) VALUES ('" . h(1) . "', 'a/b.iso', 10), ('" . h(4) . "', 'c/d.iso', 20)");
$pr = indexPrune($db, $cfg, null, true);
check('prune drops expired (grace + protection): 2', $pr['expired'] === 2, json_encode($pr));
$left = $db->query("SELECT info_hash FROM index_hashes ORDER BY info_hash")->fetchAll(PDO::FETCH_COLUMN);
sort($left);
$expected = [h(3), h(4)]; sort($expected);
check('prune keeps in-grace + protected', $left === $expected, json_encode($left));
check('prune removes orphaned files (h1 gone), keeps h4 files', (int)$db->query("SELECT COUNT(*) FROM index_files WHERE info_hash='" . h(1) . "'")->fetchColumn() === 0
    && (int)$db->query("SELECT COUNT(*) FROM index_files WHERE info_hash='" . h(4) . "'")->fetchColumn() === 1);

$db->exec("TRUNCATE TABLE index_hashes"); @unlink(indexStateFile());
for ($i = 1; $i <= 12; $i++) $db->exec("INSERT INTO index_hashes (info_hash, last_seen, grace_until, meta_status) VALUES ('" . h(700 + $i) . "', NOW() - INTERVAL " . (13 - $i) . " HOUR, NOW() + INTERVAL 2 DAY, 'none')");
$cfgCap = $cfg; $cfgCap['index_max_rows'] = '10';
$pr2 = indexPrune($db, $cfgCap, null, true);
check('cap prunes 2 oldest unprotected (12 - max 10)', $pr2['capped'] === 2 && (int)$db->query("SELECT COUNT(*) FROM index_hashes")->fetchColumn() === 10, json_encode($pr2));
$oldest = (int)$db->query("SELECT COUNT(*) FROM index_hashes WHERE info_hash IN ('" . h(701) . "','" . h(702) . "')")->fetchColumn();
check('cap kept the newest (dropped h701,h702)', $oldest === 0);
$db->exec("TRUNCATE TABLE index_hashes"); @unlink(indexStateFile());
$db->exec("INSERT INTO index_hashes (info_hash, last_seen, meta_status, meta_fetched_at) VALUES ('" . h(801) . "', NOW(), 'done', NOW()), ('" . h(802) . "', NOW(), 'done', NOW() - INTERVAL 3 DAY)");
indexStateUpdate(function (array &$s) { $s['protect_backfill_at'] = time(); return true; });
$pr3 = indexPrune($db, $cfg, null, true);
$p801 = $db->query("SELECT protected_until FROM index_hashes WHERE info_hash='" . h(801) . "'")->fetchColumn();
$p802 = $db->query("SELECT protected_until FROM index_hashes WHERE info_hash='" . h(802) . "'")->fetchColumn();
check('backfill protects a row resolved since the last pass', $p801 !== null && $pr3['protected_backfill'] === 1, json_encode([$p801, $pr3]));
check('… and leaves one resolved three days before it alone (every earlier pass had it)', $p802 === null, json_encode($p802));
@unlink(indexStateFile());
$pr4 = indexPrune($db, $cfg, null, true);
check('the first pass on an install looks at everything', $pr4['protected_backfill'] === 1 && $db->query("SELECT protected_until FROM index_hashes WHERE info_hash='" . h(802) . "'")->fetchColumn() !== null, json_encode($pr4));
check('… and records when it ran', (int)indexStateRead()['protect_backfill_at'] > 0);
$db->exec("TRUNCATE TABLE index_hashes"); @unlink(indexStateFile());

$db->exec("TRUNCATE TABLE index_hashes"); @unlink(indexStateFile());
for ($i = 1; $i <= 12; $i++) $db->exec("INSERT INTO index_hashes (info_hash, last_seen, protected_until, meta_status) VALUES ('" . h(800 + $i) . "', NOW() - INTERVAL " . (13 - $i) . " HOUR, NOW() + INTERVAL 5 DAY, 'done')");
$pr3 = indexPrune($db, $cfgCap, null, true);
check('protected rows survive the cap', $pr3['capped'] === 0 && (int)$db->query("SELECT COUNT(*) FROM index_hashes")->fetchColumn() === 12, json_encode($pr3));

$db->exec("TRUNCATE TABLE index_hashes"); @unlink(indexStateFile());
$db->exec("INSERT INTO index_hashes (info_hash, last_seen, grace_until, meta_status, protected_until) VALUES ('" . h(950) . "', NOW() - INTERVAL 12 HOUR, NOW() + INTERVAL 1 DAY, 'done', NULL)");
for ($i = 1; $i <= 11; $i++) $db->exec("INSERT INTO index_hashes (info_hash, last_seen, grace_until, meta_status) VALUES ('" . h(950 + $i) . "', NOW() - INTERVAL " . (13 - $i) . " HOUR, NOW() + INTERVAL 2 DAY, 'none')");
$prB = indexPrune($db, $cfgCap, null, true);
check('prune backfills protection for freshly-done rows', $prB['protected_backfill'] === 1, json_encode($prB));
check('freshly-done row survives the cap prune', (int)$db->query("SELECT COUNT(*) FROM index_hashes WHERE info_hash='" . h(950) . "' AND protected_until IS NOT NULL")->fetchColumn() === 1);
$db->exec("TRUNCATE TABLE index_hashes"); $db->exec("TRUNCATE TABLE index_files"); @unlink(indexStateFile());
foreach (['user_favourites', 'user_lists', 'user_list_items'] as $t) $db->exec("DELETE FROM `$t` WHERE 1");
$KS = ['star' => h(1200), 'listed' => h(1201), 'plain' => h(1202), 'grace' => h(1203)];
$mkKept = static function (PDO $db, array $KS): void {
    $db->exec("TRUNCATE TABLE index_hashes");
    foreach (['star', 'listed', 'plain'] as $k) {
        $db->exec("INSERT INTO index_hashes (info_hash, last_seen, grace_until, protected_until, meta_status)
                   VALUES ('" . $KS[$k] . "', NOW(), NOW() - INTERVAL 9 DAY, NOW() - INTERVAL 2 DAY, 'done')");
    }
    $db->exec("INSERT INTO index_hashes (info_hash, last_seen, grace_until, meta_status)
               VALUES ('" . $KS['grace'] . "', NOW() - INTERVAL 3 DAY, NOW() - INTERVAL 2 DAY, 'none')");
};
$db->exec("INSERT INTO user_favourites (user_id, info_hash) VALUES (4242, '" . $KS['star'] . "')");
$db->exec("INSERT INTO user_favourites (user_id, info_hash) VALUES (4242, '" . $KS['grace'] . "')");
$db->exec("INSERT INTO user_lists (id, user_id, name, slug) VALUES (9911, 4242, 'keep', 'keep')");
$db->exec("INSERT INTO user_list_items (list_id, info_hash) VALUES (9911, '" . $KS['listed'] . "')");
$alive = static function (PDO $db, string $hash): bool {
    return (int)$db->query("SELECT COUNT(*) FROM index_hashes WHERE info_hash='$hash'")->fetchColumn() === 1;
};

check('keep_saved: the helper reads the three modes and nothing else',
    indexKeepSavedMode(['index_keep_saved' => 'forever']) === 'forever'
    && indexKeepSavedMode(['index_keep_saved' => 'extend']) === 'extend'
    && indexKeepSavedMode(['index_keep_saved' => 'nonsense']) === 'off'
    && indexKeepSavedMode([]) === 'off');
check('keep_saved: off writes no clause at all', indexKeepSavedClause(['index_keep_saved' => 'off'], 'protected_until') === '');
check('keep_saved: the days are clamped to [1, 3650]',
    indexKeepSavedDays(['index_keep_saved_days' => '0']) === 90
    && indexKeepSavedDays(['index_keep_saved_days' => '99999']) === 3650
    && indexKeepSavedDays(['index_keep_saved_days' => '7']) === 7);

$cfgOff = $cfg; $cfgOff['index_keep_saved'] = 'off';
$mkKept($db, $KS);
indexPrune($db, $cfgOff, null, true);
check('keep_saved off: a starred hash is pruned like any other', !$alive($db, $KS['star']));
check('keep_saved off: a listed hash is pruned like any other', !$alive($db, $KS['listed']));

$cfgFor = $cfg; $cfgFor['index_keep_saved'] = 'forever';
$mkKept($db, $KS);
$prK = indexPrune($db, $cfgFor, null, true);
check('keep_saved forever: the starred hash survives', $alive($db, $KS['star']), json_encode($prK));
check('keep_saved forever: a hash on a list survives too', $alive($db, $KS['listed']));
check('keep_saved forever: a hash nobody kept still goes', !$alive($db, $KS['plain']));
check('keep_saved forever: the grace branch is spared as well', $alive($db, $KS['grace']));

$cfgExt = $cfg; $cfgExt['index_keep_saved'] = 'extend'; $cfgExt['index_keep_saved_days'] = '5';
$mkKept($db, $KS);
indexPrune($db, $cfgExt, null, true);
check('keep_saved extend: 2 days past protection, 5 days of grace → still there', $alive($db, $KS['star']));
check('keep_saved extend: a hash nobody kept is unaffected', !$alive($db, $KS['plain']));
$cfgExt1 = $cfgExt; $cfgExt1['index_keep_saved_days'] = '1';
$mkKept($db, $KS);
indexPrune($db, $cfgExt1, null, true);
check('keep_saved extend: 2 days past protection, 1 day of grace → gone', !$alive($db, $KS['star']));

$db->exec("TRUNCATE TABLE index_hashes"); @unlink(indexStateFile());
$db->exec("INSERT INTO index_hashes (info_hash, last_seen, grace_until, meta_status)
           VALUES ('" . $KS['star'] . "', NOW() - INTERVAL 40 HOUR, NOW() + INTERVAL 2 DAY, 'none')");
for ($i = 1; $i <= 12; $i++) {
    $db->exec("INSERT INTO index_hashes (info_hash, last_seen, grace_until, meta_status)
               VALUES ('" . h(1300 + $i) . "', NOW() - INTERVAL " . (13 - $i) . " HOUR, NOW() + INTERVAL 2 DAY, 'none')");
}
$cfgCapKeep = $cfgFor; $cfgCapKeep['index_max_rows'] = '10';
$prCap = indexPrune($db, $cfgCapKeep, null, true);
check('keep_saved forever: the cap does not evict a starred hash, oldest though it is',
    $alive($db, $KS['star']) && (int)$db->query("SELECT COUNT(*) FROM index_hashes")->fetchColumn() === 10, json_encode($prCap));

foreach (['user_favourites', 'user_lists', 'user_list_items'] as $t) $db->exec("DELETE FROM `$t` WHERE 1");
$db->exec("TRUNCATE TABLE index_hashes");

$plh = fopen(indexPruneLockFile(), 'c'); flock($plh, LOCK_EX);
check('prune lock: concurrent prune returns null', indexPrune($db, $cfgCap, null, true) === null);
flock($plh, LOCK_UN); fclose($plh);

check('prune throttled (< 1h since last)', indexPrune($db, $cfg, time() + 10) === null);

$db->exec("TRUNCATE TABLE index_hashes"); $db->exec("TRUNCATE TABLE whitelist"); @unlink(indexStateFile());
$db->exec("INSERT INTO index_hashes (info_hash, name, last_seen, grace_until, meta_status) VALUES ('" . h(9001) . "', 'Cool Torrent', NOW(), NOW() + INTERVAL 3 DAY, 'done')");
$cfgP = $cfg; $cfgP['whitelist_path'] = '';
$pr9 = indexPromote($db, $cfgP, [h(9001)]);
check('promote returns promoted 1', $pr9['promoted'] === 1 && $pr9['error'] === null, json_encode($pr9));
check('promote added to whitelist (source admin)', (int)$db->query("SELECT COUNT(*) FROM whitelist WHERE info_hash='" . h(9001) . "' AND source='admin'")->fetchColumn() === 1);
check('promote set promoted_at + carried name', $db->query("SELECT promoted_at FROM index_hashes WHERE info_hash='" . h(9001) . "'")->fetchColumn() !== null
    && $db->query("SELECT name FROM whitelist WHERE info_hash='" . h(9001) . "'")->fetchColumn() === 'Cool Torrent');
check('promote invalid hash → error', indexPromote($db, $cfgP, ['nothex'])['error'] !== null);

$db->exec("TRUNCATE TABLE index_hashes"); $db->exec("TRUNCATE TABLE index_files");
for ($i = 1; $i <= 4; $i++) $db->exec("INSERT INTO index_hashes (info_hash, last_seen, grace_until, meta_status) VALUES ('" . h(300 + $i) . "', NOW(), NOW() + INTERVAL 3 DAY, '" . ['none','failed','done','none'][$i - 1] . "')");
$db->exec("INSERT INTO index_files (info_hash, path, size) VALUES ('" . h(301) . "', 'x', 1)");
check('rowsCount = 4', indexRowsCount($db) === 4);
$del = indexDelete($db, [h(301), h(302)]);
check('delete 2 by hash + cascade files', $del === 2 && (int)$db->query("SELECT COUNT(*) FROM index_files WHERE info_hash='" . h(301) . "'")->fetchColumn() === 0);
$rm = indexRequestMeta($db, [h(303), h(304)], 5);
check('requestMeta queues (done → pending too)', $rm === 2 && (int)$db->query("SELECT COUNT(*) FROM index_hashes WHERE meta_status='pending' AND meta_priority=5")->fetchColumn() === 2, (string)$rm);
$db->exec("INSERT INTO index_hashes (info_hash, last_seen, grace_until, meta_status) VALUES ('" . h(305) . "', NOW(), NOW() + INTERVAL 3 DAY, 'done')");
$sc = indexMetaStep($db, $cfg, 'all');
check('scope all requeues non-fetching (the done row)', $sc['n'] >= 1 && $sc['next'] === null, json_encode($sc));
check('scope invalid → null', indexMetaStep($db, $cfg, 'bogus') === null);
$status = indexStatus($db, $cfg);
check('status shape', isset($status['counts']['total'], $status['state']['last_poll_at']) && $status['enabled'] === true);

check('too short: empty is browsing, not a search', !indexSearchTooShort('') && !indexSearchTooShort('   '));
check('too short: one and two characters refused', indexSearchTooShort('a') && indexSearchTooShort('ab'));
check('too short: surrounding whitespace does not count as length', indexSearchTooShort(' a ') && indexSearchTooShort("ab\t"));
check('too short: three characters allowed', !indexSearchTooShort('abc') && !indexSearchTooShort('a b'));
check('too short: counts characters, not bytes (ąę = 2, ąęó = 3)', indexSearchTooShort('ąę') && !indexSearchTooShort('ąęó'));
check('too short: two hex digits are still too short (not a hash prefix)', indexSearchTooShort('ab') && indexSearchTooShort('1f'));
check('too short: a hash prefix is never refused', !indexSearchTooShort('abcdef') && !indexSearchTooShort(strtoupper(h(1))));
check('hash prefix regex is the shared constant (the shape: hex, six to forty characters)', preg_match(INDEX_HASH_PREFIX_RE, 'abcdef') === 1 && preg_match(INDEX_HASH_PREFIX_RE, 'abcde') === 0
    && preg_match(INDEX_HASH_PREFIX_RE, 'abcdeg') === 0 && preg_match(INDEX_HASH_PREFIX_RE, h(1) . '0') === 0);
check('hash prefix rule: all-letter words of six to eleven characters are words, not hashes',
    !indexIsHashPrefix('abcdef') && !indexIsHashPrefix('decade') && !indexIsHashPrefix('FACADE') && !indexIsHashPrefix('deface') && !indexIsHashPrefix('efface')
    && !indexIsHashPrefix('abcdefabcde'));
check('hash prefix rule: a digit among the characters still makes it a prefix, so does twelve characters of any hex',
    indexIsHashPrefix('abc123') && indexIsHashPrefix('ABC123') && indexIsHashPrefix('1bcdef') && indexIsHashPrefix('abcdefabcdef') && indexIsHashPrefix(h(1))
    && indexIsHashPrefix(strtoupper(h(1))) && !indexIsHashPrefix('abc12') && !indexIsHashPrefix('abc12g') && !indexIsHashPrefix(h(1) . '0'));
check('too short: the hash clause follows the same rule (a hash prefix is longer than the floor either way)', !indexSearchTooShort('abc123') && indexSearchTooShort('ab'));

$hA = 'cafe' . str_repeat('0', 36); $hB = 'beef' . str_repeat('0', 36);
$db->exec("TRUNCATE TABLE index_hashes"); $db->exec("TRUNCATE TABLE index_files");
$db->exec("INSERT INTO index_hashes (info_hash, name, last_seen, grace_until, meta_status, last_seeders, last_leechers) VALUES ('$hA', 'Prefix Lookup Target', NOW(), NOW() + INTERVAL 3 DAY, 'done', 4, 1)");
$db->exec("INSERT INTO index_hashes (info_hash, name, last_seen, grace_until, meta_status, last_seeders, last_leechers) VALUES ('$hB', 'Another Resolved Row', NOW(), NOW() + INTERVAL 3 DAY, 'done', 2, 0)");
testCatalogue($db);
$byPrefix = indexSearchCatalogue($db, $cfg, ['search' => 'CAFE0000', 'include_whitelist' => false]);
check('catalogue: 8-char hex prefix (any case) finds exactly its row', $byPrefix['total'] === 1 && count($byPrefix['rows']) === 1
    && $byPrefix['rows'][0]['info_hash'] === $hA && $byPrefix['rows'][0]['name'] === 'Prefix Lookup Target', json_encode($byPrefix));
$byFull = indexSearchCatalogue($db, $cfg, ['search' => $hB, 'include_whitelist' => false]);
check('catalogue: the full hash finds its row', $byFull['total'] === 1 && ($byFull['rows'][0]['info_hash'] ?? '') === $hB, json_encode($byFull));
$browse = indexSearchCatalogue($db, $cfg, ['search' => '', 'include_whitelist' => false]);
check('catalogue: the empty search still lists everything', $browse['total'] === 2, json_encode($browse));
$hC = 'f00d' . str_repeat('0', 36);
$db->exec("INSERT INTO index_hashes (info_hash, name, last_seen, grace_until, meta_status, last_seeders, last_leechers) VALUES ('$hC', 'Decade Facade Edition', NOW(), NOW() + INTERVAL 3 DAY, 'done', 1, 0)");
testCatalogue($db);
$lstWord = indexListSelect($db, $cfg, ['search' => 'decade']);
check('admin list: "decade" is searched as a name, not taken for the start of a hash', $lstWord['total'] === 1 && ($lstWord['rows'][0]['info_hash'] ?? '') === $hC, json_encode($lstWord['total']));
$lstHash = indexListSelect($db, $cfg, ['search' => 'F00D0000']);
check('… and a hex term with a digit still finds its hash', $lstHash['total'] === 1 && ($lstHash['rows'][0]['info_hash'] ?? '') === $hC, json_encode($lstHash['total']));
check('the file names: a word of a-f is looked for, a hash prefix is not', indexFileWords($cfg, 'decade') === ['decade'] && indexFileWords($cfg, 'abc123') === [] && indexFileWords($cfg, 'f00d0000') === []);
$db->exec("DELETE FROM index_hashes WHERE info_hash = '$hC'");

$short = static fn(?int $count, int $rows, int $limit, int $before = 0): array => array_values(indexFilesShortfall($count, $rows, $limit, $before));
check('a list that ends on the limit is whole for the page and short of the torrent', $short(18000, 5, 5) === [false, 5, true], json_encode($short(18000, 5, 5)));
check('a complete list is neither', $short(4, 4, 5) === [false, 4, false], json_encode($short(4, 4, 5)));
check('while more is stored it is not short: asking again gets the rest', $short(18000, 4, 3) === [true, 3, false], json_encode($short(18000, 4, 3)));
check('the last page counts from the offset', $short(18000, 2, 3, 3) === [false, 5, true], json_encode($short(18000, 2, 3, 3)));
check('a row whose metadata was never fetched is never called short', $short(null, 0, 5) === [false, 0, false]);

check('defaults reproduce 1.37.0: 2 000 a page, scrolling', indexFilesBatch(settingsFresh()) === 2000 && indexFilesMode(settingsFresh()) === 'scroll');
check('a new site: the panel shows 5 000, waits for the button and loads 100 000 at most', indexFilesAdminBatch(settingsFresh()) === 5000 && indexFilesAdminMax(settingsFresh()) === 100000 && indexFilesAdminMax([]) === 100000 && indexFilesAdminMode(settingsFresh()) === 'button');
check('public batch: above the ceiling clamps down', indexFilesBatch(['index_files_batch' => '50000']) === IDX_FILES_BATCH_MAX);
check('public batch: below the floor clamps up', indexFilesBatch(['index_files_batch' => '10']) === IDX_FILES_BATCH_MIN);
check('public batch: empty and missing both mean the default', indexFilesBatch(['index_files_batch' => '']) === 2000 && indexFilesBatch([]) === 2000);
check('public total: above the ceiling clamps down', indexFilesMax(['index_files_max' => '99999999']) === IDX_FILES_MAX_HARD);
check('public total below one batch is raised to one batch', indexFilesMax(['index_files_batch' => '5000', 'index_files_max' => '1000']) === 5000);
check('panel batch: above the ceiling clamps down', indexFilesAdminBatch(['index_files_admin_batch' => '999999']) === IDX_FILES_ADMIN_BATCH_MAX);
check('panel total: above the ceiling clamps down', indexFilesAdminMax(['index_files_admin_max' => '99999999']) === IDX_FILES_ADMIN_MAX_HARD);
check('mode: a value that is not a mode falls back per audience', indexFilesMode(['index_files_mode' => '; DROP']) === 'scroll' && indexFilesAdminMode(['index_files_admin_mode' => '; DROP']) === 'button');
check('mode: a real mode survives on both sides', indexFilesMode(['index_files_mode' => 'all']) === 'all' && indexFilesAdminMode(['index_files_admin_mode' => 'scroll']) === 'scroll');

check('the page that reaches the total ends the list, the one before it does not', indexFilesCapped(true, 0, 5, 10) === false && indexFilesCapped(true, 5, 5, 10) === true);
check('panel: a first slice below the panel total leaves the Load-all button', indexFilesCapped(true, 0, 5000, 1000000) === false);
check('panel: a list already at the panel total takes the button away', indexFilesCapped(true, 0, 5000, 5000) === true);
check('a complete list is never capped, whatever the total', indexFilesCapped(false, 0, 12, 10) === false);

$db->exec("TRUNCATE TABLE index_hashes"); $db->exec("TRUNCATE TABLE index_files");
$db->exec("TRUNCATE TABLE whitelist"); $db->exec("TRUNCATE TABLE whitelist_files");
$hMatch = h(7010);
$db->exec("INSERT INTO index_hashes (info_hash, name, last_seen, grace_until, meta_status, files_count) VALUES ('$hMatch', 'Big Show Complete', NOW(), NOW() + INTERVAL 3 DAY, 'done', 150)");
$insF = $db->prepare("INSERT INTO index_files (info_hash, path, size) VALUES (?, ?, ?)");
for ($i = 1; $i <= 150; $i++) {
    $p = sprintf('Show/Season %d/ep%03d.mkv', intdiv($i - 1, 50) + 1, $i);
    if ($i === 5)   $p = 'Show/Season 1/zebra-promo.mkv';
    if ($i === 140) $p = 'Show/Extras/zebra-interview.mkv';
    $insF->execute([$hMatch, $p, 1000 + $i]);
}
$pageRows = $db->prepare("SELECT id, path FROM index_files WHERE info_hash = ? ORDER BY id LIMIT 100");
$pageRows->execute([$hMatch]);
$page = $pageRows->fetchAll(PDO::FETCH_ASSOC);
$pageLast = (int)$page[count($page) - 1]['id'];
$pagePaths = array_column($page, 'path');
check('the fixture: one match on the first page, one beyond it',
      in_array('Show/Season 1/zebra-promo.mkv', $pagePaths, true) && !in_array('Show/Extras/zebra-interview.mkv', $pagePaths, true),
      json_encode(array_slice($pagePaths, 0, 6)));

check('the list and the search look for the same words of a path: three characters or more, and none that nearly every path has',
      indexFileWords($cfg, 'Zebra.S01 1080p mkv, x-1 the') === ['zebra', 's01'], json_encode(indexFileWords($cfg, 'Zebra.S01 1080p mkv, x-1 the')));
check('… and nothing for an empty term, a hash, or a term made of such words alone', indexFileWords($cfg, '') === [] && indexFileWords($cfg, $hMatch) === []
      && indexFileWords($cfg, 'CAFE0000') === [] && indexFileWords($cfg, 'c++') === [] && indexFileWords($cfg, 'MKV 1080p') === []);
check('… which the setting names: empty, every word counts', indexFileWords(['index_files_skip_words' => ''] + $cfg, 'mkv 1080p') === ['mkv', '1080p']);

$mm = indexFileListMatches($db, $cfg, 'index', $hMatch, 'zebra', $pageLast);
$mRows = $mm['rows'];
check('a match BEYOND the capped page comes back — with its whole folder chain from the root',
      ($mRows[0]['path'] ?? '') === 'Show/Extras/zebra-interview.mkv' && ($mRows[0]['in_page'] ?? null) === false
      && ($mRows[0]['size'] ?? 0) === 1140, json_encode($mm));
check('… and the one already on the page is marked so, which is what keeps the tree from drawing it twice',
      count($mRows) === 2 && ($mRows[1]['path'] ?? '') === 'Show/Season 1/zebra-promo.mkv' && ($mRows[1]['in_page'] ?? null) === true
      && $mm['more'] === false, json_encode($mm));
check('… and nothing that is not a match rides along', count(array_filter($mRows, fn($r) => !str_contains($r['path'], 'zebra'))) === 0);
$one = indexFileListMatches($db, $cfg, 'index', $hMatch, 'zebra', $pageLast, 1);
check('the cap is spent on what is NOT on the screen first, and says when it stopped',
      count($one['rows']) === 1 && $one['rows'][0]['path'] === 'Show/Extras/zebra-interview.mkv' && $one['more'] === true,
      json_encode($one));
check('a path has to have every word, each from its beginning',
      array_column(indexFileListMatches($db, $cfg, 'index', $hMatch, 'extras ZEBRA', $pageLast)['rows'], 'path') === ['Show/Extras/zebra-interview.mkv']
      && indexFileListMatches($db, $cfg, 'index', $hMatch, 'ebra', $pageLast)['rows'] === []);
check('a hash, a two-letter term and a term nothing matches all add nothing',
      indexFileListMatches($db, $cfg, 'index', $hMatch, $hMatch, $pageLast)['rows'] === []
      && indexFileListMatches($db, $cfg, 'index', $hMatch, 'ze', $pageLast)['rows'] === []
      && indexFileListMatches($db, $cfg, 'index', $hMatch, 'okapi', $pageLast)['rows'] === []);
check('an unknown kind is refused rather than built into a statement',
      indexFileListMatches($db, $cfg, 'index_files; DROP', $hMatch, 'zebra', $pageLast) === ['rows' => [], 'more' => false]);
check('another torrent\'s files never answer for this one',
      indexFileListMatches($db, $cfg, 'index', h(7011), 'zebra', 0)['rows'] === []);
testCatalogue($db);
$hit = indexSearchCatalogue($db, $cfg, ['search' => 'zebra', 'search_files' => true, 'include_whitelist' => false]);
check('… and the search that produced the hit agrees about the same term',
      in_array($hMatch, array_column($hit['rows'], 'info_hash'), true), json_encode($hit));
$db->exec("INSERT INTO whitelist (info_hash, name, source, meta_status, files_count) VALUES ('" . h(7012) . "', 'WL Zebra', 'admin', 'done', 2)");
$wlMatchId = (int)$db->lastInsertId();
$db->exec("INSERT INTO whitelist_files (whitelist_id, path, size) VALUES ($wlMatchId, 'wl/readme.txt', 10), ($wlMatchId, 'wl/zebra.bin', 20)");
$wlm = indexFileListMatches($db, $cfg, 'whitelist', $wlMatchId, 'zebra', 0);
check('the whitelist arm finds its own match the same way',
      count($wlm['rows']) === 1 && $wlm['rows'][0]['path'] === 'wl/zebra.bin' && $wlm['rows'][0]['in_page'] === false, json_encode($wlm));
$filesEp = (string)@file_get_contents($root . '/api/index_files.php');
check('the endpoint asks only on the first page, only with a term, and only adds a key when it did',
      str_contains($filesEp, 'indexFileListMatches($db, $cfg, $filesKind, $filesOwner, $matchTerm, $pageLast)')
      && str_contains($filesEp, "\$matchTerm !== '' && \$offset === 0") && str_contains($filesEp, "\$out['matches'] = \$matches['rows'];"));

$db->exec("TRUNCATE TABLE index_hashes"); $db->exec("TRUNCATE TABLE index_files"); $db->exec("TRUNCATE TABLE index_polls");
@unlink(indexStateFile()); indexTotalCacheDrop(); indexStatusCacheDrop();

$rowsRead = function () use ($db): int {
    $r = $db->query("SHOW SESSION STATUS LIKE 'Handler_read_next'")->fetch(PDO::FETCH_NUM);
    return (int)($r[1] ?? 0);
};
$setState = function (array $kv): void {
    indexStateUpdate(function (array &$s) use ($kv) { foreach ($kv as $k => $v) $s[$k] = $v; return true; });
};
$seed = function (int $from, int $count) use ($db): void {
    $vals = [];
    for ($i = 1; $i <= $count; $i++) $vals[] = "('" . h($from + $i) . "', NOW(), NOW() + INTERVAL 3 DAY, 'none', $i)";
    foreach (array_chunk($vals, 1000) as $chunk) {
        $db->exec("INSERT INTO index_hashes (info_hash, last_seen, grace_until, meta_status, last_seeders) VALUES " . implode(',', $chunk));
    }
};
$N = 3000;
$seed(20000, $N);
$noise = intdiv($N, 4);

indexTotalCacheDrop();
$b = $rowsRead(); $coldTotal = indexTotalCached($db); $cold = $rowsRead() - $b;
check('control: a cold count really walks the whole table', $coldTotal === $N && $cold >= $N, "total=$coldTotal read=$cold of $N");
$b = $rowsRead(); indexTotalCached($db); $warm = $rowsRead() - $b;
check('control: a warm cached total reads no rows at all', $warm < $noise, "read=$warm");

$cfgTick = $cfg;
$cfgTick['index_enabled'] = '1';
$cfgTick['index_meta_daily_budget'] = '0';
$cfgTick['index_meta_auto_queue'] = '0';
$cfgTick['index_search_enabled'] = '0';
$cfgTick['index_keep_files'] = '0';
$cfgTick['index_poll_minutes'] = '1440';
$T = 2000000;

$cfgTick['index_max_rows'] = '100';
$setState(['last_poll_at' => $T, 'last_tick_at' => $T - 60, 'last_prune_at' => $T, 'force_idle_until' => $T + 600, 'max_rows_seen' => 100, 'poll_skip' => 0,
           'tidy_cursor' => 'done', 'meta_retry_day' => date('Y-m-d', $T)]);
$b = $rowsRead(); $tkA = indexTick($db, $cfgTick, null, $T); $dA = $rowsRead() - $b;
check('the hour-long stand-down skips the count entirely', $tkA['prune'] === null && $dA < $noise, "read=$dA of $N, prune=" . json_encode($tkA['prune']));

$setState(['last_poll_at' => $T - 600, 'last_tick_at' => $T + 60, 'last_prune_at' => $T + 60, 'force_idle_until' => 0, 'max_rows_seen' => 100]);
$b = $rowsRead(); $tkB = indexTick($db, $cfgTick, null, $T + 60); $dB = $rowsRead() - $b;
check('an ordinary minute — no poll, cap unmoved — does not count', $tkB['prune'] === null && $dB < $noise, "read=$dB of $N");

$db->exec("TRUNCATE TABLE index_hashes"); $seed(20000, $N);
$cfgTick['index_max_rows'] = '200000';
$setState(['last_poll_at' => $T + 180, 'last_tick_at' => $T + 120, 'last_prune_at' => $T + 180, 'force_idle_until' => 0, 'max_rows_seen' => 200000]);
$b = $rowsRead(); $tkC = indexTick($db, $cfgTick, null, $T + 180); $dC = $rowsRead() - $b;
check('a poll since the last tick is what pays for a count', $tkC['prune'] === null && $dC >= $N, "read=$dC of $N");

$cfgTick['index_max_rows'] = '100';
$setState(['last_poll_at' => $T + 240, 'last_tick_at' => $T + 200, 'last_prune_at' => $T + 200, 'force_idle_until' => 0, 'max_rows_seen' => 100]);
$tkD = indexTick($db, $cfgTick, null, $T + 240);
check('an overshoot after a poll is still trimmed on the spot', $tkD['prune'] !== null && $tkD['prune']['capped'] === $N - 100 && indexRowsCount($db) === 100,
      json_encode([$tkD['prune'], indexRowsCount($db)]));

$db->exec("TRUNCATE TABLE index_hashes"); $seed(30000, $N);
$cfgTick['index_max_rows'] = '100';
$setState(['last_poll_at' => $T + 300, 'last_tick_at' => $T + 360, 'last_prune_at' => $T + 300, 'force_idle_until' => 0, 'max_rows_seen' => 200000]);
$tkE = indexTick($db, $cfgTick, null, $T + 360);
check('lowering the cap is noticed on the next tick, with no poll in sight', $tkE['prune'] !== null && $tkE['prune']['capped'] === $N - 100, "capped=" . json_encode($tkE['prune']));
check('…and the tick remembers the new cap, so it is not re-noticed every minute', (int)indexStateRead()['max_rows_seen'] === 100, json_encode(indexStateRead()['max_rows_seen']));

$db->exec("TRUNCATE TABLE index_hashes");
$seed(40000, $N);
$setState(['last_poll_at' => $T + 400, 'last_tick_at' => $T + 460, 'last_prune_at' => $T + 400, 'force_idle_until' => 0, 'max_rows_seen' => 100]);
$b = $rowsRead(); $tkF = indexTick($db, $cfgTick, null, $T + 460); $dF = $rowsRead() - $b;
check('rows that arrived from outside PHP do not buy a count on every tick', $tkF['prune'] === null && $dF < $noise, "read=$dF of $N");
$prF = indexPrune($db, $cfgTick, $T + 400 + IDX_PRUNE_EVERY + 1);
check('…and the hourly prune still trims them, which is what makes skipping safe', $prF !== null && $prF['capped'] === $N - 100, json_encode($prF));

$db->exec("TRUNCATE TABLE index_hashes");
$seed(50000, 50);
@file_put_contents(indexTotalCacheFile(), json_encode(['at' => time(), 'total' => 9999999]));
$cfgPoison = $cfgTick; $cfgPoison['index_max_rows'] = '40';
$setState(['last_prune_at' => 0, 'poll_skip' => 0, 'force_idle_until' => 0]);
$prG = indexPrune($db, $cfgPoison, time(), true);
check('a poisoned cache cannot inflate a delete: 10 capped, 40 left', $prG !== null && $prG['capped'] === 10 && indexRowsCount($db) === 40, json_encode([$prG['capped'] ?? null, indexRowsCount($db)]));

$db->exec("TRUNCATE TABLE index_hashes"); $db->exec("TRUNCATE TABLE index_polls"); @unlink(indexStateFile());
@file_put_contents(indexTotalCacheFile(), json_encode(['at' => time(), 'total' => 9999999]));
$entH = []; for ($i = 1; $i <= 10; $i++) $entH[] = [h(60000 + $i), 3, 1, 0];
$fileH = $tmp . '/idx_hist.gz'; makeScrape($entH, true, $fileH);
$tsH = 1500000;
$pH = indexPoll($db, $cfg, function () use ($fileH) { return ['file' => $fileH, 'gzip' => true]; }, $tsH);
$histRows = $db->query("SELECT index_rows FROM index_polls WHERE ts = $tsH")->fetchColumn();
check('the poll history records the total AFTER the poll, not a cache warmed before it',
      $pH['kept'] === 10 && (int)$histRows === 10, json_encode([$pH['kept'], $histRows]));

$callsCached = function (string $fn): bool {
    $r = new ReflectionFunction($fn);
    $src = implode('', array_slice(file($r->getFileName()), $r->getStartLine() - 1, $r->getEndLine() - $r->getStartLine() + 1));
    foreach (token_get_all('<?php ' . $src) as $t) {
        if (is_array($t) && $t[0] === T_STRING && $t[1] === 'indexTotalCached') return true;
    }
    return false;
};
foreach (['indexPoll' => 'the poll history is the total AFTER the poll',
          'indexPrune' => 'this number sizes a DELETE',
          'indexTick' => 'this number stands one call away from that DELETE'] as $fn => $why) {
    check("$fn() reads the exact count, never the cache", !$callsCached($fn), $why);
}
check('control: the same check does see a cached read where one belongs (indexListSelect, the pager\'s count)', $callsCached('indexListSelect'));

$db->exec("TRUNCATE TABLE index_polls");
@unlink($fileH);
indexTotalCacheDrop(); indexStatusCacheDrop();

foreach (['index_hashes', 'index_files', 'whitelist', 'whitelist_files', 'banned_hashes'] as $t) $db->exec("TRUNCATE TABLE `$t`");

foreach (['index_hashes', 'index_files', 'whitelist', 'whitelist_files'] as $t) $db->exec("TRUNCATE TABLE `$t`");
$mk = function (string $hash, string $name, int $seeders) use ($db) {
    $db->prepare("INSERT INTO index_hashes (info_hash, name, last_seeders, last_leechers, meta_status, total_size, files_count)
                  VALUES (?, ?, ?, 0, 'done', 1000, 1)")->execute([$hash, $name, $seeders]);
};
$file = function (string $hash, string $path) use ($db) {
    $db->prepare("INSERT INTO index_files (info_hash, path, size) VALUES (?, ?, 10)")->execute([$hash, $path]);
};
$H = ['name' => str_repeat('a1', 20), 'file' => str_repeat('b2', 20), 'both' => str_repeat('c3', 20), 'none' => str_repeat('d4', 20)];
$mk($H['name'], 'quokka documentary', 7);
$mk($H['file'], 'unrelated release',  9);
$mk($H['both'], 'quokka extras',      3);
$mk($H['none'], 'nothing to see',     5);
$file($H['name'], 'readme.txt');
$file($H['file'], 'quokka/episode1.mkv');
$file($H['both'], 'quokka/episode2.mkv');
$file($H['none'], 'other.bin');
testCatalogue($db);

$ask = function (array $extra) use ($db, $cfg): array {
    $r = indexSearchCatalogue($db, $cfg, $extra + ['search' => 'quokka', 'page' => 1, 'per_page' => 50]);
    return $r;
};
$namesOf = static fn(array $r): array => array_column($r['rows'], 'info_hash');

$plain = $ask(['sort' => 'relevance:desc']);
check('files off: only the names match', count($plain['rows']) === 2 && $plain['total'] === 2,
    implode(',', $namesOf($plain)));

foreach (['relevance:desc', 'seeders:desc', 'seeders:asc', 'name:asc', 'last:desc'] as $sort) {
    $r = $ask(['sort' => $sort, 'search_files' => 1]);
    $got = $namesOf($r);
    sort($got);
    $want = [$H['name'], $H['both'], $H['file']];
    sort($want);
    check("files on, sort=$sort: name-match, file-match and both — each exactly once",
        $got === $want && count($got) === 3, implode(',', $got));
    check("files on, sort=$sort: total agrees with the rows", (int)$r['total'] === 3, (string)$r['total']);
}

$asc = $ask(['sort' => 'seeders:asc', 'search_files' => 1]);
$desc = $ask(['sort' => 'seeders:desc', 'search_files' => 1]);
check('files on: ascending and descending are reverses of one another',
    $namesOf($asc) === array_reverse($namesOf($desc)),
    implode(',', $namesOf($asc)) . ' | ' . implode(',', $namesOf($desc)));

$short = indexSearchCatalogue($db, $cfg, ['search' => 'quok', 'search_files' => 1, 'sort' => 'seeders:desc', 'page' => 1, 'per_page' => 50]);
check('the LIKE fallback branch searches file names too', count($short['rows']) === 3, (string)count($short['rows']));

$wlHash = str_repeat('e5', 20);
$db->prepare("INSERT INTO whitelist (info_hash, name, total_size, files_count, source, created_at, banned, content_status)
              VALUES (?, 'quokka on the whitelist', 500, 1, 'admin', NOW(), 0, 'none')")->execute([$wlHash]);
$wlRowId = (int)$db->lastInsertId();
$db->prepare("INSERT INTO whitelist_files (whitelist_id, path, size) VALUES (?, 'quokka/wl.mkv', 10)")->execute([$wlRowId]);
$mk($wlHash, 'quokka on the whitelist', 11);
$file($wlHash, 'quokka/wl.mkv');
testCatalogue($db);
foreach (['relevance:desc', 'seeders:desc'] as $sort) {
    $r = indexSearchCatalogue($db, $cfg, ['search' => 'quokka', 'search_files' => 1, 'include_whitelist' => true,
                                          'sort' => $sort, 'page' => 1, 'per_page' => 50]);
    $hashes = array_column($r['rows'], 'info_hash');
    $at = array_search($wlHash, $hashes, true);
    check("two arms, sort=$sort: a hash in both tables is returned once",
        count(array_keys($hashes, $wlHash, true)) === 1, implode(',', $hashes));
    check("two arms, sort=$sort: and it is the whitelist row that wins",
        $at !== false && ($r['rows'][$at]['src'] ?? '') === 'whitelist', json_encode($at === false ? null : $r['rows'][$at]));
    check("two arms, sort=$sort: four distinct rows in total",
        count($hashes) === 4 && count(array_unique($hashes)) === 4 && (int)$r['total'] === 4,
        implode(',', $hashes) . ' total=' . $r['total']);
}

$db->exec("TRUNCATE TABLE index_hashes"); $db->exec("TRUNCATE TABLE index_files");

foreach (['index_hashes', 'index_files'] as $t) $db->exec("TRUNCATE TABLE `$t`");
$mk($H['name'], 'wombat documentary', 7);
$mk($H['file'], 'unrelated release',  9);
$mk($H['both'], 'wombat extras',      3);
$mk($H['none'], 'nothing to see',     5);
$file($H['name'], 'readme.txt');
$file($H['file'], 'wombat/episode1.mkv');
$file($H['both'], 'wombat/episode2.mkv');
$file($H['none'], 'other.bin');
testCatalogue($db);
foreach (['last:desc', 'seeders:desc', 'name:asc', 'size:desc'] as $sort) {
    $r = indexListSelect($db, $cfg, ['search' => 'wombat', 'search_files' => 1, 'sort' => $sort, 'page' => 1, 'per_page' => 50]);
    $got = array_column($r['rows'], 'info_hash');
    sort($got);
    $want = [$H['name'], $H['both'], $H['file']];
    sort($want);
    check("panel listing, sort=$sort: name, file and both — each exactly once",
        $got === $want && (int)$r['total'] === 3, implode(',', $got) . ' total=' . $r['total']);
}
$noFiles = indexListSelect($db, $cfg, ['search' => 'wombat', 'sort' => 'last:desc', 'page' => 1, 'per_page' => 50]);
check('panel listing without the file search: only the names match',
    count($noFiles['rows']) === 2 && (int)$noFiles['total'] === 2, (string)$noFiles['total']);
$shortP = indexListSelect($db, $cfg, ['search' => 'womb', 'search_files' => 1, 'sort' => 'last:desc', 'page' => 1, 'per_page' => 50]);
check('panel listing: the LIKE fallback searches file names too', count($shortP['rows']) === 3, (string)count($shortP['rows']));
$db->exec("TRUNCATE TABLE index_hashes"); $db->exec("TRUNCATE TABLE index_files");

@unlink(indexStateFile());
foreach (glob($tmp . '/idx*.gz') ?: [] as $f) @unlink($f);
@unlink($tmp . '/idx_plain.bin');

finish();
