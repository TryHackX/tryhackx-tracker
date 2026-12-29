<?php
if (!usersEnabled($cfg)) jsonResponse(['error' => 'accounts_disabled'], 400);
$u = currentUser($db);
if (!$u) jsonResponse(['error' => 'login_required'], 401);

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $input = readJsonBody();
    requireCsrf($input['csrf_token'] ?? null);
    $upTo = (int)($input['up_to'] ?? 0) ?: PHP_INT_MAX;
    if (!empty($input['delete_read'])) {
        $st = $db->prepare("DELETE FROM user_notifications WHERE user_id = ? AND read_at IS NOT NULL AND id <= ?");
        $st->execute([(int)$u['id'], $upTo]);
        jsonResponse(['success' => true, 'deleted' => $st->rowCount()]);
    }
    if (!empty($input['all'])) {
        $st = $db->prepare("UPDATE user_notifications SET read_at = NOW() WHERE user_id = ? AND read_at IS NULL AND id <= ?");
        $st->execute([(int)$u['id'], $upTo]);
        jsonResponse(['success' => true, 'marked' => $st->rowCount()]);
    }
    $ids = array_values(array_filter(array_map('intval', (array)($input['ids'] ?? [])), fn($v) => $v > 0));
    if (!$ids) jsonResponse(['error' => __('api.notifications.no_ids')], 400);
    $in = implode(',', array_fill(0, count($ids), '?'));
    $st = $db->prepare("UPDATE user_notifications SET read_at = NOW() WHERE user_id = ? AND read_at IS NULL AND id IN ($in)");
    $st->execute(array_merge([(int)$u['id']], $ids));
    jsonResponse(['success' => true, 'marked' => $st->rowCount()]);
}

$perPage = 10;
$page = max(1, (int)($_GET['page'] ?? 1));
$cnt = $db->prepare("SELECT COUNT(*) AS total, COUNT(read_at) AS seen, IFNULL(MAX(id), 0) AS newest FROM user_notifications WHERE user_id = ?");
$cnt->execute([(int)$u['id']]);
$all = array_map('intval', $cnt->fetch(PDO::FETCH_ASSOC));
$total = $all['total'];
$pages = max(1, (int)ceil($total / $perPage));
$page = min($page, $pages);
$cols = 'id, type, title, body, created_at, read_at, link';
try {
    $db->query("SELECT link FROM user_notifications LIMIT 0");
} catch (\Throwable $e) {
    $cols = 'id, type, title, body, created_at, read_at, NULL AS link';
}
$hasRich = true;
try {
    $db->query("SELECT rich, rich_format FROM user_notifications LIMIT 0");
} catch (\Throwable $e) {
    $hasRich = false;
}
$cols .= $hasRich ? ', rich, rich_format' : ', NULL AS rich, NULL AS rich_format';
$st = $db->prepare("SELECT $cols FROM user_notifications
                    WHERE user_id = ? ORDER BY (read_at IS NULL) DESC, id DESC LIMIT ? OFFSET ?");
$st->bindValue(1, (int)$u['id'], PDO::PARAM_INT);
$st->bindValue(2, $perPage, PDO::PARAM_INT);
$st->bindValue(3, ($page - 1) * $perPage, PDO::PARAM_INT);
$st->execute();
$rows = [];
foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $n) {
    $n['id'] = (int)$n['id'];
    $n['created_time'] = userDisplayAt($n['created_at'], $u, $cfg);
    $src = (string)($n['rich'] ?? '');
    $fmt = (string)($n['rich_format'] ?? '');
    unset($n['rich']);
    $n['rich_format'] = $src !== '' ? $fmt : null;
    $n['rich_html'] = '';
    $n['rich_doc'] = '';
    if ($src !== '' && in_array($fmt, richtextRichFormats(), true)) {
        $n['rich_html'] = richtextRender($src, $fmt, $cfg, true);
    } elseif ($src !== '' && $fmt === 'html') {
        $clean = htmlSafeClean($src, 'site');
        if ($clean !== '') $n['rich_doc'] = htmlSafeSiteFrame($clean);
    }
    $rows[] = $n;
}
jsonResponse(['success' => true, 'notifications' => $rows, 'total' => $total, 'page' => $page, 'pages' => $pages,
              'unread' => $total - $all['seen'], 'read' => $all['seen'], 'newest' => $all['newest']]);
