<?php
require_once __DIR__ . '/_lib.php';
$root = dirname(__DIR__);

function h(int $i): string { return substr(sprintf('%040x', $i * 0x9E3779B1 + 7), -40); }

$db = getDb(); $cfg = getSettings($db); ensureSchema($db, $cfg);
check('rate accessor: default is 60/min', apiRateLimitPerMin([]) === 60);
check('rate accessor: 0 means unlimited and survives', apiRateLimitPerMin(['api_rate_limit_per_min' => '0']) === 0);
check('rate accessor: rubbish falls back to 0, never negative', apiRateLimitPerMin(['api_rate_limit_per_min' => '-5']) === 0);
check('rate accessor: absurd values are capped', apiRateLimitPerMin(['api_rate_limit_per_min' => '9999999']) === 100000);
check('byte accessor: default is 5 GB', apiRateLimitBytesDay([]) === 5368709120);
check('byte accessor: 0 means unlimited', apiRateLimitBytesDay(['api_rate_limit_bytes_day' => '0']) === 0);

$db->exec("DELETE FROM api_clients WHERE label LIKE 'rl-test%'");
$rc = apiClientCreate($db, 'rl-test client', 'federation');
$rcId = (int)$rc['id'];
$cfgRl = array_merge($cfg, ['api_rate_limit_per_min' => '100', 'api_rate_limit_bytes_day' => '100000',
                            'api_ban_exempt_ips' => '']);
$client = ['id' => $rcId, 'label' => 'rl-test client'];
$counters = static function (PDO $db, int $id): array {
    $r = $db->query("SELECT rl_min_count, rl_day_bytes, rl_blocked_count FROM api_clients WHERE id = $id")->fetch(PDO::FETCH_ASSOC);
    return ['min' => (int)$r['rl_min_count'], 'bytes' => (int)$r['rl_day_bytes'], 'blocked' => (int)$r['rl_blocked_count']];
};
check('schema: the counters exist on api_clients', $counters($db, $rcId) === ['min' => 0, 'bytes' => 0, 'blocked' => 0]);

$bump = static fn(PDO $db, int $id, int $bytes) => apiRateLimit($db, $cfgRl, $client, $bytes);
$bump($db, $rcId, 100);
check('counter: the first request opens the window at 1', $counters($db, $rcId)['min'] === 1);
$bump($db, $rcId, 100);
$bump($db, $rcId, 100);
$c3 = $counters($db, $rcId);
check('counter: it really counts up rather than resetting', $c3['min'] === 3, json_encode($c3));
check('counter: bytes accumulate alongside', $c3['bytes'] === 300, json_encode($c3));
$bump($db, $rcId, 100);
check('counter: … and nobody under the limits is refused', $counters($db, $rcId) === ['min' => 4, 'bytes' => 400, 'blocked' => 0], json_encode($counters($db, $rcId)));

$db->prepare("UPDATE api_clients SET rl_min_start = NOW() - INTERVAL 61 SECOND WHERE id = ?")->execute([$rcId]);
$bump($db, $rcId, 50);
$cw = $counters($db, $rcId);
check('counter: a minute later the window starts over', $cw['min'] === 1, json_encode($cw));
check('counter: … but the daily bytes do NOT reset with it', $cw['bytes'] === 450, json_encode($cw));

$db->prepare("UPDATE api_clients SET rl_day = CURDATE() - INTERVAL 1 DAY WHERE id = ?")->execute([$rcId]);
$bump($db, $rcId, 7);
$cd = $counters($db, $rcId);
check('counter: a new day starts the byte budget from this request', $cd['bytes'] === 7, json_encode($cd));

apiChargeBytes($db, ['id' => $rcId], 1000);
check('apiChargeBytes adds what we SENT to the same budget', $counters($db, $rcId)['bytes'] === 1007);
apiChargeBytes($db, ['id' => $rcId], 0);
check('apiChargeBytes ignores a zero-byte reply', $counters($db, $rcId)['bytes'] === 1007);
apiChargeBytes($db, ['id' => 0], 500);
check('apiChargeBytes ignores an unknown client', $counters($db, $rcId)['bytes'] === 1007);

check('the never-ban list also exempts from the rate limit',
      apiIpExempt('127.0.0.1', array_merge($cfg, ['api_ban_exempt_ips' => '127.0.0.1, ::1'])) === true);
$db->exec("DELETE FROM api_clients WHERE id = $rcId");

$db->exec("TRUNCATE TABLE index_hashes");
$db->exec("TRUNCATE TABLE index_files");
$db->exec("TRUNCATE TABLE fed_peers");
$db->exec("DELETE FROM api_clients WHERE scope = 'federation'");

$cfgF = $cfg;
$cfgF['fed_enabled'] = '1'; $cfgF['fed_export_enabled'] = '1'; $cfgF['fed_export_files'] = '1';
$cfgF['fed_export_max_batch'] = '2000'; $cfgF['fed_node_name'] = 'test-node';

