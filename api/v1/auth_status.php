<?php
$rawBody = apiReadRawBody();
$client = apiAuthenticate($db, $cfg, 'v1/auth/status', $rawBody);
apiRequireScope($client, 'users');
if (!usersEnabled($cfg)) jsonResponse(['ok' => false, 'error' => 'users_disabled'], 503);
if (!authBridgeEnabled($cfg)) jsonResponse(['ok' => false, 'error' => 'bridge_disabled'], 503);

$payload = json_decode((string)$rawBody, true);
if (!is_array($payload)) jsonResponse(['ok' => false, 'error' => 'invalid_json'], 422);

$identity = null;
$user = null;
$in = apiTextFields($payload, 'external_id', 'user_id', 'login');
if ($in['external_id'] !== '') {
    $identity = authIdentityFind($db, (int)$client['id'], $in['external_id']);
    if ($identity) $user = userFindById($db, (int)$identity['user_id']);
} elseif ((int)$in['user_id'] > 0) {
    $user = userFindById($db, (int)$in['user_id']);
} elseif ($in['login'] !== '') {
    $user = userFindByLogin($db, $in['login']);
} else {
    jsonResponse(['ok' => false, 'error' => 'external_id_or_user_required'], 422);
}

if (!$user) jsonResponse(['ok' => true, 'linked' => false, 'found' => false, 'server_time' => time()]);
if (!$identity) {
    $st = $db->prepare("SELECT * FROM user_identities WHERE user_id = ? AND client_id = ? LIMIT 1");
    $st->execute([(int)$user['id'], (int)$client['id']]);
    $identity = $st->fetch(PDO::FETCH_ASSOC) ?: null;
}

$left = max((string)($identity['logout_at'] ?? ''), (string)($identity['left_at'] ?? ''));

jsonResponse([
    'ok' => true,
    'found' => true,
    'linked' => $identity !== null,
    'user' => ['id' => (int)$user['id'], 'username' => $user['username'], 'status' => $user['status']],
    'external_id' => $identity ? (string)$identity['external_id'] : null,
    'provider' => $identity ? (string)$identity['provider'] : null,
    'last_login_at' => $identity ? $identity['last_login_at'] : null,
    'logged_out_at' => $left !== '' && $left >= (string)$identity['last_login_at'] ? $left : null,
    'groups' => userGroupsForPartner($db, (int)$user['id']),
    'server_time' => time(),
]);
