<?php

function commentNotifyPrefs(?array $user): array
{
    $v = (int)($user['comment_notify'] ?? COMMENT_NOTIFY_ALL);
    $out = [];
    foreach (COMMENT_NOTIFY_KEYS as $k => $bit) $out[$k] = ($v & $bit) !== 0;
    return $out;
}

function commentPrefsRequest(PDO $db, array $cfg, ?array $me, array $input, bool $post): array
{
    $uid = (int)($me['id'] ?? 0);
    if (!commentsEnabled($cfg)) return commentFail(404, 'disabled');
    if ($uid <= 0) return commentFail(401, 'login');
    if ($post) {
        if (!verifyCsrfToken($input['csrf_token'] ?? null)) return ['status' => 403, 'body' => csrfRefusal()];
        $v = (int)($me['comment_notify'] ?? COMMENT_NOTIFY_ALL);
        $any = false;
        foreach (COMMENT_NOTIFY_KEYS as $k => $bit) {
            if (!array_key_exists($k, $input)) continue;
            $any = true;
            $v = !empty($input[$k]) ? ($v | $bit) : ($v & ~$bit);
        }
        if (!$any) return commentFail(400, 'nothing_to_change');
        $v &= COMMENT_NOTIFY_ALL;
        $db->prepare("UPDATE users SET comment_notify = ? WHERE id = ?")->execute([$v, $uid]);
        $me['comment_notify'] = $v;
    }
    return ['status' => 200, 'body' => ['success' => true, 'prefs' => commentNotifyPrefs($me)]];
}

function commentForgetAccount(PDO $db, int $userId, array $cfg): array
{
    $out = ['comments' => 0, 'comment_tombstones' => 0, 'comment_stamps' => 0, 'comment_quotes' => 0];
    $st = $db->prepare("SELECT id, info_hash FROM hash_comments WHERE user_id = ? FOR UPDATE");
    $st->execute([$userId]);
    $theirs = $st->fetchAll(PDO::FETCH_ASSOC);
    if ($theirs) $out['comment_quotes'] = commentNotifyFollow($db, $cfg, $theirs, 'forgotten');
    $keep = commentAccountTombstones($db, $userId);
    if ($keep) {
        $in = implode(',', array_fill(0, count($keep), '?'));
        $st = $db->prepare("UPDATE hash_comments SET status = 'deleted', body = '', user_id = NULL, guest_tag = NULL, ip_bucket = NULL,
                                   edited_at = NULL, edited_by = NULL, deleted_at = COALESCE(deleted_at, NOW())
                             WHERE id IN ($in) AND user_id = ?");
        $st->execute(array_merge($keep, [$userId]));
        $out['comment_tombstones'] = $st->rowCount();
    }
    $st = $db->prepare("DELETE FROM hash_comments WHERE user_id = ?");
    $st->execute([$userId]);
    $out['comments'] = $st->rowCount();
    foreach (['edited_by', 'deleted_by', 'approved_by'] as $col) {
        $st = $db->prepare("UPDATE hash_comments SET `$col` = NULL WHERE `$col` = ?");
        $st->execute([$userId]);
        $out['comment_stamps'] += $st->rowCount();
    }
    return $out;
}

function commentAccountTombstones(PDO $db, int $userId): array
{
    if ($userId <= 0) return [];
    $st = $db->prepare("SELECT DISTINCT info_hash, COALESCE(root_id, id) AS thread FROM hash_comments WHERE user_id = ?");
    $st->execute([$userId]);
    $keep = [];
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $t) {
        $q = $db->prepare("SELECT id, parent_id, user_id, status FROM hash_comments WHERE info_hash = ? AND (id = ? OR root_id = ?) ORDER BY id DESC");
        $q->execute([(string)$t['info_hash'], (int)$t['thread'], (int)$t['thread']]);
        $rows = $q->fetchAll(PDO::FETCH_ASSOC);
        $below = [];
        foreach ($rows as $r) {
            $id = (int)$r['id'];
            $theirs = $r['user_id'] !== null && (int)$r['user_id'] === $userId;
            $survives = !$theirs && in_array((string)$r['status'], ['visible', 'pending'], true);
            if ($theirs && !empty($below[$id])) $keep[] = $id;
            $p = (int)($r['parent_id'] ?? 0);
            if ($p > 0 && ($survives || !empty($below[$id]))) $below[$p] = true;
        }
    }
    sort($keep);
    return array_values(array_unique($keep));
}