$t0 = time() - 1000;
$ins = $db->prepare("INSERT INTO index_hashes (info_hash, name, first_seen, last_seen, last_seeders, last_leechers, seen_count,
                     meta_status, meta_fetched_at, total_size, files_count, piece_length)
                     VALUES (?, ?, NOW(), NOW(), 5, 2, 3, 'done', FROM_UNIXTIME(?), 1000, 2, 262144)");
for ($i = 1; $i <= 10; $i++) {
    $ins->execute([h($i), 'Torrent ' . $i, $t0 + $i]);
    $db->prepare("INSERT INTO index_files (info_hash, path, size) VALUES (?, ?, 500)")->execute([h($i), 'dir/file' . $i . '.bin']);
}
$db->exec("INSERT INTO index_hashes (info_hash, meta_status) VALUES ('" . h(90) . "', 'none'), ('" . h(91) . "', 'pending'), ('" . h(92) . "', 'failed')");

$p1 = fedExportRows($db, $cfgF, 0, '', 4, true);
check('page 1: 4 rows', count($p1['rows']) === 4, (string)count($p1['rows']));
check('page 1: has_more', $p1['has_more'] === true);
check('page 1: ordered by meta_fetched_at', $p1['rows'][0]['h'] === h(1) && $p1['rows'][3]['h'] === h(4));
check('row shape: name/size/sl/mf', $p1['rows'][0]['n'] === 'Torrent 1' && $p1['rows'][0]['s'] === 1000 && $p1['rows'][0]['sl'] === [5, 2] && $p1['rows'][0]['mf'] === $t0 + 1);
check('row carries files', isset($p1['rows'][0]['files']) && $p1['rows'][0]['files'][0][0] === 'dir/file1.bin');
$p2 = fedExportRows($db, $cfgF, $p1['next']['since'], $p1['next']['after'], 4, false);
check('page 2 continues after the cursor', count($p2['rows']) === 4 && $p2['rows'][0]['h'] === h(5));
check('files omitted when not requested', !isset($p2['rows'][0]['files']));
$p3 = fedExportRows($db, $cfgF, $p2['next']['since'], $p2['next']['after'], 4, false);
check('page 3 is the tail (2 rows, no more)', count($p3['rows']) === 2 && $p3['has_more'] === false);
check('never exports unresolved rows', !in_array(h(90), array_column($p3['rows'], 'h'), true));
$p4 = fedExportRows($db, $cfgF, $p3['next']['since'], $p3['next']['after'], 4, false);
check('cursor at the end → empty page', count($p4['rows']) === 0 && $p4['next'] === null);
$ins->execute([h(20), 'Same-sec A', $t0 + 500]);
$ins->execute([h(21), 'Same-sec B', $t0 + 500]);
$tie1 = fedExportRows($db, $cfgF, $t0 + 499, '', 1, false);
$tie2 = fedExportRows($db, $cfgF, $tie1['next']['since'], $tie1['next']['after'], 10, false);
$tieHashes = array_column($tie2['rows'], 'h');
$firstTie = min(h(20), h(21)); $secondTie = max(h(20), h(21));
check('same-second rows split cleanly across pages', $tie1['rows'][0]['h'] === $firstTie && in_array($secondTie, $tieHashes, true) && !in_array($firstTie, $tieHashes, true), json_encode([$tie1['rows'][0]['h'], $tieHashes]));
$ins->execute([h(30), 'Open-second row', time() + 3]);
$fresh = fedExportRows($db, $cfgF, 0, '', 100, false);
check('rows in the open/future second are held back', !in_array(h(30), array_column($fresh['rows'], 'h'), true), json_encode(array_column($fresh['rows'], 'h')));
$db->exec("DELETE FROM index_hashes WHERE info_hash = '" . h(30) . "'");
$db->exec("INSERT INTO banned_hashes (info_hash) VALUES ('" . h(1) . "')");
$db->exec("INSERT INTO whitelist (info_hash) VALUES ('" . h(2) . "')");
$clean = fedExportRows($db, $cfgF, 0, '', 100, false);
$cleanHashes = array_column($clean['rows'], 'h');
check('banned + whitelisted hashes are excluded from the export', !in_array(h(1), $cleanHashes, true) && !in_array(h(2), $cleanHashes, true) && count($cleanHashes) === 10, json_encode($cleanHashes));
$db->exec("DELETE FROM banned_hashes WHERE info_hash = '" . h(1) . "'");
$db->exec("DELETE FROM whitelist WHERE info_hash = '" . h(2) . "'");

$epochNull = $db->query('SELECT FROM_UNIXTIME(0)')->fetchColumn() === null;
check('cold cursor and since=1 return the same first page',
      array_column(fedExportRows($db, $cfgF, 0, '', 5, false)['rows'], 'h')
      === array_column(fedExportRows($db, $cfgF, 1, '', 5, false)['rows'], 'h'));
