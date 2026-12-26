<?php
if (!profileVotesEnabled($cfg)) jsonResponse(['error' => 'not_found'], 404);

$me = currentUser($db);
[$owner, $isOwn] = profileRowsOf($db, $cfg, $me, 'votes');

if (session_status() === PHP_SESSION_ACTIVE) session_write_close();
header('Cache-Control: private, no-store');

$p = profileVotesParams($_GET);
$reader = [
    'is_owner'  => $isOwn,
    'can_wl'    => userCan($db, $cfg, 'whitelist.view') && ($cfg['index_search_include_whitelist'] ?? '1') === '1',
    'can_hash'  => userCan($db, $cfg, 'index.magnet'),
    'file_hits' => null,
];
$wantFiles = $p['files'] && userCan($db, $cfg, 'index.files');
if ($p['search'] !== '' && $wantFiles && mb_strlen($p['search']) >= 2) {
    if (!rateLimitAllow('idxsearch', ipBucket(getClientIp($cfg)), (int)($cfg['rate_limit_index_search'] ?? 120), 3600)) {
        rateLimitRefuse('idxsearch', ipBucket(getClientIp($cfg)), (int)($cfg['rate_limit_index_search'] ?? 120));
    }
    $reader['file_hits'] = profileVotesFileHits($db, $cfg, (int)$owner['id'], $p['search'], $reader['can_wl']);
}

$res = profileVotesList($db, $cfg, (int)$owner['id'], $p, $reader, userDisplayTimezone($me, $cfg));
$p['files'] = $wantFiles;
$p['page'] = $res['page'];
jsonResponse([
    'success'   => true,
    'own'       => $isOwn,
    'mode'      => repMode($cfg),
    'min_votes' => repMinVotes($cfg),
    'rows'      => favMarkRows($db, $cfg, $res['rows']),
    'total'     => $res['total'],
    'page'      => $res['page'],
    'pages'     => $res['pages'],
    'per_page'  => $res['per_page'],
    'params'    => $p,
]);
