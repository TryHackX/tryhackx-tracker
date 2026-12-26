<?php
$rawBody = apiReadRawBody();
$client = apiAuthenticate($db, $cfg, 'v1/auth/verify', $rawBody);
apiRequireScope($client, 'users');
if (!usersEnabled($cfg)) jsonResponse(['ok' => false, 'error' => 'users_disabled'], 503);
if (!authBridgeEnabled($cfg)) jsonResponse(['ok' => false, 'error' => 'bridge_disabled'], 503);

$payload = json_decode((string)$rawBody, true);
if (!is_array($payload)) jsonResponse(['ok' => false, 'error' => 'invalid_json'], 422);
$token = apiTextFields($payload, 'token')['token'];
if ($token === '') jsonResponse(['ok' => false, 'error' => 'token_required'], 422);

$row = authHandoffRedeem($db, $token, 'out');
if (!$row) jsonResponse(['ok' => false, 'error' => 'invalid_token'], 403);
if ((int)$row['client_id'] !== (int)$client['id']) jsonResponse(['ok' => false, 'error' => 'invalid_token'], 403);

$user = userFindById($db, (int)$row['user_id']);
if (!$user) jsonResponse(['ok' => false, 'error' => 'user_not_found'], 404);
if (!userIsActive($user)) jsonResponse(['ok' => false, 'error' => 'account_suspended'], 403);

$identity = null;
$st = $db->prepare("SELECT * FROM user_identities WHERE user_id = ? AND client_id = ? LIMIT 1");
$st->execute([(int)$user['id'], (int)$client['id']]);
$identity = $st->fetch(PDO::FETCH_ASSOC) ?: null;

authHandoffPrune($db);
auditNote(['target_type' => 'user', 'target_id' => $user['username'], 'with' => ['site' => $client['label'], 'name' => $user['username']]]);
jsonResponse([
    'ok' => true,
    'user' => ['id' => (int)$user['id'], 'username' => $user['username'], 'email' => $user['email'],
               'status' => $user['status'], 'email_verified' => (int)($user['email_verified'] ?? 0) === 1,
               'created_at' => $user['created_at']],
    'external_id' => $identity ? (string)$identity['external_id'] : null,
    'groups' => userGroupsForPartner($db, (int)$user['id']),
    'server_time' => time(),
]);
