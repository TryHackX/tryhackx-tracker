<?php
$isPost = ($_SERVER['REQUEST_METHOD'] ?? '') === 'POST';

if ($isPost) {
    $in = readJsonBody();
    if (($in['op'] ?? '') !== 'clear') {
        jsonResponse(['error' => __('api.common.unknown_op')], 400);
    }
    try {
        $n = (int)$db->exec("DELETE FROM csp_reports");
    } catch (\Throwable $e) {
        jsonResponse(['error' => __('api.csp.unavailable')], 500);
    }
    auditNote(['target_type' => 'table', 'target_id' => 'csp_reports', 'say' => 'api.csp.cleared', 'with' => ['n' => $n], 'detail' => ['deleted' => $n]]);
    jsonResponse(['ok' => true, 'deleted' => $n]);
}

try {
    $st = $db->query("SELECT scope, directive, blocked, sample_doc, hits, first_seen, last_seen
                        FROM csp_reports ORDER BY last_seen DESC LIMIT 200");
    $rows = $st->fetchAll();
    $total = count($rows) < 200 ? count($rows) : (int)$db->query("SELECT COUNT(*) FROM csp_reports")->fetchColumn();
} catch (\Throwable $e) {
    jsonResponse(['error' => __('api.csp.unavailable')], 500);
}

foreach ($rows as &$r) { $r['hits'] = (int)$r['hits']; }
unset($r);

jsonResponse([
    'ok'        => true,
    'rows'      => $rows,
    'total'     => $total,
    'reporting' => cspReportingOn($cfg),
    'mode'      => cspMode($cfg),
    'keep_rows' => cspReportKeepRows($cfg),
]);
