<?php
$rawBody = apiReadRawBody();
$client = apiAuthenticate($db, $cfg, 'v1/users/provision', $rawBody);
apiRequireScope($client, 'users');
if (!usersEnabled($cfg)) jsonResponse(['ok' => false, 'error' => 'users_disabled'], 503);

$payload = json_decode((string)$rawBody, true);
if (!is_array($payload)) jsonResponse(['ok' => false, 'error' => 'invalid_json'], 422);
$in = apiTextFields($payload, 'username', 'email', 'password', 'group', 'duration', 'note');

$group = null;
$duration = $in['duration'] !== '' ? $in['duration'] : 'permanent';
if ($in['group'] !== '') {
    $group = userGroupBySlug($db, $in['group']);
    if (!$group) jsonResponse(['ok' => false, 'error' => 'group_not_found'], 404);
    if ($group['slug'] === 'guest') jsonResponse(['ok' => false, 'error' => 'group_not_grantable'], 422);
    $why = userGroupNotForKeys($cfg, $group);
    if ($why !== '') jsonResponse(['ok' => false, 'error' => 'group_not_grantable', 'detail' => $why], 403);
    if (userDurationExpiry($db, 0, (int)$group['id'], $duration) === '') jsonResponse(['ok' => false, 'error' => 'invalid_duration', 'allowed' => array_keys(USER_DURATIONS)], 422);
}
$password = strInput($payload, 'password');
$generated = false;
if ($password === '') { $password = bin2hex(random_bytes(8)) . 'aZ9!'; $generated = true; }

$db->beginTransaction();
$r = userCreate($db, $cfg, $in['username'], $in['email'], $password, getClientIp($cfg), 'api:' . $client['label']);
if (isset($r['error'])) {
    $db->rollBack();
    $code = in_array($r['error'], ['username_taken', 'email_taken'], true) ? 409 : 422;
    jsonResponse(['ok' => false, 'error' => $r['error']], $code);
}
$u = $r['user'];
$uLang = recipientLang($cfg, $u);
userNotify($db, (int)$u['id'], 'welcome', langFor($uLang, 'notify.welcome', ['site' => $cfg['site_name'] ?? 'Tracker']),
    langFor($uLang, $generated ? 'notify.welcome_api_generated_body' : 'notify.welcome_api_body'));

$grant = null;
if ($group) {
    $expiresAt = userDurationExpiry($db, (int)$u['id'], (int)$group['id'], $duration);
    userGrantGroup($db, (int)$u['id'], (int)$group['id'], $expiresAt, 'api:' . $client['label'], mb_substr($in['note'], 0, 255));
    $grant = ['group' => $group['slug'], 'expires_at' => $expiresAt];
}
$db->commit();
userVerifySend($db, $cfg, $u);
auditNote([
    'target_type' => 'user', 'target_id' => $u['username'], 'say' => $grant !== null ? 'user.create.group' : 'user.create', 'with' => ['name' => $u['username'], 'group' => $grant['group'] ?? ''],
    'detail' => ['id' => (int)$u['id'], 'group' => $grant['group'] ?? null,
                 'expires_at' => $grant['expires_at'] ?? null, 'password_generated' => $generated],
]);
jsonResponse(['ok' => true, 'user_id' => (int)$u['id'], 'username' => $u['username'],
              'password' => $generated ? $password : null, 'grant' => $grant, 'server_time' => time()]);