check('cold cursor exports rows at all', count(fedExportRows($db, $cfgF, 0, '', 5, false)['rows']) > 0);
check('the streaming path agrees with it', (function () use ($db, $cfgF) {
    $seen = [];
    fedExportStream($db, $cfgF, 0, '', 5, false, function ($l) use (&$seen) { $seen[] = $l; return strlen($l); });
    return count($seen) > 0;
})());
if ($epochNull) {
    check('… on a database where FROM_UNIXTIME(0) IS NULL, the export still works',
          count(fedExportRows($db, $cfgF, 0, '', 5, false)['rows']) > 0);
} else {
    skip('cold cursor against a NULL FROM_UNIXTIME(0)',
         'this MariaDB returns a value for FROM_UNIXTIME(0) (11.4 does, 11.8 does not) — run the suite on the server for this half');
}
$sqlHasClamp = str_contains((string)@file_get_contents($root . '/includes/federation.php'), 'FROM_UNIXTIME(GREATEST(1, ?))');
check('the export queries clamp the cursor away from unix time 0', $sqlHasClamp);

$r = fedPeerSave($db, null, ['name' => 'peer-one', 'base_url' => 'https://other.example.org/', 'bearer' => '', 'pull_enabled' => 1, 'pull_files' => 1]);
check('peer created', isset($r['id']), json_encode($r));
$peerId = (int)$r['id'];
$peers = fedPeersList($db);
check('peers list has the peer (URL trimmed)', count($peers) === 1 && $peers[0]['base_url'] === 'https://other.example.org');
check('bearer never leaks via the list', !isset($peers[0]['bearer']) && $peers[0]['has_bearer'] === false);
check('bad URL rejected', isset(fedPeerSave($db, null, ['name' => 'x2', 'base_url' => 'ftp://nope'])['error']));
$httpTry = fedPeerSave($db, null, ['name' => 'x-http', 'base_url' => 'http://plain.example.org']);
check('http:// peer URL rejected', isset($httpTry['error']));
check('… and the message says why', str_contains(strtolower((string)($httpTry['error'] ?? '')), 'https'), (string)($httpTry['error'] ?? ''));
check('… and nothing was written', (int)$db->query("SELECT COUNT(*) FROM fed_peers WHERE name = 'x-http'")->fetchColumn() === 0);
check('HTTPS:// in capitals is still accepted', !isset(fedPeerSave($db, null, ['name' => 'x-caps', 'base_url' => 'HTTPS://caps.example.org'])['error']));
$db->exec("DELETE FROM fed_peers WHERE name = 'x-caps'");
check('bad name rejected', isset(fedPeerSave($db, null, ['name' => '!', 'base_url' => 'https://x.org'])['error']));
check('bad bearer rejected', isset(fedPeerSave($db, $peerId, ['name' => 'peer-one', 'base_url' => 'https://other.example.org', 'bearer' => 'not-a-key'])['error']));
$ok = fedPeerSave($db, $peerId, ['name' => 'peer-one', 'base_url' => 'https://other.example.org', 'bearer' => str_repeat('a', 16) . '.' . str_repeat('b', 64), 'pull_enabled' => 1, 'pull_files' => 0]);
check('bearer accepted + stored', !isset($ok['error']) && fedPeersList($db)[0]['has_bearer'] === true);
check('duplicate name rejected', isset(fedPeerSave($db, null, ['name' => 'peer-one', 'base_url' => 'https://x.org'])['error']));
$at = fn(): string => (string)$db->query("SELECT last_pull_cursor FROM fed_peers WHERE id = $peerId")->fetchColumn();
$same = ['name' => 'peer-one', 'base_url' => 'https://other.example.org', 'pull_enabled' => 1, 'pull_files' => 0];
$db->exec("UPDATE fed_peers SET last_pull_cursor = '5:ab'");
fedPeerSave($db, $peerId, ['pull_enabled' => 0] + $same);
$kept = $at();
fedPeerSave($db, $peerId, ['from_start' => 1] + $same);
$again = $at();
$db->exec("UPDATE fed_peers SET last_pull_cursor = '5:ab'");
fedPeerSave($db, $peerId, ['base_url' => 'https://new.example.org'] + $same);
check('the pull goes on where it was, until it is sent back to the beginning or the peer has another address', [$kept, $again, $at()] === ['5:ab', '', ''], json_encode([$kept, $again, $at()]));
$nobody = fedPeerSave($db, 999999, $same);
check('a peer that is not there is not saved', ($nobody['code'] ?? 0) === 404 && isset($nobody['error']), json_encode($nobody));
$c = fedPeerGrant($db, $peerId);
check('a peer gets one key, and one that is not there gets none', isset($c['secret']) && fedPeerGrant($db, $peerId) === null && fedPeerGrant($db, 999999) === null
    && (int)$db->query("SELECT COUNT(*) FROM api_clients WHERE scope = 'federation'")->fetchColumn() === 1);
$db->exec("INSERT INTO fed_review (info_hash, peer_id, peer_name, name) VALUES ('" . h(1) . "', $peerId, 'peer-one', 'x'), ('" . h(1) . "', 77, 'peer-two', 'x')");
check('peer delete drops the inbound client too', fedPeerDelete($db, $peerId) === true
    && (int)$db->query("SELECT COUNT(*) FROM fed_peers")->fetchColumn() === 0
    && $db->query("SELECT GROUP_CONCAT(peer_name) FROM fed_review")->fetchColumn() === 'peer-two'
    && (int)$db->query("SELECT COUNT(*) FROM api_clients WHERE id = " . (int)$c['id'])->fetchColumn() === 0);

