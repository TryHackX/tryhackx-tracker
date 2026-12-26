<?php
$input = readJsonBody();
requireCsrf($input['csrf_token'] ?? null);
if (!accountExportOn($cfg)) jsonResponse(['error' => __('api.account.export_off')], 404);
$me = currentUser($db);
if (!$me) jsonResponse(['error' => 'login_required'], 401);
if (!rateLimitAllow('user_update', ipBucket(getClientIp($cfg)), 20, 900)) jsonResponse(['error' => __('api.login.too_many')], 429);
if ((int)($me['pass_set'] ?? 1) === 0) jsonResponse(['error' => __('api.account.no_password_yet'), 'code' => 'no_password'], 409);
if (!password_verify(strInput($input, 'current_password'), (string)$me['pass_hash'])) {
    jsonResponse(['error' => __('api.account.current_password_wrong'), 'code' => 'wrong_password'], 403);
}
if (!rateLimitAllow('user_export', 'u' . (int)$me['id'], 5, 86400)) jsonResponse(['error' => __('api.account.export_limit')], 429);
auditLog($db, 'user.export', ['target_type' => 'user', 'target_id' => $me['username'], 'with' => ['name' => $me['username']]]);
session_write_close();
$site = trim((string)preg_replace('/[^A-Za-z0-9]+/', '-', (string)($cfg['site_name'] ?? 'tracker')), '-') ?: 'tracker';
header('Content-Type: application/json; charset=utf-8');
header('Content-Disposition: attachment; filename="' . $site . '-' . $me['username'] . '-' . date('Y-m-d') . '.json"');
header('Cache-Control: private, no-store');
$db->beginTransaction();
accountExport($db, $cfg, $me, static function (string $piece): void { echo $piece; });
$db->rollBack();
exit;
