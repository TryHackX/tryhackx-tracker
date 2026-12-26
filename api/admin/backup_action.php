<?php
$input = readJsonBody();
$op    = strtolower(trim((string)($input['op'] ?? '')));
$known = ['run', 'cancel', 'verify', 'trial', 'prune', 'delete', 'restore', 'restore-db', 'token'];
if (!in_array($op, $known, true)) {
    jsonResponse(['error' => __('api.admin.unknown_op_list', ['ops' => implode(', ', $known)])], 400);
}

if (backupCommand($cfg) === '') {
    jsonResponse(['error' => __('api.backup.no_helper')], 400);
}
if (!trackerExecAvailable()) {
    jsonResponse(['error' => __('api.helper.exec_disabled')], 500);
}

$password = (string)($input['password'] ?? '');
$id     = trim((string)($input['id'] ?? ''));
$dryRun = !empty($input['dry_run']);
if ($op !== 'prune' || !$dryRun) requireAdminReauth($password, $cfg);
if (session_status() === PHP_SESSION_ACTIVE) session_write_close();
if (!$dryRun && $op !== 'token') register_shutdown_function('backupForget');
if (in_array($op, ['verify', 'trial', 'delete', 'restore', 'restore-db', 'token'], true)) {
    if (!backupValidId($id)) jsonResponse(['error' => __('api.backup.not_our_archive')], 400);
}

