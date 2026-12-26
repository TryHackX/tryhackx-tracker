<?php
$input = readJsonBody();
requireCsrf($input['csrf_token'] ?? null);
if (!usersEnabled($cfg)) jsonResponse(['error' => 'accounts_disabled'], 400);
$u = currentUser($db);
if (!$u) jsonResponse(['error' => 'login_required'], 401);
if (trim((string)$u['email']) === '') jsonResponse(['error' => __('api.users.no_email_address')], 400);
if ((int)$u['email_verified'] === 1) jsonResponse(['error' => __('api.users.already_verified')], 400);
if (!rateLimitAllow('user_verify', ipBucket(getClientIp($cfg)), 3, 3600)) {
    jsonResponse(['error' => 'rate_limit', 'retry_after' => 3600, 'message' => __('api.users.verify_rate_limit')], 429);
}

$sent = userVerifySend($db, $cfg, $u);
if ($sent === 'limit') jsonResponse(['error' => 'rate_limit', 'message' => __('api.account.mail_limit')], 429);
jsonResponse(['success' => true, 'sent' => $sent === 'sent',
    'message' => $sent === 'sent' ? __('api.users.verify_link_sent') : __('api.users.verify_mail_failed')]);
