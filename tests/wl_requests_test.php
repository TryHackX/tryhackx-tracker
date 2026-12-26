<?php
require_once __DIR__ . '/_lib.php';
[$db, $cfg] = testStart();

[$hash, $hash2, $hash3] = array_map('sha1', ['asked for', 'asked for too', 'a third one']);
foreach ([$hash, $hash2, $hash3] as $h) $db->prepare("INSERT INTO index_hashes (info_hash, name, last_seen, last_seeders, meta_status) VALUES (?, 'Quolbex', NOW(), 3, 'done')")->execute([$h]);
[$ua, $ub] = [testAccount('wr_ann'), testAccount('wr_bob')];

$wc = ['wl_req_enabled' => '1', 'wl_req_days' => '7', 'wl_req_per_day' => '3', 'wl_req_note' => '1'] + $cfg;
$r1 = wlReqSubmit($db, $wc, $hash, $ua, 'please <b>keep</b>');
$r1b = wlReqSubmit($db, $wc, $hash, $ua, '');
$r2 = wlReqSubmit($db, $wc, $hash, $ub, 'me too');
$req = $db->query("SELECT * FROM wl_requests WHERE info_hash = '$hash' AND open_slot = 1")->fetch(PDO::FETCH_ASSOC);
check('a whitelist request: one per torrent, others support it, a note without markup', !empty($r1['ok']) && !empty($r1b['already']) && !empty($r2['ok'])
      && $req && (int)$req['supporters'] === 2 && !str_contains((string)$req['note'], '<') && str_contains((string)$req['note'], 'keep'), json_encode($req));
$list = testRoute('admin/wl_requests', ['panel' => true, 'cfg' => ['wl_req_enabled' => '1'], 'get' => ['status' => 'open']])['json'] ?? [];
$row = $list['rows'][0] ?? [];
check('… and the panel shows it with who asked, who joined in and how alive the torrent is', [$list['total'] ?? 0, $row['info_hash'] ?? '', $row['who'] ?? '', array_column($row['votes'] ?? [], 'who'), $row['seeders'] ?? null]
      === [1, $hash, 'wr_ann', ['wr_ann', 'wr_bob'], 3], json_encode($list));
$r3 = wlReqSubmit($db, $wc, $hash2, $ua, '');
$lim = wlReqSubmit($db, ['wl_req_per_day' => '2'] + $wc, $hash3, $ua, '');
check('… a daily limit per person, and only for torrents in the index', ($lim['error'] ?? '') === 'limit'
      && (wlReqSubmit($db, $wc, str_repeat('d5', 20), $ub, '')['error'] ?? '') === 'not_found'
      && (wlReqSubmit($db, ['wl_req_per_day' => '2'] + $wc, $hash2, $ub, '')['ok'] ?? false) === true
      && (wlReqSubmit($db, ['wl_req_per_day' => '2'] + $wc, $hash2, $ua, '')['already'] ?? false) === true);
$rej = wlReqDecide($db, $wc, (int)$db->query("SELECT id FROM wl_requests WHERE info_hash = '$hash2' AND open_slot = 1")->fetchColumn(), 'reject', 'no seeders', null);
$again = wlReqSubmit($db, $wc, $hash2, $ub, '');
check('… after a rejection the torrent waits the set days', !empty($rej['ok']) && ($again['error'] ?? '') === 'cooldown'
      && (wlReqSubmit($db, ['wl_req_days' => '0'] + $wc, $hash2, $ub, '')['ok'] ?? false) === true);
$db->exec("DELETE FROM user_notifications WHERE type = 'wl_request' AND user_id IN ($ua, $ub)");
$ok = wlReqDecide($db, $wc, (int)$req['id'], 'approve', '', null);
$listed = (int)$db->query("SELECT COUNT(*) FROM whitelist WHERE info_hash = '$hash' AND banned = 0")->fetchColumn();
$notes = (int)$db->query("SELECT COUNT(*) FROM user_notifications WHERE type = 'wl_request' AND user_id IN ($ua, $ub)")->fetchColumn();
check('… approving puts it on the whitelist and tells everybody who asked', !empty($ok['ok']) && $listed === 1 && $notes === 2
      && (wlReqDecide($db, $wc, (int)$req['id'], 'approve', '', null)['error'] ?? '') === 'not_found', json_encode([$ok, $listed, $notes]));
check('… nothing to ask for once it is listed, and nothing for a guest', (wlReqSubmit($db, $wc, $hash, $ub, '')['error'] ?? '') === 'listed' && wlReqState($db, $wc, $hash2, null) === null);

finish();