$ru = fedPeerSave($db, null, ['name' => 'peer-upper', 'base_url' => 'https://up.example.org',
    'bearer' => strtoupper(str_repeat('a', 16)) . '.' . strtoupper(str_repeat('b', 64)), 'pull_enabled' => 0, 'pull_files' => 1]);
$storedBearer = $db->query("SELECT bearer FROM fed_peers WHERE id = " . (int)$ru['id'])->fetchColumn();
check('peer INSERT lowercases the bearer', $storedBearer === str_repeat('a', 16) . '.' . str_repeat('b', 64), (string)$storedBearer);
$db->exec("TRUNCATE TABLE fed_peers");

check('fedExportEnabled needs both flags', !fedExportEnabled(array_merge($cfg, ['fed_enabled' => '0', 'fed_export_enabled' => '1'])) && fedExportEnabled($cfgF));
check('fedExportMaxBatch clamps', fedExportMaxBatch(array_merge($cfg, ['fed_export_max_batch' => '999999'])) === 20000);

$db->exec("TRUNCATE TABLE index_hashes");
$db->exec("TRUNCATE TABLE index_files");
$base = time() - 7200;
$ins = $db->prepare("INSERT INTO index_hashes (info_hash, name, total_size, files_count, piece_length,
        last_seeders, last_leechers, first_seen, last_seen, seen_count, meta_status, meta_fetched_at)
    VALUES (?, ?, ?, ?, 262144, 3, 4, NOW(), NOW(), 1, 'done', FROM_UNIXTIME(?))");
$insF = $db->prepare("INSERT INTO index_files (info_hash, path, size) VALUES (?, ?, ?)");
for ($i = 0; $i < 40; $i++) {
    $h = str_pad(dechex($i + 0x100), 40, '0', STR_PAD_LEFT);
    $ins->execute([$h, 'torrent ' . $i, 1000 + $i, 5, $base + $i]);
    for ($f = 0; $f < 5; $f++) $insF->execute([$h, 'dir/file-' . $f . '.bin', 100 + $f]);
}

$collect = static function (array $cfgUse, int $since = 0, string $after = '', int $limit = 1000, bool $files = true) use ($db) {
    $lines = [];
    $res = fedExportStream($db, $cfgUse, $since, $after, $limit, $files, static function (string $l) use (&$lines) {
        $lines[] = rtrim($l, "\n");
        return strlen($l);
    });
    return [$res, $lines];
};

$cfgS = array_merge($cfg, ['fed_export_max_batch' => '20000', 'fed_export_max_bytes' => '0', 'fed_export_max_files' => '0']);
[$res, $lines] = $collect($cfgS);
check('stream: every row is emitted as its own line', $res['rows'] === 40 && count($lines) === 40, json_encode([$res['rows'], count($lines)]));
check('stream: each line is a complete JSON object', count(array_filter($lines, static fn($l) => is_array(json_decode($l, true)))) === 40);
check('stream: files travel with their row', count(json_decode($lines[0], true)['files'] ?? []) === 5, $lines[0]);
check('stream: the file records are counted', $res['files'] === 200, (string)$res['files']);
check('stream: nothing left to fetch', $res['has_more'] === false && $res['stopped_by'] === 'end');
$first = json_decode($lines[0], true); $last = json_decode($lines[39], true);
check('stream: rows come back in cursor order', $first['mf'] < $last['mf'], json_encode([$first['mf'], $last['mf']]));
check('stream: the cursor points at the last row sent',
      $res['next']['since'] === $last['mf'] && $res['next']['after'] === $last['h'], json_encode($res['next']));

[$res2, $lines2] = $collect($cfgS, 0, '', 10);
check('stream: the row budget ends the page', $res2['rows'] === 10 && $res2['stopped_by'] === 'rows', json_encode($res2));
check('stream: … and it reports there is more', $res2['has_more'] === true);
[$res3, $lines3] = $collect($cfgS, $res2['next']['since'], $res2['next']['after'], 10);
check('stream: the cursor resumes without repeating a row',
      json_decode($lines3[0], true)['h'] !== json_decode($lines2[9], true)['h'], $lines3[0]);
check('stream: … and without skipping one', json_decode($lines3[0], true)['h'] === json_decode($lines[10], true)['h']);

$cfgB = array_merge($cfgS, ['fed_export_max_bytes' => '600']);
[$res4, $lines4] = $collect($cfgB);
check('stream: the byte budget ends the page early', $res4['stopped_by'] === 'bytes' && $res4['rows'] < 40, json_encode($res4));
check('stream: … at or just past the budget, never far beyond', $res4['bytes'] >= 600 && $res4['bytes'] < 600 + 2000, (string)$res4['bytes']);
check('stream: … and the cursor is still usable', is_array($res4['next']) && strlen((string)$res4['next']['after']) === 40);

