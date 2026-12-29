<?php
$ranges = ['1h' => 3600, '6h' => 21600, '24h' => 86400, '7d' => 604800, '14d' => 1209600, '30d' => 2592000];
$now = time();

$from = isset($_GET['from']) ? (int)$_GET['from'] : 0;
$to   = isset($_GET['to'])   ? (int)$_GET['to']   : 0;
if ($from <= 0 || $to <= $from) {
    $key = strtolower(trim(strInput($_GET, 'range', '24h')));
    $span = $ranges[$key] ?? $ranges['24h'];
    $to = $now;
    $from = $now - $span;
} else {
    $from = max($from, $now - netlimitKeepDays($cfg) * 86400 - 86400);
    $to   = min($to, $now + 60);
}

try {
    $data = netlimitSeries($db, $cfg, $from, $to);
} catch (\Throwable $e) {
    jsonResponse(['error' => __('api.net.samples_read_failed', ['msg' => $e->getMessage()])], 500);
}

require_once __DIR__ . '/../../includes/siteevents.php';
$data['ok'] = true;
$data['events'] = siteEvents($db, $from, $to);
$data['server_time'] = $now;
$data['sample_seconds'] = netlimitSampleSeconds($cfg);
$data['monitor'] = netlimitMonitorEnabled($cfg);
jsonResponse($data);
