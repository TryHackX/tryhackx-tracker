<?php
$rawBody = apiReadRawBody();
$client = apiAuthenticate($db, $cfg, 'v1/users/revoke', $rawBody);
apiRequireScope($client, 'users', 'shop');
if (!usersEnabled($cfg)) jsonResponse(['ok' => false, 'error' => 'users_disabled'], 503);

$payload = json_decode((string)$rawBody, true);
if (!is_array($payload)) jsonResponse(['ok' => false, 'error' => 'invalid_json'], 422);
$target = userApiTarget($db, $client, $payload);
if (isset($target['error'])) jsonResponse(['ok' => false, 'error' => $target['error']], (int)$target['status']);
$u = $target['user'];
$in = apiTextFields($payload, 'group', 'order_id');
$group = userGroupBySlug($db, $in['group']);
if (!$group) jsonResponse(['ok' => false, 'error' => 'group_not_found'], 404);
$orderId = $in['order_id'];

$why = userGroupNotForKeys($cfg, $group);
if ($why !== '' && ($orderId === '' || userGroupOpensPanel($group))) {
    jsonResponse(['ok' => false, 'error' => 'group_not_revocable', 'detail' => $why], 403);
}

$uid = (int)$u['id'];
$gid = (int)$group['id'];

if ($orderId === '') {
    $removed = userRevokeGroup($db, $uid, $gid);
    auditNote(['target_type' => 'user', 'target_id' => $u['username'], 'say' => $removed ? 'user.revoke' : 'user.revoke.none', 'with' => ['name' => $u['username'], 'group' => $group['slug']],
               'detail' => ['group' => $group['slug'], 'removed' => $removed]]);
    jsonResponse(['ok' => true, 'removed' => $removed, 'expires_at' => null, 'server_time' => time()]);
}

if (!userValidOrderId($orderId)) {
    jsonResponse(['ok' => false, 'error' => 'invalid_order_id'], 422);
}
$order = userOrderFind($db, (int)$client['id'], $orderId);
if ($order === null) jsonResponse(['ok' => false, 'error' => 'order_not_found'], 404);
if ((int)$order['user_id'] !== $uid || (int)$order['group_id'] !== $gid) {
    jsonResponse(['ok' => false, 'error' => 'order_mismatch',
                  'detail' => 'That order belongs to a different account or group.'], 409);
}

$done = userMembershipChange($db, $uid, function () use ($db, $client, $orderId, $order, $uid, $gid): ?array {
    $take = $db->prepare("UPDATE user_group_orders SET action = 'revoked' WHERE client_id = ? AND order_id = ? AND action = 'grant'");
    $take->execute([(int)$client['id'], $orderId]);
    if ($take->rowCount() !== 1) return null;

    $cur = userMembership($db, $uid, $gid);
    $removed = false;
    $restoredTo = null;
    $adjusted = false;
    if ($cur !== null) {
        $orderNew = $order['new_expires_at'];
        if ((string)$cur['expires_at'] === (string)$orderNew) {
            if (empty($order['prev_member'])) {
                $removed = userRevokeGroup($db, $uid, $gid);
            } else {
                $db->prepare("UPDATE user_group_members SET expires_at = ?, warned_at = NULL WHERE user_id = ? AND group_id = ?")
                   ->execute([$order['prev_expires_at'], $uid, $gid]);
                $restoredTo = $order['prev_expires_at'];
                $adjusted = true;
            }
        } elseif ($orderNew !== null && $cur['expires_at'] !== null) {
            $from = (!empty($order['prev_member']) && $order['prev_expires_at'] !== null)
                  ? strtotime((string)$order['prev_expires_at'])
                  : strtotime((string)$order['created_at']);
            $span = max(0, strtotime((string)$orderNew) - $from);
            $left = strtotime((string)$cur['expires_at']) - $span;
            if ($left <= time()) {
                $removed = userRevokeGroup($db, $uid, $gid);
            } else {
                $restoredTo = date('Y-m-d H:i:s', $left);
                $db->prepare("UPDATE user_group_members SET expires_at = ?, warned_at = NULL WHERE user_id = ? AND group_id = ?")
                   ->execute([$restoredTo, $uid, $gid]);
                $adjusted = true;
            }
        }
    }
    return ['removed' => $removed, 'back' => $restoredTo, 'adjusted' => $adjusted];
});
if ($done === null) {
    jsonResponse(['ok' => true, 'removed' => false, 'replayed' => true, 'order_id' => $orderId,
                  'order_state' => (string)(userOrderFind($db, (int)$client['id'], $orderId)['action'] ?? 'revoked'), 'expires_at' => null, 'server_time' => time()]);
}
['removed' => $removed, 'back' => $restoredTo, 'adjusted' => $adjusted] = $done;
userPermissionsForget($uid);

auditNote(['target_type' => 'user', 'target_id' => $u['username'],
           'say' => 'user.revoke.order.' . ($removed ? 'gone' : ($restoredTo !== null ? 'back' : 'kept')), 'with' => ['name' => $u['username'], 'group' => $group['slug'], 'order' => $orderId, 'until' => (string)$restoredTo],
           'detail' => ['group' => $group['slug'], 'order_id' => $orderId, 'removed' => $removed,
                        'expires_at' => $restoredTo, 'adjusted' => $adjusted]]);
jsonResponse(['ok' => true, 'removed' => $removed, 'adjusted' => $adjusted, 'expires_at' => $restoredTo,
              'order_id' => $orderId, 'order_state' => 'revoked', 'replayed' => false, 'server_time' => time()]);
