<?php
require_once __DIR__ . '/_lib.php';
$root = dirname(__DIR__);
require_once $root . '/includes/hashcheck.php';
$db = getDb();
$dir = (string)getenv('TEST_FILES');
$black = "$dir/blacklist";
$white = "$dir/whitelist";
$calls = "$dir/reloads";
$one = static function (string $sql, ...$args) use ($db) { $st = $db->prepare($sql); $st->execute($args); return $st->fetchColumn(); };
$lines = static fn(string $f): array => is_file($f) ? file($f, FILE_IGNORE_NEW_LINES) : [];
$h = static fn(string $two): string => str_repeat($two, 20);
$J = static fn($v): string => (string)json_encode($v, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
$set = static function (array $with) use ($db): array { setSettings($db, $with); return $GLOBALS['cfg'] = getSettings($db, true); };
$cfg = $set(['blacklist_path' => $black, 'whitelist_path' => $white, 'index_enabled' => '1', 'opentracker_service_name' => '', 'rep_enabled' => '1', 'rep_min_votes' => '1', 'tracker_schedule_enabled' => '0']);
$inIndex = static function (string $hash, string $name) use ($db): void {
    $db->prepare("INSERT INTO index_hashes (info_hash, name, meta_status, first_seen, last_seen, last_seeders) VALUES (?, ?, 'done', NOW(), NOW(), 5)")->execute([$hash, $name]);
    $db->prepare("INSERT INTO index_files (info_hash, path, size) VALUES (?, 'a.mkv', 10)")->execute([$hash]);
    indexCatalogSync($db, [$hash], true);
};
$found = static fn(string $name): int => count(indexSearchCatalogue($db, ['search' => $name], $GLOBALS['cfg'])['rows'] ?? []);

$db->exec("INSERT INTO whitelist (info_hash, name) VALUES ('" . $h('f0') . "', 'Stays')");
foreach ([['blacklist', '0'], ['blacklist', '1'], ['whitelist', '0'], ['whitelist', '1']] as $n => [$mode, $sched]) {
    $what = "$mode mode, schedule " . ($sched === '1' ? 'on' : 'off');
    $cfg = $set(['tracker_mode' => $mode, 'tracker_schedule_enabled' => $sched]);
    [$a, $b] = [$h('a' . $n), $h('b' . $n)];
    $inIndex($a, "Blocked Film $n");
    $db->prepare("INSERT INTO whitelist (info_hash, name) VALUES (?, ?)")->execute([$b, "Registered Film $n"]);
    whitelistRegenerate($db, $cfg);
    $before = [$found("Blocked Film $n"), $found("Registered Film $n")];
    $r = trackerBlockHashes($db, $cfg, [$a, strtoupper($b)], ['source' => 'report', 'source_id' => 77, 'reason' => 'Report #77 blocked']);
    check("$what: the block is in the database and in the blacklist file, with its reason", $r['ok'] && $r['banned'] === 2 && !array_diff([$a, $b], $lines($black))
          && $one("SELECT CONCAT_WS('|', reason, source, source_id, name) FROM banned_hashes WHERE info_hash = ?", $a) === "Report #77 blocked|report|77|Blocked Film $n", $J($r));
    check('… the torrent leaves the search, with its files', $before === [1, 1] && $found("Blocked Film $n") === 0 && $found("Registered Film $n") === 0
          && (int)$one('SELECT COUNT(*) FROM index_hashes WHERE info_hash = ?', $a) + (int)$one('SELECT COUNT(*) FROM index_files WHERE info_hash = ?', $a) + (int)$one('SELECT COUNT(*) FROM index_catalog WHERE info_hash = ?', $a) === 0, $J($before));
    check('… the hash check says so', hashCheckLookup($db, $cfg, $a, ['seen' => true, 'registered' => true])['banned'] !== null && isHashBlocked($db, $cfg, $a));
    check('… it cannot be registered again, and the list served in whitelist mode does not have it', whitelistAddHashes($db, $cfg, [['hash' => $a, 'input' => $a]], ['source' => 'admin'])['summary']['banned'] === 1
          && ($mode === 'blacklist' || !in_array($b, $lines($white), true)));
    $r = trackerUnblockHash($db, $cfg, $a);
    $r2 = trackerUnblockHash($db, $cfg, $b);
    check('… let go, it is gone from both places', $r['ok'] && $r2['ok'] && !array_intersect([$a, $b], $lines($black)) && !isHashBanned($db, $a) && !isHashBanned($db, $b) && ($mode === 'blacklist' || in_array($b, $lines($white), true)), $J([$r, $r2]));
}

$cfg = $set(['tracker_mode' => 'whitelist', 'tracker_schedule_enabled' => '0', 'tracker_mode_switch_cmd' => '']);
$to = static function (string $mode) use ($db, &$cfg): bool { $out = ['ok' => true, 'changed' => false, 'from' => null, 'to' => null, 'error' => null, 'output' => '', 'notes' => [], 'skipped' => null]; return scheduleSwitchTo($db, $cfg, $mode, $out); };
$kept = [$h('c0') => 'Report #12 blocked', $h('c1') => 'court decision 7/26'];
trackerBlockHashes($db, $cfg, [$h('c0')], ['source' => 'report', 'source_id' => 12, 'reason' => 'Report #12 blocked']);
trackerBlockHashes($db, $cfg, [$h('c1'), $h('c2')], ['source' => 'admin', 'reason' => 'court decision 7/26']);
$was = $db->query('SELECT * FROM banned_hashes ORDER BY info_hash')->fetchAll(PDO::FETCH_ASSOC);
$ok = $to('blacklist') && $to('whitelist');
check('there and back again, every ban keeps its reason, its source and its report', $ok && $db->query('SELECT * FROM banned_hashes ORDER BY info_hash')->fetchAll(PDO::FETCH_ASSOC) === $was);
$to('blacklist');
trackerUnblockHash($db, $cfg, $h('c2'));
$to('whitelist');
check('a ban lifted in open mode does not come back in whitelist mode', !isHashBlocked($db, $cfg, $h('c2')));
trackerUnblockHash($db, $cfg, $h('c1'));
$to('blacklist');
check('… nor one lifted in whitelist mode in open mode', !in_array($h('c1'), $lines($black), true) && !isHashBlocked($db, $cfg, $h('c1')));
file_put_contents($black, $h('c3') . "\n", FILE_APPEND);
$to('whitelist');
check('a hash added to the file by hand becomes a ban of its own', $one('SELECT source FROM banned_hashes WHERE info_hash = ?', $h('c3')) === 'import');

$cfg = $set(['tracker_mode' => 'blacklist', 'blacklist_path' => "$dir/nowhere/blacklist"]);
$inIndex($h('d0'), 'Hidden Word Film');
$db->prepare("INSERT INTO index_blocked (info_hash, name, word, created_at) VALUES (?, 'Hidden Word Film', 'word', NOW())")->execute([$h('d0')]);
$r = trackerBlockHashes($db, $cfg, [$h('d1')], ['source' => 'admin', 'reason' => 'x']);
check('a file that cannot be written is no success, and the reason is told', !$r['ok'] && str_contains((string)$r['problem'], 'nowhere') && isHashBanned($db, $h('d1')), $J($r));
$r = indexBlockedAction($db, $cfg, 'ban', [$h('d0')]);
check('… a hidden name stays on its list, to be tried again', $r['ok'] === false && str_contains((string)$r['error'], 'nowhere') && (int)$one('SELECT COUNT(*) FROM index_blocked') === 1, $J($r));
$cfg = $set(['blacklist_path' => $black]);
$r = indexBlockedAction($db, $cfg, 'ban', [$h('d0')]);
indexCatalogWalk($db, 5.0);
check('… and leaves it for good when it works', $r['ok'] === true && $r['n'] === 1 && (int)$one('SELECT COUNT(*) FROM index_blocked') === 0
      && $one('SELECT reason FROM banned_hashes WHERE info_hash = ?', $h('d0')) === 'Hidden name: word', $J($r));
check('the ban that waited is not in the file yet', !in_array($h('d1'), $lines($black), true));
$cfg = $set(['blocks_joined_at' => '1']);
$t = blocksTick($db, $cfg);
check('… the background job adds it, once', $t['added'] === 1 && in_array($h('d1'), $lines($black), true) && blocksTick($db, $cfg)['added'] === 0, $J($t));
$cfg = $set(['blacklist_path' => '']);
$r = trackerBlockHashes($db, $cfg, [$h('d2')], []);
check('without a blacklist file in Settings the ban is in the database, and the panel says that the tracker does not know', $r['ok'] && $r['warning'] !== null && isHashBanned($db, $h('d2')), $J($r));
$cfg = $set(['blacklist_path' => "$dir/nowhere/blacklist"]);
file_put_contents($black, $h('d3') . "\n", FILE_APPEND);
@mkdir("$dir/as-folder");
$cfg = $set(['blacklist_path' => "$dir/as-folder"]);
$r = trackerUnblockHash($db, $cfg, $h('d1'));
check('in open mode a hash that stays in the file stays banned', !$r['ok'] && $r['problem'] !== null && isHashBanned($db, $h('d1')), $J($r));
$cfg = $set(['tracker_mode' => 'whitelist']);
$r = trackerUnblockHash($db, $cfg, $h('d1'));
check('… in whitelist mode it is let go, with a warning', $r['ok'] && $r['warning'] !== null && !isHashBanned($db, $h('d1')), $J($r));

$cfg = $set(['tracker_mode' => 'blacklist', 'blacklist_path' => $black, 'blocks_joined_at' => '0']);
$db->exec('DELETE FROM banned_hashes');
$inIndex($h('e1'), 'Old Blocked Film');
$db->prepare("INSERT INTO banned_hashes (info_hash, reason, source, source_id) VALUES (?, 'Report #5 blocked', 'report', 5)")->execute([$h('e0')]);
file_put_contents($black, $h('e0') . "\n" . strtoupper($h('e1')) . "\nnonsense\n");
$t = blocksTick($db, $cfg);
$cfg = getSettings($db, true);
check('the first run reads them into the database', $t['joined'] === 1 && $one('SELECT source FROM banned_hashes WHERE info_hash = ?', $h('e1')) === 'import' && $found('Old Blocked Film') === 0
      && $one('SELECT reason FROM banned_hashes WHERE info_hash = ?', $h('e0')) === 'Report #5 blocked', $J($t));
file_put_contents($black, $h('e2') . "\n", FILE_APPEND);
check('… later ones do not', blocksTick($db, $cfg)['joined'] === null && !isHashBanned($db, $h('e2')) && isHashBlocked($db, $cfg, $h('e2')));

$many = array_map(static fn(int $i): string => sha1("batch $i"), range(1, 200));
whitelistStateUpdate(static function (array &$s): void { $s = ['pending_reload' => false, 'reloads' => []] + $s; $s['last_reload_attempt_at'] = $s['last_reload_at'] = $s['fail_count'] = 0; });
$cfg = $set(['opentracker_service_name' => 'no-such-tracker-unit', 'opentracker_restart_use_sudo' => '0', 'opentracker_auto_reload' => '1']);
$t0 = microtime(true);
$r = trackerBlockHashes($db, $cfg, $many, ['source' => 'admin']);
check('two hundred hashes are one write and one reload', $r['banned'] === 200 && count(array_intersect($many, $lines($black))) === 200 && $r['reload'] !== null && whitelistStateRead()['fail_count'] === 1, $J([$r, whitelistStateRead()['fail_count']]));
check('… and what is due is not forgotten in open mode', whitelistStateRead()['pending_reload'] === true);
$cfg = $set(['opentracker_service_name' => '']);

$inIndex($h('90'), 'Described Film');
$uid = testAccount('blocksvoter');
$db->prepare("INSERT INTO hash_content (info_hash, description, description_format, content_status, content_user_id, content_reviewed_at) VALUES (?, 'Words', 'bbcode', 'approved', ?, '2026-01-02 03:04:05')")->execute([$h('90'), $uid]);
$db->prepare("INSERT INTO wl_content_edits (info_hash, user_id, description, description_format, status, hash_content_id) VALUES (?, ?, 'Better words', 'bbcode', 'pending', ?)")->execute([$h('90'), $uid, $db->lastInsertId()]);
$db->prepare("INSERT INTO hash_votes (info_hash, voter_type, voter_key, vote, scale, weight) VALUES (?, 'user', ?, 1, 'thumbs', 100)")->execute([$h('90'), (string)$uid]);
repRecount($db, $h('90'), $cfg);
$state = static fn(): string => $one("SELECT CONCAT_WS('|', c.content_status, c.content_reviewed_at, e.status) FROM hash_content c JOIN wl_content_edits e ON e.info_hash = c.info_hash WHERE c.info_hash = ?", $h('90'));
$votes = static fn(bool $owner): array => profileVotesList($db, $GLOBALS['cfg'], $uid, [], ['is_owner' => $owner, 'can_wl' => true, 'can_hash' => true]);
$was = $state();
trackerBlockHashes($db, $cfg, [$h('90')], ['source' => 'report', 'source_id' => 1]);
check('while it is banned its words are away, and nobody else sees it in a list or a profile', str_starts_with($state(), 'rejected|') && str_ends_with($state(), '|rejected')
      && $votes(false)['total'] === 0 && $votes(true)['rows'][0]['banned'] === true && $votes(true)['rows'][0]['name'] === 'Described Film' && favRowsFor($db, [$h('90')], true, false) === [] && favRowsFor($db, [$h('90')])[0]['banned'] === true, $J([$state(), $votes(false)]));
repUpkeepTick($db, $cfg);
trackerUnblockHash($db, $cfg, $h('90'));
$inIndex($h('90'), 'Described Film');
$counted = repUpkeepTick($db, $cfg);
check('let go, it has them back as they were, the ratings too', $state() === $was && (int)$one('SELECT votes_count FROM index_hashes WHERE info_hash = ?', $h('90')) === 1 && $counted[1] === 1 && repFor($db, $cfg, $h('90'))['percent'] === 100, $J([$state(), $was, $counted]));
trackerBlockHashes($db, $cfg, [$h('90')], []);
$db->exec("UPDATE banned_hashes SET created_at = NOW() - INTERVAL 91 DAY WHERE info_hash = '" . $h('90') . "'");
check('after ninety days of a ban the ratings go', repUpkeepTick($db, $cfg)[0] === 1 && (int)$one('SELECT COUNT(*) FROM hash_votes WHERE info_hash = ?', $h('90')) === 0);

$cfg = $set(['tracker_mode' => 'whitelist']);
$four = [['81', 'pending', 'none'], ['82', 'rejected', 'none'], ['83', 'none', 'failed'], ['84', 'none', 'none']];
foreach ($four as [$two, $review, $probe]) $db->prepare('INSERT INTO whitelist (info_hash, review_status, probe_status) VALUES (?, ?, ?)')->execute([$h($two), $review, $probe]);
trackerBlockHashes($db, $cfg, array_map(static fn($r) => $h($r[0]), $four), []);
foreach ($four as [$two]) trackerUnblockHash($db, $cfg, $h($two));
check('only what the tracker may serve is back on its list', array_values(array_intersect(array_map(static fn($r) => $h($r[0]), $four), $lines($white))) === [$h('84')], $J($lines($white)));

finish();
