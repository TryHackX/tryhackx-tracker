<?php

function commentCan(PDO $db, array $cfg, ?array $me, string $perm): bool
{
    if (!commentsEnabled($cfg)) return false;
    $uid = (int)($me['id'] ?? 0);
    if ($uid > 0) return userIdHasPermission($db, $cfg, $uid, $perm);
    $p = userEffectivePermissions($db, null, $cfg);
    return !empty($p[$perm]);
}

function commentReaderCan(PDO $db, array $cfg, ?array $me, string $perm): bool
{
    $uid = (int)($me['id'] ?? 0);
    if ($uid > 0) return userIdHasPermission($db, $cfg, $uid, $perm);
    if (!usersEnabled($cfg)) return userLegacyDefault($perm);
    $p = userEffectivePermissions($db, null, $cfg);
    return !empty($p[$perm]);
}

function commentHashVisible(PDO $db, array $cfg, ?array $me, string $hash): bool
{
    if (!preg_match('/^[0-9a-f]{40}$/', $hash)) return false;
    if (!indexEnabled($cfg) || ($cfg['index_search_enabled'] ?? '1') !== '1') return false;
    if (!commentReaderCan($db, $cfg, $me, 'index.browse')) return false;
    $st = $db->prepare("SELECT info_hash, name FROM index_hashes WHERE info_hash = ? LIMIT 1");
    $st->execute([$hash]);
    $row = $st->fetch(PDO::FETCH_ASSOC);
    if ($row && !indexHiddenRows($db, $cfg, [$row])) return true;
    if (!commentReaderCan($db, $cfg, $me, 'whitelist.view') || ($cfg['index_search_include_whitelist'] ?? '1') !== '1') return false;
    $st = $db->prepare("SELECT 1 FROM whitelist WHERE info_hash = ? AND " . WL_SERVED_SQL . " LIMIT 1");
    $st->execute([$hash]);
    return (bool)$st->fetchColumn();
}

function commentCaptchaReady(array $cfg): bool
{
    return captchaConfigured($cfg);
}

function commentMayPost(PDO $db, array $cfg, ?array $me): array
{
    $no = static fn(string $r, ?string $until = null): array => ['ok' => false, 'reason' => $r, 'until' => $until];
    if (!commentsEnabled($cfg)) return $no('disabled');
    $uid = (int)($me['id'] ?? 0);
    if (!commentCan($db, $cfg, $me, 'comment.view') || !commentCan($db, $cfg, $me, 'comment.post')) {
        return $no($uid > 0 ? 'no_permission' : 'login');
    }
    if ($uid <= 0) {
        return commentCaptchaReady($cfg) ? ['ok' => true, 'reason' => '', 'until' => null] : $no('guest_captcha');
    }
    $until = pmMutedUntil($me);
    if ($until !== null) return $no('muted', $until);
    return ['ok' => true, 'reason' => '', 'until' => null];
}

function commentWriterMayLink(array $cfg, ?array $me): bool
{
    return commentLinksOn($cfg) && (int)($me['id'] ?? 0) > 0;
}

function commentImagesMayUse(PDO $db, array $cfg, ?array $me): bool
{
    if ((int)($me['id'] ?? 0) <= 0 || !commentsEnabled($cfg) || commentImagesMax($cfg) === 0) return false;
    if (!commentImagesUploadOn($cfg) && !commentImagesLinksOn($cfg)) return false;
    return commentCan($db, $cfg, $me, 'comment.images');
}

function commentImagesMayUpload(PDO $db, array $cfg, ?array $me): bool
{
    return commentImagesUploadOn($cfg) && commentImagesMayUse($db, $cfg, $me);
}

