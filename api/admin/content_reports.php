<?php
$kinds = contentReportPanelKinds($db, $cfg);
$on = array_keys(array_filter($kinds, fn($k) => $k['on']));
if (!empty($_GET['counts'])) {
    $counts = contentReportOpenCounts($db, $on, $cfg);
    $out = [];
    foreach ($on as $k) $out[$k] = ['open' => (int)($counts[$k] ?? 0) + ($k === 'comment' ? commentPendingCount($db) : 0), 'handle' => (bool)$kinds[$k]['handle']];
    jsonResponse(['kinds' => $out]);
}
$kind = strInput($_GET, 'kind');
if (!isset(CONTENT_REPORT_KINDS[$kind])) jsonResponse(['error' => 'bad_kind'], 400);
if (!isset($kinds[$kind])) jsonResponse(['error' => 'no_permission'], 403);
if (!$kinds[$kind]['on']) jsonResponse(['error' => 'disabled'], 404);
$f = contentReportFilters($_GET);
$perPage = max(1, min(100, (int)($cfg['items_per_page'] ?? 25)));
$list = contentReportList($db, $cfg, $kind, $f, max(1, (int)($_GET['page'] ?? 1)), $perPage);
jsonResponse($list + [
    'open'       => (int)(contentReportOpenCounts($db, [$kind], $cfg)[$kind] ?? 0),
    'may_handle' => (bool)$kinds[$kind]['handle'],
    'filters'    => $f,
] + ($kind === 'comment' && $list['page'] === 1 ? commentHeldList($db, $cfg) : []));
