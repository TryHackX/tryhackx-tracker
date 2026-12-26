<?php
require_once __DIR__ . '/../includes/hashcheck.php';

if (!userCan($db, $cfg, 'status.hash_check')) {
    jsonResponse(['error' => __('api.hashcheck.denied')], 403);
}
$perHour = (int)($cfg['rate_limit_hash_check'] ?? 120);
if (!rateLimitAllow('hashcheck', ipBucket(getClientIp($cfg)), $perHour, 3600)) {
    jsonResponse(['error' => 'rate_limit', 'retry_after' => 3600], 429);
}
if (session_status() === PHP_SESSION_ACTIVE) session_write_close();

$p = parseMagnetOrHash(strInput($_GET, 'hash'));
if ($p['hash'] === null) {
    jsonResponse(['error' => $p['error'] === 'empty' ? __('api.hashcheck.empty') : (string)$p['error']], 400);
}
$out = hashCheckLookup($db, $cfg, $p['hash'], hashCheckGates($db, $cfg));
$me = usersEnabled($cfg) ? currentUser($db) : null;
foreach ([['banned', 'since'], ['registered', 'since'], ['seen', 'first'], ['seen', 'last']] as [$of, $at]) {
    if ($out[$of] !== null) $out[$of][$at . '_time'] = userDisplayAt($out[$of][$at], $me, $cfg);
}
jsonResponse(['success' => true] + $out);
