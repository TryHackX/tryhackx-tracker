<?php

function pmEnabled(array $cfg): bool
{
    return usersEnabled($cfg) && (($cfg['pm_enabled'] ?? '0') === '1');
}

function pmDefaultWho(array $cfg): string
{
    $v = (string)($cfg['pm_who'] ?? 'friends');
    return in_array($v, ['all', 'friends', 'nobody'], true) ? $v : 'friends';
}

function pmWhoFor(array $cfg, array $user): string
{
    $v = (string)($user['pm_who'] ?? '');
    return in_array($v, ['all', 'friends', 'nobody'], true) ? $v : pmDefaultWho($cfg);
}

function pmMaxPerDay(array $cfg): int { return max(1, min(1000, (int)($cfg['pm_max_per_day'] ?? 50) ?: 50)); }
function pmRatePerHour(array $cfg): int { return max(1, min(100000, (int)($cfg['rate_limit_pm'] ?? 240) ?: 240)); }
function pmMaxChars(array $cfg): int  { return max(200, min(20000, (int)($cfg['pm_max_chars'] ?? 4000) ?: 4000)); }

function pmLiveSeconds(array $cfg): int
{
    $v = (int)($cfg['pm_live_seconds'] ?? 0);
    return $v <= 0 ? 0 : max(2, min(60, $v));
}

function pmTypingEnabled(array $cfg): bool
{
    return pmLiveSeconds($cfg) > 0 && (($cfg['pm_typing_enabled'] ?? '0') === '1');
}

function pmArchiveReturns(array $cfg): bool
{
    return (string)($cfg['pm_archive_returns'] ?? '1') !== '0';
}

function pmTrashDays(array $cfg): int
{
    $v = $cfg['pm_trash_days'] ?? '30';
    return max(0, min(365, is_numeric($v) ? (int)$v : 30));
}

function pmMutedUntil(?array $user): ?string
{
    if (!$user) return null;
    $until = $user['pm_muted_until'] ?? null;
    if ($until === null || $until === '') return null;
    return strtotime((string)$until) > time() ? (string)$until : null;
}

function mutedRefusal(?array $user, array $cfg): ?array
{
    $raw = pmMutedUntil($user);
    if ($raw === null) return null;
    $until = moderationUntilText($raw, $user, $cfg);
    return ['success' => false, 'error' => 'muted', 'code' => 'muted', 'until' => $until,
            'message' => __($until === null ? 'js.err.muted_forever' : 'js.err.muted', ['until' => (string)$until])];
}

function pmTypingWindow(array $cfg): int { return max(4, min(20, pmLiveSeconds($cfg) * 2 + 2)); }

