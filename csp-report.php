<?php
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
    http_response_code(405);
    header('Allow: POST');
    exit;
}

function cspReportDone(): void {
    http_response_code(204);
    exit;
}

$ctype = strtolower(trim(explode(';', (string)($_SERVER['CONTENT_TYPE'] ?? ''))[0]));
if (!in_array($ctype, ['application/csp-report', 'application/reports+json', 'application/json'], true)) {
    cspReportDone();
}

require_once __DIR__ . '/includes/csp.php';
if ((int)($_SERVER['CONTENT_LENGTH'] ?? 0) > CSP_REPORT_MAX_BYTES) cspReportDone();
$raw = (string)file_get_contents('php://input', false, null, 0, CSP_REPORT_MAX_BYTES + 1);
if ($raw === '' || strlen($raw) > CSP_REPORT_MAX_BYTES) cspReportDone();

$body = json_decode($raw, true);
if (!is_array($body)) cspReportDone();
$rep = cspReportNormalise($body);
if ($rep === null) cspReportDone();

if (!cspDocIsOurs($rep['doc'], (string)($_SERVER['HTTP_HOST'] ?? ''))) cspReportDone();

if (!file_exists(__DIR__ . '/config/installed.lock')) cspReportDone();
require_once __DIR__ . '/config/database.php';
require_once __DIR__ . '/includes/settings.php';

try {
    $db  = getDb();
    $cfg = getSettings($db);
    if (!cspReportingOn($cfg)) cspReportDone();
    cspReportStore($db, $cfg, $rep, ($_GET['s'] ?? '') === 'panel' ? 'panel' : 'public');
} catch (\Throwable $e) {
    error_log('[tracker] csp-report: ' . $e->getMessage());
}
cspReportDone();
