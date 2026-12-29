<?php
if (!favWhoEnabled($cfg) || !profilesEnabled($cfg)) jsonResponse(['error' => 'not_found'], 404);

$me = currentUser($db);
if (!$me) jsonResponse(['error' => 'not_found'], 404);
if (!userIdHasPermission($db, $cfg, (int)$me['id'], 'index.browse')) jsonResponse(['error' => 'not_found'], 404);
if (!userIdHasPermission($db, $cfg, (int)$me['id'], 'favourites.view_others')) jsonResponse(['error' => 'not_found'], 404);

$perHour = (int)($cfg['rate_limit_index_search'] ?? 120);
if (!rateLimitAllow('idxsearch', ipBucket(getClientIp($cfg)), $perHour, 3600)) {
    rateLimitRefuse('idxsearch', ipBucket(getClientIp($cfg)), $perHour);
}

$hash = strtolower(trim(strInput($_GET, 'hash')));
if (!preg_match('/^[0-9a-f]{40}$/', $hash)) jsonResponse(['error' => __('api.common.invalid_hash')], 400);

if (session_status() === PHP_SESSION_ACTIVE) session_write_close();
header('Cache-Control: private, no-store');

$p = whoParams($_GET, 25, 100);
$fav = whoFavPage($db, $cfg, $hash, (int)$me['id'], $p);

$lists = $fav['page'] === 1 && whoListsEnabled($cfg)
    ? whoListsPage($db, $cfg, $hash, (int)$me['id'], ['page' => 1, 'per_page' => WHO_PER_PAGE, 'search' => ''])['rows'] : [];

jsonResponse([
    'success'  => true,
    'lists'    => $lists,
    'rows'     => $fav['rows'],
    'total'    => $fav['total'],
    'page'     => $fav['page'],
    'pages'    => $fav['pages'],
    'per_page' => $fav['per_page'],
]);
