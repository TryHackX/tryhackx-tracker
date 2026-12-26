<?php
$lists = function (int $userId) use ($db, $cfg): array {
    $st = $db->prepare("SELECT l.id, l.name, l.description, l.description_format, (SELECT COUNT(*) FROM user_list_items i WHERE i.list_id = l.id) AS items
                          FROM user_lists l WHERE l.user_id = ? AND l.visibility = 'public' ORDER BY l.name, l.id LIMIT 200");
    $st->execute([$userId]);
    return array_map(fn($l) => ['id' => (int)$l['id'], 'name' => (string)$l['name'], 'items' => (int)$l['items'],
                                'excerpt' => listDescExcerpt($l['description'], $l['description_format'], $cfg)], $st->fetchAll(PDO::FETCH_ASSOC));
};
if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
    $u = userFindById($db, (int)($_GET['id'] ?? 0));
    if (!$u) jsonResponse(['error' => __('api.users.not_found')], 404);
    jsonResponse(['lists' => $lists((int)$u['id'])]);
}
$input = readJsonBody();
$op = strInput($input, 'op');
if (!in_array($op, ['hide', 'clear'], true)) jsonResponse(['error' => __('api.common.unknown_op')], 400);
$st = $db->prepare("SELECT * FROM user_lists WHERE id = ? AND visibility = 'public'");
$st->execute([(int)($input['list'] ?? 0)]);
$list = $st->fetch(PDO::FETCH_ASSOC);
$u = $list ? userFindById($db, (int)$list['user_id']) : null;
if (!$u) jsonResponse(['error' => __('api.lists.not_public')], 404);
if (!panelMayTouchAccount($db, $cfg, $u)) jsonResponse(['error' => __('api.users.owner_only_staff')], 403);

if ($op === 'hide') {
    $db->prepare("UPDATE user_lists SET visibility = 'private' WHERE id = ?")->execute([(int)$list['id']]);
} else {
    $db->prepare("UPDATE user_lists SET description = '' WHERE id = ?")->execute([(int)$list['id']]);
    imagesRefsTouch($db, $cfg, 'list', (string)$list['id']);
}
auditNote(['target_type' => 'user', 'target_id' => $u['username'], 'say' => 'user.list.' . $op, 'with' => ['name' => $u['username'], 'list' => $list['name']],
           'detail' => ['list' => (int)$list['id'], 'excerpt' => mb_substr((string)$list['description'], 0, 300)]]);
$lang = recipientLang($cfg, $u);
$told = $op === 'hide' ? 'notify.list_hidden' : 'notify.list_cleared';
userNotify($db, (int)$u['id'], 'account', langFor($lang, $told, ['name' => $list['name']]), langFor($lang, $told . '_body'));
jsonResponse(['success' => true, 'message' => __('api.lists.panel_' . $op), 'lists' => $lists((int)$u['id'])]);
