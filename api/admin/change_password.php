<?php
$input = readJsonBody();
$currentPassword = strInput($input, 'current_password');
$newPassword = strInput($input, 'new_password');
$newUsername = trim(strInput($input, 'admin_username'));

if ($currentPassword === '') {
    jsonResponse(['error' => __('api.account.current_password_required')], 400);
}

requireAdminReauth($currentPassword, $cfg, true);

$rename = $newUsername !== '' && $newUsername !== (string)($cfg['admin_username'] ?? 'admin');
if ($rename) {
    if (!userValidUsername($newUsername)) {
        jsonResponse(['error' => __('api.users.invalid_username')], 400);
    }
    $holder = userIdByName($db, $newUsername);
    if ($holder > 0 && $holder !== (int)($cfg['owner_user_id'] ?? 0)) {
        jsonResponse(['error' => __('api.users.username_taken')], 400);
    }
}
if ($newPassword !== '') {
    $issues = passwordIssues($newPassword, $cfg, [$rename ? $newUsername : (string)($cfg['admin_username'] ?? 'admin')], true);
    if ($issues) jsonResponse(['error' => passwordProblem($issues, $cfg, true)], 400);
}
if (!$rename && $newPassword === '') {
    jsonResponse(['error' => __('api.account.no_changes')], 400);
}

try {
    panelCredentialsSave($db, $cfg, $rename ? $newUsername : null, $newPassword !== '' ? $newPassword : null);
} catch (\Throwable $e) {
    error_log('[tracker] the panel\'s sign-in was not changed: ' . $e->getMessage());
    jsonResponse(['error' => __('api.account.credentials_not_saved')], 500);
}

if ($newPassword !== '') {
    $_SESSION['panel_stamp'] = adminPanelStamp(trim((string)file_get_contents(dirname(__DIR__, 2) . '/config/hash.txt')));
    panelSessionsEnd($db, null, (int)($_SESSION['panel_row'] ?? 0));
    $owner = ownerAccount($db, getSettings($db));
    if ($owner !== null) {
        userSignOutOthers($db, (int)$owner['id'], true);
        userCredentialsChanged($db, (int)$owner['id']);
    }
}
auditNote(['target_type' => 'panel', 'target_id' => $newUsername, 'say' => array_merge($rename ? ['password.change.name'] : [], $newPassword !== '' ? ['password.change.password'] : []),
           'with' => ['name' => $newUsername]]);
$changes = [];
if ($rename) $changes[] = __('api.account.username_updated');
if ($newPassword !== '') $changes[] = __('api.account.password_changed');
if (ownerAccountProblem($db, getSettings($db)) !== '') $changes[] = __('api.account.no_linked_account');
jsonResponse(['success' => true, 'message' => implode('. ', $changes)]);
