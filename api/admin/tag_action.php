<?php
$input = readJsonBody();
$op = (string)($input['op'] ?? '');
$forumOps = ['forum_approve', 'forum_ignore', 'forum_target', 'forum_import', 'forum_all', 'forum_refresh'];
$changeOps = ['change_approve', 'change_reject', 'change_remove'];
$catOps = ['cat_add', 'cat_save', 'cat_move', 'cat_delete', 'cat_assign', 'sugg_accept', 'sugg_reject', 'grp_add', 'grp_save', 'grp_move', 'grp_delete', 'cat_group'];
if (!in_array($op, array_merge(['approve', 'reject', 'save', 'hide', 'unhide', 'delete', 'merge'], $forumOps, $changeOps, $catOps), true)) jsonResponse(['error' => 'invalid'], 400);
$manage = panelCan($db, $cfg, 'panel.tags.manage');
$actor = (int)($_SESSION['admin_via_user'] ?? 0) ?: null;
if (in_array($op, $catOps, true)) {
    if (!$manage) jsonResponse(['success' => false, 'error' => 'forbidden', 'message' => tagsMessage(['error' => 'forbidden'])], 403);
    $r = in_array($op, ['grp_add', 'grp_save', 'grp_move', 'grp_delete', 'cat_group'], true) ? tagsGroupAction($db, $op, $input) : tagsCatAction($db, $op, $input, $actor);
    if (empty($r['ok'])) jsonResponse(['success' => false, 'error' => $r['error'], 'message' => tagsMessage($r)], 400);
    auditNote(['target_type' => 'tag_category', 'target_id' => is_string($input['name'] ?? null) && $input['name'] !== '' ? $input['name'] : (int)($input['id'] ?? $input['category'] ?? 0),
               'detail' => auditBody()[1] + ['n' => (int)$r['n']]]);
    jsonResponse(['success' => true, 'n' => (int)$r['n']]);
}
if (in_array($op, $changeOps, true)) {
    if ($op === 'change_remove' && !$manage && !userCan($db, $cfg, 'tags.moderate')) jsonResponse(['success' => false, 'error' => 'forbidden', 'message' => tagsMessage(['error' => 'forbidden'])], 403);
    $r = tagsChangesAction($db, $op, (array)($input['items'] ?? []), $actor, !empty($input['all']));
    if (empty($r['ok'])) jsonResponse(['success' => false, 'error' => $r['error'], 'message' => tagsMessage($r)], 400);
    $items = array_slice(array_filter((array)($input['items'] ?? []), 'is_array'), 0, 20);
    auditNote(['target_type' => 'hash', 'target_id' => !empty($input['all']) ? '*' : (string)($items[0]['hash'] ?? ''), 'with' => ['n' => (int)$r['n']],
               'detail' => ['items' => array_map(fn($one) => mb_substr(($one['hash'] ?? '') . ' ' . ($one['tag'] ?? ''), 0, 90), $items), 'n' => (int)$r['n']]]);
    jsonResponse(['success' => true, 'n' => (int)$r['n']]);
}
if (in_array($op, $forumOps, true)) {
    if (!$manage) jsonResponse(['success' => false, 'error' => 'forbidden', 'message' => tagsMessage(['error' => 'forbidden'])], 403);
    $r = tagsForumDecide($db, $cfg, $op, $input);
    if (empty($r['ok'])) jsonResponse(['success' => false, 'error' => $r['error'], 'message' => tagsMessage($r)], 400);
    $slugs = array_map(fn($s) => is_string($s) ? $s : '', (array)($input['slugs'] ?? [$input['slug'] ?? '']));
    auditNote(['target_type' => 'forum_tag', 'target_id' => implode(', ', array_filter($slugs)) ?: '#' . (int)($input['client'] ?? 0),
               'detail' => ['client' => (int)($input['client'] ?? 0), 'to' => is_string($input['target'] ?? null) ? $input['target'] : null, 'on' => $op === 'forum_import' ? !empty($input['on']) : null, 'n' => (int)$r['n']]]);
    jsonResponse(['success' => true, 'n' => (int)$r['n'], 'added' => (int)($r['added'] ?? 0), 'removed' => (int)($r['removed'] ?? 0), 'skipped' => $r['skipped'] ?? []]);
}
$ids = array_slice(array_filter(array_map('strval', (array)($input['ids'] ?? [$input['id'] ?? ''])), 'strlen'), 0, 50);
$name = is_string($input['name'] ?? null) ? $input['name'] : '';
$names = [];
if ($ids) {
    $in = implode(',', array_fill(0, count($ids), '?'));
    $st = $db->prepare("SELECT name FROM tags WHERE id IN ($in)");
    $st->execute($ids);
    $names = $st->fetchAll(PDO::FETCH_COLUMN);
}
auditNote(['target_type' => 'tag', 'target_id' => $names ? mb_strimwidth(implode(', ', $names), 0, 80, '…') : ($name !== '' ? $name : implode(', ', $ids)),
           'detail' => ['ids' => $ids, 'into' => $op === 'merge' ? $input['into'] ?? null : null, 'name' => $name !== '' ? $name : null]]);
$r = tagsAdminAction($db, $cfg, $op, $input, $manage, $actor);
if (empty($r['ok'])) jsonResponse(['success' => false, 'error' => $r['error'], 'message' => tagsMessage($r)], $r['error'] === 'forbidden' ? 403 : 400);
jsonResponse(['success' => true, 'n' => (int)$r['n']]);
