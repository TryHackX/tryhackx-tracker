<?php
if (!usersEnabled($cfg)) jsonResponse(['error' => 'accounts_disabled'], 400);
$me = currentUser($db);
if (!$me) jsonResponse(['error' => 'login_required'], 401);
$uid = (int)$me['id'];
$offered = user2faFeatureEnabled($cfg);
if (!$offered && !user2faEnabled($db, $uid)) jsonResponse(['error' => 'twofa_disabled'], 404);
$need = user2faRequiredFor($db, $cfg, $me);

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header('Cache-Control: private, no-store');
    jsonResponse([
        'success'       => true,
        'feature'       => $offered,
        'enabled'       => user2faEnabled($db, $uid),
        'required'      => (bool)$need['required'],
        'why'           => $need['why'],
        'recovery_left' => user2faRecoveryLeft($db, $uid),
    ]);
}

$input = readJsonBody();
requireCsrf($input['csrf_token'] ?? null);
if (!rateLimitAllow('user2fa', ipBucket(getClientIp($cfg)), 20, 900)) {
    jsonResponse(['error' => __('api.login.too_many')], 429);
}
$op = (string)($input['op'] ?? '');
$password = (string)($input['current_password'] ?? '');
$needsPassword = in_array($op, ['begin', 'disable', 'recovery'], true);
if ($needsPassword && (int)($me['pass_set'] ?? 1) === 0) jsonResponse(['error' => __('api.account.no_password_yet'), 'code' => 'no_password'], 409);
if ($needsPassword && !password_verify($password, (string)$me['pass_hash'])) {
    jsonResponse(['error' => __('api.account.current_password_wrong'), 'code' => 'wrong_password'], 403);
}

switch ($op) {
    case 'begin':
        $setup = user2faBeginSetup($db, $cfg, $me);
        if (isset($setup['error'])) jsonResponse($setup, 409);
        $qr = null;
        try {
            require_once dirname(__DIR__) . '/includes/qr.php';
            $qr = qrSvg(qrMatrix((string)$setup['uri']), __('api.twofa.qr_label'));
        } catch (\Throwable $e) {
            error_log('[2fa] the QR could not be drawn: ' . $e->getMessage());
        }
        jsonResponse(['success' => true] + $setup + ['qr' => $qr]);

    case 'confirm':
        $r = user2faConfirmSetup($db, $uid, (string)($input['code'] ?? ''));
        if (!$r['ok']) jsonResponse(['error' => $r['error']], $r['error'] === 'bad_code' ? 400 : 409);
        $lang = recipientLang($cfg, $me);
        userNotify($db, $uid, 'account', langFor($lang, 'notify.twofa_on'), langFor($lang, 'notify.twofa_on_body')
            . (authBridgeEnabled($cfg) ? ' ' . langFor($lang, 'account.twofa_bridge', ['name' => authBridgeProviderName($db, $cfg)]) : ''));
        userAlert($db, $cfg, $me, 'twofa_on');
        userMaybeOpenPanelSession($db, $me, 'setup');
        jsonResponse(['success' => true, 'recovery' => $r['recovery']]);

    case 'disable':
        if (!user2faEnabled($db, $uid)) jsonResponse(['error' => 'not_on'], 409);
        user2faDisable($db, $uid);
        userNotify($db, $uid, 'account', langFor(recipientLang($cfg, $me), 'notify.twofa_off'), langFor(recipientLang($cfg, $me), 'notify.twofa_off_body'));
        userAlert($db, $cfg, $me, 'twofa_off');
        if (!empty($_SESSION['admin_via_user']) && userPanelGate($db, $cfg, $me) !== '') adminPanelKeysDrop();
        jsonResponse(['success' => true, 'enabled' => false]);

    case 'recovery':
        if (!user2faEnabled($db, $uid)) jsonResponse(['error' => 'not_on'], 409);
        jsonResponse(['success' => true, 'recovery' => user2faRegenerateRecovery($db, $uid)]);

    default:
        jsonResponse(['error' => __('api.common.unknown_op')], 400);
}
