<?php
$page = max(1, (int)($_GET['page'] ?? 1));
$perPage = max(1, (int)($cfg['items_per_page'] ?? 25));

$allowedSorts = [
    'hash'   => 'b.info_hash',
    'reason' => 'b.reason',
    'source' => 'b.source',
    'date'   => 'b.created_at',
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
    $orderParts[] = 'b.created_at DESC';
}
$orderParts[] = 'b.info_hash ASC';

$where = [];
$params = [];

$search = trim(strInput($_GET, 'search'));
if ($search !== '') {
    if (isValidInfoHash($search)) {
        $where[] = "b.info_hash = ?";
        $params[] = strtolower($search);
    } else {
        $where[] = "(b.info_hash LIKE ? OR b.reason LIKE ? OR w.name LIKE ? OR b.name LIKE ?)";
        $like = likeEscape($search) . '%';
        array_push($params, $like, '%' . $like, '%' . $like, '%' . $like);
    }
}

$whereClause = $where ? 'WHERE ' . implode(' AND ', $where) : '';
$from = "banned_hashes b LEFT JOIN whitelist w ON w.info_hash = b.info_hash";

$countStmt = $db->prepare("SELECT COUNT(*) FROM $from $whereClause");
$countStmt->execute($params);
$total = (int)$countStmt->fetchColumn();
[$page, $pages, $offset] = listPage($total, $page, $perPage);

$orderClause = implode(', ', $orderParts);
$sql = "SELECT b.info_hash, b.reason, b.source, b.source_id, b.created_at, w.id AS whitelist_id, COALESCE(w.name, b.name) AS name
        FROM $from $whereClause ORDER BY $orderClause LIMIT ? OFFSET ?";
$stmt = $db->prepare($sql);
$paramIdx = 1;
foreach ($params as $p) {
    $stmt->bindValue($paramIdx++, $p, PDO::PARAM_STR);
}
$stmt->bindValue($paramIdx++, $perPage, PDO::PARAM_INT);
$stmt->bindValue($paramIdx, $offset, PDO::PARAM_INT);
$stmt->execute();
$rows = $stmt->fetchAll();

foreach ($rows as &$row) {
    $row['source_id'] = $row['source_id'] !== null ? (int)$row['source_id'] : null;
    $row['whitelist_id'] = $row['whitelist_id'] !== null ? (int)$row['whitelist_id'] : null;
    $row['reason'] = banReasonText($row['reason']);
}
unset($row);

jsonResponse([
    'rows' => $rows,
    'total' => $total,
    'page' => $page,
    'pages' => $pages,
]);
