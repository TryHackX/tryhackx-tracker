<?php
if (!listsEnabled($cfg)) jsonResponse(['error' => 'lists_disabled'], 404);

$me = currentUser($db);

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $input = readJsonBody();
    requireCsrf($input['csrf_token'] ?? null);
    if (!$me) jsonResponse(['error' => 'login_required'], 401);
    $op = $input['op'] ?? null;
    if (!in_array($op, ['add', 'check', 'remove'], true)) jsonResponse(['error' => 'unknown_op', 'message' => __('api.common.unknown_op')], 400);
    if ($op !== 'remove' && !userCan($db, $cfg, 'lists.use')) jsonResponse(['error' => 'no_permission', 'message' => __('api.lists.may_not_use')], 403);
    $pieces = $op === 'add' && is_string($input['text'] ?? null) ? array_slice(splitHashInput($input['text']), 0, LIST_PASTE_MAX) : null;
    $uid  = (int)$me['id'];
    if ($op === 'check') userRateSpend('listcheck', $uid, USER_ASKS_PER_HOUR);
    else userRateSpend('listedit', $uid, USER_CHANGES_PER_HOUR, max(1, (int)ceil(count($pieces ?? []) / 10)));
    $lid  = (int)($input['list'] ?? 0);
    $own  = $db->prepare("SELECT id FROM user_lists WHERE id = ? AND user_id = ? LIMIT 1");
    $own->execute([$lid, $uid]);
    if (!$own->fetchColumn()) jsonResponse(['error' => 'not_found', 'message' => __('api.lists.not_found')], 404);

    $itemId = (int)($input['id'] ?? 0);
    if ($op === 'remove' && $itemId > 0) {
        $db->prepare("DELETE FROM user_list_items WHERE id = ? AND list_id = ?")->execute([$itemId, $lid]);
        $db->prepare("UPDATE user_lists SET updated_at = NOW() WHERE id = ?")->execute([$lid]);
        jsonResponse(['success' => true, 'removed' => $itemId, 'items' => listItemCount($db, $lid)]);
    }

    if ($op !== 'remove' && !userCan($db, $cfg, 'index.browse')) jsonResponse(['error' => 'no_permission'], 403);
    $canWl = userCan($db, $cfg, 'whitelist.view') && ($cfg['index_search_include_whitelist'] ?? '1') === '1';

    if ($pieces !== null) jsonResponse(['success' => true] + listAdd($db, $cfg, $uid, $lid, $pieces, $canWl));

    $token = trim((string)($input['magnet'] ?? $input['hash'] ?? ''));
    $p = parseMagnetOrHash($token);
    if ($p['hash'] === null) jsonResponse(['error' => 'invalid_hash', 'message' => __('api.lists.invalid_hash'), 'detail' => $p['error'] ?? null], 400);
    $hash = strtolower($p['hash']);

    if ($op === 'check') {
        $k = listHashKnown($db, $hash, $canWl);
        jsonResponse(['success' => true, 'hash' => $hash, 'known' => $k['known'], 'name' => $k['name'],
                      'blocked' => isHashBlocked($db, $cfg, $hash)]);
    }
    if ($op === 'remove') {
        $db->prepare("DELETE FROM user_list_items WHERE list_id = ? AND info_hash = ?")->execute([$lid, $hash]);
        $db->prepare("UPDATE user_lists SET updated_at = NOW() WHERE id = ?")->execute([$lid]);
        jsonResponse(['success' => true, 'removed' => $hash, 'items' => listItemCount($db, $lid)]);
    }

    $r = listAdd($db, $cfg, $uid, $lid, [$token], $canWl);
    $one = $r['lines'][0];
    if ($one['state'] === 'blocked') jsonResponse(['error' => 'hash_blocked', 'message' => __('api.lists.hash_blocked')], 409);
    if ($one['state'] === 'unknown') jsonResponse(['error' => 'hash_unknown', 'message' => __('api.lists.hash_unknown')], 404);
    if ($one['state'] === 'full') jsonResponse(['error' => 'list_full', 'limit' => listsMaxItems($cfg), 'message' => __('api.lists.list_full', ['n' => listsMaxItems($cfg)])], 409);
    jsonResponse(['success' => true, 'hash' => $hash, 'name' => $one['name'], 'items' => $r['items'], 'already' => $one['state'] === 'already']);
}

$lid = (int)($_GET['list'] ?? 0);
if ($lid < 1) jsonResponse(['error' => 'not_found'], 404);

