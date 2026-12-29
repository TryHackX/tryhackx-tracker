<?php
$input = readJsonBody();
requireCsrf($input['csrf_token'] ?? null);
if (!userCan($db, $cfg, 'index.magnet')) {
    jsonResponse(['error' => __('api.index.search_access_required')], 403);
}
$hash = strtolower(trim((string)($input['h'] ?? '')));
if (!preg_match('/^[0-9a-f]{40}$/', $hash)) jsonResponse(['error' => __('api.common.invalid_hash')], 400);
$ip = getClientIp($cfg);
if (!rateLimitAllow('magnet_click', ipBucket($ip), 600, 3600)) {
    jsonResponse(['error' => 'rate_limit', 'retry_after' => 3600], 429);
}
$me = usersEnabled($cfg) ? currentUser($db) : null;
if (session_status() === PHP_SESSION_ACTIVE) session_write_close();
$who = hash_hmac('sha256', $me !== null ? 'u' . (int)$me['id'] : 'ip' . ipBucket($ip), (string)($cfg['hmac_secret'] ?? 'magnet'));
$ins = $db->prepare("INSERT IGNORE INTO magnet_click_log (info_hash, who, day) VALUES (?, ?, UTC_DATE())");
if (tagsHashKnown($db, $hash) && $ins->execute([$hash, $who]) && $ins->rowCount() === 1) {
    $db->prepare("INSERT INTO magnet_clicks (info_hash, clicks, last_at) VALUES (?, 1, NOW())
                  ON DUPLICATE KEY UPDATE clicks = clicks + 1, last_at = NOW()")->execute([$hash]);
}
$st = $db->prepare("SELECT clicks FROM magnet_clicks WHERE info_hash = ?");
$st->execute([$hash]);
jsonResponse(['success' => true, 'clicks' => (int)$st->fetchColumn()]);