function pmTypingTouch(PDO $db, array $cfg, int $threadId, int $userId): void
{
    if (!pmTypingEnabled($cfg)) return;
    $db->prepare("INSERT INTO message_typing (thread_id, user_id, until)
                  VALUES (?, ?, NOW() + INTERVAL ? SECOND)
                  ON DUPLICATE KEY UPDATE until = VALUES(until)")
       ->execute([$threadId, $userId, pmTypingWindow($cfg)]);
}

function pmSomeoneTyping(PDO $db, array $cfg, int $threadId, int $otherId): bool
{
    if (!pmTypingEnabled($cfg)) return false;
    $st = $db->prepare("SELECT 1 FROM message_typing WHERE thread_id = ? AND user_id = ? AND until > NOW() LIMIT 1");
    $st->execute([$threadId, $otherId]);
    return (bool)$st->fetchColumn();
}

function pmTypingPrune(PDO $db): int
{
    $st = $db->prepare("DELETE FROM message_typing WHERE until < NOW() - INTERVAL 1 MINUTE LIMIT 500");
    $st->execute();
    return $st->rowCount();
}

function pmCanWrite(PDO $db, array $cfg, array $sender, ?array $target): array
{
    if (!pmEnabled($cfg)) return ['ok' => false, 'reason' => 'disabled'];
    if (!$target) return ['ok' => false, 'reason' => 'not_found'];
    $sid = (int)$sender['id'];
    $tid = (int)$target['id'];
    if ($sid === $tid) return ['ok' => false, 'reason' => 'self'];
    if (!userIsActive($target)) return ['ok' => false, 'reason' => 'not_found'];
    if (!userIdHasPermission($db, $cfg, $sid, 'pm.send')) return ['ok' => false, 'reason' => 'no_permission'];
    if (pmMutedUntil($sender) !== null) return ['ok' => false, 'reason' => 'muted'];
    $blockedBy = blockRow($db, $tid, $sid);
    if ($blockedBy !== null) return ['ok' => false, 'reason' => !empty($blockedBy['hide_profile']) ? 'not_found' : 'blocked'];
    if (blockRow($db, $sid, $tid) !== null) return ['ok' => false, 'reason' => 'you_blocked'];
    $who = pmWhoFor($cfg, $target);
    if ($who === 'nobody') return ['ok' => false, 'reason' => 'nobody'];
    if ($who === 'friends' && !areFriends($db, $sid, $tid)) return ['ok' => false, 'reason' => 'friends_only'];
    return ['ok' => true, 'reason' => ''];
}

function pmSentToday(PDO $db, int $userId): int
{
    $st = $db->prepare("SELECT COUNT(*) FROM user_messages WHERE sender_id = ? AND created_at >= CURDATE()");
    $st->execute([$userId]);
    return (int)$st->fetchColumn();
}

function pmThreadFor(PDO $db, int $a, int $b, bool $create = true): ?array
{
    $low = min($a, $b); $high = max($a, $b);
    $st = $db->prepare("SELECT * FROM message_threads WHERE u_low = ? AND u_high = ? LIMIT 1");
    $st->execute([$low, $high]);
    $t = $st->fetch(PDO::FETCH_ASSOC);
    if ($t) return $t;
    if (!$create) return null;
    $db->prepare("INSERT INTO message_threads (u_low, u_high) VALUES (?, ?) ON DUPLICATE KEY UPDATE u_low = VALUES(u_low)")->execute([$low, $high]);
    $st->execute([$low, $high]);
    return $st->fetch(PDO::FETCH_ASSOC) ?: null;
}

function pmInThread(array $thread, int $userId): bool
{
    return (int)$thread['u_low'] === $userId || (int)$thread['u_high'] === $userId;
}

function pmOtherId(array $thread, int $userId): int
{
    return (int)$thread['u_low'] === $userId ? (int)$thread['u_high'] : (int)$thread['u_low'];
}

function pmClearedCol(array $thread, int $userId): string
{
    return (int)$thread['u_low'] === $userId ? 'u_low_cleared_id' : 'u_high_cleared_id';
}

function pmClearedId(array $thread, int $userId): int
{
    return (int)($thread[pmClearedCol($thread, $userId)] ?? 0);
}

function pmClearedSql(string $t = 't'): string
{
    return "IF($t.u_low = ?, $t.u_low_cleared_id, $t.u_high_cleared_id)";
}

function pmSide(array $thread, int $userId): array
{
    $side = (int)$thread['u_low'] === $userId ? 'u_low' : 'u_high';
    return ['hidden' => $side . '_hidden', 'cleared' => $side . '_cleared_id',
            'upto' => $side . '_trash_upto', 'at' => $side . '_trashed_at'];
}

function pmTrashUpto(array $thread, int $userId): int
{
    return (int)($thread[pmSide($thread, $userId)['upto']] ?? 0);
}

function pmVisibleFrom(array $thread, int $userId): int
{
    return max(pmClearedId($thread, $userId), pmTrashUpto($thread, $userId));
}

function pmArchived(array $thread, int $userId): bool
{
    return (int)($thread[pmSide($thread, $userId)['hidden']] ?? 0) === 1;
}

function pmVisibleSql(string $t = 't'): string
{
    return "IF($t.u_low = ?, GREATEST($t.u_low_cleared_id, $t.u_low_trash_upto), GREATEST($t.u_high_cleared_id, $t.u_high_trash_upto))";
}

function pmTrashUptoSql(string $t = 't'): string
{
    return "IF($t.u_low = ?, $t.u_low_trash_upto, $t.u_high_trash_upto)";
}

function pmThreadState(PDO $db, array $cfg, array $thread, int $userId): array
{
    $cleared = pmClearedId($thread, $userId);
    $upto = pmTrashUpto($thread, $userId);
    $live = $db->prepare("SELECT 1 FROM user_messages WHERE thread_id = ? AND id > ? LIMIT 1");
    $live->execute([(int)$thread['id'], max($cleared, $upto)]);
    $hasLive = (bool)$live->fetchColumn();
    $inTrash = 0;
    if ($upto > $cleared) {
        $n = $db->prepare("SELECT COUNT(*) FROM user_messages WHERE thread_id = ? AND id > ? AND id <= ?");
        $n->execute([(int)$thread['id'], $cleared, $upto]);
        $inTrash = (int)$n->fetchColumn();
    }
    $at = $inTrash ? ($thread[pmSide($thread, $userId)['at']] ?? null) : null;
    $archived = pmArchived($thread, $userId);
    return [
        'place'      => $hasLive ? ($archived ? 'archive' : 'inbox') : ($inTrash ? 'trash' : 'none'),
        'archived'   => $archived,
        'live'       => $hasLive,
        'trash'      => $inTrash,
        'upto'       => $inTrash ? $upto : 0,
        'trashed_at' => $at !== null ? (string)$at : null,
        'until'      => pmTrashUntil($cfg, $at),
    ];
}

function pmTrashUntil(array $cfg, $at): ?string
{
    if ($at === null || $at === '' || ($ts = strtotime((string)$at)) === false) return null;
    return date('Y-m-d H:i:s', $ts + pmTrashDays($cfg) * 86400);
}

function pmHiddenDays(PDO $db): int
{
    return max(1, min(365, (int)(getSettings($db)['pm_hidden_days'] ?? 30) ?: 30));
}

function pmNotHiddenSql(PDO $db, string $otherCol): string
{
    return "(NOT EXISTS (SELECT 1 FROM user_blocks hb WHERE hb.user_id = $otherCol AND hb.blocked_id = ? AND hb.hide_profile = 1)
             OR EXISTS (SELECT 1 FROM user_messages hm WHERE hm.thread_id = t.id AND hm.sender_id = $otherCol
                           AND (hm.read_at IS NULL OR hm.read_at >= NOW() - INTERVAL " . pmHiddenDays($db) . " DAY)))";
}

