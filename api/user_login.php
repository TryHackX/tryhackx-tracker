<?php
$input = readJsonBody();
requireCsrf($input['csrf_token'] ?? null);
if (!usersEnabled($cfg)) {
    jsonResponse(['error' => 'accounts_disabled'], 400);
}
$ip = getClientIp($cfg);
$perWindow = (int)($cfg['rate_limit_user_login'] ?? 10);
if (!rateLimitAllow('user_login', ipBucket($ip), $perWindow, 900)) {
    jsonResponse(['error' => __('api.login.too_many')], 429);
}
if (isCaptchaRequired($cfg, 'login')) {
    if (!verifyCaptcha(captchaTokenFromInput($input), $cfg)) {
        captchaRefuse();
    }
    onCaptchaSolved();
}

$user = userAuthenticate($db, (string)($input['login'] ?? ''), (string)($input['password'] ?? ''));
if (!$user) {
    resetCaptchaGrace($cfg);
    userPanelLoginFailed($db, userFindByLogin($db, (string)($input['login'] ?? '')), 'password');
    jsonResponse(['error' => __('api.login.invalid_credentials')], 401);
}
if (!userIsActive($user)) {
    userPanelLoginFailed($db, $user, 'banned');
    $ban = moderationBanWords($db, $cfg, $user);
    jsonResponse(['error' => $ban['text'], 'code' => 'banned', 'reason' => $ban['reason'], 'contact' => $ban['contact']], 403);
}

$second = '';
if (user2faEnabled($db, (int)$user['id'])) {
    $code = trim((string)($input['code'] ?? ''));
    if ($code === '') {
        jsonResponse(['error' => 'twofa_required', 'twofa' => true], 401);
    }
    $second = user2faTry($db, $cfg, $user, $code);
    if ($second === 'locked') jsonResponse(['error' => 'twofa_locked', 'twofa' => true], 429);
    if ($second === 'wrong') {
        resetCaptchaGrace($cfg);
        userPanelLoginFailed($db, $user, 'code');
        jsonResponse(['error' => 'twofa_invalid', 'twofa' => true], 401);
    }
}
$choice = strInput($input, 'session');
if ($choice === '' && !empty($input['remember'])) $choice = '30d';
$choice = userSignIn($db, $user, $ip, $choice);
userMaybeOpenPanelSession($db, $user);

jsonResponse(['success' => true, 'user' => ['id' => (int)$user['id'], 'username' => $user['username']], 'session' => $choice]
             + ($second === 'recovery' ? ['recovery_left' => user2faRecoveryLeft($db, (int)$user['id'])] : []));
