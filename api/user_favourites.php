<?php
if (!favEnabled($cfg)) jsonResponse(['error' => 'favourites_disabled'], 404);

$me = currentUser($db);

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $input = readJsonBody();
    requireCsrf($input['csrf_token'] ?? null);
    if (!$me) jsonResponse(['error' => 'login_required'], 401);
    $op = $input['op'] ?? 'toggle';
    if (!in_array($op, ['toggle', 'add', 'remove', 'bell'], true)) jsonResponse(['error' => 'unknown_op', 'message' => __('api.common.unknown_op')], 400);
    userRateSpend('favtoggle', (int)$me['id']);
    $hash = strtolower(trim((string)($input['hash'] ?? '')));
    if (!preg_match('/^[0-9a-f]{40}$/', $hash)) jsonResponse(['error' => __('api.common.invalid_hash')], 400);

    $canWl = userCan($db, $cfg, 'whitelist.view') && ($cfg['index_search_include_whitelist'] ?? '1') === '1';
    $want = match ($op) { 'toggle' => !favHas($db, (int)$me['id'], $hash), 'bell' => !empty($input['on']), default => $op === 'add' };
    if ($want) {
        if (!userCan($db, $cfg, 'favourites.use') || !userCan($db, $cfg, 'index.browse')) jsonResponse(['error' => 'no_permission'], 403);
        if (isHashBlocked($db, $cfg, $hash)) jsonResponse(['error' => 'hash_blocked', 'message' => __('api.lists.hash_blocked')], 409);
        if (!listHashKnown($db, $hash, $canWl)['known'] && !($op === 'bell' && favHas($db, (int)$me['id'], $hash))) jsonResponse(['error' => 'hash_unknown', 'message' => __('api.lists.hash_unknown')], 404);
    }
    if ($op === 'bell') {
        if ($want && favBellMax($cfg) < 1) jsonResponse(['error' => 'no_permission'], 403);
        $r = favBellSet($db, $cfg, (int)$me['id'], $hash, $want, $canWl);
        if (!empty($r['error'])) jsonResponse(['error' => $r['error'], 'limit' => $r['limit'] ?? null], 409);
        jsonResponse(['success' => true, 'on' => favHas($db, (int)$me['id'], $hash), 'bell' => $r['bell']]);
    }
    $r = favToggle($db, $cfg, (int)$me['id'], $hash, $want);
    if (!empty($r['error'])) {
        jsonResponse(['error' => $r['error'], 'limit' => $r['limit'] ?? favMaxPerUser($cfg)], 409);
    }
    jsonResponse(['success' => true, 'on' => $r['on'], 'count' => favCountOf($db, (int)$me['id'])]);
}

[$owner, $isOwn] = profileRowsOf($db, $cfg, $me, 'fav');
if (strInput($_GET, 'user') === '' && !userCan($db, $cfg, 'favourites.use')) jsonResponse(['error' => 'no_permission'], 403);

if (session_status() === PHP_SESSION_ACTIVE) session_write_close();
header('Cache-Control: private, no-store');

$page = max(1, (int)($_GET['page'] ?? 1));
$perPage = max(1, min(100, (int)($_GET['per_page'] ?? 25)));
$search = trim(strInput($_GET, 'search'));
$sort = strInput($_GET, 'sort', 'added:desc');
$wantFiles = strInput($_GET, 'files', '1') !== '0' && userCan($db, $cfg, 'index.files');
$canWl = userCan($db, $cfg, 'whitelist.view') && ($cfg['index_search_include_whitelist'] ?? '1') === '1';

$hashes = favHashesOf($db, (int)$owner['id'], favMaxPerUser($cfg));
$rows = $hashes ? favRowsFor($db, $hashes, $canWl, $isOwn) : [];
$canMagnet = userCan($db, $cfg, 'index.magnet');
$hashShown = $isOwn || $canMagnet;

$rows = torrentRowsSort(torrentRowsFind($db, $cfg, $rows, $search, $wantFiles, $canWl, static fn(): bool => $hashShown), $sort);
$total = count($rows);
$pages = max(1, (int)ceil($total / $perPage));
$page = min($page, $pages);
$slice = array_slice($rows, ($page - 1) * $perPage, $perPage);
$slice = factsListAttach($db, $cfg, $slice);
foreach ($slice as &$r) {
    if (!$hashShown) $r['info_hash'] = null;
    foreach (['total_size', 'files_count', 'seeders', 'leechers'] as $k) {
        $r[$k] = $r[$k] !== null ? (int)$r[$k] : null;
    }
}
unset($r);
if (!$isOwn) $slice = favMarkRows($db, $cfg, $slice);
elseif (favBellMax($cfg) > 0) {
    $bells = favBells($db, (int)$me['id'], array_column($slice, 'info_hash'));
    foreach ($slice as &$r) if (isset($bells[$r['info_hash']]) || favQuiet($cfg, $r) > 0) $r['bell'] = isset($bells[$r['info_hash']]);
    unset($r);
}

jsonResponse([
    'success'  => true,
    'own'      => $isOwn,
    'rows'     => $slice,
    'total'    => $total,
    'page'     => $page,
    'pages'    => $pages,
    'per_page' => $perPage,
    'max'      => favMaxPerUser($cfg),
    'capped'   => count($hashes) >= favMaxPerUser($cfg),
]);
