<?php
$input = readJsonBody();
requireCsrf($input['csrf_token'] ?? null);
if (!usersEnabled($cfg)) jsonResponse(['error' => 'accounts_disabled'], 400);
$me = currentUser($db);
if (!$me) jsonResponse(['error' => 'login_required'], 401);
$gate = userPanelGate($db, $cfg, $me);
if ($gate === 'none') jsonResponse(['error' => __('api.auth.unauthorized')], 403);

$ip = getClientIp($cfg);
if (isLoginLocked($ip, $cfg) || !rateLimitAllow('user_login', ipBucket($ip), (int)($cfg['rate_limit_user_login'] ?? 10), 900)) {
    jsonResponse(['error' => __('api.login.locked')], 429);
}
$refuse = static function (string $why, array $answer) use ($db, $cfg, $me, $ip): void {
    recordLoginFailure($ip, $cfg);
    userPanelLoginFailed($db, $me, $why);
    jsonResponse($answer, 401);
};
if (!password_verify(strInput($input, 'password'), (string)$me['pass_hash'])) {
    $refuse('password', ['error' => __('adminlogin.wrong_password')]);
}
if (user2faEnabled($db, (int)$me['id'])) {
    $code = trim(strInput($input, 'code'));
    if ($code === '') jsonResponse(['error' => 'twofa_required', 'twofa' => true], 401);
    $second = user2faTry($db, $cfg, $me, $code);
    if ($second === 'locked') jsonResponse(['error' => 'twofa_locked', 'twofa' => true], 429);
    if ($second === 'wrong') $refuse('code', ['error' => 'twofa_invalid', 'twofa' => true]);
}
if ($gate !== '') jsonResponse(['error' => __('adminlogin.needs_' . $gate)], 403);

session_regenerate_id(true);
userMaybeOpenPanelSession($db, $me);
clearLoginFailures($ip);
jsonResponse(['success' => true]);