auditNote(['target_type' => 'backup', 'target_id' => $id]);
switch ($op) {
    case 'run':
        $profile = trim((string)($input['profile'] ?? ''));
        if ($profile !== '' && !in_array($profile, BACKUP_PROFILES, true)) {
            jsonResponse(['error' => __('api.backup.unknown_profile')], 400);
        }
        $r = backupStart($cfg, $profile, 'admin');
        if (!$r['ok']) jsonResponse(['error' => $r['error'] ?? __('api.backup.start_failed'), 'output' => $r['output']], 500);
        jsonResponse(['success' => true, 'id' => (string)($r['json']['id'] ?? ''), 'mode' => (string)($r['json']['mode'] ?? ''),
                      'profile' => $r['profile'], 'items' => (string)($r['json']['items'] ?? ''),
                      'message' => __('api.backup.started')]);

    case 'cancel':
        $r = backupCancel($cfg);
        if (!$r['ok']) jsonResponse(['error' => $r['error'] ?? __('api.backup.cancel_failed'), 'output' => $r['output']], 500);
        jsonResponse(['success' => true, 'message' => __('api.backup.cancelled')]);

    case 'verify':
        $r = backupVerify($cfg, $id, !empty($input['deep']));
        jsonResponse(['success' => (bool)$r['ok'], 'id' => $id, 'deep' => !empty($input['deep']),
                      'message' => (string)($r['json']['message'] ?? ($r['error'] ?? __('api.backup.no_answer'))),
                      'error' => $r['ok'] ? null : (string)($r['json']['message'] ?? $r['error'])]);

    case 'trial':
        $r = backupTrial($cfg, $id);
        if (!$r['ok']) jsonResponse(['error' => $r['error'] ?? __('api.backup.start_failed'), 'output' => $r['output']], 500);
        jsonResponse(['success' => true, 'id' => $id, 'message' => __('api.backup.trial_started')]);

    case 'prune':
        $r = backupPrune($cfg, $dryRun);
        if (!$r['ok']) jsonResponse(['error' => $r['error'] ?? __('api.backup.rotation_failed'), 'output' => $r['output']], 500);
        $removed = (array)($r['json']['removed'] ?? []);
        if ($dryRun) auditSuppress();
        auditNote(['target_id' => implode(', ', array_slice($removed, 0, 3)), 'detail' => ['removed' => $removed]]);
        jsonResponse(['success' => true, 'dry_run' => $dryRun, 'removed' => $removed,
                      'message' => $dryRun
                          ? ($removed ? __('api.backup.prune_dry_some', ['n' => count($removed)]) : __('api.backup.prune_dry_none'))
                          : ($removed ? __('api.backup.prune_some', ['n' => count($removed)]) : __('api.backup.prune_none'))]);

    case 'delete':
        $r = backupDelete($cfg, $id);
        if (!$r['ok']) jsonResponse(['error' => $r['error'] ?? __('api.backup.delete_failed'), 'output' => $r['output']], 500);
        jsonResponse(['success' => true, 'deleted' => $id, 'message' => __('api.backup.deleted')]);

    case 'restore':
        $items = backupSanitizeItems((string)($input['items'] ?? ''));
        if ($items === '') jsonResponse(['error' => __('api.backup.pick_item')], 400);
        $fileItems = implode(',', array_filter(explode(',', $items), fn($i) => !str_ends_with($i, '-db') && !str_ends_with($i, '-db-lekka')));
        if ($fileItems === '') {
            jsonResponse(['error' => __('api.backup.db_only')], 400);
        }
        if ($dryRun) auditSuppress();
        auditNote(['detail' => ['items' => $fileItems]]);
        $r = backupRestore($cfg, $id, $fileItems, $dryRun);
        if (!$r['ok']) jsonResponse(['error' => $r['error'] ?? __('api.backup.restore_failed'), 'output' => (string)($r['json']['output'] ?? $r['output'])], 500);
        jsonResponse(['success' => true, 'id' => $id, 'items' => $fileItems, 'dry_run' => $dryRun,
                      'output' => (string)($r['json']['output'] ?? ''),
                      'message' => $dryRun ? __('api.backup.dry_run_done')
                                           : __('api.backup.restored', ['items' => $fileItems])]);

    case 'restore-db':
        $dbName  = trim((string)($input['db'] ?? ''));
        $confirm = trim((string)($input['confirm'] ?? ''));
        if (!preg_match('/^[A-Za-z0-9_]{1,64}$/', $dbName)) jsonResponse(['error' => __('api.backup.invalid_db_name')], 400);
        if ($dbName !== $confirm) {
            jsonResponse(['error' => __('api.backup.confirm_mismatch', ['db' => $dbName])], 400);
        }
        if ($dryRun) auditSuppress();
        auditNote(['detail' => ['db' => $dbName]]);
        $r = backupRestoreDb($cfg, $id, $dbName, $confirm, $dryRun, auditActor($db));
        if (!$r['ok']) jsonResponse(['error' => $r['error'] ?? __('api.backup.db_restore_failed'), 'output' => $r['output']], 500);
        if ($dryRun) {
            jsonResponse(['success' => true, 'dry_run' => true, 'db' => $dbName,
                          'dump_bytes' => (int)($r['json']['dump_bytes'] ?? 0),
                          'message' => (string)($r['json']['message'] ?? __('api.backup.db_dry_run_done'))]);
        }
        jsonResponse(['success' => true, 'db' => $dbName, 'message' => __('api.backup.db_restore_started')]);

    case 'token':
        $secret = (string)($cfg['hmac_secret'] ?? '');
        if ($secret === '') jsonResponse(['error' => __('api.backup.no_hmac')], 500);
        $token = backupIssueToken($id, $secret);
        if ($token === null) jsonResponse(['error' => __('api.backup.state_unwritable')], 500);
        $one = array_column((array)(backupKnown($cfg, 'list', fn() => backupList($cfg))['archives'] ?? []), null, 'id')[$id] ?? [];
        jsonResponse(['success' => true, 'id' => $id, 'token' => $token, 'expires_in' => BACKUP_TOKEN_TTL,
                      'file' => (string)($one['file'] ?? ''), 'sha256' => (string)($one['sha256'] ?? ''),
                      'url' => getBaseUrl() . 'api.php?endpoint=admin/backup_download&id=' . rawurlencode($id) . '&token=' . rawurlencode($token)]);
}
