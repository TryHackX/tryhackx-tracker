<?php
require_once __DIR__ . '/../../includes/contentqueue.php';
$input = readJsonBody();
$op = (string)($input['op'] ?? '');
if (!in_array($op, ['list', 'item', 'ids', 'bulk', 'approve', 'reject', 'clear', 'edits', 'edit_apply', 'edit_reject'], true)) {
    jsonResponse(['error' => __('api.common.unknown_op')], 400);
}
if (in_array($op, ['list', 'item', 'ids', 'edits'], true)) auditSuppress();

$needPassword = static function () use ($db, $cfg): bool {
    $via = (int)($_SESSION['admin_via_user'] ?? 0);
    return $via <= 0 || !userIdHasPermission($db, $cfg, $via, 'content.delete_any');
};
$refuseStrangers = static function (array $who): void {
    if ($who) jsonResponse(['error' => __('api.content.private_picture', ['user' => implode(', ', array_unique($who))]), 'code' => 'private_picture'], 409);
};

if ($op === 'list') {
    $f = contentQueueFilter($input, repMode($cfg) === 'stars');
    $per = (int)($input['per'] ?? 25);
    if (!in_array($per, [25, 50, 100], true)) $per = 25;
    $cs = $db->prepare("SELECT (SELECT COUNT(*) " . $f['fromW'] . ") + (SELECT COUNT(*) " . $f['fromC'] . ")");
    $cs->execute($f['args']);
    $total = (int)$cs->fetchColumn();
    $pages = max(1, (int)ceil($total / $per));
    $page = max(1, min((int)($input['page'] ?? 1), $pages));
    $rows = contentQueueRows($db, $cfg, contentQueueKeys($db, $f, $per, ($page - 1) * $per));
    $edits = (int)$db->query("SELECT COUNT(*) FROM wl_content_edits WHERE status = 'pending'")->fetchColumn();
    jsonResponse(['success' => true, 'rows' => $rows, 'total' => $total, 'page' => $page, 'pages' => $pages, 'per' => $per,
                  'status' => $f['status'], 'source' => $f['source'], 'format' => $f['format'], 'sort' => $f['sort'],
                  'waiting' => contentPendingCount($db), 'edits_pending' => $edits, 'rep_mode' => repMode($cfg),
                  'may_punish' => panelCan($db, $cfg, 'panel.moderation.handle'), 'need_password' => $needPassword(),
                  'review_on' => ($cfg['wl_content_review'] ?? '1') === '1']);
}

if ($op === 'ids') {
    $f = contentQueueFilter($input, repMode($cfg) === 'stars');
    jsonResponse(['success' => true, 'items' => contentQueueKeys($db, $f, 2000, 0, true)]);
}

if ($op === 'item') {
    $id = (int)($input['id'] ?? 0);
    $kind = (string)($input['kind'] ?? 'wl');
    if ($id < 1 || !in_array($kind, ['wl', 'idx'], true)) jsonResponse(['error' => __('api.content.invalid_id')], 400);
    $row = contentRowById($db, $kind, $id);
    if (!$row) jsonResponse(['error' => __('api.content.invalid_id')], 404);
    jsonResponse(['success' => true, 'id' => $id, 'kind' => $kind,
                  'sha' => hash('sha256', (string)$row['description_format'] . "\n" . (string)($row['description'] ?? '')),
                  'description_html' => richtextRenderIn('description', $db, (string)($row['description'] ?? ''), (string)$row['description_format'],
                                                         ['rt_magnet_self' => (string)$row['info_hash']] + $cfg, true)]);
}

if ($op === 'bulk') {
    $action = (string)($input['action'] ?? '');
    if (!in_array($action, ['approve', 'reject', 'clear'], true)) jsonResponse(['error' => __('api.common.unknown_op')], 400);
    if ($action === 'clear' && $needPassword()) requireAdminReauth((string)($input['password'] ?? ''), $cfg);
    $items = is_array($input['items'] ?? null) ? array_slice($input['items'], 0, 200) : [];
    $note = (string)($input['note'] ?? '');
    $done = 0;
    $failed = 0;
    $changed = 0;
    $seen = [];
    $hashes = [];
    foreach ($items as $it) {
        $kind = is_array($it) ? (string)($it['kind'] ?? '') : '';
        $id = is_array($it) ? (int)($it['id'] ?? 0) : 0;
        if ($id < 1 || !in_array($kind, ['wl', 'idx'], true) || isset($seen[$kind . $id])) { $failed++; continue; }
        $seen[$kind . $id] = true;
        $was = contentRowById($db, $kind, $id);
        if ($action !== 'clear' && !contentQueueShaOk($was, $it['sha'] ?? null)) { $changed++; continue; }
        if ($was) $hashes[] = (string)$was['info_hash'];
        $ok = $action === 'approve' ? contentApprove($db, $cfg, $kind, $id)
            : ($action === 'reject' ? contentReject($db, $cfg, $kind, $id, $note) : forumDescDelete($db, $cfg, $kind, $id, !empty($input['resend']), !empty($input['tell'])));
        if ($ok) $done++; else $failed++;
    }
    auditNote(['action' => 'content.bulk_' . $action, 'target_type' => 'hash', 'target_id' => $hashes[0] ?? '', 'with' => ['n' => $done],
               'detail' => ['hashes' => array_slice($hashes, 0, 50), 'done' => $done, 'failed' => $failed, 'changed' => $changed]]);
    jsonResponse(['success' => true, 'done' => $done, 'failed' => $failed, 'changed' => $changed, 'waiting' => contentPendingCount($db)]);
}

