<?php
$input = readJsonBody();
$op = (string)($input['op'] ?? '');
if (!in_array($op, ['status', 'begin', 'confirm', 'cancel', 'disable', 'regen'], true)) {
    jsonResponse(['error' => __('api.common.unknown_op')], 400);
}

twofaSyncSetting($db, $cfg);
$state = twofaState();

if ($op === 'status') {
    auditSuppress();
    jsonResponse([
        'success' => true,
        'enabled' => twofaEnabled(),
        'recovery_left' => twofaRecoveryLeft(),
        'confirmed_at' => (int)($state['confirmed_at'] ?? 0),
        'pending' => !empty($state['pending']),
        'staff_without' => count(array_filter(moderationStaffIds($db), fn($id) => $id !== (int)($cfg['owner_user_id'] ?? 0) && !user2faEnabled($db, $id))),
        'accounts_2fa' => user2faFeatureEnabled($cfg),
        'writable' => is_writable(dirname(twofaFile())),
    ]);
}

if ($op === 'cancel') {
    $s = twofaState();
    $s['pending'] = null;
    twofaStateWrite($s);
    auditSuppress();
    jsonResponse(['success' => true]);
}

$password = (string)($input['password'] ?? '');
$needPassword = in_array($op, ['begin', 'disable', 'regen'], true);
$failures = (int)($_SESSION['reauth_failures'] ?? 0);
if ($needPassword) {
    requireAdminReauth($password, $cfg, true);
}

if ($op === 'begin') {
    if (twofaEnabled()) {
        jsonResponse(['error' => __('api.twofa.already_on')], 409);
    }
    if (!is_writable(dirname(twofaFile()))) {
        jsonResponse(['error' => __('api.twofa.config_not_writable')], 500);
    }
    $r = twofaBeginSetup($cfg);
    if (!empty($r['error'])) jsonResponse(['error' => $r['error']], 500);
    $qr = null;
    try {
        require_once dirname(__DIR__, 2) . '/includes/qr.php';
        $qr = qrSvg(qrMatrix((string)($r['uri'] ?? '')), __('api.twofa.qr_label'));
    } catch (Throwable $e) {
        error_log('[2fa] the QR could not be drawn: ' . $e->getMessage());
    }
    auditSuppress();
    jsonResponse(['success' => true] + $r + [
        'note' => __('api.twofa.begin_note'),
        'qr' => $qr,
        'qr_note' => $qr === null
            ? __('api.twofa.qr_unavailable')
            : __('api.twofa.qr_local'),
    ]);
}

if ($op === 'confirm') {
    $r = twofaConfirmSetup((string)($input['code'] ?? ''));
    if (!empty($r['error'])) jsonResponse(['error' => $r['error']], 400);
    twofaSyncSetting($db, $cfg);
    jsonResponse(['success' => true, 'recovery_left' => twofaRecoveryLeft(),
                  'message' => __('api.twofa.confirmed')]);
}

if (!twofaEnabled()) jsonResponse(['error' => __('api.twofa.not_on')], 409);

if (trim((string)($input['code'] ?? '')) === '') jsonResponse(['error' => __('api.twofa.code_required')], 403);
$second = twofaTry($db, $cfg, (string)$input['code']);
if ($second === 'locked') jsonResponse(['error' => __('api.login.code_locked')], 429);
if ($second === 'wrong') {
    $_SESSION['reauth_failures'] = $failures;
    adminReauthRefuse(adminReauthFailed($cfg, __('api.twofa.code_required')));
}

if ($op === 'disable') {
    if (!twofaDisable()) jsonResponse(['error' => __('api.twofa.disable_failed')], 500);
    twofaSyncSetting($db, $cfg);
    jsonResponse(['success' => true, 'message' => __('api.twofa.disabled')]);
}

$r = twofaRegenerateRecovery();
if (!empty($r['error'])) jsonResponse(['error' => $r['error']], 500);
jsonResponse(['success' => true, 'recovery' => $r['recovery'],
              'message' => __('api.twofa.regenerated')]);
