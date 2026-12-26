<?php
$rawBody = apiReadRawBody();
$client = apiAuthenticate($db, $cfg, 'v1/users/lookup', $rawBody);
apiRequireScope($client, 'users', 'shop');
if (!usersEnabled($cfg)) jsonResponse(['ok' => false, 'error' => 'users_disabled'], 503);

$payload = json_decode((string)$rawBody, true);
if (!is_array($payload)) jsonResponse(['ok' => false, 'error' => 'invalid_json'], 422);
$in = apiTextFields($payload, 'login', 'user_id', 'external_id');
if ($in['login'] === '' && (int)$in['user_id'] <= 0 && $in['external_id'] === '') {
    jsonResponse(['ok' => false, 'error' => 'login_required'], 422);
}
$target = userApiTarget($db, $client, $payload);
auditNote(['target_type' => 'user', 'target_id' => '', 'say' => 'api.lookup.none', 'detail' => ['by' => array_keys(array_filter($in))]]);
if (($target['error'] ?? '') === 'user_not_found') jsonResponse(['ok' => true, 'found' => false, 'server_time' => time()]);
if (isset($target['error'])) jsonResponse(['ok' => false, 'error' => $target['error']], (int)$target['status']);
$u = $target['user'];
if ($client['scope'] === 'shop') {
    if ((int)$in['user_id'] > 0) {
        $mine = $db->prepare("SELECT 1 FROM user_group_orders WHERE user_id = ? AND client_id = ? LIMIT 1");
        $mine->execute([(int)$u['id'], (int)$client['id']]);
        if (!$mine->fetchColumn()) jsonResponse(['ok' => true, 'found' => false, 'server_time' => time()]);
    }
    if (mb_strtolower($in['login']) !== mb_strtolower((string)$u['email'])) $u['email'] = null;
}

auditNote(['target_id' => $u['username'], 'say' => 'api.lookup', 'with' => ['name' => $u['username']]]);
$eff = userGrantEffective($db, $cfg, $u);
$groups = userGroupsForPartner($db, (int)$u['id']);
jsonResponse([
    'ok' => true, 'found' => true,
    'user' => ['id' => (int)$u['id'], 'username' => $u['username'], 'email' => $u['email'],
               'status' => $u['status'], 'created_at' => $u['created_at']],
    'groups' => $groups,
    'effective' => $eff['effective'], 'reason' => $eff['reason'],
    'server_time' => time(),
]);
