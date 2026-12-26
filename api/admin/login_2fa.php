<?php
$input = readJsonBody();

requireCsrf($input['csrf_token'] ?? null);

$ip = getClientIp();
if (isLoginLocked($ip, $cfg)) {
    jsonResponse(['error' => __('api.login.locked_2fa')], 429);
}
if (!twofaPendingActive()) {
    jsonResponse(['error' => __('api.login.start_again')], 401);
}
if (!twofaEnabled()) {
    unset($_SESSION['2fa_pending']);
    jsonResponse(['error' => __('api.login.start_again')], 401);
}

$code = trim((string)($input['code'] ?? ''));
if ($code === '') jsonResponse(['error' => __('api.login.enter_code')], 400);

$second = twofaTry($db, $cfg, $code);
if ($second === 'locked' || $second === 'wrong') auditNote(['action' => 'login.2fa_fail']);
if ($second === 'locked') jsonResponse(['error' => __('api.login.code_locked')], 429);
if ($second === 'wrong') {
    recordLoginFailure($ip, $cfg);
    jsonResponse(['error' => __('api.login.code_wrong')], 401);
}

adminGrantSession();
panelSessionOpen($db, $cfg, null);
clearLoginFailures($ip);
twofaSyncSetting($db, $cfg);

$left = twofaRecoveryLeft();
auditNote(['say' => $second === 'recovery' ? 'login.ok.recovery' : 'login.ok.app', 'with' => ['left' => $left]]);
jsonResponse([
    'success' => true,
    'used_recovery' => $second === 'recovery',
    'recovery_left' => $left,
    'message' => $second === 'recovery'
        ? __('api.login.recovery_used', ['left' => $left])
        : null,
]);
