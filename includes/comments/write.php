<?php

function commentGuestTag(string $ip, array $cfg, ?int $at = null): string
{
    $bucket = ipBucket($ip);
    $key = 'comment-guest|' . (string)($cfg['hmac_secret'] ?? '') . '|' . (defined('ADMIN_PASSWORD_HASH') ? ADMIN_PASSWORD_HASH : '')
         . '|' . (defined('DB_PASS') ? DB_PASS : '') . '|' . (defined('DB_NAME') ? DB_NAME : '') . '|' . dirname(__DIR__);
    return substr(hash_hmac('sha256', gmdate('Y-m-d', $at ?? time()) . '|' . $bucket, $key), 0, 4);
}

function commentFloodCheck(PDO $db, array $cfg, ?array $me, string $ip, array $input, string $action = 'post', array $opts = [], ?array &$ticket = null): ?array
{
    $uid = (int)($me['id'] ?? 0);
    $guest = $uid <= 0;
    $session = session_status() === PHP_SESSION_ACTIVE;
    $ticket = null;
    $words = is_string($input['body'] ?? null) ? writtenText((string)$input['body']) : '';
    $t = antispamCheck($db, $cfg, 'comment', antispamSubject($me, $ip), $action === 'post' ? $words : null,
                       ['mode' => $action === 'post' ? 'write' : 'edit', 'input' => $input, 'verify' => $opts['verify'] ?? null]);
    if (!$t['ok']) return ['status' => (int)$t['status'], 'error' => (string)$t['body']['error'], 'body' => $t['body']];
    $key = $guest ? 'g' . ipBucket($ip) : 'u' . $uid;
    if (!rateLimitAllow('comment', $key, commentRatePerHour($cfg), 3600)) {
        antispamRelease($db, $t['ticket']);
        return ['status' => 429, 'error' => 'rate_limit', 'retry_after' => 3600];
    }
    if ($action === 'post' && !$guest && $session) addCaptchaPoints($cfg, 'comment');
    $ticket = $t['ticket'];
    return null;
}

function commentFloodAnswer(array $flood): array
{
    if (isset($flood['body']) && is_array($flood['body'])) return ['status' => (int)$flood['status'], 'body' => $flood['body']];
    $extra = $flood;
    unset($extra['status'], $extra['error'], $extra['body']);
    return commentFail((int)$flood['status'], (string)$flood['error'], [], $extra);
}

function commentFail(int $status, string $code, array $vars = [], array $extra = []): array
{
    return ['status' => $status, 'body' => ['success' => false, 'error' => $code, 'message' => __('api.comment.' . $code, $vars)] + $extra];
}

function commentRefuse(int $status, string $why, ?array $me, array $cfg): array
{
    return $why === 'muted' ? ['status' => 403, 'body' => mutedRefusal($me, $cfg)] : commentFail($status, $why);
}

function commentBodyFrom(array $input, array $cfg): array
{
    $raw = $input['body'] ?? '';
    if (!is_string($raw)) return ['fail' => commentFail(400, 'invalid')];
    if (strlen($raw) > COMMENT_RAW_BYTES) return ['fail' => commentFail(413, 'too_long_source', ['max' => commentSourceCap($cfg)])];
    if (!mb_check_encoding($raw, 'UTF-8')) return ['fail' => commentFail(400, 'bad_encoding')];
    return ['clean' => writtenText($raw)];
}

