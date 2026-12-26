<?php
$input = readJsonBody();
$password = strInput($input, 'password');
$reason = trim(strInput($input, 'reason'));

if ($password === '') {
    jsonResponse(['error' => __('api.report.admin_password_required')], 400);
}

requireAdminReauth($password, $cfg);

$table = trim(strInput($input, 'source')) === 'archives' ? 'archives' : 'reports';
$rows = reportsAsked($db, $input, $table);
$report = $rows[0] + ['torrents' => $rows];
$ids = array_map('intval', array_column($rows, 'id'));
$in = implode(',', $ids);

$waiting = $db->query("SELECT * FROM appeals WHERE report_id IN ($in) AND status = 'pending'")->fetchAll();

$db->beginTransaction();
try {
    foreach (['sent_emails' => 'report_id', 'appeals' => 'report_id', 'appeal_archives' => 'report_id', $table => 'id'] as $from => $key) $db->exec("DELETE FROM `$from` WHERE `$key` IN ($in)");
    $db->commit();
} catch (\Exception $e) {
    $db->rollBack();
    error_log('[reports] delete_permanently failed: ' . $e->getMessage());
    jsonResponse(['error' => __('api.report.delete_db_error')], 500);
}

$unblock = null;
if (!empty($input['unblock']) && panelCan($db, $cfg, 'panel.reports.block')) {
    foreach ($rows as $r) {
        $unblock = trackerUnblockHash($db, $cfg, $r['infoHash']);
        if (!$unblock['ok']) break;
    }
}

if (isset($input['no_mail'])) $report['no_mail'] = !empty($input['no_mail']) ? 1 : 0;
$emailSent = sendDeletionNotification($db, $report, $reason, $cfg);
$db->exec("DELETE FROM sent_emails WHERE report_id IN ($in)");
foreach ($waiting as $a) appealMail($db, $a, 'auto_closed', $cfg);

auditNote(['detail' => ['hash' => $report['infoHash'], 'title' => mb_substr((string)$report['objectTitle'], 0, 120), 'was_blocked' => (int)$report['blocked'], 'from' => $table, 'reason' => mb_substr($reason, 0, 200)] + (count($ids) > 1 ? ['ids' => $ids] : [])]);
$response = [
    'success' => true,
    'message' => __('api.report.deleted_permanently', ['notified' => $emailSent ? __('api.report.yes') : __('api.report.no')]),
    'unblocked' => !empty($unblock['ok']),
    'appeals_closed' => count($waiting),
];
if (!empty($unblock['reload'])) $response['reload'] = $unblock['reload'];
if ($unblock !== null && ($unblock['problem'] ?? $unblock['warning']) !== null) $response['blacklist_warning'] = $unblock['problem'] ?? $unblock['warning'];
jsonResponse($response);