function pmHiddenUntil(PDO $db, ?array $thread, int $userId, int $otherId): ?int
{
    if (!profileHiddenFrom($db, $otherId, $userId)) return null;
    if (!$thread) return 0;
    $st = $db->prepare("SELECT UNIX_TIMESTAMP(MAX(COALESCE(read_at, NOW()))) - UNIX_TIMESTAMP() FROM user_messages WHERE thread_id = ? AND sender_id = ?");
    $st->execute([(int)$thread['id'], $otherId]);
    $read = $st->fetchColumn();
    if ($read === null || $read === false) return 0;
    $left = (int)$read + pmHiddenDays($db) * 86400;
    return $left > 0 ? time() + $left : 0;
}

function pmPreview(string $body, string $format, int $max = 140): string
{
    $s = str_replace(["\r\n", "\r"], "\n", $body);
    if ($format !== 'markdown') {
        do {
            $s = preg_replace('/\[quote(?:=[^\]\n]*)?\](?:[^\[]++|\[(?!\/?quote\b))*+\[\/quote\]/iu', "\n", $s, -1, $n) ?? $s;
        } while ($n);
        $s = preg_replace('/\[(hide|postshide|spoiler)(?:=[^\]\n]*)?\].*?\[\/\1\]/isu', ' […] ', $s) ?? $s;
        $s = preg_replace('/\[(youtube|yt)(?:=[^\]\n]*)?\].*?\[\/\1\]/isu', ' YouTube ', $s) ?? $s;
        $s = str_replace('[*]', " \x01 ", $s);
    }
    if ($format !== 'bbcode') {
        $s = preg_replace('/^[ \t]*>(?!!).*$/mu', '', $s) ?? $s;
        $s = preg_replace('/\|\|[^|\n]++\|\||>![^\n]+?!</u', ' […] ', $s) ?? $s;
        $s = preg_replace('/^[ \t]*[-*+][ \t]+/mu', " \x01 ", $s) ?? $s;
    }
    $s = listDescStrip($s, $format);
    if ($s === '') $s = listDescStrip($body, $format);
    $s = str_replace("\x01", '-', trim($s, " \x01"));
    return mb_strlen($s) > $max ? rtrim(mb_substr($s, 0, $max - 1)) . '…' : $s;
}

