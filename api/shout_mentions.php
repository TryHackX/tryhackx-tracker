<?php
$me = currentUser($db);
$for = strInput($_GET, 'for') === 'comment' ? 'comment' : 'shout';
if ($for === 'comment') {
    if (!commentsEnabled($cfg)) jsonResponse(['error' => 'disabled'], 403);
    if (!$me) jsonResponse(['error' => 'login_required'], 401);
    if (!commentMayPost($db, $cfg, $me)['ok']) jsonResponse(['error' => 'no_permission'], 403);
} else {
    if (!shoutEnabled($cfg)) jsonResponse(['error' => 'disabled'], 403);
    if (!$me) jsonResponse(['error' => 'login_required'], 401);
    if (!userCan($db, $cfg, 'shout.post')) jsonResponse(['error' => 'no_permission'], 403);
}

if (session_status() === PHP_SESSION_ACTIVE) session_write_close();
header('Cache-Control: private, no-store');

if (!rateLimitAllow('shoutmention', ipBucket(getClientIp($cfg)), 90, 60)) {
    jsonResponse(['error' => 'rate_limit', 'retry_after' => 60], 429);
}

$q = trim(strInput($_GET, 'q'));
if (mb_strlen($q) < 2 || !preg_match('/^[A-Za-z0-9_.-]{2,32}$/', $q)) {
    jsonResponse(['success' => true, 'names' => []]);
}

$uid = (int)$me['id'];
$wrote = $for === 'comment' ? "SELECT 1 FROM hash_comments w WHERE w.user_id = u.id AND w.status = 'visible'" : 'SELECT 1 FROM shouts w WHERE w.user_id = u.id AND w.deleted_at IS NULL';
$st = $db->prepare("SELECT u.username FROM users u
                     WHERE " . userActiveSql('u') . " AND u.username LIKE ?
                       AND (u.profile_listed = 1 OR EXISTS ($wrote)
                            OR EXISTS (SELECT 1 FROM user_friends f WHERE f.status = 'accepted' AND f.user_id = u.id AND f.friend_id = ?)
                            OR EXISTS (SELECT 1 FROM user_friends f WHERE f.status = 'accepted' AND f.friend_id = u.id AND f.user_id = ?))
                       AND NOT EXISTS (SELECT 1 FROM user_blocks b WHERE b.user_id = u.id AND b.blocked_id = ? AND b.hide_profile = 1)
                       AND NOT EXISTS (SELECT 1 FROM user_blocks b WHERE b.user_id = ? AND b.blocked_id = u.id)
                     ORDER BY u.username ASC LIMIT 8");
$st->execute([likeEscape($q) . '%', $uid, $uid, $uid, $uid]);

jsonResponse(['success' => true, 'names' => array_map('strval', $st->fetchAll(PDO::FETCH_COLUMN))]);
