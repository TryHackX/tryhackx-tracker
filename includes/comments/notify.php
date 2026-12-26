<?php

const COMMENT_PARTICIPANTS_MAX = 50;
const COMMENT_NOTIFY_MINE    = 1;
const COMMENT_NOTIFY_DESC    = 2;
const COMMENT_NOTIFY_THREAD  = 4;
const COMMENT_NOTIFY_MENTION = 8;
const COMMENT_NOTIFY_REPLY   = 16;
const COMMENT_NOTIFY_ALL     = 31;

const COMMENT_NOTIFY_KEYS    = ['mine' => COMMENT_NOTIFY_MINE, 'desc' => COMMENT_NOTIFY_DESC,
                                'thread' => COMMENT_NOTIFY_THREAD, 'mention' => COMMENT_NOTIFY_MENTION,
                                'reply' => COMMENT_NOTIFY_REPLY];

function commentNotifyNew(PDO $db, array $cfg, array $row): array
{
    if (($row['status'] ?? '') !== 'visible' || !commentsEnabled($cfg)) return [];
    $hash = (string)$row['info_hash'];
    $author = $row['user_id'] === null ? 0 : (int)$row['user_id'];
    $id = (int)$row['id'];
    $why = [];
    $parentId = (int)($row['parent_id'] ?? 0);
    if ($parentId > 0) {
        $st = $db->prepare("SELECT user_id FROM hash_comments WHERE id = ? AND info_hash = ? AND status = 'visible' LIMIT 1");
        $st->execute([$parentId, $hash]);
        $pa = (int)($st->fetchColumn() ?: 0);
        if ($pa > 0) $why[$pa]['reply'] = true;
    }
    foreach (commentMentionIds($db, (string)$row['body'], $author) as $m) $why[(int)$m]['mention'] = true;
    try {
        $st = $db->prepare("SELECT submitter_id FROM whitelist WHERE info_hash = ? LIMIT 1");
        $st->execute([$hash]);
        $reg = (int)($st->fetchColumn() ?: 0);
        if ($reg > 0) $why[$reg]['mine'] = true;
    } catch (\Throwable $e) {}
    $rec = contentRecordFor($db, $hash);
    if ($rec !== null && ($rec['content_status'] ?? '') === 'approved' && !empty($rec['content_user_id'])) {
        $why[(int)$rec['content_user_id']]['desc'] = true;
    }
    $cap = COMMENT_PARTICIPANTS_MAX;
    $st = $db->prepare("SELECT user_id FROM hash_comments WHERE info_hash = ? AND status = 'visible' AND user_id IS NOT NULL AND id < ?
                         GROUP BY user_id ORDER BY MAX(id) DESC LIMIT $cap");
    $st->execute([$hash, $id]);
    foreach ($st->fetchAll(PDO::FETCH_COLUMN) as $p) { $p = (int)$p; if ($p > 0) $why[$p]['thread'] = true; }
    unset($why[$author], $why[0]);
    if (!$why) return [];

    $ids = array_keys($why);
    $in = implode(',', array_fill(0, count($ids), '?'));
    $st = $db->prepare("SELECT id, username, language, status, comment_notify FROM users WHERE id IN ($in)");
    $st->execute($ids);
    $users = [];
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $u) $users[(int)$u['id']] = $u;
    $blocked = blockedBetween($db, $author, $ids);
    $authorName = '';
    if ($author > 0) {
        $st = $db->prepare("SELECT username FROM users WHERE id = ?");
        $st->execute([$author]);
        $authorName = (string)($st->fetchColumn() ?: '');
    }
    $who = $authorName !== '' ? $authorName : null;
    $torrent = commentTorrentName($db, $hash);
    $excerpts = [];
    $link = commentLink($hash, $id);
    $bit = ['reply' => COMMENT_NOTIFY_REPLY, 'mention' => COMMENT_NOTIFY_MENTION, 'mine' => COMMENT_NOTIFY_MINE,
            'desc' => COMMENT_NOTIFY_DESC, 'thread' => COMMENT_NOTIFY_THREAD];
    $told = [];
    foreach ($why as $uid => $reasons) {
        $u = $users[$uid] ?? null;
        if ($u === null || !userIsActive($u) || isset($blocked[$uid])) continue;
        $on = (int)($u['comment_notify'] ?? COMMENT_NOTIFY_ALL);
        $reason = null;
        foreach ($bit as $r => $b) {
            if (isset($reasons[$r]) && ($on & $b) !== 0) { $reason = $r; break; }
        }
        if ($reason === null) continue;
        if (!commentCan($db, $cfg, $u, 'comment.view')) continue;
        $type = $reason === 'mention' ? 'comment_mention' : ($reason === 'reply' ? 'comment_reply' : 'comment');
        if ($type === 'comment') {
            $st = $db->prepare("SELECT 1 FROM user_notifications WHERE user_id = ? AND read_at IS NULL AND type = 'comment'
                                   AND link LIKE ? LIMIT 1");
            $st->execute([$uid, '?action=search&hash=' . $hash . '#%']);
            if ($st->fetchColumn()) continue;
        }
        $lang = recipientLang($cfg, $u);
        $name = $who ?? langFor($lang, 'notify.comment_guest');
        $key = 'notify.comment_' . $reason;
        $excerpts[$lang] ??= commentExcerpt((string)$row['body'], COMMENT_EXCERPT, langFor($lang, 'comment.image_word'));
        if (commentAfterwards(fn () => userNotify($db, $uid, $type, langFor($lang, $key, ['user' => $name, 'name' => $torrent]),
                                                  langFor($lang, 'notify.comment_body', ['text' => $excerpts[$lang]]), $link))) $told[$uid] = $type;
    }
    return $told;
}

function commentUnreadCounts(PDO $db, int $userId): array
{
    $zero = ['comment' => 0, 'comment_mention' => 0, 'comment_reply' => 0];
    if ($userId <= 0) return $zero;
    try {
        $st = $db->prepare("SELECT COUNT(*) AS n, COALESCE(SUM(type = 'comment_mention'), 0) AS m, COALESCE(SUM(type = 'comment_reply'), 0) AS r
                              FROM user_notifications WHERE user_id = ? AND read_at IS NULL AND type IN ('comment','comment_mention','comment_reply')");
        $st->execute([$userId]);
        $r = $st->fetch(PDO::FETCH_ASSOC) ?: [];
        return ['comment' => (int)($r['n'] ?? 0), 'comment_mention' => (int)($r['m'] ?? 0), 'comment_reply' => (int)($r['r'] ?? 0)];
    } catch (\Throwable $e) {
        return $zero;
    }
}

function commentNotifyMentions(PDO $db, array $cfg, array $row, array $ids): array
{
    $author = $row['user_id'] === null ? 0 : (int)$row['user_id'];
    $told = [];
    foreach (array_unique(array_map('intval', $ids)) as $uid) {
        if ($uid <= 0 || $uid === $author) continue;
        $u = userFindById($db, $uid);
        if ($u === null || !userIsActive($u)) continue;
        if (((int)($u['comment_notify'] ?? COMMENT_NOTIFY_ALL) & COMMENT_NOTIFY_MENTION) === 0) continue;
        if (blockRow($db, $uid, $author) !== null || blockRow($db, $author, $uid) !== null) continue;
        if (!commentCan($db, $cfg, $u, 'comment.view')) continue;
        $lang = recipientLang($cfg, $u);
        $st = $db->prepare("SELECT username FROM users WHERE id = ?");
        $st->execute([$author]);
        $name = (string)($st->fetchColumn() ?: langFor($lang, 'notify.comment_guest'));
        if (commentAfterwards(fn () => userNotify($db, $uid, 'comment_mention', langFor($lang, 'notify.comment_mention', ['user' => $name, 'name' => commentTorrentName($db, (string)$row['info_hash'])]),
                   langFor($lang, 'notify.comment_body', ['text' => commentExcerpt((string)$row['body'], COMMENT_EXCERPT, langFor($lang, 'comment.image_word'))]), commentLink((string)$row['info_hash'], (int)$row['id'])))) $told[$uid] = 'comment_mention';
    }
    return $told;
}

function commentNotifyFollow(PDO $db, array $cfg, array $comments, string $what, string $newBody = ''): int
{
    if (!in_array($what, ['edited', 'deleted', 'forgotten'], true)) return 0;
    $hashOf = [];
    foreach ($comments as $c) {
        $id = (int)($c['id'] ?? 0);
        $hash = strtolower((string)($c['info_hash'] ?? ''));
        if ($id > 0 && preg_match('/^[0-9a-f]{40}$/', $hash)) $hashOf[commentLink($hash, $id)] = $hash;
    }
    if (!$hashOf) return 0;
    $names = [];
    $changed = 0;
    try {
        foreach (array_chunk(array_keys($hashOf), 200) as $chunk) {
            $in = implode(',', array_fill(0, count($chunk), '?'));
            $st = $db->prepare("SELECT n.id, n.user_id, n.link, u.language FROM user_notifications n
                                  LEFT JOIN users u ON u.id = n.user_id
                                 WHERE n.link IN ($in) AND n.type IN ('comment', 'comment_reply', 'comment_mention')");
            $st->execute($chunk);
            $groups = [];
            foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
                $lang = recipientLang($cfg, ['id' => (int)$r['user_id'], 'language' => $r['language']]);
                $hash = $what === 'forgotten' ? ($hashOf[(string)$r['link']] ?? '') : '';
                $groups[$lang . '|' . $hash][] = (int)$r['id'];
            }
            foreach ($groups as $k => $nids) {
                [$lang, $hash] = explode('|', $k, 2);
                $ph = implode(',', array_fill(0, count($nids), '?'));
                if ($what === 'forgotten') {
                    $names[$hash] ??= commentTorrentName($db, $hash);
                    $up = $db->prepare("UPDATE user_notifications SET title = ?, body = ? WHERE id IN ($ph)");
                    $up->execute(array_merge([mb_substr(langFor($lang, 'notify.comment_gone', ['name' => $names[$hash]]), 0, 190),
                                              langFor($lang, 'notify.comment_body_gone')], $nids));
                } else {
                    $body = $what === 'edited'
                        ? langFor($lang, 'notify.comment_body', ['text' => commentExcerpt($newBody, COMMENT_EXCERPT, langFor($lang, 'comment.image_word'))])
                        : langFor($lang, 'notify.comment_body_gone');
                    $up = $db->prepare("UPDATE user_notifications SET body = ? WHERE id IN ($ph)");
                    $up->execute(array_merge([$body], $nids));
                }
                $changed += $up->rowCount();
            }
        }
    } catch (\Throwable $e) {
        if ($what === 'forgotten') throw $e;
        error_log('[comments] the notifications quoting a comment (' . $what . '): ' . $e->getMessage());
    }
    return $changed;
}
