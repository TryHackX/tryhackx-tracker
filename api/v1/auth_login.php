<?php
$rawBody = apiReadRawBody();
$client = apiAuthenticate($db, $cfg, 'v1/auth/login', $rawBody);
apiRequireScope($client, 'users');
if (!usersEnabled($cfg)) jsonResponse(['ok' => false, 'error' => 'users_disabled'], 503);
if (!authBridgeEnabled($cfg)) jsonResponse(['ok' => false, 'error' => 'bridge_disabled'], 503);

$payload = json_decode((string)$rawBody, true);
if (!is_array($payload)) jsonResponse(['ok' => false, 'error' => 'invalid_json'], 422);

$in = apiTextFields($payload, 'external_id', 'username', 'name', 'email');
$r = authBridgeResolve($db, $cfg, $client, [
    'external_id' => $in['external_id'],
    'name'        => $in['username'] !== '' ? $in['username'] : $in['name'],
    'email'       => $in['email'],
]);
if (isset($r['error'])) {
    $code = 422;
    if (in_array($r['error'], ['no_account', 'account_suspended', 'account_opens_panel'], true)) $code = 403;
    if ($r['error'] === 'merge_ambiguous' || str_starts_with($r['error'], 'create_failed:')) $code = 409;
    jsonResponse(['ok' => false, 'error' => $r['error']], $code);
}

$user = $r['user'];
$ttl = authBridgeTtl($cfg);
$token = authHandoffMint($db, (int)$user['id'], (int)$client['id'], 'in', $ttl, getClientIp($cfg));
authHandoffPrune($db);

jsonResponse([
    'ok' => true,
    'created' => (bool)$r['created'],
    'merged' => (bool)$r['merged'],
    'user' => ['id' => (int)$user['id'], 'username' => $user['username'], 'status' => $user['status']],
    'handoff' => [
        'token' => $token,
        'url' => apiAbsoluteBase($cfg) . '/?action=bridge&token=' . $token,
        'expires_in' => $ttl,
    ],
    'server_time' => time(),
]);
