<?php
if (!wlProbeEnabled($cfg)) jsonResponse(['error' => __('api.wl.probe_disabled')], 404);

$raw = strInput($_GET, 'hashes');
$hashes = array_values(array_filter(array_map('trim', explode(',', $raw))));
if (!$hashes) jsonResponse(['error' => __('api.wl.probe_no_hashes')], 400);
if (count($hashes) > 64) jsonResponse(['error' => __('api.wl.probe_too_many')], 400);

if (!rateLimitAllow('wlprobe', ipBucket(getClientIp($cfg)), 240, 60)) {
    jsonResponse(['error' => __('api.wl.slow_down')], 429);
}

$status = wlProbeStatus($db, $hashes);
foreach (array_diff(array_keys($status), (array)($_SESSION['wl_probe'] ?? [])) as $other) $status[$other] = ['state' => 'unknown', 'error' => __('api.wl.probe_unknown')];
$done = 0;
foreach ($status as $s) if (in_array($s['state'], ['passed', 'failed', 'none', 'unknown'], true)) $done++;

jsonResponse([
    'success'  => true,
    'items'    => $status,
    'finished' => $done === count($status),
    'timeout_minutes' => wlProbeTimeoutMinutes($cfg),
]);
