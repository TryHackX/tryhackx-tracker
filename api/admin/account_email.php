<?php
$input = readJsonBody();
if (!$input || !is_array($input)) jsonResponse(['error' => __('api.common.invalid_input')], 400);

$u = ownerAccount($db, $cfg);
if (!$u) {
    jsonResponse(['error' => __('api.account.no_linked_account')], 400);
}

auditNote(['target_type' => 'user', 'target_id' => $u['username']]);
if (!empty($input['cancel'])) {
    userEmailChangeCancel($db, (int)$u['id']);
    jsonResponse(['success' => true, 'message' => __('api.account.email_change_cancelled')]);
}

$currentPassword = (string)($input['current_password'] ?? '');
if ($currentPassword === '') jsonResponse(['error' => __('api.account.current_password_required')], 400);
requireAdminReauth($currentPassword, $cfg);

$r = userEmailChangeStart($db, $cfg, $u, (string)($input['email'] ?? ''));
if (isset($r['error'])) {
    $msg = [
        'invalid_email' => __('api.account.email_invalid'),
        'same_email'    => __('api.account.email_same'),
        'email_taken'   => __('api.account.email_taken'),
        'cooldown'      => __('api.account.email_cooldown_2', ['until' => timeWithZone((int)($r['until'] ?? 0), $cfg)]),
        'mail_limit'    => __('api.account.mail_limit'),
        'mail_failed'   => __('api.account.mail_failed'),
    ][$r['error']] ?? __('api.account.email_change_failed');
    jsonResponse(['error' => $msg], ['mail_limit' => 429, 'mail_failed' => 503][$r['error']] ?? 400);
}

if (($r['stage'] ?? '') === 'done_direct') {
    $fresh = userFindById($db, (int)$u['id']);
    $sent = $fresh && userVerifySend($db, $cfg, $fresh) === 'sent';
    $uLang = recipientLang($cfg, $fresh ?? $u);
    userNotify($db, (int)$u['id'], 'account', langFor($uLang, 'notify.email_set'), langFor($uLang, 'notify.email_set_admin_body'));
    jsonResponse(['success' => true, 'stage' => 'done_direct', 'verify_sent' => $sent,
        'message' => $sent ? __('api.account.email_saved_sent') : __('api.account.email_saved_not_sent')]);
}

jsonResponse(['success' => true, 'stage' => $r['stage'],
    'message' => __(empty($r['again']) ? 'api.account.email_confirm_old' : 'api.account.email_change_again')]);
