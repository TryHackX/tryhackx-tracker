<?php
if (!usersEnabled($cfg)) jsonResponse(['error' => 'accounts_disabled'], 400);
if (!indexEnabled($cfg) || ($cfg['index_search_enabled'] ?? '1') !== '1') jsonResponse(['error' => 'search_disabled'], 400);
if (!userCan($db, $cfg, 'index.view') || !userCan($db, $cfg, 'index.browse')) {
    jsonResponse(['error' => currentUser($db) ? 'no_permission' : 'login_required'], 403);
}

$search = trim(strInput($_GET, 'search'));
$named = parseMagnetOrHash($search)['hash'];
$search = $named ?? mb_substr($search, 0, 200);
if (indexSearchTooShort($search)) {
    jsonResponse(['success' => false, 'error' => __('api.search.too_short'), 'code' => 'search_too_short'], 400);
}
if ($search !== '' && !userCan($db, $cfg, 'index.search')) {
    jsonResponse(['success' => false, 'error' => __('api.search.no_text'), 'code' => 'search_not_allowed'], 403);
}

$canFiles = userCan($db, $cfg, 'index.files');
$inFiles = $canFiles && $search !== '' && ($_GET['search_files'] ?? '') === '1';
$perHour = (int)($cfg['rate_limit_index_search'] ?? 120);
$refine = !$inFiles && ($_GET['refine'] ?? '') === '1';
[$pool, $most] = [$refine ? 'idxfilter' : 'idxsearch', $refine ? $perHour * 5 : $perHour];
if (!rateLimitAllow($pool, ipBucket(getClientIp($cfg)), $most, 3600)) rateLimitRefuse($pool, ipBucket(getClientIp($cfg)), $most);

$canMagnet = userCan($db, $cfg, 'index.magnet');
$canWl = userCan($db, $cfg, 'whitelist.view') && ($cfg['index_search_include_whitelist'] ?? '1') === '1';
$canContent = userCan($db, $cfg, 'content.view') && ($cfg['wl_allow_description'] ?? '0') === '1';
$signedIn = richtextViewerSignedIn($db);
$flt = factsEngineFilters($db, $cfg, factsRequest($_GET), $canContent, $signedIn);

require_once __DIR__ . '/../includes/savedsearch.php';
$savedView = null;
if (ctype_digit($saved = strInput($_GET, 'saved'))) {
    $savedView = savedSearchOn($cfg) && ($me = currentUser($db)) ? savedSearchFound($db, (int)$me['id'], (int)$saved) : null;
    if ($savedView === null) jsonResponse(['success' => false, 'error' => __('api.search.saved_gone'), 'code' => 'saved_gone'], 404);
}

if (session_status() === PHP_SESSION_ACTIVE) session_write_close();

$budget = indexSearchBudget($cfg);
if (function_exists('set_time_limit')) @set_time_limit($budget + 10);

$sort = strInput($_GET, 'sort', 'relevance:desc');
$factSort = null;
if (preg_match('/^(year|imdb|filmweb|rating|votes|steam|desc):(asc|desc)$/', $sort, $sm)
    && (!in_array($sm[1], ['rating', 'votes', 'steam'], true) || repEnabled($cfg))
    && (!in_array($sm[1], ['imdb', 'filmweb', 'desc'], true) || $canContent)) {
    $factSort = [$sm[1], $sm[2] === 'asc'];
} elseif (!preg_match('/^(relevance|seeders|leechers|size|last|name|files)(:(asc|desc))?(,(relevance|seeders|leechers|size|last|name|files)(:(asc|desc))?)*$/', $sort)) {
    $sort = 'relevance:desc';
}

$perPage = (int)($_GET['per_page'] ?? 25);
if (!in_array($perPage, [15, 25, 50, 100, 200], true)) $perPage = 25;

try {
    $searchArgs = [
        'page'              => $_GET['page'] ?? 1,
        'per_page'          => $perPage,
        'sort'              => $sort,
        'search'            => $search,
        'search_files'      => $inFiles,
        'until'             => microtime(true) + $budget,
        'include_whitelist' => $canWl,
        'wl_only'           => $canWl && ($_GET['wl'] ?? '') === '1',
        'content'           => strInput($_GET, 'content', 'any'),
        'desc_only'         => $canContent && ($_GET['desc'] ?? '') === '1',
        'search_desc'       => $canContent && ($_GET['in_desc'] ?? '') === '1',
        'desc_guest'        => !richtextViewerSignedIn($db),
        'desc_flags'        => $canContent,
        'hash_search'       => $canMagnet || $named !== null,
    ] + $flt;
    if ($savedView !== null) $searchArgs = ['within' => $savedView['hashes'], 'page' => 1, 'per_page' => SAVED_SEARCH_HITS] + $searchArgs;
    $res = $factSort !== null ? factsSortedSearch($db, $cfg, $searchArgs, $factSort[0], $factSort[1], $canContent, $signedIn)
                              : indexSearchCatalogue($db, $cfg, $searchArgs);
} catch (IndexSearchTimeout $e) {
    error_log('[index search] stopped for time: ' . mb_substr($search, 0, 80) . ' sort=' . $sort . ' — ' . $e->getMessage());
    header('Retry-After: 30');
    jsonResponse(['success' => false, 'error' => __('api.search.timeout'), 'code' => 'search_timeout'], 503);
} catch (IndexSearchTooBroad $e) {
    jsonResponse(['success' => false, 'error' => __('api.search.too_broad'), 'code' => 'search_too_broad'], 422);
}