$cfgF = array_merge($cfgS, ['fed_export_max_files' => '12']);
[$res5, $lines5] = $collect($cfgF);
check('stream: the file budget ends the page', $res5['stopped_by'] === 'files' && $res5['files'] >= 12, json_encode($res5));
check('stream: … after only a few rows', $res5['rows'] === 3, (string)$res5['rows']);

$cfgTiny = array_merge($cfgS, ['fed_export_max_bytes' => '1']);
[$res6, $lines6] = $collect($cfgTiny);
check('stream: a budget smaller than one row still sends that row', $res6['rows'] === 1 && count($lines6) === 1, json_encode($res6));
check('stream: … so the cursor always advances', $res6['next'] !== null && $res6['has_more'] === true);

[$res7, $lines7] = $collect($cfgS, 0, '', 5, false);
check('stream: files can be left out', $res7['files'] === 0 && !isset(json_decode($lines7[0], true)['files']), $lines7[0]);

$db->prepare("INSERT INTO banned_hashes (info_hash, reason) VALUES (?, 'test')")->execute([str_pad(dechex(0x100), 40, '0', STR_PAD_LEFT)]);
[$res8, $lines8] = $collect($cfgS);
check('stream: a banned hash never leaves the node', $res8['rows'] === 39
      && !in_array(str_pad(dechex(0x100), 40, '0', STR_PAD_LEFT), array_map(static fn($l) => json_decode($l, true)['h'], $lines8), true));
$db->exec("TRUNCATE TABLE banned_hashes");

[$res9, $lines9] = $collect($cfgS, 0, '', 7);
$buf = fedExportRows($db, $cfgS, 0, '', 7, true);
check('stream and buffered exporters agree on the rows',
      array_map(static fn($l) => json_decode($l, true)['h'], $lines9) === array_column($buf['rows'], 'h'));
check('… and on the cursor they hand back', $res9['next'] === $buf['next'], json_encode([$res9['next'], $buf['next']]));

$words = array_merge($cfgS, ['index_block_on' => '1', 'index_block_words' => "torrent 7\ntorrent 39"]);
$db->exec('DELETE FROM index_blocked');
[$res10, $lines10] = $collect($words);
$left = array_map(static fn($l) => json_decode($l, true)['n'], $lines10);
check('stream: a hidden name does not go to other trackers, and the cursor passes over it', $res10['rows'] === 38 && !in_array('torrent 7', $left, true) && !in_array('torrent 39', $left, true)
      && $res10['next']['since'] === $base + 39 && $res10['has_more'] === false, json_encode([$res10, count($left)]));
[$res11, $lines11] = $collect($words, $base + 38, str_repeat('f', 40));
check('stream: … also when nothing else is left to send', $lines11 === [] && $res11['next']['since'] === $base + 39, json_encode($res11));
$db->exec("INSERT INTO index_blocked (info_hash, name, word, allowed, created_at) SELECT info_hash, name, 'x', 1, NOW() FROM index_hashes WHERE name = 'torrent 7'");
check('stream: one the panel has allowed goes', $collect($words)[0]['rows'] === 39 && count(fedExportRows($db, $words, 0, '', 1000, false)['rows']) === 39);
$db->exec('DELETE FROM index_blocked');

$db->exec("UPDATE index_hashes SET files_count = 4000");
$db->exec("DELETE FROM index_files");
$db->exec("INSERT INTO index_files (info_hash, path, size) SELECT info_hash, CONCAT('some/folder/with/a/name/', seq, '.bin'), seq FROM index_hashes, seq_1_to_4000");
$before = memory_get_usage();
if (function_exists('memory_reset_peak_usage')) memory_reset_peak_usage();
$sentFiles = 0;
$res12 = fedExportStream($db, $cfgS, 0, '', 1000, true, static function (string $l) use (&$sentFiles): int { $sentFiles += substr_count($l, '.bin'); return strlen($l); });
$took = memory_get_peak_usage() - $before;
check('stream: a hundred and sixty thousand files go out in portions', $res12['rows'] === 40 && $sentFiles === 160000 && (!function_exists('memory_reset_peak_usage') || $took < 40 * 1048576), round($took / 1048576) . ' MiB');
$db->exec("UPDATE index_files SET path = CONCAT(id, REPEAT('ż', 200)) WHERE info_hash = '" . str_pad(dechex(0x100), 40, '0', STR_PAD_LEFT) . "'");
[$res13, $lines13] = $collect($cfgS, 0, '', 1);
$cutRow = json_decode($lines13[0], true);
check('stream: a line stays under the importer\'s limit, and says that its list was cut', strlen($lines13[0]) <= FED_LINE_BYTES && strlen($lines13[0]) > FED_LINE_BYTES - 6000 && $cutRow['ft'] === 1 && $cutRow['fc'] === 4000
      && count($cutRow['files']) === $res13['files'] && $res13['files'] < 4000, strlen($lines13[0]) . ' ' . $res13['files']);
$page = fedExportRows($db, array_merge($cfgS, ['fed_export_max_files' => '9000']), 0, '', 1000, true);
check('the page of an older peer knows the same limits', count($page['rows']) === 3 && $page['has_more'] === true && $page['stopped_by'] === 'files', json_encode([count($page['rows']), $page['stopped_by']]));

