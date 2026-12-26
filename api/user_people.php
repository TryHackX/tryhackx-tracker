<?php
if (!usersEnabled($cfg)) jsonResponse(['error' => 'accounts_disabled'], 404);

$me = currentUser($db);
if (!$me) jsonResponse(['error' => 'login_required'], 401);
$uid = (int)$me['id'];

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $input = readJsonBody();
    requireCsrf($input['csrf_token'] ?? null);
    userRateSpend('people', $uid);
    $op   = (string)($input['op'] ?? '');
    $name = trim((string)($input['user'] ?? ''));
    if (!userValidUsername($name)) jsonResponse(['error' => 'not_found'], 404);
    $them = userFindByLogin($db, $name);
    $undo = in_array($op, ['unfollow', 'decline', 'unblock', 'block_hide'], true);
    if (!$them || (!$undo && !userIsActive($them))) jsonResponse(['error' => 'not_found'], 404);
    $tid = (int)$them['id'];
    if ($tid === $uid) jsonResponse(['error' => 'self'], 400);

    $friendOps = ['follow', 'unfollow', 'accept', 'decline'];
    if (in_array($op, $friendOps, true)) {
        if (!friendsEnabled($cfg)) jsonResponse(['error' => 'friends_disabled'], 404);
        if (!userCan($db, $cfg, 'friends.use')) jsonResponse(['error' => 'no_permission'], 403);
    }

    $tellThem = static function (string $type) use ($db, $cfg, $them, $tid, $uid, $me): void {
        userNotify($db, $tid, $type, langFor(recipientLang($cfg, $them), 'notify.' . $type, ['user' => $me['username']]), '', null, $uid);
    };

    switch ($op) {
        case 'follow':
            $theirBlock = blockRow($db, $tid, $uid);
            if ($theirBlock !== null && !empty($theirBlock['hide_profile'])) jsonResponse(['error' => 'not_found'], 404);
            if ($theirBlock !== null || blockRow($db, $uid, $tid) !== null) {
                jsonResponse(['error' => 'blocked'], 403);
            }
            $st = $db->prepare("UPDATE user_friends SET status = 'accepted', accepted_at = NOW()
                                 WHERE user_id = ? AND friend_id = ? AND status = 'pending'");
            $st->execute([$tid, $uid]);
            if ($st->rowCount() === 1) {
                friendRequestAnswered($db, $uid, $tid);
                $tellThem('friend_accepted');
                jsonResponse(['success' => true, 'state' => 'friends']);
            }
            if (areFriends($db, $uid, $tid)) jsonResponse(['success' => true, 'state' => 'friends']);
            $ins = $db->prepare("INSERT IGNORE INTO user_friends (user_id, friend_id, status) VALUES (?, ?, 'pending')");
            $ins->execute([$uid, $tid]);
            if ($ins->rowCount() === 1 && !friendRequestUnread($db, $tid, $uid)) {
                $tellThem('friend_request');
            }
            jsonResponse(['success' => true, 'state' => friendState($db, $uid, $tid)]);

        case 'unfollow':
            $db->prepare("DELETE FROM user_friends WHERE (user_id = ? AND friend_id = ?) OR (user_id = ? AND friend_id = ?)")
               ->execute([$uid, $tid, $tid, $uid]);
            jsonResponse(['success' => true, 'state' => 'none']);

        case 'accept':
            $st = $db->prepare("UPDATE user_friends SET status = 'accepted', accepted_at = NOW()
                                 WHERE user_id = ? AND friend_id = ? AND status = 'pending'");
            $st->execute([$tid, $uid]);
            if ($st->rowCount() !== 1) jsonResponse(['error' => 'not_found'], 404);
            friendRequestAnswered($db, $uid, $tid);
            $tellThem('friend_accepted');
            jsonResponse(['success' => true, 'state' => 'friends']);

        case 'decline':
            $db->prepare("DELETE FROM user_friends WHERE user_id = ? AND friend_id = ? AND status = 'pending'")
               ->execute([$tid, $uid]);
            friendRequestAnswered($db, $uid, $tid);
            jsonResponse(['success' => true, 'state' => friendState($db, $uid, $tid)]);

        case 'block':
            $hide = !empty($input['hide_profile']) && $input['hide_profile'] !== '0' && $input['hide_profile'] !== 'false';
            $db->prepare("INSERT INTO user_blocks (user_id, blocked_id, hide_profile) VALUES (?, ?, ?) ON DUPLICATE KEY UPDATE hide_profile = VALUES(hide_profile)")
               ->execute([$uid, $tid, $hide ? 1 : 0]);
            $db->prepare("DELETE FROM user_friends WHERE (user_id = ? AND friend_id = ?) OR (user_id = ? AND friend_id = ?)")
               ->execute([$uid, $tid, $tid, $uid]);
            friendRequestAnswered($db, $uid, $tid);
            jsonResponse(['success' => true, 'blocked' => true, 'hide_profile' => $hide]);

        case 'block_hide':
            $hide = !empty($input['value']) && $input['value'] !== '0' && $input['value'] !== 'false';
            $st = $db->prepare("UPDATE user_blocks SET hide_profile = ? WHERE user_id = ? AND blocked_id = ?");
            $st->execute([$hide ? 1 : 0, $uid, $tid]);
            jsonResponse(['success' => true, 'hide_profile' => $hide]);

        case 'unblock':
            $db->prepare("DELETE FROM user_blocks WHERE user_id = ? AND blocked_id = ?")->execute([$uid, $tid]);
            jsonResponse(['success' => true, 'blocked' => false]);
    }
    jsonResponse(['error' => 'unknown_op'], 400);
}

if (session_status() === PHP_SESSION_ACTIVE) session_write_close();
header('Cache-Control: private, no-store');

$view   = strInput($_GET, 'view', 'friends');
$search = trim(strInput($_GET, 'search'));
$like   = '%' . likeEscape($search) . '%';

$active = ' AND ' . userActiveSql('u');
$tabs = [
    'friends'  => ["user_friends f JOIN users u ON u.id = IF(f.user_id = ?, f.friend_id, f.user_id)
                     WHERE (f.user_id = ? OR f.friend_id = ?) AND f.status = 'accepted'" . $active, [$uid, $uid, $uid], 'f.accepted_at'],
    'pending'  => ["user_friends f JOIN users u ON u.id = f.friend_id WHERE f.user_id = ? AND f.status = 'pending'" . $active, [$uid], 'f.created_at'],
    'incoming' => ["user_friends f JOIN users u ON u.id = f.user_id WHERE f.friend_id = ? AND f.status = 'pending'" . $active, [$uid], 'f.created_at'],
    'blocks'   => ["user_blocks b JOIN users u ON u.id = b.blocked_id WHERE b.user_id = ?", [$uid], 'b.created_at'],
];
if (!isset($tabs[$view])) $view = 'friends';
[$from, $params, $when] = $tabs[$view];
$sql = "SELECT u.id, u.username, u.avatar_sha, u.created_at, u.status, u.banned_until, $when AS since"
     . ($view === 'blocks' ? ', b.hide_profile' : '') . " FROM $from";
if ($search !== '') { $sql .= " AND u.username LIKE ?"; $params[] = $like; }
$sql .= " ORDER BY u.username ASC LIMIT 500";
$st = $db->prepare($sql);
$st->execute($params);

$base = getBaseUrl();
$rows = array_map(static fn($r) => [
    'username'     => (string)$r['username'],
    'avatar'       => userAvatarField($r, 32, $base, $cfg),
    'since'        => (string)($r['since'] ?? ''),
    'since_time'   => userDisplayAt($r['since'] ?? null, $me, $cfg),
    'suspended'    => !userIsActive($r),
    'hide_profile' => isset($r['hide_profile']) ? ((int)$r['hide_profile'] === 1) : null,
], $st->fetchAll(PDO::FETCH_ASSOC));

$counts = [];
foreach ($tabs as $tab => [$from, $args]) {
    $q = $db->prepare("SELECT COUNT(*) FROM $from");
    $q->execute($args);
    $counts[$tab] = (int)$q->fetchColumn();
}
jsonResponse([
    'success' => true,
    'view'    => $view,
    'rows'    => $rows,
    'counts'  => $counts,
    'friends_enabled' => friendsEnabled($cfg),
    'may_message' => pmEnabled($cfg) && userCan($db, $cfg, 'pm.send'),
]);
