<?php
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'GET') {
    requirePost();
    $act = readJsonBody()['act'] ?? '';
    $r = match ($act) {
        'start' => indexCompactStart($db),
        'stop'  => indexCompactStop($db),
        default => ['ok' => false, 'error' => 'act'],
    };
    auditNote(['target_type' => 'table', 'target_id' => 'index_hashes', 'say' => 'index.compact.' . ($act === 'stop' ? 'stop' : 'start')]);
    if (!$r['ok']) {
        jsonResponse(['success' => false, 'code' => $r['error'], 'error' => __('api.index.disk_' . $r['error']),
                      'need' => $r['need'] ?? null, 'free' => $r['free'] ?? null], $r['error'] === 'act' ? 400 : 409);
    }
}
try { $status = indexCompactStatus($db); }
catch (\Throwable $e) {
    error_log('[index disk] ' . $e->getMessage());
    jsonResponse(['error' => __('api.db_unavailable')], 503);
}
jsonResponse(['success' => true, 'status' => $status]);