function commentMayReply(PDO $db, array $cfg, ?array $me, ?array $gate = null): array
{
    $gate = $gate ?? commentMayPost($db, $cfg, $me);
    if (!$gate['ok']) return ['ok' => false, 'reason' => (string)$gate['reason'], 'until' => $gate['until'] ?? null];
    if (commentsReplyDepth($cfg) <= 0) return ['ok' => false, 'reason' => 'replies_off', 'until' => null];
    if (!commentCan($db, $cfg, $me, 'comment.reply')) return ['ok' => false, 'reason' => 'no_reply', 'until' => null];
    return ['ok' => true, 'reason' => '', 'until' => null];
}

function commentReplyTarget(PDO $db, array $cfg, ?array $me, string $hash, int $parentId, ?array $gate = null): array
{
    $may = commentMayReply($db, $cfg, $me, $gate);
    if (!$may['ok']) return ['ok' => false, 'status' => 403, 'error' => (string)$may['reason'], 'vars' => []];
    $row = $parentId > 0 ? commentRow($db, $parentId) : null;
    if ($row === null || (string)$row['info_hash'] !== $hash) return ['ok' => false, 'status' => 404, 'error' => 'parent_gone', 'vars' => []];
    if ((string)$row['status'] === 'deleted') return ['ok' => false, 'status' => 409, 'error' => 'parent_gone', 'vars' => []];
    if ((string)$row['status'] !== 'visible') return ['ok' => false, 'status' => 409, 'error' => 'parent_pending', 'vars' => []];
    $writer = (int)($me['id'] ?? 0);
    $author = (int)($row['user_id'] ?? 0);
    if ($writer > 0 && $author > 0 && $author !== $writer) {
        $bl = $db->prepare("SELECT 1 FROM user_blocks WHERE user_id = ? AND blocked_id = ? LIMIT 1");
        $bl->execute([$author, $writer]);
        if ($bl->fetchColumn()) return ['ok' => false, 'status' => 403, 'error' => 'reply_blocked', 'vars' => []];
    }
    $max = commentsReplyDepth($cfg);
    if ((int)($row['depth'] ?? 0) + 1 > $max) return ['ok' => false, 'status' => 409, 'error' => 'too_deep', 'vars' => ['max' => $max]];
    return ['ok' => true, 'row' => $row];
}

function commentEditRight(PDO $db, array $cfg, ?array $me, array $row): string
{
    $uid = (int)($me['id'] ?? 0);
    if ($uid <= 0 || ($row['status'] ?? '') === 'deleted') return 'no_permission';
    if (commentCan($db, $cfg, $me, 'comment.moderate')) return '';
    $own = $row['user_id'] !== null && (int)$row['user_id'] === $uid;
    if (!$own || ($row['status'] ?? '') !== 'visible' || !commentCan($db, $cfg, $me, 'comment.edit_own')) return 'no_permission';
    $gate = commentMayPost($db, $cfg, $me);
    if (!$gate['ok']) return $gate['reason'] === 'muted' ? 'muted' : 'no_permission';
    $win = commentEditMinutes($cfg) * 60;
    if ($win <= 0) return 'no_permission';
    return (int)($row['age_s'] ?? PHP_INT_MAX) < $win ? '' : 'too_late';
}

function commentDeleteRight(PDO $db, array $cfg, ?array $me, array $row): array
{
    $uid = (int)($me['id'] ?? 0);
    if ($uid <= 0 || ($row['status'] ?? '') === 'deleted') return ['right' => '', 'error' => 'no_permission'];
    $own = $row['user_id'] !== null && (int)$row['user_id'] === $uid;
    if (commentCan($db, $cfg, $me, 'comment.moderate')) return ['right' => $own ? 'own' : 'any', 'error' => ''];
    if (!$own || !commentCan($db, $cfg, $me, 'comment.delete_own')) return ['right' => '', 'error' => 'no_permission'];
    $win = commentDeleteOwnMinutes($cfg) * 60;
    if ($win > 0 && (int)($row['age_s'] ?? PHP_INT_MAX) >= $win) return ['right' => '', 'error' => 'too_late'];
    return ['right' => 'own', 'error' => ''];
}
