<?php
require_once __DIR__ . '/richtext.php';
require_once __DIR__ . '/antispam.php';
require_once __DIR__ . '/whitelist.php';
require_once __DIR__ . '/forumdescs.php';
require_once __DIR__ . '/contentcredits.php';

function contentEnabled(array $cfg): bool {
    return (($cfg['wl_allow_description'] ?? '0') === '1') || (($cfg['wl_allow_source_url'] ?? '0') === '1');
}

function contentTableFor(string $kind): string {
    if ($kind === 'wl') return 'whitelist';
    if ($kind === 'idx') return 'hash_content';
    throw new InvalidArgumentException('unknown content kind: ' . $kind);
}

function contentRecordFor(PDO $db, string $hash): ?array {
    $hash = strtolower($hash);
    $st = $db->prepare("SELECT id, name, source_url, description, description_format, content_status, content_user_id,
                               content_rejected_note, content_credits, banned, (" . WL_SERVED_SQL . ") AS served
                          FROM whitelist WHERE info_hash = ? LIMIT 1");
    $st->execute([$hash]);
    $wl = $st->fetch(PDO::FETCH_ASSOC) ?: null;
    if ($wl !== null && contentOccupied($wl)) return contentRecordOut('wl', $hash, $wl, (int)$wl['banned'] === 1);
    $st = $db->prepare("SELECT c.id, c.source_url, c.description, c.description_format, c.content_status,
                               c.content_user_id, c.content_rejected_note, c.content_credits, i.name
                          FROM hash_content c LEFT JOIN index_hashes i ON i.info_hash = c.info_hash
                         WHERE c.info_hash = ? LIMIT 1");
    $st->execute([$hash]);
    $idx = $st->fetch(PDO::FETCH_ASSOC) ?: null;
    $held = $wl !== null && (int)$wl['banned'] === 0 && (int)$wl['served'] === 0;
    if ($idx !== null && ($wl === null || $held || contentOccupied($idx))) {
        $idx['name'] = $idx['name'] ?? ($wl['name'] ?? null);
        return contentRecordOut('idx', $hash, $idx, isHashBanned($db, $hash));
    }
    if ($wl === null || ($held && contentIndexKnows($db, $hash))) return null;
    return contentRecordOut('wl', $hash, $wl, (int)$wl['banned'] === 1);
}

function contentRecordOut(string $kind, string $hash, array $r, bool $banned): array {
    return ['kind' => $kind, 'id' => (int)$r['id'], 'info_hash' => $hash, 'name' => $r['name'],
            'source_url' => $r['source_url'], 'description' => $r['description'],
            'description_format' => (string)$r['description_format'], 'content_status' => (string)$r['content_status'],
            'content_user_id' => $r['content_user_id'] !== null ? (int)$r['content_user_id'] : null,
            'content_rejected_note' => $r['content_rejected_note'],
            'content_credits' => $r['content_credits'] !== null ? (string)$r['content_credits'] : null,
            'banned' => $banned];
}

function contentOccupied(array $rec): bool {
    return ($rec['description'] !== null && $rec['description'] !== '')
        || ($rec['source_url'] !== null && $rec['source_url'] !== '');
}

function contentIndexKnows(PDO $db, string $hash): bool {
    $st = $db->prepare("SELECT 1 FROM index_hashes WHERE info_hash = ? LIMIT 1");
    $st->execute([strtolower($hash)]);
    return (bool)$st->fetchColumn();
}

function contentNameFor(PDO $db, string $hash): string {
    $rec = contentRecordFor($db, $hash);
    $name = $rec['name'] ?? null;
    if ($name === null || $name === '') {
        $st = $db->prepare("SELECT name FROM index_hashes WHERE info_hash = ? LIMIT 1");
        $st->execute([strtolower($hash)]);
        $name = $st->fetchColumn();
    }
    return is_string($name) && $name !== '' ? $name : strtolower($hash);
}

function contentAuthorRow(PDO $db, ?int $userId): ?array {
    if ($userId === null || $userId < 1) return null;
    $st = $db->prepare("SELECT username, avatar_sha, content_credit_public FROM users WHERE id = ? LIMIT 1");
    $st->execute([$userId]);
    $u = $st->fetch(PDO::FETCH_ASSOC);
    return (is_array($u) && is_string($u['username'] ?? null) && $u['username'] !== '')
        ? ['username' => (string)$u['username'], 'avatar_sha' => $u['avatar_sha'] ?? null,
           'credit_public' => (int)($u['content_credit_public'] ?? 1) === 1] : null;
}

function contentPendingCount(PDO $db): int {
    return (int)$db->query("SELECT (SELECT COUNT(*) FROM whitelist WHERE content_status = 'pending')
                                 + (SELECT COUNT(*) FROM hash_content WHERE content_status = 'pending')")->fetchColumn();
}

const CONTENT_EDIT_KINDS     = ['rewrite', 'edit'];
const CONTENT_ARCHIVE_NOTE   = 'replaced by a later proposal';
const CONTENT_ARCHIVE_KEEP   = 10;
const CONTENT_WITHDRAWN_NOTE = 'withdrawn: the description was deleted';

function contentAttach(PDO $db, array $cfg, string $hash, array $in, ?array $user, string $ip): array {
    $hash = strtolower($hash);
    $descOn = ($cfg['wl_allow_description'] ?? '0') === '1';
    $srcOn  = ($cfg['wl_allow_source_url'] ?? '0') === '1';
    $desc = $descOn ? typedText((string)($in['description'] ?? ''), true) : '';
    $src  = $srcOn ? trim((string)($in['source_url'] ?? '')) : '';
    $fmt  = (string)($in['description_format'] ?? 'bbcode');
    if (!in_array($fmt, richtextFormats($cfg), true)) $fmt = richtextFormats($cfg)[0];
    if ($desc === '' && $src === '') {
        return ['ok' => false, 'error' => __('api.content.nothing_to_attach'), 'code' => 400];
    }
    $can = function (string $perm) use ($db, $cfg, $user): bool {
        return $user !== null
            ? userIdHasPermission($db, $cfg, (int)$user['id'], $perm)
            : userCan($db, $cfg, $perm);
    };
    if ($src !== '') {
        $e = richtextValidateSourceUrl($src, $cfg);
        if ($e !== null) return ['ok' => false, 'error' => $e, 'code' => 400];
    }
    $lost = (object)['n' => 0];
    if ($desc !== '') {
        $lim = forumDescLimits($db, $hash);
        $e = richtextValidate($desc, $fmt, ['rt_lost' => $lost] + ($lim !== null ? ['rt_record_limits' => $lim] : []) + $cfg);
        if ($e !== null) return ['ok' => false, 'error' => $e, 'code' => 400];
    }

    $rec = contentRecordFor($db, $hash);
    if ($rec !== null && $rec['banned']) {
        return ['ok' => false, 'error' => __('api.content.hash_banned'), 'code' => 403];
    }
    if ($rec === null) {
        if (isHashBanned($db, $hash)) {
            return ['ok' => false, 'error' => __('api.content.hash_banned'), 'code' => 403];
        }
        if (!contentIndexKnows($db, $hash)) {
            return ['ok' => false, 'error' => __('api.content.unknown_hash'), 'code' => 404];
        }
        if (!$can('content.submit')) {
            return ['ok' => false, 'error' => __('api.wl.content_needs_access'), 'code' => 403];
        }
        $db->prepare("INSERT IGNORE INTO hash_content (info_hash) VALUES (?)")->execute([$hash]);
        $rec = contentRecordFor($db, $hash);
        if ($rec === null) return ['ok' => false, 'error' => __('api.content.unknown_hash'), 'code' => 404];
    }
    $userId = $user !== null ? (int)$user['id'] : null;
    if (imagesStrangers($db, $cfg, $desc, [(int)$userId, ...imagesTextPeople($rec['content_user_id'] ?? null, $rec['content_credits'] ?? null)])) {
        return ['ok' => false, 'error' => __('api.images.place_not_yours'), 'code' => 400];
    }

    if (contentOccupied($rec)) {
        if (!$can('content.propose')) {
            return ['ok' => false, 'error' => __('api.wl.propose_needs_access'), 'code' => 403];
        }
        $maxPending = max(0, min(50, (int)($cfg['wl_edit_max_pending'] ?? 3)));
        if ($maxPending === 0) {
            return ['ok' => false, 'error' => __('api.wl.proposals_not_accepted'), 'code' => 409];
        }
        $editKind = (string)($in['kind'] ?? 'rewrite');
        if (!in_array($editKind, CONTENT_EDIT_KINDS, true)) $editKind = 'rewrite';
        if ($editKind === 'edit') {
            if ($user === null || $rec['content_status'] !== 'approved' || !$can('content.view')) {
                return ['ok' => false, 'error' => __('api.content.edit_not_allowed'), 'code' => 400];
            }
            if (contentEditShare($rec, ['description' => $desc !== '' ? $desc : null, 'description_format' => $fmt,
                                        'source_url' => $src !== '' ? $src : null]) === 0) {
                return ['ok' => false, 'error' => __('api.content.edit_unchanged'), 'code' => 400];
            }
        }
        $col = $rec['kind'] === 'wl' ? 'whitelist_id' : 'hash_content_id';
        $st = $db->prepare("SELECT COUNT(*) FROM wl_content_edits WHERE `$col` = ? AND status = 'pending'");
        $st->execute([$rec['id']]);
        if ((int)$st->fetchColumn() >= $maxPending) {
            return ['ok' => false, 'error' => __('api.wl.proposals_pending_limit', ['max' => $maxPending]), 'code' => 429];
        }
        $base = $in['base'] ?? null;
        $db->prepare("INSERT INTO wl_content_edits (whitelist_id, hash_content_id, info_hash, source_url, description,
                             description_format, kind, ip, user_id, base_sha)
                      VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)")
           ->execute([$rec['kind'] === 'wl' ? $rec['id'] : null, $rec['kind'] === 'idx' ? $rec['id'] : null, $hash,
                      $src !== '' ? $src : null, $desc !== '' ? $desc : null, $fmt, $editKind, $ip, $userId,
                      is_string($base) && preg_match('/^[0-9a-f]{64}$/', $base) ? $base : contentSha($rec)]);
        imagesRefsTouch($db, $cfg, 'edit', (string)$db->lastInsertId());
        return ['ok' => true, 'saved' => false, 'pending' => false, 'proposed' => true, 'kind' => $rec['kind'], 'edit_kind' => $editKind,
                'note' => richtextLostNote($lost)];
    }

    if (!$can('content.submit')) {
        return ['ok' => false, 'error' => __('api.wl.content_needs_access'), 'code' => 403];
    }
    $status = ($cfg['wl_content_review'] ?? '1') === '1' ? 'pending' : 'approved';
    $table = contentTableFor($rec['kind']);
    $first = $db->prepare("UPDATE `$table` SET source_url = ?, description = ?, description_format = ?, content_status = ?,
                                  content_user_id = ?, content_reviewed_at = NULL, content_rejected_note = NULL, content_credits = ?
                            WHERE id = ? AND COALESCE(description, '') = '' AND COALESCE(source_url, '') = ''");
    $first->execute([$src !== '' ? $src : null, $desc !== '' ? $desc : null, $fmt, $status, $userId,
                     contentCreditsStart($userId), $rec['id']]);
    if ($first->rowCount() === 0) return contentAttach($db, $cfg, $hash, ['kind' => 'rewrite'] + $in, $user, $ip);
    imagesRefsTouch($db, $cfg, (string)$rec['kind'], (string)$rec['id']);
    return ['ok' => true, 'saved' => true, 'pending' => $status === 'pending', 'proposed' => false, 'kind' => $rec['kind'], 'note' => richtextLostNote($lost)];
}

function contentNotify(PDO $db, array $cfg, ?int $userId, string $titleKey, string $bodyKey, array $vars = []): void {
    if ($userId === null || $userId < 1) return;
    $lang = recipientLangOf($db, $cfg, $userId);
    userNotify($db, $userId, 'content', langFor($lang, $titleKey, $vars), langFor($lang, $bodyKey, $vars));
}

function contentRowById(PDO $db, string $kind, int $id): ?array {
    $table = contentTableFor($kind);
    $st = $db->prepare("SELECT id, info_hash, source_url, description, description_format, content_status, content_user_id,
                               content_credits
                          FROM `$table` WHERE id = ? LIMIT 1");
    $st->execute([$id]);
    $r = $st->fetch(PDO::FETCH_ASSOC);
    return $r ?: null;
}

function contentApprove(PDO $db, array $cfg, string $kind, int $id): bool {
    $row = contentRowById($db, $kind, $id);
    if (!$row || imagesStrangersIn($db, $cfg, $row)) return false;
    $table = contentTableFor($kind);
    $db->prepare("UPDATE `$table` SET content_status = 'approved', content_reviewed_at = NOW(),
                         content_rejected_note = NULL WHERE id = ?")->execute([$id]);
    if ($kind === 'wl') {
        forumDescDecided($db, (string)$row['info_hash'], (string)$row['description_format'], (string)($row['description'] ?? ''), true);
    }
    imagesRefsTouch($db, $cfg, $kind, (string)$id);
    $name = contentNameFor($db, (string)$row['info_hash']);
    contentNotify($db, $cfg, $row['content_user_id'] !== null ? (int)$row['content_user_id'] : null,
        'notify.content_published', 'notify.content_published_body', ['name' => $name, 'hash' => $row['info_hash']]);
    return true;
}

function contentReject(PDO $db, array $cfg, string $kind, int $id, ?string $note): bool {
    $row = contentRowById($db, $kind, $id);
    if (!$row) return false;
    $note = $note !== null ? mb_substr(trim($note), 0, 255) : '';
    $table = contentTableFor($kind);
    $db->prepare("UPDATE `$table` SET content_status = 'rejected', content_reviewed_at = NOW(),
                         content_rejected_note = ? WHERE id = ?")->execute([$note !== '' ? $note : null, $id]);
    if ($kind === 'wl') {
        forumDescDecided($db, (string)$row['info_hash'], (string)$row['description_format'], (string)($row['description'] ?? ''), false);
    }
    imagesRefsTouch($db, $cfg, $kind, (string)$id);
    $name = contentNameFor($db, (string)$row['info_hash']);
    contentNotify($db, $cfg, $row['content_user_id'] !== null ? (int)$row['content_user_id'] : null,
        'notify.content_rejected', $note !== '' ? 'notify.content_rejected_body_note' : 'notify.content_rejected_body',
        ['name' => $name, 'note' => $note]);
    return true;
}

function contentClear(PDO $db, string $kind, int $id): bool {
    $table = contentTableFor($kind);
    $st = $db->prepare("UPDATE `$table` SET source_url = NULL, description = NULL, content_status = 'none',
                               content_user_id = NULL, content_reviewed_at = NULL, content_rejected_note = NULL,
                               content_credits = NULL
                         WHERE id = ?");
    $st->execute([$id]);
    $done = $st->rowCount() > 0;
    imagesRefsTouch($db, null, $kind, (string)$id);
    return $done;
}

function contentEditById(PDO $db, int $editId): ?array {
    $st = $db->prepare("SELECT * FROM wl_content_edits WHERE id = ? AND status = 'pending' LIMIT 1");
    $st->execute([$editId]);
    $e = $st->fetch(PDO::FETCH_ASSOC);
    if (!$e) return null;
    $e['edit_kind'] = in_array((string)($e['kind'] ?? ''), CONTENT_EDIT_KINDS, true) ? (string)$e['kind'] : 'rewrite';
    $e['kind'] = !empty($e['whitelist_id']) ? 'wl' : 'idx';
    $e['target_id'] = !empty($e['whitelist_id']) ? (int)$e['whitelist_id'] : (int)$e['hash_content_id'];
    return $e;
}

function contentSha(array $r): string {
    return hash('sha256', (string)json_encode([(string)$r['description_format'], (string)($r['description'] ?? ''), (string)($r['source_url'] ?? '')],
                                              JSON_INVALID_UTF8_SUBSTITUTE));
}

function contentEditStale(array $cur, array $e): bool {
    return !empty($e['base_sha']) && !contentEditIsRemoval($e) && !hash_equals((string)$e['base_sha'], contentSha($cur));
}

function contentEditIsRemoval(array $e): bool {
    return (string)($e['note'] ?? '') === IMAGES_REMOVAL_NOTE;
}

function contentEditNow(PDO $db, array $cfg, array $cur, array $e): array {
    if (!contentEditIsRemoval($e)) return $e;
    $text = imagesStripFromText($cfg, (string)($cur['description'] ?? ''), imagesRemovalIds($db, (int)$e['user_id'], 0));
    return ['description' => $text !== '' ? $text : null, 'description_format' => (string)$cur['description_format'], 'source_url' => $cur['source_url']] + $e;
}

function contentEditPreview(array $cur, array $e): array {
    $kind = ($e['edit_kind'] ?? 'rewrite') === 'edit' ? 'edit' : 'rewrite';
    $empty = ($cur['description'] ?? null) === null && ($cur['source_url'] ?? null) === null;
    $asRewrite = $kind === 'edit' && ($empty || ($cur['content_status'] ?? '') === 'none');
    return ['kind' => $kind, 'as_rewrite' => $asRewrite,
            'share' => $kind === 'edit' && !$asRewrite ? contentEditShare($cur, $e) : 0];
}

function contentEditApply(PDO $db, array $cfg, array $e): bool {
    $kind = (string)$e['kind'];
    $table = contentTableFor($kind);
    $own = !$db->inTransaction();
    if ($own) $db->beginTransaction();
    try {
        $db->prepare("SELECT id FROM `$table` WHERE id = ? FOR UPDATE")->execute([(int)$e['target_id']]);
        $cur = contentRowById($db, $kind, (int)$e['target_id']);
        if ($cur) $e = contentEditNow($db, $cfg, $cur, $e);
        $ok = $cur && !imagesStrangersIn($db, $cfg, $cur, (int)$e['user_id'], (string)$e['description']) && contentEditDecide($db, (int)$e['id'], 'applied');
        if (!$ok) {
            if ($own) $db->rollBack();
            return false;
        }
        $tell = contentEditPut($db, $cfg, $kind, $cur, $e);
        if ($own) $db->commit();
    } catch (\Throwable $x) {
        if ($own && $db->inTransaction()) $db->rollBack();
        throw $x;
    }
    foreach ($tell as [$who, $title, $body, $vars]) contentNotify($db, $cfg, $who, $title, $body, $vars);
    return true;
}

function contentEditDecide(PDO $db, int $id, string $status): bool {
    $st = $db->prepare("UPDATE wl_content_edits SET status = ?, reviewed_at = NOW() WHERE id = ? AND status = 'pending'");
    $st->execute([$status, $id]);
    return $st->rowCount() > 0;
}

function contentEditPut(PDO $db, array $cfg, string $kind, array $cur, array $e): array {
    $table = contentTableFor($kind);
    $pv = contentEditPreview($cur, $e);
    contentArchive($db, $kind, (int)$e['target_id'], (string)$e['info_hash'], $cur);
    $proposer = $e['user_id'] !== null ? (int)$e['user_id'] : null;
    $previous = $cur['content_user_id'] !== null ? (int)$cur['content_user_id'] : null;
    $edit = $pv['kind'] === 'edit' && !$pv['as_rewrite'];
    $removal = contentEditIsRemoval($e);
    if ($removal) {
        $chain = contentCreditsDecode($cur['content_credits'] ?? null, $previous);
        $author = $previous;
    } elseif ($edit) {
        $chain = contentCreditsAppend(contentCreditsDecode($cur['content_credits'] ?? null, $previous), $proposer, $pv['share'], time());
        $author = $previous;
    } else {
        $chain = $proposer !== null ? [['u' => $proposer, 'k' => 'f', 't' => time()]] : [];
        $author = $proposer;
    }
    $db->prepare("UPDATE `$table` SET source_url = ?, description = ?, description_format = ?,
                         content_status = 'approved', content_user_id = ?, content_reviewed_at = NOW(),
                         content_rejected_note = NULL, content_credits = ? WHERE id = ?")
       ->execute([$e['source_url'], $e['description'], (string)$e['description_format'],
                  $author, contentCreditsEncode($chain), (int)$e['target_id']]);
    forumDescProposalDone($db, $e, true);
    imagesRefsTouch($db, $cfg, $kind, (string)$e['target_id']);
    imagesRefsTouch($db, $cfg, 'edit', (string)$e['id']);
    $vars = ['name' => contentNameFor($db, (string)$e['info_hash'])] + ($edit && !$removal ? ['pct' => $pv['share']] : []);
    [$toProposer, $toAuthor] = $removal ? ['images_removed', 'images_removed_from']
                             : ($edit ? ['content_edit_applied', 'content_edited'] : ['content_proposal_applied', 'content_replaced']);
    $tell = [[$proposer, 'notify.' . $toProposer, 'notify.' . $toProposer . '_body', $vars]];
    if ($previous !== null && $previous !== $proposer) $tell[] = [$previous, 'notify.' . $toAuthor, 'notify.' . $toAuthor . '_body', $vars];
    return $tell;
}

function contentArchive(PDO $db, string $kind, int $id, string $hash, array $cur): void {
    if ($cur['description'] === null && $cur['source_url'] === null) return;
    $db->prepare("INSERT INTO wl_content_edits (whitelist_id, hash_content_id, info_hash, source_url, description,
                         description_format, status, note, user_id, reviewed_at)
                  VALUES (?, ?, ?, ?, ?, ?, 'rejected', ?, ?, NOW())")
       ->execute([$kind === 'wl' ? $id : null, $kind === 'idx' ? $id : null, $hash, $cur['source_url'], $cur['description'],
                  (string)$cur['description_format'], CONTENT_ARCHIVE_NOTE, $cur['content_user_id']]);
    contentArchivePrune($db, $kind, $id);
    imagesRefsTouch($db, null, 'edit', (string)$db->lastInsertId());
}

function contentArchivePrune(PDO $db, string $kind, int $homeId): int {
    if ($homeId <= 0) return 0;
    $col = $kind === 'wl' ? 'whitelist_id' : 'hash_content_id';
    $st = $db->prepare("SELECT id FROM wl_content_edits WHERE `$col` = ? AND status = 'rejected' AND note = ?
                         ORDER BY id DESC LIMIT 1 OFFSET " . CONTENT_ARCHIVE_KEEP);
    $st->execute([$homeId, CONTENT_ARCHIVE_NOTE]);
    $edge = $st->fetchColumn();
    if ($edge === false) return 0;
    $del = $db->prepare("DELETE FROM wl_content_edits WHERE `$col` = ? AND status = 'rejected' AND note = ? AND id <= ?");
    $del->execute([$homeId, CONTENT_ARCHIVE_NOTE, (int)$edge]);
    return $del->rowCount();
}

const CONTENT_EDIT_IP_DAYS = 30;
const CONTENT_EDIT_KEEP_DAYS = 180;

function contentEditsPrune(PDO $db, array $cfg, ?int $now = null, int $limit = 1000): int {
    $st = $db->prepare("UPDATE wl_content_edits SET ip = '' WHERE ip <> '' AND status <> 'pending'
                          AND reviewed_at < COALESCE(FROM_UNIXTIME(?), NOW()) - INTERVAL " . CONTENT_EDIT_IP_DAYS . " DAY LIMIT $limit");
    $st->execute([$now]);
    $n = $st->rowCount();
    $st = $db->prepare("SELECT id FROM wl_content_edits WHERE (status = 'applied' OR (status = 'rejected' AND note = ?))
                          AND reviewed_at < COALESCE(FROM_UNIXTIME(?), NOW()) - INTERVAL " . CONTENT_EDIT_KEEP_DAYS . " DAY ORDER BY id LIMIT $limit");
    $st->execute([FORUM_DESC_SUPERSEDED, $now]);
    foreach ($st->fetchAll(PDO::FETCH_COLUMN) as $id) {
        $db->prepare("DELETE FROM wl_content_edits WHERE id = ?")->execute([$id]);
        imagesRefsTouch($db, $cfg, 'edit', (string)$id);
        $n++;
    }
    return $n;
}

function contentEditReject(PDO $db, array $cfg, array $e): bool {
    if (!contentEditDecide($db, (int)$e['id'], 'rejected')) return false;
    forumDescProposalDone($db, $e, false);
    imagesRefsTouch($db, $cfg, 'edit', (string)$e['id']);
    $name = contentNameFor($db, (string)$e['info_hash']);
    $isEdit = ($e['edit_kind'] ?? 'rewrite') === 'edit';
    contentNotify($db, $cfg, $e['user_id'] !== null ? (int)$e['user_id'] : null,
                  $isEdit ? 'notify.content_edit_rejected' : 'notify.content_proposal_rejected',
                  'notify.content_proposal_rejected_body', ['name' => $name]);
    return true;
}

function contentDeleteRight(PDO $db, array $cfg, ?array $rec, ?array $me): ?string {
    if ($rec === null || !contentOccupied($rec) || $me === null || !usersEnabled($cfg)) return null;
    $uid = (int)($me['id'] ?? 0);
    if ($uid <= 0) return null;
    if (($rec['content_user_id'] ?? null) === $uid && userIdHasPermission($db, $cfg, $uid, 'content.delete_own')) return 'own';
    if (($rec['content_status'] ?? '') === 'approved' && empty($rec['banned'])
        && userIdHasPermission($db, $cfg, $uid, 'content.delete_any')) return 'any';
    return null;
}

function contentDelete(PDO $db, array $cfg, array $rec, array $me, string $right, array $opts = []): array {
    $meId = (int)($me['id'] ?? 0);
    $name = contentNameFor($db, (string)$rec['info_hash']);
    $author = $rec['content_user_id'] ?? null;
    $col = $rec['kind'] === 'wl' ? 'whitelist_id' : 'hash_content_id';
    $st = $db->prepare("SELECT id, user_id FROM wl_content_edits WHERE `$col` = ? AND status = 'pending'");
    $st->execute([(int)$rec['id']]);
    $waiting = $st->fetchAll(PDO::FETCH_ASSOC);
    contentClear($db, (string)$rec['kind'], (int)$rec['id']);
    $withdrawn = 0;
    if ($waiting) {
        $up = $db->prepare("UPDATE wl_content_edits SET status = 'rejected', reviewed_at = NOW(), note = ? WHERE id = ? AND status = 'pending'");
        $told = [];
        foreach ($waiting as $w) {
            $up->execute([CONTENT_WITHDRAWN_NOTE, (int)$w['id']]);
            $withdrawn += $up->rowCount();
            imagesRefsTouch($db, $cfg, 'edit', (string)$w['id']);
            $pid = $w['user_id'] !== null ? (int)$w['user_id'] : 0;
            if ($pid > 0 && $pid !== $meId && !isset($told[$pid])) {
                $told[$pid] = true;
                contentNotify($db, $cfg, $pid, 'notify.content_proposal_withdrawn', 'notify.content_proposal_withdrawn_body', ['name' => $name]);
            }
        }
    }
    if ($right === 'any' && $author !== null && (int)$author !== $meId && ($opts['notify'] ?? true) !== false) {
        contentNotify($db, $cfg, (int)$author, 'notify.content_deleted', 'notify.content_deleted_body', ['name' => $name]);
    }
    if (($opts['log'] ?? true) !== false) {
        $authorName = null;
        if ($author !== null) {
            $au = $db->prepare("SELECT username FROM users WHERE id = ?");
            $au->execute([(int)$author]);
            $authorName = $au->fetchColumn() ?: null;
        }
        auditLog($db, 'content.delete', ['target_type' => 'hash', 'target_id' => (string)$rec['info_hash'], 'say' => $right === 'own' ? 'content.delete.own' : 'content.delete',
            'with' => ['torrent' => $name, 'name' => $authorName ?? '?'],
            'detail'      => ['right' => $right, 'home' => $rec['kind'], 'id' => (int)$rec['id'], 'status' => (string)$rec['content_status'],
                              'author_id' => $author !== null ? (int)$author : null, 'author' => $authorName, 'withdrawn' => $withdrawn,
                              'silent' => ($opts['notify'] ?? true) === false],
        ]);
    }
    return ['ok' => true, 'withdrawn' => $withdrawn];
}

function contentForgetAccount(PDO $db, int $userId): int {
    $changed = 0;
    foreach (['whitelist', 'hash_content'] as $table) {
        $up = $db->prepare("UPDATE `$table` SET content_user_id = ?, content_credits = ? WHERE id = ?");
        foreach (contentOfAccount($db, $table, $userId) as $r) {
            $uid = $r['content_user_id'] !== null ? (int)$r['content_user_id'] : null;
            $chain = contentCreditsDecode($r['content_credits'], $uid);
            foreach ($chain as &$c) if ((int)$c['u'] === $userId) $c['u'] = 0;
            unset($c);
            $up->execute([$uid === $userId ? null : $uid, contentCreditsEncode($chain), (int)$r['id']]);
            $changed++;
        }
    }
    return $changed;
}

function contentOfAccount(PDO $db, string $table, int $userId): array {
    $st = $db->prepare("SELECT id, content_user_id, content_credits FROM `$table` WHERE content_user_id = ? OR content_credits LIKE ?");
    $st->execute([$userId, contentCreditsLikeFor($userId)]);
    return $st->fetchAll(PDO::FETCH_ASSOC);
}

const CONTENT_HOMES_BATCH = 200;

function contentMoveToWhitelist(PDO $db, ?array $cfg, array $hashes): int {
    $n = 0;
    foreach (array_chunk(array_values($hashes), 500) as $chunk) {
        $st = $db->prepare("SELECT c.info_hash FROM hash_content c JOIN whitelist w ON w.info_hash = c.info_hash
                             WHERE c.info_hash IN (" . implode(',', array_fill(0, count($chunk), '?')) . ") AND " . WL_SERVED_SQL);
        $st->execute($chunk);
        foreach ($st->fetchAll(PDO::FETCH_COLUMN) as $h) if (contentRehome($db, $cfg, 'wl', (string)$h)) $n++;
    }
    return $n;
}

function contentMoveToIndex(PDO $db, array $ids, ?array $cfg = null): int {
    $n = 0;
    foreach (array_chunk(array_values($ids), 500) as $chunk) {
        $st = $db->prepare("SELECT w.info_hash FROM whitelist w WHERE w.id IN (" . implode(',', array_fill(0, count($chunk), '?')) . ")
                               AND (w.description IS NOT NULL OR w.source_url IS NOT NULL
                                    OR EXISTS (SELECT 1 FROM wl_content_edits e WHERE e.whitelist_id = w.id AND e.status = 'pending'))");
        $st->execute($chunk);
        foreach ($st->fetchAll(PDO::FETCH_COLUMN) as $h) if (contentRehome($db, $cfg, 'idx', (string)$h)) $n++;
    }
    return $n;
}

function contentRehome(PDO $db, ?array $cfg, string $to, string $hash): bool {
    $own = !$db->inTransaction();
    if ($own) $db->beginTransaction();
    try {
        $row = static function (string $table) use ($db, $hash): ?array {
            $st = $db->prepare("SELECT id, " . ($table === 'whitelist' ? 'banned' : '0 AS banned') . ", source_url, description, description_format, content_status,
                                       content_user_id, content_reviewed_at, content_rejected_note, content_credits FROM `$table` WHERE info_hash = ? LIMIT 1 FOR UPDATE");
            $st->execute([$hash]);
            return $st->fetch(PDO::FETCH_ASSOC) ?: null;
        };
        $wl = $row('whitelist');
        if ($to === 'idx') $db->prepare("INSERT IGNORE INTO hash_content (info_hash) VALUES (?)")->execute([$hash]);
        $idx = $row('hash_content');
        if ($wl === null || $idx === null) {
            if ($own) $db->commit();
            return false;
        }
        [$newId, $oldId] = $to === 'wl' ? [(int)$wl['id'], (int)$idx['id']] : [(int)$idx['id'], (int)$wl['id']];
        $fromWl = contentOccupied($wl) && ((string)$wl['description'] !== '' || (string)$idx['description'] === '');
        [$keep, $other] = $fromWl ? [$wl, $idx] : [$idx, $wl];
        if (!$fromWl && (string)$idx['source_url'] === '' && $wl['content_status'] === $idx['content_status']) $keep['source_url'] = $wl['source_url'];
        if ($to === 'idx' && $fromWl && ($f = forumDescFor($db, $hash)) !== null && $f['import_sha'] !== null) {
            $theirs = hash_equals((string)$f['import_sha'], forumDescSha((string)$wl['description_format'], (string)$wl['description']));
            if (!$theirs && $f['audience'] === 'members') contentArchive($db, 'idx', $newId, $hash, $wl);
            if ($theirs || $f['audience'] === 'members') $keep = $idx;
        }
        if ((int)$wl['banned'] === 1 && $to === 'idx' && $keep['content_status'] === 'approved') {
            $keep['content_status'] = 'rejected';
            $keep['content_rejected_note'] = BAN_NOTE_PUBLISHED;
        }
        if (contentOccupied($other) && contentSha($other) !== contentSha($keep)) contentArchive($db, $to, $newId, $hash, $other);
        $db->prepare("UPDATE `" . contentTableFor($to) . "` SET source_url = ?, description = ?, description_format = ?, content_status = ?, content_user_id = ?,
                             content_reviewed_at = ?, content_rejected_note = ?, content_credits = ? WHERE id = ?")
           ->execute([$keep['source_url'], $keep['description'], $keep['description_format'], $keep['content_status'], $keep['content_user_id'],
                      $keep['content_reviewed_at'], $keep['content_rejected_note'], $keep['content_credits'], $newId]);
        $db->prepare($to === 'wl' ? "UPDATE wl_content_edits SET whitelist_id = ?, hash_content_id = NULL WHERE hash_content_id = ?"
                                  : "UPDATE wl_content_edits SET hash_content_id = ?, whitelist_id = NULL WHERE whitelist_id = ?")->execute([$newId, $oldId]);
        imagesRefsTouch($db, $cfg, $to, (string)$newId);
        if ($to === 'wl') {
            $db->prepare("DELETE FROM hash_content WHERE id = ?")->execute([$oldId]);
            imagesRefsTouch($db, $cfg, 'idx', (string)$oldId);
        } else {
            contentClear($db, 'wl', $oldId);
            $db->prepare("DELETE FROM hash_content WHERE id = ? AND description IS NULL AND source_url IS NULL
                             AND NOT EXISTS (SELECT 1 FROM wl_content_edits e WHERE e.hash_content_id = ?)")->execute([$newId, $newId]);
        }
        if ($own) $db->commit();
        return true;
    } catch (\Throwable $e) {
        if ($own && $db->inTransaction()) $db->rollBack();
        throw $e;
    }
}

function contentHomesTick(PDO $db, array $cfg, int $limit = CONTENT_HOMES_BATCH): int {
    $n = contentMoveToWhitelist($db, $cfg, $db->query("SELECT c.info_hash FROM hash_content c JOIN whitelist w ON w.info_hash = c.info_hash
                                                        WHERE " . WL_SERVED_SQL . " LIMIT $limit")->fetchAll(PDO::FETCH_COLUMN));
    $lost = $db->query("SELECT e.id, e.info_hash FROM wl_content_edits e LEFT JOIN whitelist w ON w.id = e.whitelist_id LEFT JOIN hash_content c ON c.id = e.hash_content_id
                         WHERE e.status = 'pending' AND w.id IS NULL AND c.id IS NULL LIMIT $limit")->fetchAll(PDO::FETCH_KEY_PAIR);
    foreach ($lost as $id => $hash) {
        $rec = contentRecordFor($db, (string)$hash);
        if ($rec === null) {
            $db->prepare("INSERT IGNORE INTO hash_content (info_hash) VALUES (?)")->execute([(string)$hash]);
            $st = $db->prepare("SELECT 'idx' AS kind, id FROM hash_content WHERE info_hash = ?");
            $st->execute([(string)$hash]);
            $rec = $st->fetch(PDO::FETCH_ASSOC);
        }
        $db->prepare("UPDATE wl_content_edits SET whitelist_id = ?, hash_content_id = ? WHERE id = ? AND status = 'pending'")
           ->execute([$rec['kind'] === 'wl' ? $rec['id'] : null, $rec['kind'] === 'idx' ? $rec['id'] : null, (int)$id]);
        $n++;
    }
    return $n;
}

function richtextContentFor(PDO $db, array $cfg, string $hash, bool $asAdmin = false): array {
    $out = ['source_url' => null, 'source_trusted' => false, 'description_html' => '',
            'content_status' => 'none', 'format' => 'bbcode', 'rejected_note' => null,
            'kind' => null, 'author' => null, 'author_id' => null, 'author_avatar' => '',
            'credits' => [], 'author_hidden' => false];
    $rec = contentRecordFor($db, $hash);
    if ($rec === null) return $out;
    $out['kind'] = $rec['kind'];
    if (!empty($rec['banned']) && !$asAdmin) return $out;

    $status = (string)($rec['content_status'] ?? 'none');
    $out['content_status'] = $status;
    $out['format'] = (string)($rec['description_format'] ?? 'bbcode');
    $out['rejected_note'] = contentNoteText($rec['content_rejected_note'] ?? null);
    if (!$asAdmin && $status !== 'approved') return $out;

    $out['source_url'] = $rec['source_url'] ?: null;
    $out['source_trusted'] = $out['source_url'] ? richtextIsTrusted((string)$out['source_url'], $cfg) : false;
    $out['description_html'] = richtextRenderIn('description', $db, $rec['description'] ?? '', $out['format'], ['rt_magnet_self' => $hash] + $cfg,
                                                richtextViewerSignedIn($db));
    $out['author_id'] = $rec['content_user_id'];
    $author = contentAuthorRow($db, $rec['content_user_id']);
    $out['author_hidden'] = $author !== null && !$author['credit_public'];
    if ($out['author_hidden'] && !$asAdmin) $author = null;
    $out['author'] = $author !== null ? $author['username'] : null;
    $out['author_avatar'] = $author !== null
        ? userAvatarField($author, 20, getBaseUrl(), $cfg) : '';
    if (!$asAdmin) {
        $viewer = currentUser($db);
        $out['credits'] = contentCreditsForDisplay($db, $cfg, contentCreditsDecode($rec['content_credits'] ?? null, $rec['content_user_id']),
                                                   $viewer !== null ? (int)$viewer['id'] : null);
    }
    return $out;
}