if ($op === 'edits') {
    $total = (int)$db->query("SELECT COUNT(*) FROM wl_content_edits WHERE status = 'pending'")->fetchColumn();
    $pages = max(1, (int)ceil($total / 25));
    $page = max(1, min((int)($input['page'] ?? 1), $pages));
    $st = $db->prepare(
        "SELECT e.id, e.whitelist_id, e.hash_content_id, e.info_hash, e.source_url, e.description, e.description_format,
                e.kind AS edit_kind, e.base_sha, e.created_at, e.ip, e.user_id, e.note, u.username AS author, u.avatar_sha AS author_avatar_sha,
                u.content_credit_public AS author_credit_public,
                COALESCE(w.name, i.name) AS name,
                COALESCE(w.source_url, c.source_url) AS cur_source_url,
                COALESCE(w.description, c.description) AS cur_description,
                COALESCE(w.description_format, c.description_format, 'bbcode') AS cur_format,
                COALESCE(w.content_status, c.content_status, 'none') AS cur_status,
                COALESCE(w.content_user_id, c.content_user_id) AS cur_user_id, COALESCE(w.content_credits, c.content_credits) AS cur_credits,
                ua.username AS cur_author, f.url AS forum_url, f.author_name AS forum_author, f.forum_at,
                CASE WHEN e.whitelist_id IS NOT NULL THEN 'wl' ELSE 'idx' END AS kind
           FROM wl_content_edits e
           LEFT JOIN whitelist w ON w.id = e.whitelist_id
           LEFT JOIN hash_content c ON c.id = e.hash_content_id
           LEFT JOIN index_hashes i ON i.info_hash = e.info_hash
           LEFT JOIN users u ON u.id = e.user_id
           LEFT JOIN users ua ON ua.id = COALESCE(w.content_user_id, c.content_user_id)
           LEFT JOIN forum_descs f ON f.edit_id = e.id
          WHERE e.status = 'pending' ORDER BY e.created_at, e.id LIMIT 25 OFFSET ?");
    $st->bindValue(1, ($page - 1) * 25, PDO::PARAM_INT);
    $st->execute();
    $rows = $st->fetchAll();
    foreach ($rows as &$r) {
        $r['sha'] = hash('sha256', (string)$r['description_format'] . "\n" . (string)($r['description'] ?? ''));
        $cur = ['description' => $r['cur_description'], 'description_format' => $r['cur_format'], 'source_url' => $r['cur_source_url'], 'content_status' => $r['cur_status']];
        $r = contentEditNow($db, $cfg, $cur, $r);
        $r['stale'] = contentEditStale($cur, $r);
        $r['new_html'] = richtextRenderIn('description', $db, $r['description'] ?? '', (string)$r['description_format'], ['rt_magnet_self' => (string)$r['info_hash']] + $cfg, true);
        $r['cur_html'] = richtextRenderIn('description', $db, $r['cur_description'] ?? '', (string)$r['cur_format'], ['rt_magnet_self' => (string)$r['info_hash']] + $cfg, true);
        $r['new_trusted'] = $r['source_url'] ? richtextIsTrusted((string)$r['source_url'], $cfg) : false;
        $r['author_avatar'] = contentQueueFace($r, $cfg);
        $r['author_hidden'] = $r['author'] !== null && (int)($r['author_credit_public'] ?? 1) !== 1;
        $pv = contentEditPreview($cur, $r);
        $r['edit_kind'] = $pv['kind'];
        $r['share'] = $pv['share'];
        $r['as_rewrite'] = $pv['as_rewrite'];
        $r['strangers'] = array_values(array_unique(imagesStrangersIn($db, $cfg, ['content_user_id' => $r['cur_user_id'], 'content_credits' => $r['cur_credits'], 'description' => $r['description']],
                                                                     (int)$r['user_id'])));
        unset($r['author_avatar_sha'], $r['author_credit_public'], $r['cur_status'], $r['cur_user_id'], $r['cur_credits'], $r['description'], $r['cur_description'], $r['base_sha']);
    }
    unset($r);
    jsonResponse(['success' => true, 'rows' => $rows, 'total' => $total, 'page' => $page, 'pages' => $pages, 'waiting' => contentPendingCount($db), 'edits_pending' => $total]);
}

if ($op === 'edit_apply' || $op === 'edit_reject') {
    $eid = (int)($input['id'] ?? 0);
    if ($eid < 1) jsonResponse(['error' => __('api.content.invalid_id')], 400);
    $e = contentEditById($db, $eid);
    if (!$e) jsonResponse(['error' => __('api.content.proposal_gone')], 404);
    if ($op === 'edit_apply' && !contentQueueShaOk($e, $input['sha'] ?? null)) jsonResponse(['error' => __('api.content.changed'), 'changed' => true], 409);
    auditNote(['target_type' => 'hash', 'target_id' => (string)$e['info_hash']]);
    if ($op === 'edit_reject') {
        if (!contentEditReject($db, $cfg, $e)) jsonResponse(['error' => __('api.content.proposal_gone')], 404);
        auditNote(['detail' => ['proposal' => $eid, 'kind' => $e['edit_kind']]]);
        jsonResponse(['success' => true, 'message' => __('api.content.proposal_rejected')]);
    }
    $cur = contentRowById($db, (string)$e['kind'], (int)$e['target_id']);
    if ($cur && empty($input['force']) && contentEditStale($cur, $e)) {
        auditSuppress();
        jsonResponse(['error' => __('api.content.stale'), 'stale' => true], 409);
    }
    if ($cur) $e = contentEditNow($db, $cfg, $cur, $e);
    $refuseStrangers($cur ? imagesStrangersIn($db, $cfg, $cur, (int)$e['user_id'], (string)$e['description']) : []);
    $pv = $cur ? contentEditPreview($cur, $e) : ['kind' => $e['edit_kind'], 'share' => 0, 'as_rewrite' => false];
    if (!contentEditApply($db, $cfg, $e)) jsonResponse(['error' => __('api.content.proposal_gone')], 404);
    $removal = contentEditIsRemoval($e);
    $asEdit = $removal || ($pv['kind'] === 'edit' && !$pv['as_rewrite']);
    auditNote(['detail' => ['proposal' => $eid, 'kind' => $asEdit ? 'edit' : 'rewrite', 'share' => $asEdit ? $pv['share'] : null]]);
    jsonResponse(['success' => true, 'kind' => $asEdit ? 'edit' : 'rewrite', 'share' => $asEdit ? $pv['share'] : null,
                  'message' => $removal ? __('api.content.removal_applied', ['pct' => $pv['share']])
                      : ($asEdit ? __('api.content.edit_applied', ['pct' => $pv['share']]) : __('api.content.proposal_applied'))]);
}

$id = (int)($input['id'] ?? 0);
if ($id < 1) jsonResponse(['error' => __('api.content.invalid_id')], 400);
$kind = (string)($input['kind'] ?? 'wl');
if (!in_array($kind, ['wl', 'idx'], true)) jsonResponse(['error' => __('api.content.invalid_id')], 400);

$rec = contentRowById($db, $kind, $id);
if ($rec) auditNote(['target_type' => 'hash', 'target_id' => (string)$rec['info_hash'], 'detail' => ['title' => mb_substr(contentNameFor($db, (string)$rec['info_hash']), 0, 120), 'author_id' => $rec['content_user_id'] ?? null]]);
if (($op === 'approve' || $op === 'reject') && !contentQueueShaOk($rec, $input['sha'] ?? null)) {
    jsonResponse(['error' => __('api.content.changed'), 'changed' => true], 409);
}

if ($op === 'approve') {
    $refuseStrangers(($row = contentRowById($db, $kind, $id)) ? imagesStrangersIn($db, $cfg, $row) : []);
    if (!contentApprove($db, $cfg, $kind, $id)) jsonResponse(['error' => __('api.content.invalid_id')], 404);
    jsonResponse(['success' => true, 'message' => __('api.content.published'), 'waiting' => contentPendingCount($db)]);
}

if ($op === 'reject') {
    if (!contentReject($db, $cfg, $kind, $id, (string)($input['note'] ?? ''))) jsonResponse(['error' => __('api.content.invalid_id')], 404);
    jsonResponse(['success' => true, 'message' => __('api.content.rejected'), 'waiting' => contentPendingCount($db)]);
}

if ($needPassword()) requireAdminReauth((string)($input['password'] ?? ''), $cfg);
if (forumDescDelete($db, $cfg, $kind, $id, !empty($input['resend']), !empty($input['tell']))) auditSuppress();
jsonResponse(['success' => true, 'message' => __('api.content.deleted'), 'waiting' => contentPendingCount($db)]);
