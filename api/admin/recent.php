<?php
require_once __DIR__ . '/../../includes/cleanup.php';
$kinds = array_filter(explode(',', strInput($_GET, 'kinds'))) ?: CLEANUP_KINDS;
$user = (int)($_GET['user'] ?? 0);
$before = (int)($_GET['before'] ?? 0);
$list = recentEntries($db, $cfg, $kinds, $user > 0 ? $user : null, $before > 0 ? $before : null);
$may = panelCan($db, $cfg, 'panel.moderation.clean');
$owner = panelIsOwner($db);
foreach ($list['rows'] as &$r) {
    $r['may_clean'] = $may && $r['user_id'] !== null && $r['name'] !== null && ($owner || !$r['staff']);
    unset($r['key']);
}
unset($r);
jsonResponse(['success' => true, 'may_clean' => $may, 'undo_days' => cleanupUndoDays($cfg), 'cleanups' => $may && $before === 0 ? cleanupList($db, $cfg) : []] + $list);
