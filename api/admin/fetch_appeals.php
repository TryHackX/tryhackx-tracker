<?php
$appealSource = ($_GET['source'] ?? 'appeals') === 'archives' ? 'appeal_archives' : 'appeals';

$withRenderedAnswer = static function (array $a) use ($cfg): array {
    $fmt = (string)($a['admin_response_format'] ?? 'plain');
    $a['admin_response_format'] = $fmt;
    $a['admin_response_html'] = ($fmt !== 'plain' && (string)($a['admin_response'] ?? '') !== '')
        ? reportTextHtml((string)$a['admin_response'], $fmt, $cfg) : '';
    return $a;
};

if (isset($_GET['id'])) {
    $id = (int)$_GET['id'];
    $stmt = $db->prepare("SELECT * FROM `$appealSource` WHERE id = ?");
    $stmt->execute([$id]);
    $appeal = $stmt->fetch();
    if ($appeal) {
        $appeal['hash_blocked'] = isHashBlocked($db, $cfg, (string)$appeal['infoHash']);
        $st = $db->prepare("SELECT id, name, appeal_type FROM appeals WHERE infoHash = ? AND status = 'pending' AND id != ? ORDER BY id LIMIT 20");
        $st->execute([$appeal['infoHash'], $id]);
        $appeal['others'] = $st->fetchAll(PDO::FETCH_ASSOC);
    }
    jsonResponse(['appeal' => $appeal ? $withRenderedAnswer($appeal) : null]);
}

$page = max(1, (int)($_GET['page'] ?? 1));
$perPage = max(1, min(200, (int)($cfg['items_per_page'] ?? 25)));

$allowedSorts = [
    'date'   => 'timestamp',
    'id'     => 'id',
    'name'   => 'name',
    'email'  => 'email',
    'hash'   => 'infoHash',
    'status' => 'status',
    'report' => 'report_id',
    'type'   => 'appeal_type',
    'ip'     => 'ip',
];

$sortParam = strInput($_GET, 'sort', 'date:desc');
$orderParts = [];
foreach (explode(',', $sortParam) as $part) {
    $pieces = explode(':', trim($part));
    $col = $allowedSorts[$pieces[0] ?? ''] ?? null;
    if (!$col) continue;
    $dir = (strtolower($pieces[1] ?? 'asc') === 'desc') ? 'DESC' : 'ASC';
    $orderParts[] = "$col $dir";
}
if (empty($orderParts)) {
    $orderParts[] = 'timestamp DESC';
}
$orderParts[] = 'id DESC';

$where = [];
$params = [];

$search = trim(strInput($_GET, 'search'));
if ($search !== '') {
    $where[] = "(name LIKE ? OR email LIKE ? OR infoHash LIKE ? OR message LIKE ?)";
    $searchParam = '%' . likeEscape($search) . '%';
    $params = array_merge($params, [$searchParam, $searchParam, $searchParam, $searchParam]);
}

$status = $_GET['status'] ?? 'all';
if ($status !== 'all' && in_array($status, ['pending', 'accepted', 'rejected'], true)) {
    $where[] = "status = ?";
    $params[] = $status;
}

$whereClause = $where ? 'WHERE ' . implode(' AND ', $where) : '';

$countStmt = $db->prepare("SELECT COUNT(*) FROM `$appealSource` $whereClause");
$countStmt->execute($params);
$total = (int)$countStmt->fetchColumn();
[$page, $pages, $offset] = listPage($total, $page, $perPage);

$pendingCount = (int)$db->query("SELECT COUNT(*) FROM appeals WHERE status = 'pending'")->fetchColumn();

$orderClause = implode(', ', $orderParts);
$sql = "SELECT * FROM `$appealSource` $whereClause ORDER BY $orderClause LIMIT ? OFFSET ?";
$stmt = $db->prepare($sql);
$paramIdx = 1;
foreach ($params as $p) {
    $stmt->bindValue($paramIdx++, $p, PDO::PARAM_STR);
}
$stmt->bindValue($paramIdx++, $perPage, PDO::PARAM_INT);
$stmt->bindValue($paramIdx, $offset, PDO::PARAM_INT);
$stmt->execute();
$appeals = array_map($withRenderedAnswer, $stmt->fetchAll());

jsonResponse([
    'appeals' => $appeals,
    'total' => $total,
    'page' => $page,
    'pages' => $pages,
    'pending_count' => $pendingCount,
]);