if ($savedView !== null) {
    $order = array_flip($savedView['hashes']);
    usort($res['rows'], static fn(array $a, array $b): int => $order[$a['info_hash']] <=> $order[$b['info_hash']]);
}

$repInResults = repEnabled($cfg) && repShowInResults($cfg);
$repChip = !$repInResults && repChipOn($cfg);

$favMark = [];
if (favEnabled($cfg) && $canMagnet && userCan($db, $cfg, 'favourites.use')) {
    $meFav = currentUser($db);
    if ($meFav) $favMark = favMarkFor($db, (int)$meFav['id'], array_column($res['rows'], 'info_hash'));
}

$factsMap = $canContent ? factsChipsFor($db, array_column($res['rows'], 'info_hash'), $signedIn) : [];
$thumbMap = ($canContent && thumbsOn($cfg, 'search')) ? thumbsFor($db, $cfg, array_column($res['rows'], 'info_hash'), $signedIn) : [];
$tagViewer = usersEnabled($cfg) ? currentUser($db) : null;
$tagMap = factsChipsOn($cfg, 'search') ? tagsForHashes($db, array_column($res['rows'], 'info_hash'), $tagViewer ? (int)$tagViewer['id'] : null,
                                                     $tagViewer !== null && userCan($db, $cfg, 'tags.moderate')) : [];
$rows = [];
foreach ($res['rows'] as $r) {
    $row = [
        'name'     => $r['name'],
        'size'     => $r['total_size'],
        'files_count' => $r['files_count'],
        'seeders'  => $r['seeders'],
        'leechers' => $r['leechers'],
        'last_seen' => $r['last_seen'],
        'last_seen_time' => userDisplayAt($r['last_seen'] ?? null, $tagViewer, $cfg),
        'src'      => $r['src'],
    ];
    if ($canMagnet) {
        $row['info_hash'] = $r['info_hash'];
        if ($favMark !== [] || (favEnabled($cfg) && $canMagnet)) $row['fav'] = isset($favMark[$r['info_hash']]);
    }
    if ($repInResults || $repChip) {
        $row['rep'] = repChipFrom($cfg, (int)($r['votes_count'] ?? 0), (int)($r['score_x100'] ?? 0));
    }
    $row['content_status'] = (string)($r['content_status'] ?? 'none');
    if ($canContent) $row['desc'] = (int)($r['desc'] ?? 0);
    $chips = tagsMergeChips(factsRowChips($factsMap[strtolower((string)$r['info_hash'])] ?? null, (string)($r['name'] ?? ''), $cfg, 'search'),
                            $tagMap[strtolower((string)$r['info_hash'])] ?? null, $cfg);
    if ($chips !== null) $row['facts'] = $chips;
    if (isset($thumbMap[strtolower((string)$r['info_hash'])])) $row['thumb'] = $thumbMap[strtolower((string)$r['info_hash'])];
    $rows[] = $row;
}

jsonResponse([
    'success' => true, 'rows' => $rows, 'total' => $res['total'], 'page' => $res['page'], 'pages' => $res['pages'],
    'total_capped' => !empty($res['total_capped']),
    'sort_limited' => !empty($res['sort_limited']),
    'named' => $named === null ? null : ['hash' => $named, 'known' => array_filter(indexInfoRows($db, $cfg, $named, $canWl)) !== [], 'open' => ($cfg['search_paste_opens'] ?? '1') === '1'],
    'saved' => $savedView === null ? null : ['label' => savedSearchLabel($db, savedSearchParams($savedView['query']), langCurrent()), 'query' => $savedView['query']],
    'keep' => $savedView === null ? savedSearchState($db, $cfg, $tagViewer, $_GET) : null,
    'files' => $res['files'],
    'building' => indexCatalogBuilding($db),
    'can' => ['files' => $canFiles, 'magnet' => $canMagnet, 'whitelist' => $canWl, 'content' => $canContent],
    'rep_in_results' => $repInResults,
    'rep_chip' => $repChip,
]);
