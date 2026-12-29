<?php
$input = readJsonBody();
requireCsrf($input['csrf_token'] ?? null);
if (!usersRegistrationEnabled($cfg)) {
    jsonResponse(['error' => 'registration_disabled'], 400);
}
if (!captchaConfigured($cfg)) {
    jsonResponse(['error' => 'registration_unavailable'], 503);
}
requireCaptcha($input, $cfg);

$ip = getClientIp($cfg);
$tries = (int)($cfg['rate_limit_user_register_try'] ?? 30);
if (!rateLimitAllow('user_register_try', ipBucket($ip), $tries, 3600)) rateLimitRefuse('user_register_try', ipBucket($ip), $tries);

if (empty($input['terms_accepted'])) {
    jsonResponse(['error' => __('api.users.terms_required'), 'code' => 'terms_required'], 400);
}
if (userEmailVerifyRequired($cfg) && trim((string)($input['email'] ?? '')) === '') {
    jsonResponse(['error' => __('api.users.email_required'), 'code' => 'email_required'], 400);
}

$domainErr = userEmailDomainCheck($cfg, (string)($input['email'] ?? ''));
if ($domainErr !== null) jsonResponse(['error' => __('api.users.' . $domainErr), 'code' => $domainErr], 400);
[$username, $email, $password] = [trim(strInput($input, 'username')), trim(strInput($input, 'email')), strInput($input, 'password')];
$r = ['error' => userCreateProblem($db, $cfg, $username, $email, $password)];
if ($r['error'] === null) {
    $perHour = (int)($cfg['rate_limit_user_register'] ?? 5);
    if (!rateLimitAllow('user_register', ipBucket($ip), $perHour, 3600)) rateLimitRefuse('user_register', ipBucket($ip), $perHour);
    $r = userCreate($db, $cfg, $username, $email, $password, $ip);
}
if (isset($r['error'])) {
    $msgs = [
        'invalid_username' => __('api.users.invalid_username'),
        'invalid_email'    => __('api.account.email_invalid'),
        'weak_password'    => passwordProblem(passwordIssues($password, $cfg, [$username, $email]), $cfg),
        'username_taken'   => __('api.users.username_taken'),
        'email_taken'      => __('api.users.email_taken'),
    ];
    jsonResponse(['error' => $msgs[$r['error']] ?? $r['error'], 'code' => $r['error']]
                 + ($r['error'] === 'username_taken' ? ['free' => userFreeNames($db, $cfg, $username, 3)] : []), 400);
}
$user = $r['user'];
userSignIn($db, $user, $ip, strInput($input, 'session'));
$uLang = recipientLang($cfg, $user);
userNotify($db, (int)$user['id'], 'welcome', langFor($uLang, 'notify.welcome', ['site' => $cfg['site_name'] ?? 'Tracker']),
    langFor($uLang, 'notify.welcome_body'));
$verifySent = userVerifySend($db, $cfg, $user) === 'sent';

jsonResponse(['success' => true, 'user' => ['id' => (int)$user['id'], 'username' => $user['username']],
              'verify_sent' => $verifySent, 'captcha_solved' => true]);
