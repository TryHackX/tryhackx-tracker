<?php
$source = ($_GET['source'] ?? 'reports') === 'archives' ? 'archives' : 'reports';

if (isset($_GET['id'])) {
    $id = (int)$_GET['id'];
    $stmt = $db->prepare("SELECT r.*, c.label AS api_client_label FROM `$source` r
                          LEFT JOIN api_clients c ON c.id = r.api_client_id WHERE r.id = ?");
    $stmt->execute([$id]);
    $report = $stmt->fetch();
    if ($report) {
        $banOf = $db->prepare("SELECT reason, source, source_id FROM banned_hashes WHERE info_hash = ?");
        $blockOf = static function (array $r) use ($db, $cfg, $banOf): array {
            $is = isHashBlocked($db, $cfg, (string)$r['infoHash']);
            $banOf->execute([strtolower((string)$r['infoHash'])]);
            $ban = $banOf->fetch(PDO::FETCH_ASSOC) ?: ['reason' => null, 'source' => null, 'source_id' => null];
            return ['ban' => $is ? ['reason' => banReasonText($ban['reason']), 'own' => $ban['source'] === 'report' && (int)$ban['source_id'] === (int)$r['id']] : null] + ((int)$r['blocked'] === 1 && !$is ? ['block_missing' => true] : []);
        };
        $report += $blockOf($report);
        $case = $report['group_id'] !== null ? reportCaseRows($db, $report) : [];
        if (count($case) > 1) {
            $known = listHashesKnown($db, array_map(static fn(array $r): string => strtolower((string)$r['infoHash']), $case));
            $report['torrents'] = array_map(static fn(array $r): array => [
                'id' => (int)$r['id'], 'infoHash' => $r['infoHash'], 'name' => $known[strtolower((string)$r['infoHash'])]['name'] ?? ($r['magnet_link'] ? parseMagnetOrHash($r['magnet_link'])['name'] : null),
                'state' => reportState($r), 'blocked' => (int)$r['blocked'], 'checked' => (int)$r['checked'], 'here' => $r['archived'] === ($source === 'archives'),
            ] + $blockOf($r), $case);
        }
        $st = $db->prepare("SELECT (SELECT COUNT(*) FROM reports WHERE infoHash = ?) AS open, (SELECT COUNT(*) FROM archives WHERE infoHash = ?) AS archived");
        $st->execute([$report['infoHash'], $report['infoHash']]);
        $report['same_hash'] = array_map('intval', $st->fetch(PDO::FETCH_ASSOC));
        $ids = array_map('intval', array_column($case, 'id')) ?: [$id];
        $report['pending_appeals'] = (int)$db->query("SELECT COUNT(*) FROM appeals WHERE report_id IN (" . implode(',', $ids) . ") AND status = 'pending'")->fetchColumn();
        $names = reportNamesShown($cfg);
        $report['names_shown'] = $names === 'decided' && !transparencyEnabled($cfg) ? 'blocked' : $names;
    }
    jsonResponse(['report' => $report ?: null]);
}

$page = max(1, (int)($_GET['page'] ?? 1));
$perPage = max(1, min(200, (int)($cfg['items_per_page'] ?? 25)));

$allowedSorts = [
    'date'           => 'r.timestamp',
    'checked'        => 'r.checked',
    'blocked'        => '(CASE WHEN r.blocked = 1 THEN 3 WHEN r.checked = 1 THEN 2 WHEN r.opened_at IS NOT NULL THEN 1 ELSE 0 END)',
    'id'             => 'r.id',
    'name'           => 'r.name',
    'company'        => 'r.company',
    'email'          => 'r.email',
    'representative' => 'r.representative',
    'object'         => 'r.objectTitle',
    'hash'           => 'r.infoHash',
    'ip'             => 'r.ip',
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
    $orderParts[] = 'r.timestamp DESC';
}
$orderParts[] = 'r.id DESC';

$where = [];
$params = [];

$search = trim(strInput($_GET, 'search'));
if ($search !== '') {
    $where[] = "(name LIKE ? OR company LIKE ? OR email LIKE ? OR infoHash LIKE ? OR objectTitle LIKE ? OR representative LIKE ? OR link LIKE ? OR magnet_link LIKE ? OR ip LIKE ?)";
    $searchParam = '%' . likeEscape($search) . '%';
    $params = array_merge($params, [$searchParam, $searchParam, $searchParam, $searchParam, $searchParam, $searchParam, $searchParam, $searchParam, $searchParam]);
}

$status = $_GET['status'] ?? 'all';
switch ($status) {
    case 'pending':
        $where[] = "checked = 0 AND blocked = 0";
        break;
    case 'reviewed':
        $where[] = "checked = 1 AND blocked = 0";
        break;
    case 'blocked':
        $where[] = "blocked = 1";
        break;
}

$whereClause = $where ? 'WHERE ' . implode(' AND ', $where) : '';

$countSql = "SELECT COUNT(DISTINCT COALESCE(group_id, id)) FROM `$source` $whereClause";
$countStmt = $db->prepare($countSql);
$countStmt->execute($params);
$total = (int)$countStmt->fetchColumn();
[$page, $pages, $offset] = listPage($total, $page, $perPage);

$orderClause = implode(', ', $orderParts);
$sql = "SELECT r.*, c.label AS api_client_label, IF(r.group_id IS NULL, 1, (SELECT COUNT(*) FROM `$source` x WHERE x.group_id = r.group_id)) AS torrents_n
        FROM (SELECT COALESCE(MIN(IF(checked = 0 AND blocked = 0, id, NULL)), MIN(id)) AS id FROM `$source` $whereClause GROUP BY COALESCE(group_id, id)) g
        JOIN `$source` r ON r.id = g.id
        LEFT JOIN api_clients c ON c.id = r.api_client_id
        ORDER BY $orderClause LIMIT ? OFFSET ?";
$stmt = $db->prepare($sql);
$paramIdx = 1;
foreach ($params as $p) {
    $stmt->bindValue($paramIdx++, $p, PDO::PARAM_STR);
}
$stmt->bindValue($paramIdx++, $perPage, PDO::PARAM_INT);
$stmt->bindValue($paramIdx, $offset, PDO::PARAM_INT);
$stmt->execute();
$reports = $stmt->fetchAll();

if ($source === 'reports' && $reports) {
    $hashes = array_values(array_unique(array_column($reports, 'infoHash')));
    $st = $db->prepare("SELECT infoHash, COUNT(*) FROM reports WHERE infoHash IN (" . implode(',', array_fill(0, count($hashes), '?')) . ") GROUP BY infoHash");
    $st->execute($hashes);
    $same = $st->fetchAll(PDO::FETCH_KEY_PAIR);
    foreach ($reports as &$r) $r['same_open'] = (int)($same[$r['infoHash']] ?? 1);
    unset($r);
}

$pendingReports = (int)$db->query("SELECT COUNT(DISTINCT COALESCE(group_id, id)) FROM reports WHERE checked = 0 AND blocked = 0")->fetchColumn();

jsonResponse([
    'reports' => $reports,
    'total' => $total,
    'page' => $page,
    'pages' => $pages,
    'source' => $source,
    'pending_reports' => $pendingReports,
]);
