<?php
$input = readJsonBody();
requireCsrf($input['csrf_token'] ?? null);
if (!usersEnabled($cfg)) jsonResponse(['error' => 'accounts_disabled'], 400);
$u = currentUser($db);
if (!$u) jsonResponse(['error' => 'login_required'], 401);

if (!empty($input['cancel_email_change'])) {
    userEmailChangeCancel($db, (int)$u['id']);
    jsonResponse(['success' => true, 'changed' => ['email_change_cancelled']]);
}

if (array_key_exists('timezone', $input)) {
    if (!userSetTimezone($db, (int)$u['id'], (string)$input['timezone'])) {
        jsonResponse(['error' => __('api.account.timezone_invalid')], 400);
    }
    $fresh = userFindById($db, (int)$u['id']) ?: $u;
    $zone = userDisplayTimezone($fresh, $cfg);
    jsonResponse(['success' => true, 'changed' => ['timezone'],
                  'timezone' => $fresh['timezone'] ?? null,
                  'zone' => $zone->getName(), 'offset' => tzOffsetLabel($zone)]);
}

$noPassword = (int)($u['pass_set'] ?? 1) === 0;
if (!empty($input['set_password'])) {
    if (!$noPassword) jsonResponse(['error' => __('api.account.password_there')], 400);
    if (trim((string)$u['email']) === '') jsonResponse(['error' => __('api.users.no_email_address')], 400);
    if (!accountMailAllow($cfg, (int)$u['id'], (string)$u['email'], (int)$u['email_verified'] === 1)) jsonResponse(['error' => __('api.account.mail_limit')], 429);
    $sent = userResetSend($db, $cfg, $u);
    jsonResponse(['success' => true, 'sent' => $sent, 'message' => __($sent ? 'api.account.password_link_sent' : 'api.users.verify_mail_failed')]);
}

if (isset($input['unlink'])) {
    $links = array_filter(authIdentitiesForUser($db, (int)$u['id']), static fn(array $i): bool => (int)$i['id'] === (int)$input['unlink']);
    if (!$links) jsonResponse(['error' => __('api.common.not_found')], 404);
    if ($noPassword) jsonResponse(['error' => __('api.account.unlink_needs_password'), 'code' => 'no_password'], 409);
    $link = reset($links);
    authIdentityUnlink($db, $link);
    if ((int)($_SESSION['bridge_identity'] ?? 0) === (int)$link['id']) unset($_SESSION['bridge_identity'], $_SESSION['bridge_login_at']);
    authIdentityTell($db, $cfg, $u, (string)$link['provider'], false, 'member');
    auditLog($db, 'auth.bridge.unlink', ['target_type' => 'user', 'target_id' => $u['username'], 'say' => 'auth.bridge.unlink.own', 'with' => ['site' => (string)$link['provider'], 'name' => $u['username']]]);
    jsonResponse(['success' => true, 'changed' => ['unlinked']]);
}

if (!rateLimitAllow('user_update', ipBucket(getClientIp($cfg)), 20, 900)) {
    jsonResponse(['error' => __('api.login.too_many')], 429);
}
$firstAddress = $noPassword && (int)$u['email_verified'] !== 1 && authBridgeJustArrived() && array_key_exists('email', $input) && empty($input['new_password']);
if ($noPassword && !$firstAddress) jsonResponse(['error' => __('api.account.no_password_yet'), 'code' => 'no_password'], 409);
if (!$firstAddress && !password_verify((string)($input['current_password'] ?? ''), (string)$u['pass_hash'])) {
    jsonResponse(['error' => __('api.account.current_password_wrong')], 403);
}

$emailSet = array_key_exists('email', $input);
$newPass = strInput($input, 'new_password');
if ($newPass !== '' && trim(strInput($input, 'email')) === trim((string)($u['email'] ?? ''))) $emailSet = false;
$issues = $newPass === '' ? [] : passwordIssues($newPass, $cfg, [$u['username'], $u['email'], strInput($input, 'email')]);
if ($issues) jsonResponse(['error' => passwordProblem($issues, $cfg)], 400);
if (!$emailSet && $newPass === '') jsonResponse(['error' => __('api.account.nothing_to_change')], 400);

$changed = [];
$emailStage = null;

if ($emailSet) {
    $domainErr = userEmailDomainCheck($cfg, (string)$input['email']);
    if ($domainErr !== null) jsonResponse(['error' => __('api.users.' . $domainErr)], 400);
    $r = userEmailChangeStart($db, $cfg, $u, (string)$input['email']);
    if (isset($r['error'])) {
        $msgs = [
            'invalid_email' => __('api.account.email_invalid'),
            'same_email'    => __('api.account.email_same_yours'),
            'email_taken'   => __('api.users.email_taken'),
            'cooldown'      => __('api.account.email_cooldown_2', ['until' => userDisplayTime((int)($r['until'] ?? 0), userDisplayTimezone($u, $cfg), 'Y-m-d H:i')]),
            'taken_limit'   => __('api.account.email_taken_limit'),
            'mail_limit'    => __('api.account.mail_limit'),
            'mail_failed'   => __('api.account.mail_failed'),
        ];
        jsonResponse(['error' => $msgs[$r['error']] ?? $r['error']], ['taken_limit' => 429, 'mail_limit' => 429, 'mail_failed' => 503][$r['error']] ?? 400);
    }
    $emailStage = $r['stage'];
    $changed[] = $emailStage === 'done_direct' ? 'email' : 'email_change_started';
}

$verifySent = false;
if ($newPass !== '') {
    userPasswordStore($db, (int)$u['id'], $newPass);
    userSignOutOthers($db, (int)$u['id'], true);
    userCredentialsChanged($db, (int)$u['id'], $emailStage !== null);
    $changed[] = 'password';
    $uLang = recipientLang($cfg, $u);
    userNotify($db, (int)$u['id'], 'account', langFor($uLang, 'notify.password_changed'), langFor($uLang, 'notify.password_changed_body'));
    userAlert($db, $cfg, $u, 'password');
}
if ($emailStage === 'done_direct') {
    $fresh = userFindById($db, (int)$u['id']) ?? $u;
    $verifySent = userVerifySend($db, $cfg, $fresh) === 'sent';
    $uLang = recipientLang($cfg, $fresh);
    userNotify($db, (int)$u['id'], 'account', langFor($uLang, trim((string)$fresh['email']) !== '' ? 'notify.email_set' : 'notify.email_removed'),
               $verifySent ? langFor($uLang, 'notify.email_set_body') : '');
}

jsonResponse(['success' => true, 'changed' => $changed, 'email_stage' => $emailStage, 'email_again' => !empty($r['again']), 'verify_sent' => $verifySent]);
