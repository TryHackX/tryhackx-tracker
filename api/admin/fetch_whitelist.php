<?php
$fullIp = panelCan($db, $cfg, 'panel.users.edit');

$page = max(1, (int)($_GET['page'] ?? 1));
$perPage = (int)($_GET['per_page'] ?? 0);
if (!in_array($perPage, [15, 25, 50, 100, 200], true)) $perPage = max(1, (int)($cfg['items_per_page'] ?? 25));

$allowedSorts = [
    'id'       => 'id',
    'hash'     => 'info_hash',
    'name'     => 'name',
    'size'     => 'total_size',
    'source'   => 'source',
    'ip'       => 'ip',
    'meta'     => 'meta_status',
    'seeders'  => 'scrape_seeders',
    'leechers' => 'scrape_leechers',
    'files'    => 'files_count',
    'date'     => 'created_at',
    'banned'   => 'banned',
];

$groupByIp = ($_GET['group'] ?? '') === 'ip';
$orderParts = [];
if ($groupByIp) {
    $orderParts = ['ip ASC', 'created_at DESC'];
} else {
    $sortParam = strInput($_GET, 'sort', 'date:desc');
    foreach (explode(',', $sortParam) as $part) {
        $pieces = explode(':', trim($part));
        $col = $allowedSorts[$pieces[0] ?? ''] ?? null;
        if (!$col) continue;
        $dir = (strtolower($pieces[1] ?? 'asc') === 'desc') ? 'DESC' : 'ASC';
        $orderParts[] = "$col $dir";
    }
}
if (empty($orderParts)) {
    $orderParts[] = 'created_at DESC';
}
$orderParts[] = 'id DESC';

function whitelistFulltextTerm(string $term): string {
    $clean = preg_replace('/[+\-><()~"@*]/u', ' ', $term) ?? '';
    $words = preg_split('/\s+/u', trim($clean), -1, PREG_SPLIT_NO_EMPTY) ?: [];
    $out = [];
    foreach ($words as $w) {
        if (mb_strlen($w) < 2) continue;
        $out[] = $w . '*';
    }
    return implode(' ', $out);
}

$where = [];
$params = [];

$search = trim(strInput($_GET, 'search'));
$searchFiles = ($_GET['search_files'] ?? '') === '1';
$fulltextClause = null;
$likeClause = null;
if ($search !== '') {
    if (preg_match('/^[a-f0-9]{6,40}$/i', $search)) {
        $where[] = "info_hash LIKE ?";
        $params[] = strtolower($search) . '%';
    } elseif ($fullIp && preg_match('/^[0-9a-f:.\/]+$/i', $search) && (str_contains($search, '.') || str_contains($search, ':'))) {
        $where[] = "ip LIKE ?";
        $params[] = $search . '%';
    } else {
        $any = ['%' . likeEscape($search) . '%'];
        $like = ['sql' => "name LIKE ?", 'params' => $any];
        if ($searchFiles) $like = ['split' => ["name LIKE ?", $any, "id IN (SELECT whitelist_id FROM whitelist_files WHERE path LIKE ?)", $any]];
        $likeClause = $like;
        $ft = mb_strlen($search) >= 3 ? whitelistFulltextTerm($search) : '';
        if ($ft !== '') {
            $fulltextClause = ['sql' => "MATCH(name) AGAINST(? IN BOOLEAN MODE)", 'params' => [$ft]];
            if ($searchFiles) {
                $fulltextClause = ['split' => ["MATCH(name) AGAINST(? IN BOOLEAN MODE)", [$ft],
                                               "id IN (SELECT whitelist_id FROM whitelist_files WHERE MATCH(path) AGAINST(? IN BOOLEAN MODE))", [$ft]]];
            }
        }
    }
}

$sourceFilter = $_GET['source'] ?? '';
if (in_array($sourceFilter, ['web', 'api', 'admin', 'forum'], true)) {
    $where[] = "source = ?";
    $params[] = $sourceFilter;
}
$metaFilter = $_GET['meta'] ?? '';
if (in_array($metaFilter, ['none', 'pending', 'fetching', 'done', 'failed'], true)) {
    $where[] = "meta_status = ?";
    $params[] = $metaFilter;
}
$bannedFilter = $_GET['banned'] ?? 'active';
switch ($bannedFilter) {
    case 'banned':
        $where[] = "banned = 1";
        break;
    case 'all':
        break;
    case 'dead':
        $where[] = '(banned = 0 AND dead_since IS NOT NULL' . (wlMaintDeadDays($cfg) > 0 ? ' OR ' . wlMaintDeadSql($cfg) : '') . ')';
        break;
    default:
        $where[] = "banned = 0";
        break;
}
$reviewFilter = strInput($_GET, 'review');
if (in_array($reviewFilter, ['none', 'pending', 'approved', 'rejected'], true)) {
    $where[] = "review_status = ?";
    $params[] = $reviewFilter;
}
$contentFilter = strInput($_GET, 'content');
if (in_array($contentFilter, ['none', 'pending', 'approved', 'rejected'], true)) {
    $where[] = "content_status = ?";
    $params[] = $contentFilter;
}
$ipOf = (int)($_GET['ip_of'] ?? 0);
if ($ipOf > 0) {
    $where[] = "ip = (SELECT f.ip FROM whitelist f WHERE f.id = ?) AND ip <> ''";
    $params[] = $ipOf;
}

