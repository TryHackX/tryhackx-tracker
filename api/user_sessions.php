<?php
if (!usersEnabled($cfg)) jsonResponse(['error' => 'accounts_disabled'], 400);
$me = currentUser($db);
if (!$me) jsonResponse(['error' => 'login_required'], 401);
$uid = (int)$me['id'];

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    header('Cache-Control: private, no-store');
    $rows = userSessionList($db, $uid);
    $tz = userDisplayTimezone($me, $cfg);
    foreach ($rows as &$r) foreach (['first', 'last'] as $k) $r[$k] = $r[$k] !== null ? userDisplayTime($r[$k], $tz, 'Y-m-d H:i') : null;
    unset($r);
    jsonResponse([
        'success'  => true,
        'sessions' => $rows,
        'count'    => count($rows),
    ]);
}

$input = readJsonBody();
requireCsrf($input['csrf_token'] ?? null);
if (!rateLimitAllow('usersessions', ipBucket(getClientIp($cfg)), 20, 900)) {
    jsonResponse(['error' => __('api.login.too_many')], 429);
}
$op = strInput($input, 'op');
if (!in_array($op, ['others', 'one'], true)) jsonResponse(['error' => __('api.common.unknown_op')], 400);
if ((int)($me['pass_set'] ?? 1) === 0) jsonResponse(['error' => __('api.account.no_password_yet'), 'code' => 'no_password'], 409);
if (!password_verify((string)($input['current_password'] ?? ''), (string)$me['pass_hash'])) {
    jsonResponse(['error' => __('api.account.current_password_wrong'), 'code' => 'wrong_password'], 403);
}

if ($op === 'one') {
    $device = userSignOutDevice($db, $uid, (int)($input['id'] ?? 0));
    if ($device === null) jsonResponse(['error' => __('api.account.device_gone'), 'code' => 'gone'], 404);
    auditLog($db, 'user.session_ended', ['target_type' => 'user', 'target_id' => $me['username'], 'with' => ['device' => $device !== '' ? $device : '?']]);
    jsonResponse(['success' => true, 'device' => $device]);
}
$ended = userSignOutOthers($db, $uid, true);
$meLang = recipientLang($cfg, $me);
userNotify($db, $uid, 'account', langFor($meLang, 'notify.sessions_ended'), langFor($meLang, 'notify.sessions_ended_body', ['n' => $ended]));
auditLog($db, 'user.sessions_cleared', ['target_type' => 'user', 'target_id' => $me['username'], 'with' => ['n' => $ended]]);
jsonResponse(['success' => true, 'ended' => $ended]);
