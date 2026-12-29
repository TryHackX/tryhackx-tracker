<?php
$input = readJsonBody();
requireCsrf($input['csrf_token'] ?? null);
if (!usersEnabled($cfg)) jsonResponse(['error' => 'accounts_disabled'], 400);
$me = currentUser($db);
if (!$me) jsonResponse(['error' => 'login_required'], 401);
$op = strInput($input, 'op');
if ($op === 'keep') {
    if (accountDeleteCancel($db, (int)$me['id'])) userNotify($db, (int)$me['id'], 'account', langFor(recipientLang($cfg, $me), 'notify.delete_kept'));
    jsonResponse(['success' => true]);
}
if ($op !== 'ask') jsonResponse(['error' => __('api.common.unknown_op')], 400);
if (!rateLimitAllow('user_update', ipBucket(getClientIp($cfg)), 20, 900)) jsonResponse(['error' => __('api.login.too_many')], 429);
$why = accountDeleteRefusal($db, $cfg, $me);
if ($why !== '') jsonResponse(['error' => __('account.delete_not_' . $why), 'code' => $why], 409);
if (!password_verify(strInput($input, 'current_password'), (string)$me['pass_hash'])) {
    jsonResponse(['error' => __('api.account.current_password_wrong'), 'code' => 'wrong_password'], 403);
}
if (!accountMailAllow($cfg, (int)$me['id'], (string)$me['email'], true)) jsonResponse(['error' => __('api.account.mail_limit')], 429);
if (accountDeleteAsk($db, $cfg, $me) !== 'sent') jsonResponse(['error' => __('api.account.mail_failed')], 503);
jsonResponse(['success' => true, 'message' => __('api.account.delete_sent', ['email' => maskEmail((string)$me['email'])])]);
