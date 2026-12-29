<?php
$rawBody = apiReadRawBody();
$client = apiAuthenticate($db, $cfg, 'v1/auth/merge', $rawBody);
apiRequireScope($client, 'users');
if (!usersEnabled($cfg)) jsonResponse(['ok' => false, 'error' => 'users_disabled'], 503);
if (!authBridgeEnabled($cfg)) jsonResponse(['ok' => false, 'error' => 'bridge_disabled'], 503);

$payload = json_decode((string)$rawBody, true);
if (!is_array($payload)) jsonResponse(['ok' => false, 'error' => 'invalid_json'], 422);
$in = apiTextFields($payload, 'external_id', 'user_id', 'login', 'username', 'email');
$externalId = $in['external_id'];
if ($externalId === '' || strlen($externalId) > 191) jsonResponse(['ok' => false, 'error' => 'external_id_required'], 422);

$existing = authIdentityFind($db, (int)$client['id'], $externalId);

if (!empty($payload['unlink'])) {
    if (!$existing) jsonResponse(['ok' => true, 'linked' => false, 'found' => false, 'server_time' => time()]);
    authIdentityUnlink($db, $existing);
    $holder = userFindById($db, (int)$existing['user_id']);
    if ($holder) authIdentityTell($db, $cfg, $holder, (string)$existing['provider'], false);
    auditNote(['action' => 'auth.bridge.unlink', 'target_type' => 'user', 'target_id' => (int)$existing['user_id'], 'with' => ['site' => $client['label'], 'id' => $externalId],
               'detail' => ['client_id' => (int)$client['id'], 'external_id' => $externalId]]);
    jsonResponse(['ok' => true, 'linked' => false, 'found' => true,
                  'user_id' => (int)$existing['user_id'], 'server_time' => time()]);
}

$user = null;
if ((int)$in['user_id'] > 0) {
    $user = userFindById($db, (int)$in['user_id']);
} elseif ($in['login'] !== '') {
    $user = userFindByLogin($db, $in['login']);
} else {
    jsonResponse(['ok' => false, 'error' => 'login_or_user_id_required'], 422);
}
if (!$user) jsonResponse(['ok' => false, 'error' => 'user_not_found'], 404);
if (!userIsActive($user)) jsonResponse(['ok' => false, 'error' => 'account_suspended'], 403);

if ($existing && (int)$existing['user_id'] !== (int)$user['id']) {
    jsonResponse(['ok' => false, 'error' => 'external_id_linked_elsewhere',
                  'linked_user_id' => (int)$existing['user_id']], 409);
}
$other = $db->prepare("SELECT external_id FROM user_identities WHERE user_id = ? AND client_id = ? LIMIT 1");
$other->execute([(int)$user['id'], (int)$client['id']]);
$otherExt = (string)($other->fetchColumn() ?: '');
if ($otherExt !== '' && $otherExt !== $externalId) {
    jsonResponse(['ok' => false, 'error' => 'account_linked_elsewhere', 'linked_external_id' => $otherExt], 409);
}

if (!$existing && authBridgeTooImportant($db, $cfg, $user)) jsonResponse(['ok' => false, 'error' => 'account_opens_panel'], 403);

$identity = authIdentityLink($db, (int)$user['id'], $client, [
    'external_id' => $externalId,
    'name' => $in['username'],
    'email' => $in['email'],
]);
if (!$existing) authIdentityTell($db, $cfg, $user, (string)$client['label'], true);
auditNote(['target_type' => 'user', 'target_id' => $user['username'], 'with' => ['site' => $client['label'], 'name' => $user['username']],
    'detail' => ['client_id' => (int)$client['id'], 'external_id' => $externalId, 'explicit' => true]]);

jsonResponse([
    'ok' => true, 'linked' => true, 'created' => false,
    'user' => ['id' => (int)$user['id'], 'username' => $user['username'], 'status' => $user['status']],
    'identity_id' => (int)($identity['id'] ?? 0),
    'server_time' => time(),
]);
