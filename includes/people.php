<?php
require_once __DIR__ . '/antispam.php';
require_once __DIR__ . '/moderation.php';
require_once __DIR__ . '/messages.php';

function friendsEnabled(array $cfg): bool
{
    return usersEnabled($cfg) && (($cfg['friends_enabled'] ?? '0') === '1');
}

function directoryEnabled(array $cfg): bool
{
    return usersEnabled($cfg) && (($cfg['directory_enabled'] ?? '0') === '1');
}

function friendState(PDO $db, int $me, int $them): string
{
    if ($me <= 0 || $them <= 0 || $me === $them) return 'none';
    $st = $db->prepare("SELECT user_id, friend_id, status FROM user_friends
                         WHERE (user_id = ? AND friend_id = ?) OR (user_id = ? AND friend_id = ?)");
    $st->execute([$me, $them, $them, $me]);
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
        if ($r['status'] === 'accepted') return 'friends';
        return (int)$r['user_id'] === $me ? 'following' : 'follower';
    }
    return 'none';
}

function areFriends(PDO $db, int $a, int $b): bool
{
    if ($a <= 0 || $b <= 0 || $a === $b) return false;
    $st = $db->prepare("SELECT 1 FROM user_friends
                         WHERE status = 'accepted'
                           AND ((user_id = ? AND friend_id = ?) OR (user_id = ? AND friend_id = ?)) LIMIT 1");
    $st->execute([$a, $b, $b, $a]);
    return (bool)$st->fetchColumn();
}

function friendRequestUnread(PDO $db, int $toId, int $fromId): bool
{
    if ($toId <= 0 || $fromId <= 0) return false;
    try {
        $st = $db->prepare("SELECT 1 FROM user_notifications
                             WHERE user_id = ? AND read_at IS NULL AND type = 'friend_request' AND sender_id = ? LIMIT 1");
        $st->execute([$toId, $fromId]);
        return (bool)$st->fetchColumn();
    } catch (\Throwable $e) {
        return false;
    }
}

function friendRequestAnswered(PDO $db, int $toId, int $fromId): void
{
    $db->prepare("UPDATE user_notifications SET read_at = NOW() WHERE user_id = ? AND read_at IS NULL AND type = 'friend_request' AND sender_id = ?")
       ->execute([$toId, $fromId]);
}

function blockRow(PDO $db, int $owner, int $other): ?array
{
    if ($owner <= 0 || $other <= 0) return null;
    $st = $db->prepare("SELECT * FROM user_blocks WHERE user_id = ? AND blocked_id = ? LIMIT 1");
    $st->execute([$owner, $other]);
    $r = $st->fetch(PDO::FETCH_ASSOC);
    return $r ?: null;
}

function blockedBy(PDO $db, int $uid): array
{
    if ($uid <= 0) return [];
    $st = $db->prepare("SELECT blocked_id FROM user_blocks WHERE user_id = ?");
    $st->execute([$uid]);
    return array_map('intval', $st->fetchAll(PDO::FETCH_COLUMN));
}

function blockedBetween(PDO $db, int $uid, array $ids): array
{
    if ($uid <= 0 || !$ids) return [];
    $in = implode(',', array_fill(0, count($ids), '?'));
    $st = $db->prepare("SELECT blocked_id FROM user_blocks WHERE user_id = ? AND blocked_id IN ($in)
                        UNION SELECT user_id FROM user_blocks WHERE blocked_id = ? AND user_id IN ($in)");
    $st->execute(array_merge([$uid], $ids, [$uid], $ids));
    return array_fill_keys(array_map('intval', $st->fetchAll(PDO::FETCH_COLUMN)), true);
}

function profileHiddenFrom(PDO $db, int $ownerId, int $viewerId): bool
{
    $b = blockRow($db, $ownerId, $viewerId);
    return $b !== null && (int)$b['hide_profile'] === 1;
}

function peopleContext(PDO $db, array $cfg, ?array $viewer): array
{
    $signed = $viewer !== null;
    $pm = pmEnabled($cfg);
    return [
        'pm'            => $pm,
        'friends'       => friendsEnabled($cfg),
        'directory'     => directoryEnabled($cfg),
        'may_message'   => $pm && $signed && userCan($db, $cfg, 'pm.send'),
        'may_report'    => $pm && $signed && userCan($db, $cfg, 'pm.report'),
        'may_friend'    => friendsEnabled($cfg) && $signed && userCan($db, $cfg, 'friends.use'),
        'may_directory' => directoryEnabled($cfg) && $signed && userCan($db, $cfg, 'directory.view'),
        'who_default'   => pmDefaultWho($cfg),
        'max_chars'     => pmMaxChars($cfg),
        'max_per_day'   => pmMaxPerDay($cfg),
        'typing'        => pmTypingEnabled($cfg),
        'unread'        => ($pm && $signed) ? pmUnreadCount($db, (int)$viewer['id']) : 0,
        'trash_days'      => pmTrashDays($cfg),
        'archive_returns' => pmArchiveReturns($cfg),
    ];
}
