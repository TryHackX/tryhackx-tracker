<?php
$done = [];
$blocked = false;
foreach (reportsAsked($db, readJsonBody(), 'archives') as $r) {
    $is = isHashBlocked($db, $cfg, (string)$r['infoHash']);
    if (!archiveMove($db, 'archives', 'reports', ['checked' => 0, 'checked_at' => null, 'blocked' => $is ? 1 : 0] + $r, 'checked = VALUES(checked), checked_at = VALUES(checked_at), blocked = VALUES(blocked), hide_public = VALUES(hide_public), no_mail = VALUES(no_mail)')) continue;
    $done[] = (int)$r['id'];
    $blocked = $blocked || $is;
}
if (!$done) jsonResponse(['error' => __('api.report.restore_db_error')], 500);

try {
    sendStatusNotification($db, $done, 'restored', $cfg);
} catch (Exception $e) {
}

jsonResponse(['success' => true, 'message' => __($blocked ? 'api.report.restored_blocked' : 'api.report.restored'), 'blocked' => $blocked]);
