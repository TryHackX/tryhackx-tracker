<?php
$input = readJsonBody();
requireCsrf($input['csrf_token'] ?? null);
if (!usersEnabled($cfg)) jsonResponse(['error' => 'accounts_disabled'], 400);
if (!captchaConfigured($cfg)) jsonResponse(['error' => 'unavailable'], 503);
requireCaptcha($input, $cfg);

$ip = getClientIp($cfg);
if (!rateLimitAllow('user_reset', ipBucket($ip), 5, 3600)) {
    jsonResponse(['error' => 'rate_limit', 'retry_after' => 3600], 429);
}

$u = userFindByLogin($db, (string)($input['login'] ?? ''));

ignore_user_abort(true);
while (ob_get_level()) ob_end_clean();
header('Content-Type: application/json; charset=utf-8');
echo json_encode(['success' => true, 'message' => __('api.account.reset_link_sent')]);
if (session_status() === PHP_SESSION_ACTIVE) session_write_close();
if (function_exists('fastcgi_finish_request')) fastcgi_finish_request();
else flush();

userResetSend($db, $cfg, $u);
exit;
