<?php
$input = readJsonBody();
$wantReload = !empty($input['reload']) && $input['reload'] !== '0' && $input['reload'] !== 'false';

$r = whitelistRegenerate($db, $cfg);

$reload = null;
if ($r['ok'] && $wantReload) {
    whitelistMarkDirty(true);
    $reload = whitelistMaybeReload($cfg, true);
    if ($reload === null) {
        $reload = ['attempted' => false, 'ok' => false, 'output' => __('api.wl.reload_not_tried')];
    }
}

auditNote(['target_type' => 'file', 'target_id' => basename((string)($cfg['whitelist_path'] ?? '')) ?: 'whitelist', 'with' => ['n' => (int)$r['count']],
           'detail' => ['count' => (int)$r['count'], 'bytes' => (int)$r['bytes'], 'reload' => $reload['ok'] ?? null]]);
jsonResponse([
    'success' => (bool)$r['ok'],
    'count' => (int)$r['count'],
    'bytes' => (int)$r['bytes'],
    'ms' => (int)$r['ms'],
    'error' => $r['error'],
    'busy' => (bool)($r['busy'] ?? false),
    'errors' => $r['errors'] ?? [],
    'suggestions' => $r['suggestions'] ?? [],
    'reload' => $reload,
]);