function pmBoxCounts(PDO $db, int $userId): array
{
    $st = $db->prepare("SELECT COALESCE(SUM(x.live AND x.h = 0), 0) AS inbox, COALESCE(SUM(x.live AND x.h = 1), 0) AS archive,
                               COALESCE(SUM(x.tr), 0) AS trash,
                               COALESCE(SUM(IF(x.h = 0, x.unread, 0)), 0) AS unread_inbox,
                               COALESCE(SUM(IF(x.h = 1, x.unread, 0)), 0) AS unread_archive
                          FROM (SELECT IF(t.u_low = ?, t.u_low_hidden, t.u_high_hidden) AS h,
                                       EXISTS(SELECT 1 FROM user_messages m WHERE m.thread_id = t.id AND m.id > " . pmVisibleSql() . ") AS live,
                                       EXISTS(SELECT 1 FROM user_messages m WHERE m.thread_id = t.id
                                                 AND m.id > " . pmClearedSql() . " AND m.id <= " . pmTrashUptoSql() . ") AS tr,
                                       (SELECT COUNT(*) FROM user_messages m WHERE m.thread_id = t.id AND m.sender_id <> ?
                                                 AND m.read_at IS NULL AND m.id > " . pmVisibleSql() . ") AS unread
                                  FROM message_threads t
                                  JOIN users u ON u.id = IF(t.u_low = ?, t.u_high, t.u_low)
                                 WHERE (t.u_low = ? OR t.u_high = ?) AND " . pmNotHiddenSql($db, 'u.id') . ") x");
    $st->execute(array_fill(0, 10, $userId));
    $r = $st->fetch(PDO::FETCH_ASSOC) ?: [];
    $out = [];
    foreach (['inbox', 'archive', 'trash', 'unread_inbox', 'unread_archive'] as $k) $out[$k] = (int)($r[$k] ?? 0);
    return $out;
}

function pmUnreadCount(PDO $db, int $userId): int
{
    $st = $db->prepare("SELECT COUNT(*) FROM user_messages m
                          JOIN message_threads t ON t.id = m.thread_id
                          JOIN users u ON u.id = IF(t.u_low = ?, t.u_high, t.u_low)
                         WHERE m.sender_id <> ? AND m.read_at IS NULL
                           AND (t.u_low = ? OR t.u_high = ?)
                           AND m.id > " . pmVisibleSql() . "
                           AND " . pmNotHiddenSql($db, 'u.id'));
    $st->execute(array_fill(0, 6, $userId));
    return (int)$st->fetchColumn();
}

function pmUnreadCountFriends(PDO $db, int $userId): int
{
    $st = $db->prepare("SELECT COUNT(*) FROM user_messages m
                          JOIN message_threads t ON t.id = m.thread_id
                          JOIN users u ON u.id = IF(t.u_low = ?, t.u_high, t.u_low)
                         WHERE m.sender_id <> ? AND m.read_at IS NULL
                           AND (t.u_low = ? OR t.u_high = ?)
                           AND m.id > " . pmVisibleSql() . "
                           AND " . pmNotHiddenSql($db, 'u.id') . "
                           AND u.id IN (SELECT IF(f.user_id = ?, f.friend_id, f.user_id) FROM user_friends f
                                         WHERE f.status = 'accepted' AND (f.user_id = ? OR f.friend_id = ?))");
    $st->execute(array_fill(0, 9, $userId));
    return (int)$st->fetchColumn();
}

function pmInboxStamp(PDO $db, int $userId): string
{
    $one = $db->prepare("SELECT MAX(t.last_message_at) FROM message_threads t JOIN users u ON u.id = t.u_high
                          WHERE t.u_low = ? AND " . pmNotHiddenSql($db, 'u.id'));
    $one->execute([$userId, $userId]);
    $a = (string)($one->fetchColumn() ?: '');
    $two = $db->prepare("SELECT MAX(t.last_message_at) FROM message_threads t JOIN users u ON u.id = t.u_low
                          WHERE t.u_high = ? AND " . pmNotHiddenSql($db, 'u.id'));
    $two->execute([$userId, $userId]);
    $b = (string)($two->fetchColumn() ?: '');
    return $a > $b ? $a : $b;
}

function pmListThreads(PDO $db, int $userId, string $view, ?array $ids = null, int $limit = 200): array
{
    $limit = max(1, min(500, $limit));
    $in = '';
    if ($ids !== null) {
        if (!$ids) return [];
        $ids = array_values(array_map('intval', $ids));
        $in = ' AND t.id IN (' . implode(',', array_fill(0, count($ids), '?')) . ')';
    }
    $other = "u.username AS other_name, u.status AS other_status, u.banned_until AS other_until,
                       IF(EXISTS (SELECT 1 FROM user_blocks ob WHERE ob.user_id = u.id AND ob.blocked_id = ? AND ob.hide_profile = 1), '', u.avatar_sha) AS other_avatar_sha";
    if ($view === 'trash') {
        $st = $db->prepare("SELECT z.*, lm.body AS last_body, lm.body_format AS last_format, lm.sender_id AS last_sender, lm.created_at AS last_at
              FROM (SELECT t.id, IF(t.u_low = ?, t.u_high, t.u_low) AS other_id, $other,
                           IF(t.u_low = ?, t.u_low_trashed_at, t.u_high_trashed_at) AS trashed_at,
                           (SELECT MAX(m.id) FROM user_messages m WHERE m.thread_id = t.id
                                AND m.id > " . pmClearedSql() . " AND m.id <= " . pmTrashUptoSql() . ") AS last_id,
                           (SELECT COUNT(*) FROM user_messages m WHERE m.thread_id = t.id
                                AND m.id > " . pmClearedSql() . " AND m.id <= " . pmTrashUptoSql() . ") AS n
                      FROM message_threads t
                      JOIN users u ON u.id = IF(t.u_low = ?, t.u_high, t.u_low)
                     WHERE ((t.u_low = ? AND t.u_low_trash_upto > t.u_low_cleared_id)
                         OR (t.u_high = ? AND t.u_high_trash_upto > t.u_high_cleared_id))
                       AND " . pmNotHiddenSql($db, 'u.id') . $in . ") z
              JOIN user_messages lm ON lm.id = z.last_id
             ORDER BY z.trashed_at DESC, z.id DESC LIMIT " . $limit);
        $st->execute(array_merge(array_fill(0, 11, $userId), $ids ?? []));
        return $st->fetchAll(PDO::FETCH_ASSOC);
    }
    $archived = $view === 'archive' ? 1 : 0;
    $st = $db->prepare("SELECT z.*, lm.body AS last_body, lm.body_format AS last_format, lm.sender_id AS last_sender, lm.created_at AS last_at
          FROM (SELECT t.id, t.last_message_at, IF(t.u_low = ?, t.u_high, t.u_low) AS other_id, $other,
                       (SELECT MAX(m.id) FROM user_messages m WHERE m.thread_id = t.id AND m.id > " . pmVisibleSql() . ") AS last_id,
                       (SELECT COUNT(*) FROM user_messages m WHERE m.thread_id = t.id AND m.sender_id <> ? AND m.read_at IS NULL
                            AND m.id > " . pmVisibleSql() . ") AS unread
                  FROM message_threads t
                  JOIN users u ON u.id = IF(t.u_low = ?, t.u_high, t.u_low)
                 WHERE ((t.u_low = ? AND t.u_low_hidden = ?) OR (t.u_high = ? AND t.u_high_hidden = ?))
                   AND " . pmNotHiddenSql($db, 'u.id') . $in . ") z
          JOIN user_messages lm ON lm.id = z.last_id
         ORDER BY z.last_message_at DESC, z.id DESC LIMIT " . $limit);
    $st->execute(array_merge([$userId, $userId, $userId, $userId, $userId, $userId, $userId, $archived, $userId, $archived, $userId], $ids ?? []));
    return $st->fetchAll(PDO::FETCH_ASSOC);
}

function pmDeepSearchIds(PDO $db, int $userId, string $view, string $search): array
{
    $like = '%' . likeEscape($search) . '%';
    $listed = "JOIN message_threads t ON t.id = m.thread_id
               JOIN users u ON u.id = IF(t.u_low = ?, t.u_high, t.u_low) AND " . pmNotHiddenSql($db, 'u.id');
    if ($view === 'trash') {
        $st = $db->prepare("SELECT DISTINCT m.thread_id FROM user_messages m $listed
                             WHERE (t.u_low = ? OR t.u_high = ?) AND m.body LIKE ?
                               AND m.id > " . pmClearedSql() . " AND m.id <= " . pmTrashUptoSql() . "
                             LIMIT 200");
        $st->execute([$userId, $userId, $userId, $userId, $like, $userId, $userId]);
    } else {
        $st = $db->prepare("SELECT DISTINCT m.thread_id FROM user_messages m $listed
                             WHERE (t.u_low = ? OR t.u_high = ?) AND m.body LIKE ?
                               AND m.id > " . pmVisibleSql() . "
                             LIMIT 200");
        $st->execute([$userId, $userId, $userId, $userId, $like, $userId]);
    }
    return array_map('intval', $st->fetchAll(PDO::FETCH_COLUMN));
}

const PM_THREAD_PAGE = 50;

function pmThreadMessages(PDO $db, array $thread, int $userId, string $part, int $after = 0, int $limit = 500, int $before = 0): array
{
    $limit = max(1, min(500, $limit));
    $low = $part === 'trash' ? pmClearedId($thread, $userId) : pmVisibleFrom($thread, $userId);
    $args = [(int)$thread['id'], max($after, $low)];
    $where = "thread_id = ? AND id > ?";
    if ($part === 'trash') {
        $upto = pmTrashUpto($thread, $userId);
        if ($upto <= $args[1]) return [];
        $where .= " AND id <= ?";
        $args[] = $upto;
    }
    if ($after <= 0 && $before > 0) {
        $where .= " AND id < ?";
        $args[] = $before;
    }
    $dir = $after > 0 ? 'ASC' : 'DESC';
    $st = $db->prepare("SELECT id, sender_id, body, body_format, created_at, read_at, reported
                          FROM user_messages WHERE $where ORDER BY id $dir LIMIT " . $limit);
    $st->execute($args);
    $rows = $st->fetchAll(PDO::FETCH_ASSOC);
    return $after > 0 ? $rows : array_reverse($rows);
}

function pmMarkRead(PDO $db, array $thread, int $userId, string $part): int
{
    if ($part === 'trash') {
        $st = $db->prepare("UPDATE user_messages SET read_at = NOW()
                             WHERE thread_id = ? AND sender_id <> ? AND read_at IS NULL AND id > ? AND id <= ?");
        $st->execute([(int)$thread['id'], $userId, pmClearedId($thread, $userId), pmTrashUpto($thread, $userId)]);
        return $st->rowCount();
    }
    $st = $db->prepare("UPDATE user_messages SET read_at = NOW()
                         WHERE thread_id = ? AND sender_id <> ? AND read_at IS NULL AND id > ?");
    $st->execute([(int)$thread['id'], $userId, pmVisibleFrom($thread, $userId)]);
    return $st->rowCount();
}

function pmHasVisible(PDO $db, array $thread, int $userId): bool
{
    $st = $db->prepare("SELECT 1 FROM user_messages WHERE thread_id = ? AND id > ? LIMIT 1");
    $st->execute([(int)$thread['id'], pmVisibleFrom($thread, $userId)]);
    return (bool)$st->fetchColumn();
}

function pmThreadLocked(PDO $db, int $threadId): ?array
{
    $st = $db->prepare("SELECT * FROM message_threads WHERE id = ? FOR UPDATE");
    $st->execute([$threadId]);
    return $st->fetch(PDO::FETCH_ASSOC) ?: null;
}

function pmSetArchived(PDO $db, array $thread, int $userId, bool $on): bool
{
    $col = pmSide($thread, $userId)['hidden'];
    $st = $db->prepare("UPDATE message_threads SET `$col` = ? WHERE id = ? AND `$col` <> ?");
    $st->execute([$on ? 1 : 0, (int)$thread['id'], $on ? 1 : 0]);
    return $st->rowCount() > 0;
}

function pmTrash(PDO $db, array $cfg, array $thread, int $userId, ?int $upto = null): array
{
    $side = (int)$thread['u_low'] === $userId ? 'u_low' : 'u_high';
    $final = pmTrashDays($cfg) === 0;
    $own = !$db->inTransaction();
    if ($own) $db->beginTransaction();
    try {
        $t = pmThreadLocked($db, (int)$thread['id']);
        if (!$t) { if ($own) $db->commit(); return ['changed' => false, 'final' => $final, 'was' => 0, 'upto' => 0]; }
        $cleared = (int)$t[$side . '_cleared_id'];
        $was = (int)$t[$side . '_trash_upto'];
        $mx = $db->prepare("SELECT COALESCE(MAX(id), 0) FROM user_messages WHERE thread_id = ?");
        $mx->execute([(int)$t['id']]);
        $target = (int)$mx->fetchColumn();
        if ($upto !== null && $upto > 0) $target = min($target, $upto);
        if ($target <= max($cleared, $was)) {
            if ($own) $db->commit();
            return ['changed' => false, 'final' => $final, 'was' => $was, 'upto' => $was];
        }
        if ($final) {
            $db->prepare("UPDATE message_threads SET `{$side}_cleared_id` = GREATEST(`{$side}_cleared_id`, ?),
                                 `{$side}_trash_upto` = 0, `{$side}_trashed_at` = NULL WHERE id = ?")
               ->execute([$target, (int)$t['id']]);
            if ($own) $db->commit();
            return ['changed' => true, 'final' => true, 'was' => $was, 'upto' => 0];
        }
        $db->prepare("UPDATE message_threads SET `{$side}_trash_upto` = ?, `{$side}_trashed_at` = NOW() WHERE id = ?")
           ->execute([$target, (int)$t['id']]);
        if ($own) $db->commit();
        return ['changed' => true, 'final' => false, 'was' => $was, 'upto' => $target];
    } catch (\Throwable $e) {
        if ($own && $db->inTransaction()) $db->rollBack();
        throw $e;
    }
}

function pmRestore(PDO $db, array $thread, int $userId, ?int $to = null, ?int $from = null): array
{
    $side = (int)$thread['u_low'] === $userId ? 'u_low' : 'u_high';
    $own = !$db->inTransaction();
    if ($own) $db->beginTransaction();
    try {
        $t = pmThreadLocked($db, (int)$thread['id']);
        $place = $t && (int)$t[$side . '_hidden'] === 1 ? 'archive' : 'inbox';
        $was = $t ? (int)$t[$side . '_trash_upto'] : 0;
        if (!$t || $was === 0 || ($from !== null && $from !== $was)) {
            if ($own) $db->commit();
            return ['changed' => false, 'upto' => $was, 'was' => $was, 'place' => $place, 'stale' => $from !== null && $was !== (int)$from];
        }
        $cleared = (int)$t[$side . '_cleared_id'];
        $keep = ($to !== null && $to > $cleared && $to < $was) ? (int)$to : 0;
        $db->prepare("UPDATE message_threads SET `{$side}_trash_upto` = ?,
                             `{$side}_trashed_at` = IF(? = 0, NULL, `{$side}_trashed_at`) WHERE id = ?")
           ->execute([$keep, $keep, (int)$t['id']]);
        if ($own) $db->commit();
        return ['changed' => true, 'upto' => $keep, 'was' => $was, 'place' => $place, 'stale' => false];
    } catch (\Throwable $e) {
        if ($own && $db->inTransaction()) $db->rollBack();
        throw $e;
    }
}

function pmPurge(PDO $db, array $thread, int $userId): bool
{
    $side = (int)$thread['u_low'] === $userId ? 'u_low' : 'u_high';
    $st = $db->prepare("UPDATE message_threads SET `{$side}_cleared_id` = GREATEST(`{$side}_cleared_id`, `{$side}_trash_upto`),
                               `{$side}_trash_upto` = 0, `{$side}_trashed_at` = NULL
                         WHERE id = ? AND `{$side}_trash_upto` > 0");
    $st->execute([(int)$thread['id']]);
    return $st->rowCount() > 0;
}

function pmEmptyTrash(PDO $db, int $userId): int
{
    $n = 0;
    foreach (['u_low', 'u_high'] as $side) {
        $st = $db->prepare("UPDATE message_threads SET `{$side}_cleared_id` = GREATEST(`{$side}_cleared_id`, `{$side}_trash_upto`),
                                   `{$side}_trash_upto` = 0, `{$side}_trashed_at` = NULL
                             WHERE `$side` = ? AND `{$side}_trash_upto` > 0");
        $st->execute([$userId]);
        $n += $st->rowCount();
    }
    return $n;
}

function pmTrashPurgeExpired(PDO $db, array $cfg, ?int $now = null, int $batch = 500, int $maxBatches = 10): array
{
    $out = ['purged' => 0, 'batches' => 0];
    $batch = max(1, min(5000, $batch));
    $cut = date('Y-m-d H:i:s', ($now ?? time()) - pmTrashDays($cfg) * 86400);
    try {
        foreach (['u_low', 'u_high'] as $side) {
            for ($i = 0; $i < max(1, $maxBatches); $i++) {
                $st = $db->prepare("UPDATE message_threads SET `{$side}_cleared_id` = GREATEST(`{$side}_cleared_id`, `{$side}_trash_upto`),
                                           `{$side}_trash_upto` = 0, `{$side}_trashed_at` = NULL
                                     WHERE `{$side}_trashed_at` IS NOT NULL AND `{$side}_trashed_at` <= ?
                                     ORDER BY `{$side}_trashed_at` LIMIT " . $batch);
                $st->execute([$cut]);
                $n = $st->rowCount();
                $out['batches']++;
                $out['purged'] += $n;
                if ($n < $batch) break;
            }
        }
    } catch (\Throwable $e) {
    }
    return $out;
}

function pmReportKeepDays(array $cfg): int
{
    $v = $cfg['pm_report_keep_days'] ?? '180';
    return max(0, min(3650, is_numeric($v) ? (int)$v : 180));
}

function pmReportCopyDays(array $cfg): int { return 90; }

function pmReportsPrune(PDO $db, array $cfg, ?int $now = null, int $limit = 1000): int
{
    $db->prepare("UPDATE message_reports SET snapshot = NULL WHERE snapshot IS NOT NULL AND status = 'closed' AND handled_at < COALESCE(FROM_UNIXTIME(?), NOW()) - INTERVAL " . pmReportCopyDays($cfg) . " DAY LIMIT $limit")
       ->execute([$now]);
    $days = pmReportKeepDays($cfg);
    if ($days === 0) return 0;
    $st = $db->prepare("SELECT id, message_id FROM message_reports WHERE status = 'closed' AND handled_at < COALESCE(FROM_UNIXTIME(?), NOW()) - INTERVAL $days DAY ORDER BY id LIMIT $limit");
    $st->execute([$now]);
    $old = $st->fetchAll(PDO::FETCH_KEY_PAIR);
    if (!$old) return 0;
    $in = implode(',', array_fill(0, count($old), '?'));
    $db->beginTransaction();
    $db->prepare("DELETE FROM message_reports WHERE id IN ($in)")->execute(array_keys($old));
    $db->prepare("UPDATE user_messages m LEFT JOIN message_reports r ON r.message_id = m.id SET m.reported = 0 WHERE m.id IN ($in) AND r.id IS NULL")
       ->execute(array_values($old));
    $db->commit();
    return count($old);
}

function pmMessagesPrune(PDO $db, int $limit = 1000): int
{
    $gone = $db->query("SELECT m.id FROM message_threads t JOIN user_messages m ON m.thread_id = t.id AND m.id <= LEAST(t.u_low_cleared_id, t.u_high_cleared_id)
                         WHERE m.reported = 0 AND NOT EXISTS (SELECT 1 FROM message_reports r WHERE r.context_id = m.id) LIMIT $limit")->fetchAll(PDO::FETCH_COLUMN);
    if (!$gone) return 0;
    $in = implode(',', array_fill(0, count($gone), '?'));
    $db->prepare("DELETE FROM user_messages WHERE id IN ($in)")->execute($gone);
    return count($gone);
}

function pmAfterMessage(PDO $db, array $cfg, array $thread, int $senderId, bool $recipientHadVisible): void
{
    $writerCol = pmSide($thread, $senderId)['hidden'];
    $readerCol = pmSide($thread, pmOtherId($thread, $senderId))['hidden'];
    $back = (pmArchiveReturns($cfg) || !$recipientHadVisible) ? 1 : 0;
    $db->prepare("UPDATE message_threads SET last_message_at = NOW(), `$writerCol` = 0,
                         `$readerCol` = IF(? = 1, 0, `$readerCol`) WHERE id = ?")
       ->execute([$back, (int)$thread['id']]);
}

function pmRenderBody(string $body, string $format, array $cfg, bool $signedIn = true, ?PDO $db = null): string
{
    return richtextRenderIn('message', $db, $body, $format, $cfg, $signedIn);
}
