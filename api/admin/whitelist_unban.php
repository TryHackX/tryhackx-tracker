<?php
$input = readJsonBody();
$hash = strtolower(trim((string)($input['hash'] ?? '')));

if (!isValidInfoHash($hash)) {
    jsonResponse(['error' => __('api.wl.invalid_info_hash')], 400);
}

auditNote(['target_type' => 'hash', 'target_id' => $hash]);
$r = trackerUnblockHash($db, $cfg, $hash);
if (!$r['ok']) jsonResponse(['error' => $r['problem']], 409);

jsonResponse(['success' => true, 'warning' => $r['warning']]);