check('export budget accessors: defaults', fedExportMaxBytes([]) === 8388608 && fedExportMaxFiles([]) === 200000);
check('export budget accessors: 0 means no limit', fedExportMaxBytes(['fed_export_max_bytes' => '0']) === 0);
check('export budget accessors: negatives clamp to 0', fedExportMaxFiles(['fed_export_max_files' => '-9']) === 0);

$db->exec("TRUNCATE TABLE index_hashes");
$db->exec("TRUNCATE TABLE index_files");

check('schema: index_hashes carries meta_origin_at', schemaColumnExists($db, 'index_hashes', 'meta_origin_at'));
check('schema: the quarantine table exists',
      (bool)$db->query("SHOW TABLES LIKE 'fed_review'")->fetchColumn());
check('schema: neither a page nor the minute\'s run may rebuild index_hashes', schemaHeavyAllowed() === false);
check('schema: nothing was deferred during this run', schemaDeferHeavy() === []);

$peers = [];
foreach (['Tracker znajomego nr 1', 'Tracker znajomego nr 2'] as $name) $peers[] = (int)fedPeerSave($db, null, ['name' => $name, 'base_url' => 'https://x.example.org'])['id'];
[$one, $two] = $peers;
$origin = date('Y-m-d H:i:s', time() - 7 * 86400);
$put = $db->prepare("INSERT INTO index_hashes (info_hash, name, total_size, files_count, first_seen, last_seen, seen_count, meta_status, meta_fetched_at, meta_origin_at, meta_source)
                     VALUES (?, ?, 123, 1, NOW(), NOW(), 1, 'done', NOW() - INTERVAL 1 MINUTE, ?, ?)");
$put->execute([h(901), 'from the first', $origin, fedSource($one)]);
$put->execute([h(904), 'from the second', $origin, fedSource($two)]);
$put->execute([h(902), 'mine', null, null]);
$db->exec("INSERT INTO index_files (info_hash, path, size) VALUES ('" . h(901) . "', 'a/b.iso', 123)");

$exportCfg = ['fed_enabled' => '1', 'fed_export_enabled' => '1', 'fed_export_files' => '1'];
$all = array_column(fedExportRows($db, $exportCfg, 0, '', 50, true)['rows'], null, 'h');
check('export: every row leaves when nobody in particular is asking', count($all) === 3, implode(',', array_keys($all)));
check('export: the origin time is the ORIGINAL one, not the moment it arrived here', $all[h(901)]['mo'] === strtotime($origin) && $all[h(901)]['mf'] > $all[h(901)]['mo']);
check('export: a locally resolved row falls back to its own fetch time rather than reporting 0', $all[h(902)]['mo'] === $all[h(902)]['mf'] && $all[h(902)]['mf'] > 0);
$to = fn(int $peer): array => array_column(fedExportRows($db, $exportCfg, 0, '', 50, true, $peer)['rows'], 'n');
check('split horizon: a peer is not handed back its own contribution, and gets what another one gave', !in_array('from the first', $to($one), true) && count($to($one)) === 2
      && !in_array('from the second', $to($two), true) && count($to($two)) === 2, json_encode([$to($one), $to($two)]));

$db->exec("DELETE FROM fed_review");
$db->exec("INSERT INTO index_hashes (info_hash, first_seen, last_seen, seen_count, meta_status, grace_until) VALUES ('" . h(903) . "', NOW(), NOW(), 1, 'none', NOW() + INTERVAL 1 DAY)");
$wait = $db->prepare("INSERT INTO fed_review (info_hash, peer_id, peer_name, name, total_size, files_count, piece_length, origin_at, files_json) VALUES (?, $one, 'Tracker znajomego nr 1', ?, 999, 2, 16384, '$origin', ?)");
$list = json_encode([['x/one.bin', 500], ['x/' . str_repeat('y', 900) . '.bin', 499]]);
$status = fn(int $i) => $db->query("SELECT * FROM index_hashes WHERE info_hash = '" . h($i) . "'")->fetch(PDO::FETCH_ASSOC) ?: [];
$wait->execute([h(903), 'quarantined package', $list]);
$c = fedReviewCounts($db);
check('quarantine: the queue counts what is waiting, per peer, and its room on the disk', $c['pending'] === 1 && $c['peers']['Tracker znajomego nr 1'] === ['pending' => 1, 'rejected' => 0] && $c['bytes'] > 0, json_encode($c));
$shown = fedReviewList($db, 'Tracker znajomego nr 1', 'pending', 10, 0);
check('quarantine: the queue lists the package with everything needed to judge it, and nothing of it is in the index',
      count($shown) === 1 && $shown[0]['name'] === 'quarantined package' && $shown[0]['files_count'] === 2 && $status(903)['meta_status'] === 'none');

$fill = ['fed_import_new' => '0', 'index_max_rows' => '1000', 'fed_new_keep_days' => '100'] + $cfg;
$t = fedReviewAccept($db, $fill, [], 'Tracker znajomego nr 1');
$after = $status(903);
check('quarantine: accepting merges the package as an import would, source, time and files', $t['accepted'] === 1 && $t['added'] === 0 && $t['files'] === 2 && $t['remaining'] === 0
      && $after['meta_status'] === 'done' && $after['name'] === 'quarantined package' && $after['meta_source'] === fedSource($one) && strtotime($after['meta_origin_at']) === strtotime($origin) && $after['grace_until'] === null
      && $db->query("SELECT GROUP_CONCAT(LENGTH(path) ORDER BY id) FROM index_files WHERE info_hash = '" . h(903) . "'")->fetchColumn() === '9,906', json_encode([$t, $after]));
check('quarantine: an accepted row leaves the queue', fedReviewCounts($db)['pending'] === 0);

foreach ([910, 911, 912, 913] as $i) $wait->execute([h($i), "new $i", $list]);
$wait->execute([h(902), 'mine under another name', $list]);
$db->exec("INSERT INTO banned_hashes (info_hash) VALUES ('" . h(911) . "')");
$t = fedReviewAccept($db, ['fed_import_new' => '1'] + $fill, [], 'Tracker znajomego nr 1');
$new = $status(910);
check('quarantine: a hash this tracker has never seen is added when new ones are welcome', $t['accepted'] === 3 && $t['added'] === 3 && ($new['name'] ?? '') === 'new 910' && $new['meta_status'] === 'done' && (int)$new['last_seeders'] === 0
      && in_array((int)$db->query("SELECT TIMESTAMPDIFF(DAY, NOW(), protected_until) FROM index_hashes WHERE info_hash = '" . h(910) . "'")->fetchColumn(), [99, 100], true) && (int)$db->query("SELECT COUNT(*) FROM index_files WHERE info_hash = '" . h(910) . "'")->fetchColumn() === 2, json_encode([$t, $new]));
check('quarantine: … one banned meanwhile is not, and one with a name of its own keeps it', $t['gone'] === 1 && $t['known'] === 1 && $status(911) === [] && $status(902)['name'] === 'mine' && fedReviewCounts($db)['pending'] === 0, json_encode($t));
$wait->execute([h(914), 'new 914', null]);
$off = fedReviewAccept($db, $fill, [], 'Tracker znajomego nr 1');
check('quarantine: … and with the switch off none is, which is not called "resolved here"', $off['gone'] === 1 && $off['known'] === 0 && $status(914) === [], json_encode($off));
foreach ([915, 916] as $i) $wait->execute([h($i), "new $i", null]);
$db->exec("INSERT INTO index_hashes (info_hash, meta_status) SELECT SHA1(CONCAT('r', seq)), 'none' FROM seq_1_to_" . (899 - (int)$db->query('SELECT COUNT(*) FROM index_hashes')->fetchColumn()));
indexTotalCacheDrop();
$t = fedReviewAccept($db, ['fed_import_new' => '1'] + $fill, [], 'Tracker znajomego nr 1');
check('quarantine: with no room in the index the rest goes on waiting', $t['added'] === 1 && $t['full'] === 1 && $t['remaining'] === 1 && fedReviewCounts($db)['pending'] === 1, json_encode($t));
$db->exec("DELETE FROM banned_hashes");
$db->exec("DELETE FROM fed_review");

$db->exec("INSERT INTO index_hashes (info_hash, first_seen, last_seen, seen_count, meta_status) SELECT SHA1(CONCAT('q', seq)), NOW(), NOW(), 1, 'none' FROM seq_1_to_3000");
$db->exec("INSERT INTO fed_review (info_hash, peer_id, peer_name, name, files_count, files_json) SELECT SHA1(CONCAT('q', seq)), $one, 'Tracker znajomego nr 1', CONCAT('q ', seq), 300,
           CONCAT('[', TRIM(',' FROM REPEAT('[\"a/file with a longer name.bin\",5],', 300)), ']') FROM seq_1_to_3000");
$before = memory_get_usage();
if (function_exists('memory_reset_peak_usage')) memory_reset_peak_usage();
$t0 = microtime(true);
$n = fedReviewMark($db, true, [], 'Tracker znajomego nr 1');
$took = microtime(true) - $t0;
check('quarantine: a whole peer is rejected in one go, without its files in memory', $n === 3000 && fedReviewCounts($db)['rejected'] === 3000 && $took < 10
      && (!function_exists('memory_reset_peak_usage') || memory_get_peak_usage() - $before < 8 * 1048576), "$n " . round($took, 1) . ' s');
check('quarantine: a rejected package cannot be re-offered by the next pull', (int)$db->exec("INSERT IGNORE INTO fed_review (info_hash, peer_name, name) VALUES (SHA1('q1'), 'Tracker znajomego nr 1', 'offered again')") === 0);
$first = (int)$db->query('SELECT MIN(id) FROM fed_review')->fetchColumn();
check('quarantine: one that may come back waits again, and says that its list is gone', fedReviewMark($db, false, [$first]) === 1 && fedReviewCounts($db)['pending'] === 1
      && fedReviewList($db)[0]['files_truncated'] === 2 && fedReviewMark($db, false, [$first]) === 0);
fedReviewMark($db, false, [], 'Tracker znajomego nr 1');
$db->exec("UPDATE fed_review SET files_json = '[[\"a\",1],[\"b\",2]]'");
$steps = $sum = 0;
do { $t = fedReviewAccept($db, $fill, [], 'Tracker znajomego nr 1', 0.0); $sum += $t['accepted']; $steps++; } while ($t['remaining'] && $steps < 100);
check('quarantine: accepting everything goes on over many requests, two hundred at a time', $sum === 3000 && $steps === 15 && fedReviewCounts($db)['pending'] === 0
      && (int)$db->query("SELECT COUNT(*) FROM index_files WHERE info_hash = SHA1('q2999')")->fetchColumn() === 2, "$sum in $steps");
$db->exec("INSERT INTO fed_review (info_hash, peer_name, state, decided_at) VALUES (SHA1('old'), 'x', 'rejected', NOW() - INTERVAL 181 DAY), (SHA1('new'), 'x', 'rejected', NOW() - INTERVAL 179 DAY), (SHA1('wait'), 'x', 'pending', NULL)");
check('quarantine: a rejection is forgotten after half a year', fedReviewPrune($db, []) === 1 && fedReviewPrune($db, []) === 0 && fedReviewCounts($db)['rejected'] === 1);

$plan = $db->query("EXPLAIN SELECT info_hash, meta_source FROM index_hashes WHERE info_hash > '" . str_repeat('7', 40) . "' ORDER BY info_hash LIMIT 20000")->fetch(PDO::FETCH_ASSOC);
check('undo: a step reads a range of the key, not the table', $plan['key'] === 'PRIMARY' && $plan['type'] === 'range', json_encode($plan));
$db->exec("UPDATE fed_peers SET last_pull_cursor = '9:x', rows_imported = 5");
$db->exec("INSERT INTO fed_review (info_hash, peer_id, peer_name) VALUES (SHA1('left'), $one, 'Tracker znajomego nr 1')");
$undo = ['done' => 0, 'steps' => 0, 'next' => ''];
do { $r = fedPurgeStep($db, $cfg, $one, $undo['next'], 0.0); $undo = ['done' => $undo['done'] + $r['done'], 'steps' => $undo['steps'] + 1, 'next' => $r['next']]; } while ($r['next'] !== null && $undo['steps'] < 50);
fedPurgeEnd($db, $one, 'Tracker znajomego nr 1');
$gone = $status(901);
check('undo: everything the peer gave goes back, step by step', $undo['done'] === 3006 && $undo['steps'] === 2 && $r['pct'] === 100 && (int)$db->query("SELECT COUNT(*) FROM index_hashes WHERE meta_source = '" . fedSource($one) . "'")->fetchColumn() === 0, json_encode($undo));
check('undo: the description goes, the hash and its local history stay', $gone['meta_status'] === 'none' && $gone['name'] === null && $gone['meta_source'] === null && $gone['meta_origin_at'] === null && (int)$gone['seen_count'] === 1
      && strtotime($gone['grace_until']) > time() + 86400 && $gone['protected_until'] === null && (int)$db->query("SELECT COUNT(*) FROM index_files WHERE info_hash = '" . h(901) . "'")->fetchColumn() === 0, json_encode($gone));
check('undo: a peer with a similar name and what this node resolved itself are untouched', $status(904)['name'] === 'from the second' && $status(902)['meta_status'] === 'done');
$left = $db->query("SELECT last_pull_cursor, rows_imported FROM fed_peers WHERE id = $one")->fetch(PDO::FETCH_NUM);
check('undo: the queue forgets the peer, and its next pull would begin from the first torrent', $left === ['', 0] && !isset(fedReviewCounts($db)['peers']['Tracker znajomego nr 1']), json_encode($left));

$db->exec("DELETE FROM index_hashes");
$db->exec("UPDATE fed_peers SET name = 'alpha' WHERE id = $two");
$put->execute([h(1), 'old tag', $origin, 'fed:alpha']);
$put->execute([h(2), 'old tag, long', $origin, 'fed:Tracker znajomego nr']);
$put->execute([h(3), 'new tag', $origin, fedSource($two)]);
$put->execute([h(4), 'mine', null, null]);
$put->execute([h(5), 'of a peer that is gone', null, 'fed:nobody']);
indexStateUpdate(function (array &$s) { $s['tidy_cursor'] = 'done'; unset($s['fed_tags']); return true; });
$over = [indexTidy($db, $cfg), indexStateRead()['fed_tags'], indexTidy($db, $cfg)];
$tags = $db->query('SELECT name, meta_source FROM index_hashes')->fetchAll(PDO::FETCH_KEY_PAIR);
check('old tags become numbers, once, the others stay', $over === [true, true, true] && $tags['old tag'] === fedSource($two) && $tags['old tag, long'] === fedSource($one) && $tags['new tag'] === fedSource($two) && $tags['mine'] === null && $tags['of a peer that is gone'] === 'fed:nobody', json_encode($tags));

$db->exec("DELETE FROM fed_review");
$db->exec("TRUNCATE TABLE index_hashes");
$db->exec("TRUNCATE TABLE index_files");

finish();
