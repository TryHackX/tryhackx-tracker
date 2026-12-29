<?php
if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $input = readJsonBody();
    $raw = trim((string)($input['hash'] ?? $input['magnet'] ?? ''));
} else {
    $raw = trim(strInput($_GET, 'hash'));
}
if ($raw === '' || strlen($raw) > 2100) {
    jsonResponse(['error' => __('api.wl.invalid_info_hash')], 400);
}
$p = parseMagnetOrHash($raw);
if (empty($p['hash'])) {
    jsonResponse(['error' => __('api.wl.invalid_info_hash_or_magnet')], 400);
}
if (!rateLimitAllow('whitelist_check', ipBucket(getClientIp($cfg)), 30, 3600)) {
    jsonResponse(['error' => __('api.wl.too_many_lookups')], 429);
}
$row = isHashWhitelisted($db, $p['hash']);
$state = $row ? whitelistRowState($db, $p['hash']) : null;
$banned = isHashBlocked($db, $cfg, $p['hash']) || $state === 'banned';
$sees = userCan($db, $cfg, 'whitelist.view');
jsonResponse([
    'success'     => true,
    'hash'        => $p['hash'],
    'mode'        => trackerMode($cfg),
    'whitelisted' => $sees ? !$banned && in_array($state, WL_SERVED_STATES, true) : null,
    'state'       => $banned ? 'banned' : ($sees ? $state : null),
    'banned'      => $banned,
    'added_at'    => $sees && $row ? substr((string)$row['created_at'], 0, 10) : null,
]);
