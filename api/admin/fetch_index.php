<?php
$perPage = (int)($_GET['per_page'] ?? 0);
if (!in_array($perPage, [15, 25, 50, 100, 200], true)) $perPage = (int)($cfg['items_per_page'] ?? 25);
$flt = factsEngineFilters($db, $cfg, factsRequest($_GET), true, true);
try {
    $q = [
        'page'         => $_GET['page'] ?? 1,
        'per_page'     => $perPage,
        'sort'         => strInput($_GET, 'sort', 'last:desc'),
        'search'       => strInput($_GET, 'search'),
        'search_files' => ($_GET['search_files'] ?? '') === '1',
        'meta'         => strInput($_GET, 'meta'),
        'life'         => strInput($_GET, 'life'),
        'desc'         => strInput($_GET, 'desc'),
        'desc_flags'   => true,
    ];
    $res = $flt ? indexListByEngine($db, $cfg, $q, $flt) : indexListSelect($db, $cfg, $q);
} catch (\Throwable $e) {
    if ($e instanceof IndexFiltersUnsupported) {
        jsonResponse(['success' => false, 'error' => __($e->getMessage() === 'sort' ? 'api.index.filters_sort' : 'api.index.filters_state'), 'code' => 'filters_unsupported'], 422);
    }
    if ($e instanceof IndexSearchTooBroad) {
        jsonResponse(['success' => false, 'error' => __('api.index.too_broad', ['n' => langNumber(INDEX_LIST_CATALOG_CAP)]), 'code' => 'too_broad'], 422);
    }
    if (!indexSearchStopped($e) instanceof IndexSearchTimeout) throw $e;
    error_log('[admin] fetch_index: stopped for time: ' . mb_substr(strInput($_GET, 'search'), 0, 80) . ' sort=' . strInput($_GET, 'sort') . ' — ' . $e->getMessage());
    header('Retry-After: 30');
    jsonResponse(['success' => false, 'error' => __('api.search.timeout'), 'code' => 'search_timeout'], 503);
}

$counts = ['total' => 0, 'protected' => 0, 'pending_meta' => 0];
try {
    $c = indexSharedCounts($db, 'counts', 'indexCountsCompute')[0];
    $counts = ['total' => (int)$c['total'], 'protected' => (int)$c['protected'],
               'pending_meta' => (int)$c['meta_pending'] + (int)$c['meta_fetching']];
} catch (\Throwable $e) {
    error_log('[admin] fetch_index: the list counts failed: ' . $e->getMessage());
    $counts = ['total' => null, 'protected' => null, 'pending_meta' => null];
}

$factsMap = factsChipsFor($db, array_column($res['rows'], 'info_hash'), true);
$tagMap = factsChipsOn($cfg, 'panel') ? tagsForHashes($db, array_column($res['rows'], 'info_hash'), null, true) : [];
$thumbMap = thumbsOn($cfg, 'panel') ? thumbsFor($db, $cfg, array_column($res['rows'], 'info_hash'), true) : [];
foreach ($res['rows'] as &$row) {
    $chips = tagsMergeChips(factsRowChips($factsMap[strtolower((string)$row['info_hash'])] ?? null, (string)($row['name'] ?? ''), $cfg, 'panel'),
                            $tagMap[strtolower((string)$row['info_hash'])] ?? null, $cfg);
    if ($chips !== null) $row['facts'] = $chips;
    $row['magnet'] = buildMagnet((string)$row['info_hash'], $row['name'], $cfg);
    if (isset($thumbMap[strtolower((string)$row['info_hash'])])) $row['thumb'] = $thumbMap[strtolower((string)$row['info_hash'])];
}
unset($row);
jsonResponse(['rows' => $res['rows'], 'total' => $res['total'], 'total_capped' => !empty($res['total_capped']), 'total_at' => $res['total_at'] ?? null, 'files' => $res['files'], 'page' => $res['page'], 'pages' => $res['pages'],
              'building' => trim((string)$q['search']) !== '' && indexCatalogBuilding($db),
              'counts' => $counts, 'enabled' => indexEnabled($cfg)]);