$st = $db->prepare("SELECT l.*, u.username, u.status, u.banned_until, u.lists_public,
                           TIMESTAMPDIFF(SECOND, u.created_at, COALESCE(l.desc_updated_at, l.created_at)) AS author_age_s FROM user_lists l
                    JOIN users u ON u.id = l.user_id WHERE l.id = ? LIMIT 1");
$st->execute([$lid]);
$list = $st->fetch(PDO::FETCH_ASSOC);
if (!$list || !userIsActive($list)) jsonResponse(['error' => 'not_found'], 404);

$mine = $me !== null && (int)$list['user_id'] === (int)$me['id'];
$isOwn = $mine && strInput($_GET, 'public') !== '1';
if ($isOwn) {
    if (!userCan($db, $cfg, 'lists.use')) jsonResponse(['error' => 'not_found'], 404);
} else {
    $ownerRow = ['id' => (int)$list['user_id']] + $list;
    if (!$me || !$mine && !profileReadable($db, $cfg, $ownerRow, $me)) jsonResponse(['error' => 'not_found'], 404);
    $vis = listVisibilityOf($list['visibility'] ?? null);
    if (!in_array($vis, listsVisibilitiesFor($db, $cfg, $ownerRow, (int)$me['id']), true)) jsonResponse(['error' => 'not_found'], 404);
}

$canWlView = userCan($db, $cfg, 'whitelist.view') && ($cfg['index_search_include_whitelist'] ?? '1') === '1';
$canMagnet = userCan($db, $cfg, 'index.magnet');

if (session_status() === PHP_SESSION_ACTIVE) session_write_close();
header('Cache-Control: private, no-store');

$page    = max(1, (int)($_GET['page'] ?? 1));
$perPage = max(1, min(100, (int)($_GET['per_page'] ?? 25)));
$search  = trim(strInput($_GET, 'search'));
$sort    = strInput($_GET, 'sort', 'added:desc');
$wantFiles = strInput($_GET, 'files', '1') !== '0' && userCan($db, $cfg, 'index.files');

$all = $db->prepare("SELECT id, info_hash, name, added_at FROM user_list_items
                      WHERE list_id = ? ORDER BY added_at DESC, id DESC LIMIT ?");
$all->bindValue(1, $lid, PDO::PARAM_INT);
$all->bindValue(2, listsMaxItems($cfg), PDO::PARAM_INT);
$all->execute();
$rows = $all->fetchAll(PDO::FETCH_ASSOC);
$items = listItemsWithMeta($db, $rows, $canWlView, $isOwn);

if (strInput($_GET, 'all') === '1') {
    if (!$canMagnet) jsonResponse(['error' => 'no_permission'], 403);
    $give = array_values(array_filter($items, static fn(array $r): bool => !$r['banned'] && !$r['hidden']));
    jsonResponse(['success' => true, 'items' => array_map(static fn(array $r): array => ['info_hash' => $r['info_hash'], 'name' => $r['name']], $give), 'left_out' => count($items) - count($give)]);
}

$items = torrentRowsSort(torrentRowsFind($db, $cfg, $items, $search, $wantFiles, $canWlView, static fn(array $r): bool => $canMagnet && !$r['banned'] && !$r['hidden']), $sort);

$total = count($items);
$pages = max(1, (int)ceil($total / $perPage));
$page  = min($page, $pages);

$slice = array_slice($items, ($page - 1) * $perPage, $perPage);
$slice = factsListAttach($db, $cfg, $slice);
foreach ($slice as &$row) {
    if (!$canMagnet || $row['banned'] || $row['hidden']) $row['info_hash'] = null;
}
unset($row);
$slice = favMarkRows($db, $cfg, $slice);

jsonResponse([
    'success'  => true,
    'list'     => ['id' => (int)$list['id'], 'name' => (string)$list['name'], 'slug' => (string)$list['slug'],
                   'description_html' => listDescRender($db, $cfg, $list['description'] ?? '', $list['description_format'] ?? null,
                                                        antispamWrittenNew($db, $cfg, (int)$list['user_id'], $list['author_age_s'] ?? null)),
                   'owner' => (string)$list['username'], 'own' => $isOwn]
                  + ($isOwn ? ['visibility' => listVisibilityOf($list['visibility'] ?? null)] : []),
    'rows'     => $slice,
    'total'    => $total,
    'page'     => $page,
    'pages'    => $pages,
    'per_page' => $perPage,
]);
