<?php
$input = readJsonBody();
$ip = trim((string)($input['ip'] ?? ''));
if (!filter_var($ip, FILTER_VALIDATE_IP)) {
    jsonResponse(['error' => __('api.apiban.invalid_ip')], 400);
}
if (apiIpExempt($ip, $cfg)) {
    jsonResponse(['error' => __('api.apiban.exempt')], 400);
}
$days = (int)($input['days'] ?? 0);
if ($days < 1) $days = max(1, (int)($cfg['api_ban_days'] ?? 30));
$days = min(3650, $days);
$reason = mb_substr(trim((string)($input['reason'] ?? '')), 0, 255);
$st = $db->prepare("SELECT id FROM api_bans WHERE ip_bucket = ? AND lifted_at IS NULL AND expires_at > NOW() ORDER BY expires_at DESC LIMIT 1");
$st->execute([ipBucket($ip)]);
$id = (int)$st->fetchColumn();
$extended = $id > 0;
if ($extended) {
    $db->prepare("UPDATE api_bans SET expires_at = GREATEST(expires_at, DATE_ADD(NOW(), INTERVAL ? DAY)), detail = COALESCE(?, detail) WHERE id = ?")
       ->execute([$days, $reason !== '' ? $reason : null, $id]);
} else {
    $st = $db->prepare("INSERT INTO api_bans (ip, ip_bucket, reason, detail, key_id, endpoint, request_snapshot, expires_at)
                        VALUES (?, ?, 'manual', ?, NULL, 'admin', NULL, DATE_ADD(NOW(), INTERVAL ? DAY))");
    $st->execute([$ip, ipBucket($ip), $reason !== '' ? $reason : null, $days]);
    $id = (int)$db->lastInsertId();
}
$st = $db->prepare("SELECT expires_at FROM api_bans WHERE id = ?");
$st->execute([$id]);
$until = (string)$st->fetchColumn();
auditNote(['target_type' => 'api_ban', 'target_id' => $ip, 'with' => ['ip' => $ip, 'days' => $days], 'detail' => ['id' => $id, 'reason' => $reason]]);
jsonResponse(['success' => true, 'id' => $id, 'ip_bucket' => ipBucket($ip), 'days' => $days, 'extended' => $extended, 'expires_at' => $until]);