[$filterWhere, $filterParams] = factsListFilters($db, $cfg, factsRequest($_GET), 'COALESCE(scrape_seeders, 0)', 'whitelist');
foreach ($filterWhere as $fw) $where[] = $fw;
foreach ($filterParams as $fp) $params[] = $fp;

$columns = "id, info_hash, name, source, source_ref, api_client_id, ip, ip_bucket, banned, meta_status, meta_error,
            total_size, files_count, scrape_seeders, scrape_leechers, scrape_completed, scraped_at, created_at, updated_at,
            source_url, description, description_format, content_status, content_rejected_note,
            review_status, review_note, reviewed_at, submitter_id, submitter_public";
$orderClause = implode(', ', $orderParts);

$runQuery = function (?array $extra) use ($db, $where, $params, $columns, $orderClause, $perPage, &$page, &$pages): array {
    $w = $where;
    $p = $params;
    if ($extra && isset($extra['split'])) {
        [$nameSql, $nameParams, $filesSql, $filesParams] = $extra['split'];
        $wA = 'WHERE ' . implode(' AND ', array_merge($w, [$nameSql]));
        $wB = 'WHERE ' . implode(' AND ', array_merge($w, [$filesSql]));
        $countStmt = $db->prepare("SELECT COUNT(*) FROM ((SELECT id FROM whitelist $wA) UNION (SELECT id FROM whitelist $wB)) c");
        $countStmt->execute(array_merge($p, $nameParams, $p, $filesParams));
        $total = (int)$countStmt->fetchColumn();
        [$page, $pages, $offset] = listPage($total, $page, $perPage);
        $stmt = $db->prepare("SELECT * FROM ((SELECT $columns FROM whitelist $wA) UNION (SELECT $columns FROM whitelist $wB)) arm
                              ORDER BY $orderClause LIMIT ? OFFSET ?");
        $paramIdx = 1;
        foreach (array_merge($p, $nameParams, $p, $filesParams) as $v) $stmt->bindValue($paramIdx++, $v, PDO::PARAM_STR);
        $stmt->bindValue($paramIdx++, $perPage, PDO::PARAM_INT);
        $stmt->bindValue($paramIdx, $offset, PDO::PARAM_INT);
        $stmt->execute();
        return [$total, $stmt->fetchAll()];
    }
    if ($extra) {
        $w[] = $extra['sql'];
        $p = array_merge($p, $extra['params']);
    }
    $whereClause = $w ? 'WHERE ' . implode(' AND ', $w) : '';

    $countStmt = $db->prepare("SELECT COUNT(*) FROM whitelist $whereClause");
    $countStmt->execute($p);
    $total = (int)$countStmt->fetchColumn();
    [$page, $pages, $offset] = listPage($total, $page, $perPage);

    $stmt = $db->prepare("SELECT $columns FROM whitelist $whereClause ORDER BY $orderClause LIMIT ? OFFSET ?");
    $paramIdx = 1;
    foreach ($p as $v) {
        $stmt->bindValue($paramIdx++, $v, PDO::PARAM_STR);
    }
    $stmt->bindValue($paramIdx++, $perPage, PDO::PARAM_INT);
    $stmt->bindValue($paramIdx, $offset, PDO::PARAM_INT);
    $stmt->execute();
    return [$total, $stmt->fetchAll()];
};

$total = 0;
$rows = [];
if ($fulltextClause) {
    try {
        [$total, $rows] = $runQuery($fulltextClause);
    } catch (\Throwable $e) {
        [$total, $rows] = $runQuery($likeClause);
    }
} else {
    [$total, $rows] = $runQuery($likeClause);
}

$ipsOnPage = [];
$clientsOnPage = [];
foreach ($rows as &$row) {
    $row['id'] = (int)$row['id'];
    $row['banned'] = (int)$row['banned'];
    $row['api_client_id'] = $row['api_client_id'] !== null ? (int)$row['api_client_id'] : null;
    foreach (['total_size', 'files_count', 'scrape_seeders', 'scrape_leechers', 'scrape_completed'] as $k) {
        $row[$k] = $row[$k] !== null ? (int)$row[$k] : null;
    }
    $ref = null;
    if (!empty($row['source_ref'])) {
        $decoded = json_decode((string)$row['source_ref'], true);
        if (is_array($decoded)) $ref = $decoded;
    }
    $row['source_ref'] = $ref;
    $row['submitter_id'] = $row['submitter_id'] !== null ? (int)$row['submitter_id'] : null;
    $row['submitter_public'] = (int)$row['submitter_public'] === 1;
    $d = (string)($row['description'] ?? '');
    $row['desc'] = ($row['content_status'] === 'approved' && $d !== '')
        ? 1 | ((stripos($d, '[img') !== false || str_contains($d, '![') || stripos($d, 'upl-image') !== false) ? 2 : 0)
            | ((stripos($d, 'youtu') !== false || stripos($d, '.mp4') !== false || stripos($d, '.webm') !== false) ? 4 : 0)
        : 0;
    if ($row['ip'] !== '') $ipsOnPage[$row['ip']] = true;
    if ($row['api_client_id'] !== null) $clientsOnPage[$row['api_client_id']] = true;
}
unset($row);
$factsMap = factsChipsFor($db, array_column($rows, 'info_hash'), true);
$tagMap = factsChipsOn($cfg, 'panel') ? tagsForHashes($db, array_column($rows, 'info_hash'), null, true) : [];
$thumbMap = thumbsOn($cfg, 'panel') ? thumbsFor($db, $cfg, array_column($rows, 'info_hash'), true) : [];
foreach ($rows as &$row) {
    $chips = tagsMergeChips(factsRowChips($factsMap[strtolower((string)$row['info_hash'])] ?? null, (string)($row['name'] ?? ''), $cfg, 'panel'),
                            $tagMap[strtolower((string)$row['info_hash'])] ?? null, $cfg);
    if ($chips !== null) $row['facts'] = $chips;
    $row['magnet'] = buildMagnet((string)$row['info_hash'], $row['name'], $cfg);
    if (isset($thumbMap[strtolower((string)$row['info_hash'])])) $row['thumb'] = $thumbMap[strtolower((string)$row['info_hash'])];
}
unset($row);

if ($clientsOnPage) {
    $ph = implode(',', array_fill(0, count($clientsOnPage), '?'));
    $st = $db->prepare("SELECT id, label FROM api_clients WHERE id IN ($ph)");
    $st->execute(array_keys($clientsOnPage));
    $labels = [];
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) $labels[(int)$r['id']] = (string)$r['label'];
    foreach ($rows as &$row) {
        $row['api_client_label'] = $row['api_client_id'] !== null ? ($labels[$row['api_client_id']] ?? null) : null;
    }
    unset($row);
}