function commentPostRequest(PDO $db, array $cfg, ?array $me, array $input, string $ip = '', array $opts = []): array
{
    if (!verifyCsrfToken($input['csrf_token'] ?? null)) return ['status' => 403, 'body' => csrfRefusal()];
    if (!commentsEnabled($cfg)) return commentFail(404, 'disabled');
    $hash = strtolower(trim((string)($input['hash'] ?? '')));
    if (!preg_match('/^[0-9a-f]{40}$/', $hash)) return commentFail(400, 'bad_hash');
    if (!commentHashVisible($db, $cfg, $me, $hash)) return commentFail(404, 'not_found');
    $gate = commentMayPost($db, $cfg, $me);
    if (!$gate['ok']) {
        return commentRefuse(['disabled' => 404, 'login' => 401][$gate['reason']] ?? 403, $gate['reason'], $me, $cfg);
    }
    $parent = null;
    $rawParent = $input['parent'] ?? null;
    if ($rawParent !== null && $rawParent !== '' && $rawParent !== 0 && $rawParent !== '0') {
        if (!is_int($rawParent) && !(is_string($rawParent) && ctype_digit($rawParent))) return commentFail(400, 'parent_gone');
        $t = commentReplyTarget($db, $cfg, $me, $hash, (int)$rawParent, $gate);
        if (!$t['ok']) return commentFail((int)$t['status'], (string)$t['error'], (array)($t['vars'] ?? []));
        $parent = $t['row'];
    }
    $b = commentBodyFrom($input, $cfg);
    if (isset($b['fail'])) return $b['fail'];
    $clean = $b['clean'];
    if ($clean === '') return commentFail(400, 'empty');
    $ticket = null;
    $flood = commentFloodCheck($db, $cfg, $me, $ip, $input, 'post', $opts, $ticket);
    if ($flood !== null) return commentFloodAnswer($flood);
    $imgRules = commentImageRules($db, $cfg, $me);
    $bad = commentProblem($clean, $cfg, commentWriterMayLink($cfg, $me), $imgRules);
    if ($bad !== null) {
        antispamRelease($db, $ticket);
        return commentFail(400, $bad['code'], $bad['vars']);
    }
    if (imagesStrangers($db, $cfg, $clean, [(int)($me['id'] ?? 0)])) {
        antispamRelease($db, $ticket);
        return commentFail(400, 'image_not_yours');
    }
    if ($imgRules !== null) $clean = imagesRemoteSettle($db, $cfg, $clean);

    $uid = (int)($me['id'] ?? 0);
    $guest = $uid <= 0;
    $status = $guest && commentGuestReview($cfg) ? 'pending' : 'visible';
    $parentId = $parent !== null ? (int)$parent['id'] : null;
    $rootId = $parent !== null ? ((int)($parent['root_id'] ?? 0) ?: (int)$parent['id']) : null;
    $depth = $parent !== null ? (int)($parent['depth'] ?? 0) + 1 : 0;
    $own = $parent !== null && !$db->inTransaction();
    if ($own) $db->beginTransaction();
    try {
        if ($parent !== null) {
            $lk = $db->prepare("SELECT status FROM hash_comments WHERE id = ? AND info_hash = ? FOR UPDATE");
            $lk->execute([$parentId, $hash]);
            if ((string)$lk->fetchColumn() !== 'visible') {
                if ($own) $db->rollBack();
                antispamRelease($db, $ticket);
                return commentFail(409, 'parent_gone');
            }
        }
        $db->prepare("INSERT INTO hash_comments (info_hash, parent_id, root_id, depth, user_id, guest_tag, body, body_format, status, ip_bucket)
                      VALUES (?, ?, ?, ?, ?, ?, ?, 'bbcode', ?, ?)")
           ->execute([$hash, $parentId, $rootId, $depth, $guest ? null : $uid, $guest ? commentGuestTag($ip, $cfg) : null, $clean, $status,
                      $guest ? mb_substr(ipBucket($ip), 0, 45) : null]);
        $id = (int)$db->lastInsertId();
        if ($own) $db->commit();
    } catch (\Throwable $e) {
        if ($own && $db->inTransaction()) $db->rollBack();
        throw $e;
    }
    commentAfterwards(fn () => imagesRefsTouch($db, $cfg, 'cm', (string)$id));
    $row = commentRow($db, $id);
    if ($row === null) return commentFail(500, 'failed');
    if ($status === 'visible') commentAfterwards(fn () => commentNotifyNew($db, $cfg, $row));
    $shaped = commentShape($db, $cfg, $me, [$row]);
    return ['status' => 200, 'body' => [
        'success' => true,
        'comment' => $shaped[0] ?? null,
        'pending' => $status === 'pending',
        'count'   => commentCount($db, $hash),
        'message' => __('api.comment.' . ($parent !== null ? 'replied' : 'posted') . ($status === 'pending' ? '_pending' : '')),
    ]];
}

function commentEditSourceRequest(PDO $db, array $cfg, ?array $me, int $id): array
{
    if (!commentsEnabled($cfg)) return commentFail(404, 'disabled');
    $row = commentRow($db, $id);
    if ($row === null || $row['status'] === 'deleted' || !commentHashVisible($db, $cfg, $me, (string)$row['info_hash'])) return commentFail(404, 'not_found');
    $why = commentEditRight($db, $cfg, $me, $row);
    if ($why !== '') return commentRefuse(403, $why, $me, $cfg);
    $left = 0;
    if (!commentCan($db, $cfg, $me, 'comment.moderate')) $left = max(0, commentEditMinutes($cfg) * 60 - (int)$row['age_s']);
    return ['status' => 200, 'body' => ['success' => true, 'id' => (int)$row['id'], 'body' => (string)$row['body'], 'left' => $left,
                                        'own' => $row['user_id'] !== null && (int)$row['user_id'] === (int)($me['id'] ?? 0)]];
}

function commentEditRequest(PDO $db, array $cfg, ?array $me, array $input, string $ip = '', array $opts = []): array
{
    if (!verifyCsrfToken($input['csrf_token'] ?? null)) return ['status' => 403, 'body' => csrfRefusal()];
    if (!commentsEnabled($cfg)) return commentFail(404, 'disabled');
    $row = commentRow($db, (int)($input['id'] ?? 0));
    if ($row === null || $row['status'] === 'deleted' || !commentHashVisible($db, $cfg, $me, (string)$row['info_hash'])) return commentFail(404, 'not_found');
    $why = commentEditRight($db, $cfg, $me, $row);
    if ($why !== '') return commentRefuse(403, $why, $me, $cfg);
    $b = commentBodyFrom($input, $cfg);
    if (isset($b['fail'])) return $b['fail'];
    $clean = $b['clean'];
    if ($clean === '') return commentFail(400, 'empty');
    $ticket = null;
    $flood = commentFloodCheck($db, $cfg, $me, $ip, $input, 'edit', $opts, $ticket);
    if ($flood !== null) return commentFloodAnswer($flood);
    $authorId = $row['user_id'] === null ? 0 : (int)$row['user_id'];
    $imgRules = $authorId > 0 ? commentImageRules($db, $cfg, userFindById($db, $authorId)) : null;
    $bad = commentProblem($clean, $cfg, commentLinksOn($cfg) && $authorId > 0, $imgRules);
    if ($bad !== null) {
        antispamRelease($db, $ticket);
        return commentFail(400, $bad['code'], $bad['vars']);
    }
    if (array_diff_key(imagesStrangers($db, $cfg, $clean, [$authorId]), array_flip(imagesRefsParse($cfg, (string)$row['body'], [])['own']))) {
        antispamRelease($db, $ticket);
        return commentFail(400, 'image_not_yours');
    }
    if ($imgRules !== null) $clean = imagesRemoteSettle($db, $cfg, $clean);
    $reason = trim(mb_substr((string)($input['reason'] ?? ''), 0, COMMENT_REASON_MAX, 'UTF-8'));
    $uid = (int)$me['id'];
    $changed = $clean !== (string)$row['body'];
    if (!$changed) antispamRelease($db, $ticket);
    if ($changed) {
        $st = $db->prepare("UPDATE hash_comments SET body = ?, edited_at = NOW(), edited_by = ? WHERE id = ? AND status <> 'deleted'");
        $st->execute([$clean, $uid, (int)$row['id']]);
        if ($st->rowCount() < 1) {
            antispamRelease($db, $ticket);
            return commentFail(404, 'not_found');
        }
        commentAfterwards(fn () => imagesRefsTouch($db, $cfg, 'cm', (string)$row['id']));
        $hash = (string)$row['info_hash'];
        commentNotifyFollow($db, $cfg, [$row], 'edited', $clean);
        if ($authorId !== $uid) {
            auditLog($db, 'comment.edit', ['target_type' => 'comment', 'target_id' => (string)$row['id'], 'with' => ['name' => $authorId > 0 ? (string)($row['username'] ?? '#' . $authorId) : '#' . $row['guest_tag']],
                'detail' => ['author_id' => $authorId, 'hash' => $hash, 'reason' => $reason]]);
            if ($authorId > 0 && ($opts['notify'] ?? true) !== false) {
                $author = userFindById($db, $authorId);
                if ($author !== null) {
                    $lang = recipientLang($cfg, $author);
                    commentAfterwards(fn () => userNotify($db, $authorId, 'comment_mod', langFor($lang, 'notify.comment_edited', ['name' => commentTorrentName($db, $hash)]),
                               $reason !== '' ? langFor($lang, 'notify.comment_reason', ['reason' => $reason]) : '', commentLink($hash, (int)$row['id'])));
                }
            }
        }
        if ($row['status'] === 'visible' && $authorId > 0) {
            $before = commentMentionIds($db, (string)$row['body'], $authorId);
            $new = array_values(array_diff(commentMentionIds($db, $clean, $authorId), $before));
            if ($new) {
                $fresh = commentRow($db, (int)$row['id']);
                if ($fresh !== null) commentAfterwards(fn () => commentNotifyMentions($db, $cfg, $fresh, $new));
            }
        }
    }
    $fresh = commentRow($db, (int)$row['id']);
    $shaped = $fresh !== null ? commentShape($db, $cfg, $me, [$fresh]) : [];
    return ['status' => 200, 'body' => ['success' => true, 'comment' => $shaped[0] ?? null, 'changed' => $changed,
                                        'message' => __($changed ? 'api.common.saved' : 'api.comment.unchanged')]];
}

function commentAfterwards(callable $do): bool
{
    try {
        $do();
        return true;
    } catch (\Throwable $e) {
        error_log('[comments] ' . $e->getMessage() . ' (' . basename($e->getFile()) . ':' . $e->getLine() . ')');
        return false;
    }
}

function commentDelete(PDO $db, array $cfg, ?array $me, array $row, string $reason = '', array $opts = []): array
{
    $right = ($opts['authority'] ?? '') === 'panel' && ($row['status'] ?? '') !== 'deleted'
        ? ['right' => 'any', 'error' => ''] : commentDeleteRight($db, $cfg, $me, $row);
    if ($right['right'] === '') return ['ok' => false, 'error' => $right['error'], 'status' => 403];
    $reason = trim((string)preg_replace('/[\x00-\x1F\x7F]+/u', ' ', $reason));
    $reason = mb_substr($reason, 0, COMMENT_REASON_MAX, 'UTF-8');
    if ($right['right'] === 'any' && $reason === '') return ['ok' => false, 'error' => 'reason_required', 'status' => 400];
    if ($right['right'] === 'own') $reason = '';
    $uid = (int)($me['id'] ?? 0);
    $st = $db->prepare("UPDATE hash_comments SET status = 'deleted', deleted_at = NOW(), deleted_by = ?, delete_reason = ?
                         WHERE id = ? AND status <> 'deleted'");
    $st->execute([$uid > 0 ? $uid : null, $reason !== '' ? $reason : null, (int)$row['id']]);
    if ($st->rowCount() < 1) return ['ok' => false, 'error' => 'not_found', 'status' => 404];
    commentAfterwards(fn () => imagesRefsTouch($db, $cfg, 'cm', (string)$row['id']));
    commentNotifyFollow($db, $cfg, [$row], 'deleted');
    if ($right['right'] === 'any') {
        $authorId = $row['user_id'] === null ? 0 : (int)$row['user_id'];
        $hash = (string)$row['info_hash'];
        $silent = ($opts['notify'] ?? true) === false;
        if (($opts['log'] ?? true) !== false) {
            auditLog($db, 'comment.delete', ['target_type' => 'comment', 'target_id' => (string)$row['id'],
                'with' => ['name' => $authorId > 0 ? (string)($row['username'] ?? '#' . $authorId) : '#' . $row['guest_tag'], 'reason' => $reason],
                'detail' => ['author_id' => $authorId, 'hash' => $hash, 'reason' => $reason, 'was' => (string)$row['status'], 'silent' => $silent]]);
        }
        if ($authorId > 0 && !$silent) {
            $author = userFindById($db, $authorId);
            if ($author !== null) {
                $lang = recipientLang($cfg, $author);
                userNotify($db, $authorId, 'comment_mod', langFor($lang, 'notify.comment_removed', ['name' => commentTorrentName($db, $hash)]),
                           langFor($lang, 'notify.comment_reason', ['reason' => $reason]), '?action=search&hash=' . $hash);
            }
        }
    }
    return ['ok' => true, 'right' => $right['right']];
}

function commentDeleteRequest(PDO $db, array $cfg, ?array $me, array $input, array $opts = []): array
{
    if (!verifyCsrfToken($input['csrf_token'] ?? null)) return ['status' => 403, 'body' => csrfRefusal()];
    if (!commentsEnabled($cfg)) return commentFail(404, 'disabled');
    if ((int)($me['id'] ?? 0) <= 0) return commentFail(401, 'login');
    $row = commentRow($db, (int)($input['id'] ?? 0));
    if ($row === null || $row['status'] === 'deleted'
        || ((int)$row['user_id'] !== (int)$me['id'] && !commentHashVisible($db, $cfg, $me, (string)$row['info_hash']))) return commentFail(404, 'not_found');
    $r = commentDelete($db, $cfg, $me, $row, is_string($input['reason'] ?? null) ? (string)$input['reason'] : '', $opts);
    if (!$r['ok']) return commentFail((int)$r['status'], (string)$r['error']);
    $fresh = commentRow($db, (int)$row['id']);
    $mod = commentCan($db, $cfg, $me, 'comment.moderate');
    $tomb = $fresh !== null && commentHasShownBelow($db, $fresh, $mod) ? commentTombstoneKind($fresh) : '';
    return ['status' => 200, 'body' => ['success' => true, 'right' => $r['right'], 'count' => commentCount($db, (string)$row['info_hash']),
                                        'pending' => $mod ? commentPendingCount($db, (string)$row['info_hash']) : 0, 'tomb' => $tomb,
                                        'message' => __($r['right'] === 'any' ? 'api.comment.removed' : 'api.comment.deleted')]];
}

function commentApprove(PDO $db, array $cfg, ?array $me, array $row, bool $panel = false): array
{
    if (!$panel && ((int)($me['id'] ?? 0) <= 0 || !commentCan($db, $cfg, $me, 'comment.moderate'))) return ['ok' => false, 'error' => 'no_permission', 'status' => 403];
    if ($row['status'] !== 'pending') return ['ok' => false, 'error' => 'not_pending', 'status' => 409];
    $st = $db->prepare("UPDATE hash_comments SET status = 'visible', approved_at = NOW(), approved_by = ? WHERE id = ? AND status = 'pending'");
    $st->execute([(int)($me['id'] ?? 0) ?: null, (int)$row['id']]);
    if ($st->rowCount() < 1) return ['ok' => false, 'error' => 'not_pending', 'status' => 409];
    commentAfterwards(fn () => imagesRefsTouch($db, $cfg, 'cm', (string)$row['id']));
    auditLog($db, 'comment.approve', ['target_type' => 'comment', 'target_id' => (string)$row['id'], 'with' => ['name' => '#' . $row['guest_tag']], 'detail' => ['hash' => (string)$row['info_hash']]]);
    $fresh = commentRow($db, (int)$row['id']);
    if ($fresh !== null) commentAfterwards(fn () => commentNotifyNew($db, $cfg, $fresh));
    return ['ok' => true];
}

function commentApproveRequest(PDO $db, array $cfg, ?array $me, array $input): array
{
    if (!verifyCsrfToken($input['csrf_token'] ?? null)) return ['status' => 403, 'body' => csrfRefusal()];
    if (!commentsEnabled($cfg)) return commentFail(404, 'disabled');
    $row = commentRow($db, (int)($input['id'] ?? 0));
    if ($row === null || !commentHashVisible($db, $cfg, $me, (string)$row['info_hash'])) return commentFail(404, 'not_found');
    $r = commentApprove($db, $cfg, $me, $row);
    if (!$r['ok']) return commentFail((int)$r['status'], (string)$r['error']);
    $fresh = commentRow($db, (int)$row['id']);
    $shaped = $fresh !== null ? commentShape($db, $cfg, $me, [$fresh]) : [];
    return ['status' => 200, 'body' => ['success' => true, 'comment' => $shaped[0] ?? null, 'count' => commentCount($db, (string)$row['info_hash']),
                                        'pending' => commentPendingCount($db, (string)$row['info_hash']), 'message' => __('api.comment.approved')]];
}
