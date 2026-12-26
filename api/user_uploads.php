<?php
if (!usersEnabled($cfg) || !uploadsPossible($cfg)) jsonResponse(['error' => 'not_found'], 404);

$me = currentUser($db);

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $input = readJsonBody();
    requireCsrf($input['csrf_token'] ?? null);
    if (!$me) jsonResponse(['error' => 'login_required'], 401);
    if ((string)($input['op'] ?? '') !== 'visibility') jsonResponse(['error' => __('api.common.unknown_op')], 400);
    if (!uploadsPublicEnabled($cfg)) jsonResponse(['error' => 'uploads_public_disabled'], 403);
    if (!userIdHasGrantedPermission($db, $cfg, (int)$me['id'], 'uploads.public')) jsonResponse(['error' => 'no_permission'], 403);
    $hash = strtolower(trim((string)($input['hash'] ?? '')));
    if (!preg_match('/^[0-9a-f]{40}$/', $hash)) jsonResponse(['error' => __('api.common.invalid_hash')], 400);
    $st = $db->prepare("UPDATE whitelist SET submitter_public = ? WHERE info_hash = ? AND submitter_id = ?");
    $st->execute([!empty($input['value']) ? 1 : 0, $hash, (int)$me['id']]);
    if ($st->rowCount() === 0) {
        $own = $db->prepare("SELECT 1 FROM whitelist WHERE info_hash = ? AND submitter_id = ? LIMIT 1");
        $own->execute([$hash, (int)$me['id']]);
        if (!$own->fetchColumn()) jsonResponse(['error' => 'not_found'], 404);
    }
    jsonResponse(['success' => true, 'public' => !empty($input['value'])]);
}

[$owner, $isOwn] = profileRowsOf($db, $cfg, $me, 'uploads');

if (session_status() === PHP_SESSION_ACTIVE) session_write_close();
header('Cache-Control: private, no-store');

$page = max(1, (int)($_GET['page'] ?? 1));
$perPage = max(1, min(100, (int)($_GET['per_page'] ?? 25)));
$search = trim(strInput($_GET, 'search'));

$where = ['submitter_id = ?'];
$params = [(int)$owner['id']];
if (!$isOwn) $where[] = 'submitter_public = 1';
$liveSql = "banned = 0 AND (probe_status IS NULL OR probe_status NOT IN ('failed', 'probing'))";
if (!$isOwn) $where[] = $liveSql;
if (!$isOwn && !(userCan($db, $cfg, 'whitelist.view') && ($cfg['index_search_include_whitelist'] ?? '1') === '1')) $where[] = '1 = 0';
$canMagnet = userCan($db, $cfg, 'index.magnet');
if ($search !== '') {
    $or = [nameWordsSql('name', nameWords($search), $params)];
    if (($isOwn || $canMagnet) && preg_match('/^[0-9a-f]{1,40}$/i', $search)) {
        $or[] = $isOwn ? 'info_hash LIKE ?' : '(info_hash LIKE ? AND banned <> 1)';
        $params[] = strtolower($search) . '%';
    }
    $where[] = '(' . implode(' OR ', $or) . ')';
}
$statusSql = [
    'blocked' => 'banned = 1',
    'refused' => "banned = 0 AND probe_status = 'failed'",
    'waiting' => "banned = 0 AND probe_status = 'probing'",
    'live'    => $liveSql,
];
$status = strInput($_GET, 'status');
if (isset($statusSql[$status])) $where[] = $isOwn || $status === 'live' ? $statusSql[$status] : '0 = 1';

$sortCols = ['added' => 'created_at', 'name' => 'name', 'size' => 'total_size',
             'seeders' => 'scrape_seeders', 'content' => 'content_status', 'visibility' => 'submitter_public'];
if (!$isOwn) unset($sortCols['content'], $sortCols['visibility']);
[$col, $dir] = array_pad(explode(':', strInput($_GET, 'sort', 'added:desc'), 2), 2, 'desc');
$by = $sortCols[$col] ?? 'created_at';
$order = (in_array($by, ['name', 'total_size', 'scrape_seeders'], true) ? "$by IS NULL, " : '') . $by . (strtolower($dir) === 'asc' ? ' ASC' : ' DESC') . ', id DESC';

$w = 'WHERE ' . implode(' AND ', $where);
$cnt = $db->prepare("SELECT COUNT(*) FROM whitelist $w");
$cnt->execute($params);
$total = (int)$cnt->fetchColumn();
$pages = max(1, (int)ceil($total / $perPage));
$page = min($page, $pages);

$st = $db->prepare("SELECT info_hash, name, total_size, files_count, created_at, banned, probe_status,
                           content_status, submitter_public, scrape_seeders, scrape_leechers, scraped_at
                      FROM whitelist $w ORDER BY $order LIMIT ? OFFSET ?");
$i = 1;
foreach ($params as $v) $st->bindValue($i++, $v, PDO::PARAM_STR);
$st->bindValue($i++, $perPage, PDO::PARAM_INT);
$st->bindValue($i, ($page - 1) * $perPage, PDO::PARAM_INT);
$st->execute();

$rows = [];
$fetched = $st->fetchAll(PDO::FETCH_ASSOC);
foreach ($fetched as $r) {
    $rows[] = [
        'info_hash'  => $isOwn || ($canMagnet && (int)$r['banned'] !== 1) ? $r['info_hash'] : null,
        'banned'     => (int)$r['banned'] === 1,
        'name'       => $r['name'],
        'total_size' => $r['total_size'] !== null ? (int)$r['total_size'] : null,
        'files_count'=> $r['files_count'] !== null ? (int)$r['files_count'] : null,
        'created_at' => $r['created_at'],
        'seeders'    => $r['scrape_seeders'] !== null ? (int)$r['scrape_seeders'] : null,
        'leechers'   => $r['scrape_leechers'] !== null ? (int)$r['scrape_leechers'] : null,
        'status'         => whitelistDisplayStatus($r, $cfg),
        'content_status' => $isOwn || ($r['content_status'] ?? '') === 'approved' ? (string)($r['content_status'] ?? 'none') : 'none',
        'public'         => (int)$r['submitter_public'] === 1,
    ];
}
$chipRows = factsListAttach($db, $cfg, array_map(fn($r) => ['info_hash' => (int)$r['banned'] === 1 ? null : $r['info_hash'], 'name' => $r['name']], $fetched));
foreach ($rows as $i => &$row) {
    foreach (['facts', 'thumb', 'rep'] as $chipKey) {
        if (isset($chipRows[$i][$chipKey])) $row[$chipKey] = $chipRows[$i][$chipKey];
    }
}
unset($row);
$rows = favMarkRows($db, $cfg, $rows);

jsonResponse([
    'success'    => true,
    'own'        => $isOwn,
    'rows'       => $rows,
    'total'      => $total,
    'page'       => $page,
    'pages'      => $pages,
    'per_page'   => $perPage,
    'may_publish'=> $isOwn && uploadsPublicEnabled($cfg)
                    && userIdHasGrantedPermission($db, $cfg, (int)($me['id'] ?? 0), 'uploads.public'),
]);
