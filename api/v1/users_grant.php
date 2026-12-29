<?php
$rawBody = apiReadRawBody();
$client = apiAuthenticate($db, $cfg, 'v1/users/grant', $rawBody);
apiRequireScope($client, 'users', 'shop');
if (!usersEnabled($cfg)) jsonResponse(['ok' => false, 'error' => 'users_disabled'], 503);

$payload = json_decode((string)$rawBody, true);
if (!is_array($payload)) jsonResponse(['ok' => false, 'error' => 'invalid_json'], 422);

$target = userApiTarget($db, $client, $payload);
if (isset($target['error'])) jsonResponse(['ok' => false, 'error' => $target['error']], (int)$target['status']);
$u = $target['user'];
$in = apiTextFields($payload, 'group', 'order_id', 'until', 'duration', 'note');
$group = userGroupBySlug($db, $in['group']);
if (!$group) jsonResponse(['ok' => false, 'error' => 'group_not_found'], 404);
if ($group['slug'] === 'guest') jsonResponse(['ok' => false, 'error' => 'group_not_grantable'], 422);

$why = userGroupNotForKeys($cfg, $group);
if ($why !== '') jsonResponse(['ok' => false, 'error' => 'group_not_grantable', 'detail' => $why], 403);

$uid = (int)$u['id'];
$gid = (int)$group['id'];
$clientId = (int)$client['id'];
$orderId = $in['order_id'];
if ($orderId !== '' && !userValidOrderId($orderId)) {
    jsonResponse(['ok' => false, 'error' => 'invalid_order_id',
                  'detail' => 'An order id is printable text, at most 64 characters.'], 422);
}

$replay = function (array $row) use ($uid, $gid): never {
    if ((int)$row['user_id'] !== $uid || (int)$row['group_id'] !== $gid) {
        jsonResponse(['ok' => false, 'error' => 'order_mismatch',
                      'detail' => 'That order id was used for a different account or group. Give every item of an order an id of its own.'], 409);
    }
    auditNote(['target_type' => 'user', 'target_id' => (string)$row['user_id'],
               'say' => 'user.grant.replayed', 'with' => ['order' => $row['order_id']],
               'detail' => ['order_id' => $row['order_id'], 'action' => $row['action']]]);
    jsonResponse(['ok' => true, 'user_id' => (int)$row['user_id'], 'group_id' => (int)$row['group_id'],
                  'previous_expires_at' => $row['prev_expires_at'], 'expires_at' => $row['new_expires_at'],
                  'order_id' => $row['order_id'], 'order_state' => $row['action'], 'replayed' => true,
                  'server_time' => time()]);
};
$until = $in['until'];
if (preg_match('/^\d{4}-\d{2}-\d{2}$/', $until)) $until .= ' 23:59:59';
$untilAt = $until !== '' ? strtotime($until) : 0;
if ($until !== '' && ($untilAt === false || $untilAt <= time())) jsonResponse(['ok' => false, 'error' => 'invalid_until'], 422);
$durationCode = $until !== '' ? '' : ($in['duration'] !== '' ? $in['duration'] : 'permanent');
if ($until === '' && !isset(USER_DURATIONS[$durationCode])) jsonResponse(['ok' => false, 'error' => 'invalid_duration', 'allowed' => array_keys(USER_DURATIONS)], 422);
$note = mb_substr($in['note'], 0, 255);

$done = userMembershipChange($db, $uid, function () use ($db, $client, $clientId, $orderId, $uid, $gid, $until, $untilAt, $durationCode, $note, $payload): array {
    $seen = $orderId !== '' ? userOrderFind($db, $clientId, $orderId) : null;
    if ($seen !== null) return ['seen' => $seen];

    $before = userMembership($db, $uid, $gid);
    $prevExpires = $before['expires_at'] ?? null;
    if ($until !== '' && $before !== null && $prevExpires === null && empty($payload['force'])) return ['permanent' => true];
    $expiresAt = $until !== '' ? date('Y-m-d H:i:s', $untilAt) : userDurationExpiry($db, $uid, $gid, $durationCode);

    if ($orderId !== '' && !userOrderClaim($db, [
        'client_id' => $clientId, 'order_id' => $orderId, 'user_id' => $uid, 'group_id' => $gid,
        'action' => 'grant', 'duration' => $durationCode, 'until' => $until !== '' ? $expiresAt : null,
        'prev_member' => $before !== null, 'prev_expires_at' => $prevExpires, 'new_expires_at' => $expiresAt,
    ])) return ['seen' => null];
    userGrantGroup($db, $uid, $gid, $expiresAt, 'api:' . $client['label'], $note);
    return ['before' => $prevExpires, 'until' => $expiresAt];
});
if (isset($done['permanent'])) {
    jsonResponse(['ok' => false, 'error' => 'would_shorten_permanent',
                  'detail' => 'This membership is permanent. Send "force": true to replace it with an end date.'], 409);
}
if (array_key_exists('seen', $done)) $replay($done['seen'] ?? userOrderFind($db, $clientId, $orderId));
[$prevExpires, $expiresAt] = [$done['before'], $done['until']];
if (!empty($payload['email'])) {
    $uLang = recipientLang($cfg, $u);
    userNotifyMail($db, $cfg, $u, langFor($uLang, 'mail.group_granted_subject', ['site' => $cfg['site_name'] ?? 'Tracker', 'group' => $group['name']]),
        userGrantSentence($cfg, $u, null, $expiresAt, $note, true), ['lang' => $uLang]);
}

$eff = userGrantEffective($db, $cfg, $u);
auditNote([
    'target_type' => 'user', 'target_id' => $u['username'], 'say' => array_merge([$expiresAt !== null ? 'user.grant' : 'user.grant.forever'], $orderId !== '' ? ['user.order'] : []),
    'with' => ['name' => $u['username'], 'group' => $group['slug'], 'until' => (string)$expiresAt, 'order' => $orderId],
    'detail' => ['group' => $group['slug'], 'order_id' => $orderId, 'duration' => $durationCode,
                 'previous_expires_at' => $prevExpires, 'expires_at' => $expiresAt,
                 'effective' => $eff['effective'], 'reason' => $eff['reason']],
]);
jsonResponse(['ok' => true, 'user_id' => $uid, 'group' => $group['slug'],
              'previous_expires_at' => $prevExpires, 'expires_at' => $expiresAt,
              'effective' => $eff['effective'], 'reason' => $eff['reason'],
              'order_id' => $orderId !== '' ? $orderId : null, 'replayed' => false,
              'server_time' => time()]);
