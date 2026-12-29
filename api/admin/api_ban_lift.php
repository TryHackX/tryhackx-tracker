<?php
$input = readJsonBody();
$id = (int)($input['id'] ?? 0);
if ($id < 1) {
    jsonResponse(['error' => __('api.common.invalid_id')], 400);
}
$st = $db->prepare("SELECT ip, ip_bucket FROM api_bans WHERE id = ?");
$st->execute([$id]);
[$ip, $bucket] = $st->fetch(PDO::FETCH_NUM) ?: ['', ''];
$st = $db->prepare("UPDATE api_bans SET lifted_at = NOW(), lifted_by = ? WHERE ip_bucket = ? AND lifted_at IS NULL AND expires_at > NOW()");
$st->execute([auditActor($db)['name'], $bucket]);
auditNote(['target_type' => 'api_ban', 'target_id' => $ip !== '' ? $ip : $id, 'with' => ['ip' => $ip], 'detail' => ['id' => $id]]);
jsonResponse(['success' => true, 'lifted' => $st->rowCount() > 0]);
