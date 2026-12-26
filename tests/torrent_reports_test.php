<?php
require_once __DIR__ . '/_lib.php';
[$db, $cfg] = testStart();

session_start();
[$h1, $h4, $h5] = [str_repeat('f1', 20), str_repeat('f4', 20), str_repeat('f5', 20)];
$db->prepare("INSERT INTO index_hashes (info_hash, name, last_seen, last_seeders, meta_status) VALUES (?, 'Quolbex Index Only 1080p', NOW(), 3, 'done')")->execute([$h1]);
$modPerms = (string)$db->query("SELECT permissions FROM user_groups WHERE slug = 'moderator'")->fetchColumn();
check('the torrents\' queue with its own pair of panel permissions, given to the moderators once',
      contentReportPerm('torrent', 'view') === 'panel.reports.torrents.view' && contentReportPerm('torrent', 'handle') === 'panel.reports.torrents.handle'
      && str_contains($modPerms, 'panel.reports.torrents.view') && str_contains($modPerms, 'panel.reports.torrents.handle'));

$_SESSION['csrf_token'] = 'tr-token';
$cfgOn = array_merge($cfg, ['users_enabled' => '1', 'users_require_email_verify' => '1', 'antispam_enabled' => '0', 'recaptcha_enabled' => '0',
                            'index_enabled' => '1', 'torrent_reports_enabled' => '1', 'tracker_mode' => 'blacklist', 'blacklist_path' => '',
                            'tracker_schedule_enabled' => '0', 'default_language' => 'en']);
$GLOBALS['cfg'] = $cfgOn;
$rep = testAccount('tr_rep');
$own = testAccount('tr_own');
$me = fn(int $id): array => userFindById($db, $id) ?? [];
$rq = fn(int $who, string $hash, string $reason = 'fake') => contentReportRequest($db, $cfgOn, $me($who),
    ['csrf_token' => 'tr-token', 'kind' => 'torrent', 'hash' => $hash, 'reason' => $reason], '127.0.0.1');
$db->prepare("INSERT INTO whitelist (info_hash, name, source, created_at, meta_status, submitter_id) VALUES (?, 'Quolbex Listed', 'admin', NOW(), 'done', ?)")
   ->execute([$h4, $own]);

check('reporting a torrent from Info: only with the switch on and the index on', contentReportKindOn($cfgOn, 'torrent')
      && !contentReportKindOn(['torrent_reports_enabled' => '0'] + $cfgOn, 'torrent') && !contentReportKindOn(['index_enabled' => '0'] + $cfgOn, 'torrent'));
$r1 = $rq($rep, $h1);
$r1b = $rq($rep, $h1);
$r4 = $rq($rep, $h4, 'stolen');
$own4 = $rq($own, $h4);
$none = $rq($rep, $h5);
check('… a member reports one from the index or the whitelist, once; not their own, not one that is nowhere',
      ($r1['body']['success'] ?? false) === true && ($r1['body']['already'] ?? null) === false && ($r1b['body']['already'] ?? false) === true
      && ($r4['body']['success'] ?? false) === true && ($own4['body']['error'] ?? '') === 'own_torrent' && str_contains((string)($own4['body']['message'] ?? ''), 'registered this torrent yourself') && ($none['body']['error'] ?? '') === 'not_found',
      json_encode([$r1, $r1b, $r4, $own4, $none]));
$_SESSION['loggedin'] = true;
$_SESSION['admin_via_user'] = 0;
$kinds = contentReportPanelKinds($db, $cfgOn);
$list = contentReportList($db, $cfgOn, 'torrent', contentReportFilters([]), 1, 50);
$byHash = array_column($list['groups'] ?? [], null, 'hash');
check('the panel: a card per torrent with its name and the one who registered it', !empty($kinds['torrent']['on']) && !empty($kinds['torrent']['handle'])
      && ($byHash[$h1]['name'] ?? '') === 'Quolbex Index Only 1080p' && ($byHash[$h1]['author'] ?? 'x') === ''
      && ($byHash[$h4]['author'] ?? '') === 'tr_own' && ($byHash[$h4]['state'] ?? '') === 'visible'
      && (queueMenu($db, $cfgOn)['admin']['torrent'] ?? 0) >= 2, json_encode([$kinds['torrent'] ?? null, $byHash[$h1] ?? null, $byHash[$h4] ?? null]));

indexCatalogSync($db, [$h1]);
$inCat = fn(string $h) => (int)$db->query("SELECT COUNT(*) FROM index_catalog WHERE info_hash = " . $db->quote($h))->fetchColumn() === 1;
$isBanned = fn(string $h) => (int)$db->query("SELECT COUNT(*) FROM banned_hashes WHERE info_hash = " . $db->quote($h))->fetchColumn() === 1;
$wasIn = $inCat($h1);
$x1 = contentReportActionRequest($db, $cfgOn, ['kind' => 'torrent', 'hash' => $h1, 'action' => 'remove', 'mode' => 'silent']);
$open1 = (int)$db->query("SELECT COUNT(*) FROM content_reports WHERE kind = 'torrent' AND info_hash = '$h1' AND status = 'open'")->fetchColumn();
check('"Ban the hash" in blacklist mode: on the ban list, out of the search at once, the reports closed, the card says banned',
      ($x1['body']['success'] ?? false) === true && ($x1['body']['banned'] ?? false) === true && $isBanned($h1) && $wasIn && !$inCat($h1) && $open1 === 0
      && contentReportCurrent($db, $cfgOn, 'torrent', 0, $h1)['state'] === 'banned', json_encode([$x1, $wasIn, $open1]));
$x4 = contentReportActionRequest($db, $cfgOn, ['kind' => 'torrent', 'hash' => $h4, 'action' => 'remove', 'mode' => 'silent']);
check('… a whitelisted one is flagged banned as well, and nobody can report it again', ($x4['body']['success'] ?? false) === true
      && (int)$db->query("SELECT banned FROM whitelist WHERE info_hash = '$h4'")->fetchColumn() === 1
      && contentReportTargetFor($db, $cfgOn, $me($rep), 'torrent', 0, $h4) === null, json_encode($x4));

finish();
