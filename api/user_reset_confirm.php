<?php
$input = readJsonBody();
requireCsrf($input['csrf_token'] ?? null);
if (!usersEnabled($cfg)) jsonResponse(['error' => 'accounts_disabled'], 400);
$ip = getClientIp($cfg);
if (!rateLimitAllow('user_reset_confirm', ipBucket($ip), 10, 3600)) {
    jsonResponse(['error' => 'rate_limit', 'retry_after' => 3600], 429);
}
$password = strInput($input, 'password');
$whose = userFindById($db, (int)userResetConsume($db, strInput($input, 'token'), false));
$issues = passwordIssues($password, $cfg, [$whose['username'] ?? '', $whose['email'] ?? '']);
if ($issues) jsonResponse(['error' => passwordProblem($issues, $cfg)], 400);
$userId = userResetConsume($db, strInput($input, 'token'), true);
if ($userId === null) {
    jsonResponse(['error' => __('api.users.reset_link_invalid')], 400);
}
userPasswordStore($db, $userId, $password);
userSignOutOthers($db, $userId, false);
userCredentialsChanged($db, $userId);
$uLang = recipientLangOf($db, $cfg, $userId);
userNotify($db, $userId, 'account', langFor($uLang, 'notify.password_reset'), langFor($uLang, 'notify.password_reset_body'));
userAlert($db, $cfg, userFindById($db, $userId) ?? [], 'reset');
jsonResponse(['success' => true]);
