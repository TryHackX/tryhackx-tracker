<?php
if (!directoryEnabled($cfg)) jsonResponse(['error' => 'directory_disabled'], 404);

$me = currentUser($db);
if (!$me) jsonResponse(['error' => 'login_required'], 401);
if (!userIdHasPermission($db, $cfg, (int)$me['id'], 'directory.view')) jsonResponse(['error' => 'no_permission'], 403);

if (session_status() === PHP_SESSION_ACTIVE) session_write_close();
header('Cache-Control: private, no-store');

$uid     = (int)$me['id'];
$page    = max(1, (int)($_GET['page'] ?? 1));
$perPage = max(1, min(100, (int)($_GET['per_page'] ?? 30)));
$search  = trim(strInput($_GET, 'search'));
$sort    = strInput($_GET, 'sort', 'name:asc');

$where  = [userActiveSql('u'), "u.profile_listed = 1"];
$params = [];
if ($search !== '') {
    $where[] = 'u.username LIKE ?';
    $params[] = '%' . likeEscape($search) . '%';
}
$where[] = "NOT EXISTS (SELECT 1 FROM user_blocks b WHERE b.user_id = u.id AND b.blocked_id = ? AND b.hide_profile = 1)";
$params[] = $uid;
$where[] = "NOT EXISTS (SELECT 1 FROM user_blocks b2 WHERE b2.user_id = ? AND b2.blocked_id = u.id)";
$params[] = $uid;
$w = 'WHERE ' . implode(' AND ', $where);

$cnt = $db->prepare("SELECT COUNT(*) FROM users u $w");
$cnt->execute($params);
$total = (int)$cnt->fetchColumn();
$pages = max(1, (int)ceil($total / $perPage));
$page  = min($page, $pages);

$sortKey = $sort;
$ORDER = [
    'name:asc'   => 'u.username ASC',
    'name:desc'  => 'u.username DESC',
    'since:desc' => 'u.created_at DESC, u.username ASC',
    'since:asc'  => 'u.created_at ASC, u.username ASC',
];
$order = $ORDER[$sortKey] ?? $ORDER['name:asc'];

$st = $db->prepare("SELECT u.id, u.username, u.avatar_sha, u.created_at FROM users u $w
                     ORDER BY $order LIMIT ? OFFSET ?");
$i = 1;
foreach ($params as $v) $st->bindValue($i++, $v, PDO::PARAM_STR);
$st->bindValue($i++, $perPage, PDO::PARAM_INT);
$st->bindValue($i, ($page - 1) * $perPage, PDO::PARAM_INT);
$st->execute();
$rows = $st->fetchAll(PDO::FETCH_ASSOC);

$states = [];
if ($rows && friendsEnabled($cfg)) {
    $ids = array_map(static fn($r) => (int)$r['id'], $rows);
    $in = implode(',', array_fill(0, count($ids), '?'));
    $q = $db->prepare("SELECT user_id, friend_id, status FROM user_friends
                        WHERE (user_id = ? AND friend_id IN ($in)) OR (friend_id = ? AND user_id IN ($in))");
    $q->execute(array_merge([$uid], $ids, [$uid], $ids));
    foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $f) {
        $other = (int)$f['user_id'] === $uid ? (int)$f['friend_id'] : (int)$f['user_id'];
        $states[$other] = $f['status'] === 'accepted' ? 'friends'
                        : ((int)$f['user_id'] === $uid ? 'following' : 'follower');
    }
}

$base = getBaseUrl();
jsonResponse([
    'success'  => true,
    'rows'     => array_map(static fn($r) => [
        'username' => (string)$r['username'],
        'avatar'   => userAvatarField($r, 32, $base, $cfg),
        'since'    => substr((string)$r['created_at'], 0, 10),
        'state'    => $states[(int)$r['id']] ?? 'none',
        'self'     => (int)$r['id'] === $uid,
    ], $rows),
    'total'    => $total,
    'page'     => $page,
    'pages'    => $pages,
    'per_page' => $perPage,
    'may_friend' => friendsEnabled($cfg) && userCan($db, $cfg, 'friends.use'),
    'may_message' => pmEnabled($cfg) && userCan($db, $cfg, 'pm.send'),
]);