$ipCounts = [];
$ipGroups = array_flip(array_keys($ipsOnPage));
if ($ipsOnPage) {
    $ips = array_keys($ipsOnPage);
    $ph = implode(',', array_fill(0, count($ips), '?'));
    $st = $db->prepare("SELECT ip, COUNT(*) AS c FROM whitelist WHERE ip IN ($ph) GROUP BY ip");
    $st->execute($ips);
    foreach ($st->fetchAll() as $r) $ipCounts[$r['ip']] = (int)$r['c'];
}
foreach ($rows as &$row) {
    $row['ip_group'] = $ipGroups[$row['ip']] ?? null;
    $row['ip_count'] = $ipCounts[$row['ip']] ?? 0;
    $row = whitelistRowForStaff($row, $fullIp);
}
unset($row);

$counts = ['active' => 0, 'banned' => 0, 'pending_meta' => 0];
try {
    $counts['active'] = (int)$db->query("SELECT COUNT(*) FROM whitelist WHERE banned = 0")->fetchColumn();
    $counts['banned'] = (int)$db->query("SELECT COUNT(*) FROM whitelist WHERE banned = 1")->fetchColumn();
    $counts['pending_meta'] = (int)$db->query("SELECT COUNT(*) FROM whitelist WHERE meta_status IN ('pending','fetching')")->fetchColumn();
} catch (\Throwable $e) {
    error_log('[admin] fetch_whitelist: the counts failed: ' . $e->getMessage());
    $counts = ['active' => null, 'banned' => null, 'pending_meta' => null];
}

$reviewPending = 0;
try {
    $reviewPending = (int)$db->query("SELECT COUNT(*) FROM whitelist WHERE review_status = 'pending'")->fetchColumn();
} catch (\Throwable $e) { $reviewPending = 0; }

jsonResponse([
    'rows' => $rows,
    'total' => $total,
    'review_pending' => $reviewPending,
    'page' => $page,
    'pages' => $pages,
    'counts' => $counts,
    'mode' => trackerMode($cfg),
]);
