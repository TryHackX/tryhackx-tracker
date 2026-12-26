<?php
$input = readJsonBody();
$id = (int)($input['id'] ?? 0);
$u = userFindById($db, $id);
if (!$u) jsonResponse(['error' => __('api.users.not_found')], 404);
if (!panelMayTouchAccount($db, $cfg, $u)) jsonResponse(['error' => __('api.users.owner_only_staff')], 403);
$mask = static fn(string $address): string => $address !== '' ? maskEmail($address) : '';

if (strInput($input, 'op') === 'verify_send') {
    if ((int)$u['email_verified'] === 1) jsonResponse(['error' => __('api.users.confirmed_already')], 400);
    auditNote(['target_type' => 'user', 'target_id' => $u['username'], 'say' => 'user.update.link', 'with' => ['name' => $u['username']],
               'detail' => ['to' => $mask((string)$u['email'])]]);
    $sent = userVerifySend($db, $cfg, $u);
    if ($sent !== 'sent') jsonResponse(['error' => __('api.users.link_' . $sent), 'code' => $sent], ['no_address' => 400, 'limit' => 429][$sent] ?? 502);
    jsonResponse(['success' => true, 'message' => __('api.users.link_sent')]);
}

$status = null;
if (isset($input['status'])) {
    $status = (string)$input['status'];
    if (!in_array($status, ['active', 'banned'], true)) jsonResponse(['error' => __('api.users.invalid_status')], 400);
    if ($status === 'banned' && userIsRootAdmin($u, $cfg)) jsonResponse(['error' => __('api.users.owner_cannot_ban')], 400);
    if ($status === (string)$u['status']) $status = null;
}
$email = null; $emailSet = false;
if (array_key_exists('email', $input)) {
    $email = trim((string)$input['email']);
    if ($email !== trim((string)($u['email'] ?? ''))) {
        $emailSet = true;
        if ($email !== '' && !userValidEmail($email)) jsonResponse(['error' => __('api.users.invalid_email_2')], 400);
    } else {
        $email = null;
    }
}
$password = strInput($input, 'password');
$issues = $password === '' ? [] : passwordIssues($password, $cfg, [$u['username'], $email ?? $u['email']]);
if ($issues) jsonResponse(['error' => passwordProblem($issues, $cfg)], 400);

if (($password !== '' || $emailSet) && !panelIsOwner($db)) jsonResponse(['error' => __('api.users.owner_only_credentials')], 403);
if ($status === null && !$emailSet && $password === '' && !isset($input['email_verified'])) {
    jsonResponse(['error' => __('api.users.nothing_to_change')], 400);
}
auditNote(['target_type' => 'user', 'target_id' => $u['username']]);
if (($password !== '' || $emailSet) && moderationIsStaff($db, $id)) requireAdminReauth((string)($input['confirm_password'] ?? ''), $cfg);

$changed = [];
$db->beginTransaction();
try {
    if ($status !== null) {
        $db->prepare("UPDATE users SET status = ?, banned_until = NULL WHERE id = ?")->execute([$status, $id]);
        if ($status === 'banned') {
            $db->prepare("DELETE FROM user_tokens WHERE user_id = ? AND type <> 'notme'")->execute([$id]);
            userWarningWrite($db, $id, 'ban', false, ['kind' => 'users', 'by' => auditActor($db)]);
        }
        $changed[] = 'status';
    }
    if ($emailSet) {
        $db->prepare("UPDATE users SET email = ?, email_verified = ? WHERE id = ?")
           ->execute([$email !== '' ? $email : null, $email !== '' ? 1 : 0, $id]);
        mailChoicesMove($db, trim((string)$u['email']), $email);
        $changed[] = 'email';
    }
    if ($password !== '') {
        userPasswordStore($db, $id, $password);
        $changed[] = 'password';
    }
    if (isset($input['email_verified'])) {
        $db->prepare("UPDATE users SET email_verified = IF(TRIM(COALESCE(email, '')) <> '', ?, 0) WHERE id = ?")
           ->execute([!empty($input['email_verified']) ? 1 : 0, $id]);
        $changed[] = 'email_verified';
    }
    $db->commit();
    if ($emailSet || isset($input['email_verified'])) userSyncVerifiedGroup($db, $id);
    if ($status !== null) repRecountUser($db, $cfg, $id);
    userPermissionsForget($id);
} catch (PDOException $e) {
    if ($db->inTransaction()) $db->rollBack();
    if ((int)$e->errorInfo[1] === 1062) jsonResponse(['error' => __('api.users.email_in_use')], 400);
    throw $e;
}
if ($password !== '') userSignOutOthers($db, $id, (int)($_SESSION['admin_via_user'] ?? 0) === $id);
if ($password !== '' || $emailSet) userCredentialsChanged($db, $id);
$lang = recipientLang($cfg, $u);
if ($password !== '') {
    userNotify($db, $id, 'account', langFor($lang, 'notify.password_changed'), langFor($lang, 'notify.by_admin'));
    userAlert($db, $cfg, $u, 'password', [], 'staff');
}
if ($emailSet) {
    userNotify($db, $id, 'account', langFor($lang, $email !== '' ? 'notify.email_changed' : 'notify.email_removed'), langFor($lang, 'notify.by_admin'));
    userAlert($db, $cfg, $u, $email !== '' ? 'email' : 'email_removed', ['email' => $email], 'staff');
}
$say = array_filter([
    $status !== null ? 'user.update.' . $status : null, $password !== '' ? 'user.update.password' : null, $emailSet ? 'user.update.email' : null,
    !$emailSet && isset($input['email_verified']) ? (!empty($input['email_verified']) ? 'user.update.confirmed' : 'user.update.unconfirmed') : null]);
auditNote(['say' => count($say) === 1 ? reset($say) : 'user.update', 'with' => ['name' => $u['username']], 'detail' => array_filter([
    'status' => $status !== null ? ['from' => $u['status'], 'to' => $status] : null,
    'password' => $password !== '' ? ['changed' => true] : null,
    'email' => $emailSet ? ['from' => $mask((string)$u['email']), 'to' => $mask((string)$email)] : null,
    'email_verified' => isset($input['email_verified']) ? ['from' => (int)$u['email_verified'], 'to' => !empty($input['email_verified']) ? 1 : 0] : null])]);
jsonResponse(['success' => true, 'changed' => $changed]);
