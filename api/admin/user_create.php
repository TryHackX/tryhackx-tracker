<?php
const USER_USERNAME_RULES_TXT = '3-32 characters, letters, digits, dot, dash or underscore';

if (!usersEnabled($cfg)) jsonResponse(['error' => __('api.users.accounts_disabled_msg')], 400);

$input    = readJsonBody();
$username = trim((string)($input['username'] ?? ''));
$email    = trim((string)($input['email'] ?? ''));
$password = (string)($input['password'] ?? '');
$verify   = (string)($input['verify'] ?? 'auto');
$status   = (string)($input['status'] ?? 'active');

if (!in_array($verify, ['auto', 'send', 'none'], true)) jsonResponse(['error' => __('api.users.invalid_verify_mode')], 400);
if (!in_array($status, ['active', 'banned'], true))     jsonResponse(['error' => __('api.users.invalid_status')], 400);
if ($verify !== 'send' && !panelIsOwner($db))           jsonResponse(['error' => __('api.users.owner_only_verified')], 403);
if (!userValidUsername($username)) jsonResponse(['error' => __('api.users.username_rules', ['rules' => USER_USERNAME_RULES_TXT])], 400);
$issues = passwordIssues($password, $cfg, [$username, $email]);
if ($issues) jsonResponse(['error' => passwordProblem($issues, $cfg)], 400);
if ($email === '' && $verify !== 'none') {
    jsonResponse(['error' => __('api.users.email_required_unless_none')], 400);
}
if ($email !== '' && !userValidEmail($email)) jsonResponse(['error' => __('api.users.invalid_email_2')], 400);

$res = userCreate($db, $cfg, $username, $email, $password, '', 'admin', panelIsOwner($db));
if (isset($res['error'])) {
    $msg = [
        'invalid_username' => __('api.users.username_rules', ['rules' => USER_USERNAME_RULES_TXT]),
        'invalid_email'    => __('api.users.invalid_email_2'),
        'username_taken'   => __('api.users.username_taken'),
        'email_taken'      => __('api.users.email_registered'),
    ][$res['error']] ?? __('api.users.create_failed');
    jsonResponse(['error' => $msg], 400);
}

$user = $res['user'];
$id   = (int)$user['id'];
$sent = false;

if ($verify === 'auto' && $email !== '') {
    $db->prepare("UPDATE users SET email_verified = 1 WHERE id = ?")->execute([$id]);
    userSyncVerifiedGroup($db, $id);
} elseif ($verify === 'send' && $email !== '') {
    $sent = userVerifySend($db, $cfg, $user) === 'sent';
}
if ($status === 'banned') {
    $db->prepare("UPDATE users SET status = 'banned' WHERE id = ?")->execute([$id]);
    userWarningWrite($db, $id, 'ban', false, ['kind' => 'users', 'by' => auditActor($db)]);
}

auditNote(['target_type' => 'user', 'target_id' => $username, 'say' => $status === 'banned' ? 'user.create.banned' : 'user.create', 'with' => ['name' => $username],
           'detail' => ['id' => $id, 'email' => $email !== '' ? maskEmail($email) : '', 'verify' => $verify, 'status' => $status, 'mail_sent' => $sent]]);

jsonResponse([
    'success'   => true,
    'id'        => $id,
    'verified'  => $verify === 'auto' && $email !== '',
    'mail_sent' => $sent,
    'message'   => $verify === 'auto'
        ? __('api.users.created_verified')
        : ($verify === 'send'
            ? ($sent ? __('api.users.created_mail_sent')
                     : __('api.users.created_mail_failed'))
            : __('api.users.created_unverified')),
]);
