<?php
if (!profileDescsEnabled($cfg)) jsonResponse(['error' => 'not_found'], 404);

$me = currentUser($db);
[$owner, $isOwn] = profileRowsOf($db, $cfg, $me, 'descs');
if (!profileDescsShownTo($db, $cfg, $owner, $me)) jsonResponse(['error' => 'not_found'], 404);

if (session_status() === PHP_SESSION_ACTIVE) session_write_close();
header('Cache-Control: private, no-store');

$p = profileDescsParams($_GET);
$reader = [
    'is_owner' => $isOwn,
    'can_wl'   => userCan($db, $cfg, 'whitelist.view') && ($cfg['index_search_include_whitelist'] ?? '1') === '1',
    'can_hash' => userCan($db, $cfg, 'index.magnet'),
];
$res = profileDescsList($db, $cfg, (int)$owner['id'], $p, $reader, userDisplayTimezone($me, $cfg));
$p['page'] = $res['page'];
jsonResponse([
    'success'  => true,
    'own'      => $isOwn,
    'rows'     => favMarkRows($db, $cfg, $res['rows']),
    'total'    => $res['total'],
    'page'     => $res['page'],
    'pages'    => $res['pages'],
    'per_page' => $res['per_page'],
    'params'   => $p,
]);
