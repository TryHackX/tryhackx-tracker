<?php
$rawBody = apiReadRawBody();
$client = apiAuthenticate($db, $cfg, 'v1/auth/logout', $rawBody);
apiRequireScope($client, 'users');
if (!usersEnabled($cfg)) jsonResponse(['ok' => false, 'error' => 'users_disabled'], 503);
if (!authBridgeEnabled($cfg)) jsonResponse(['ok' => false, 'error' => 'bridge_disabled'], 503);

$payload = json_decode((string)$rawBody, true);
if (!is_array($payload)) jsonResponse(['ok' => false, 'error' => 'invalid_json'], 422);
$externalId = apiTextFields($payload, 'external_id')['external_id'];
if ($externalId === '') jsonResponse(['ok' => false, 'error' => 'external_id_required'], 422);

$identity = authIdentityFind($db, (int)$client['id'], $externalId);
if (!$identity) {
    auditSuppress();
    jsonResponse(['ok' => true, 'found' => false, 'server_time' => time()]);
}

if (!authBridgeLogoutBoth($cfg)) {
    auditSuppress();
    jsonResponse(['ok' => true, 'found' => true, 'ended' => false, 'user_id' => (int)$identity['user_id'], 'server_time' => time()]);
}

authIdentityMarkLogout($db, (int)$identity['id']);
$db->prepare("UPDATE auth_handoffs SET used_at = NOW() WHERE user_id = ? AND used_at IS NULL")
   ->execute([(int)$identity['user_id']]);

auditNote(['target_type' => 'user', 'target_id' => (int)$identity['user_id'], 'with' => ['site' => $client['label']], 'detail' => ['external_id' => $externalId]]);
jsonResponse(['ok' => true, 'found' => true, 'ended' => true, 'user_id' => (int)$identity['user_id'], 'server_time' => time()]);
