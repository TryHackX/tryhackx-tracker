<?php
$input = readJsonBody();

requireCsrf($input['csrf_token'] ?? null);

$ip = getClientIp();
if (isLoginLocked($ip, $cfg)) {
    jsonResponse(['error' => __('api.login.locked')], 429);
}

if (adminLoginPathCustom($cfg)) {
    $seen = (int)($_SESSION['admin_login_form_at'] ?? 0);
    if ($seen <= 0 || (time() - $seen) > 12 * 3600) {
        jsonResponse(['error' => __('api.login.invalid_credentials')], 401);
    }
}

if (isCaptchaRequired($cfg, 'login')) {
    $capToken = captchaTokenFromInput($input);
    $solved = verifyCaptcha($capToken, $cfg, 'admin_login');
    if (!$solved && captchaProven($cfg)) {
        if ($capToken === '') auditSuppress();
        captchaRefuse();
    }
    if ($solved) onCaptchaSolved();
}

$username = trim(strInput($input, 'username'));
$password = strInput($input, 'password');

if (adminCredentialsValid($username, $password, $cfg)) {
    if (twofaEnabled()) {
        twofaPendingStart();
        auditNote(['action' => 'login.password_ok', 'ok' => true, 'say' => 'login.password_ok', 'target_type' => 'panel', 'target_id' => $username]);
        jsonResponse(['success' => false, 'needs_2fa' => true,
                      'recovery_left' => twofaRecoveryLeft(),
                      'message' => __('api.login.enter_2fa_code')]);
    }
    adminGrantSession();
    panelSessionOpen($db, $cfg, null);
    clearLoginFailures($ip);
    auditNote(['target_type' => 'panel', 'target_id' => $username, 'say' => 'login.ok']);
    jsonResponse(['success' => true]);
} else {
    recordLoginFailure($ip, $cfg);
    resetCaptchaGrace($cfg);
    jsonResponse(['error' => __('api.login.invalid_credentials')], 401);
}
