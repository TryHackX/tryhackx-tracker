<?php
$input = readJsonBody();
$id = (int)($input['id'] ?? 0);

if ($id < 1) {
    jsonResponse(['error' => __('api.common.invalid_id')], 400);
}

$stmt = $db->prepare("SELECT id, group_id FROM reports WHERE id = ?");
$stmt->execute([$id]);
$case = ($report = $stmt->fetch(PDO::FETCH_ASSOC)) ? reportCase($report) : 0;
$stmt = $db->prepare("SELECT id FROM reports WHERE (id = ? OR group_id = ?) AND checked = 0 AND blocked = 0 ORDER BY id");
$stmt->execute([$id, $case]);
$ids = $stmt->fetchAll(PDO::FETCH_COLUMN);
$stmt = $db->prepare("UPDATE reports SET opened_at = NOW() WHERE (id = ? OR group_id = ?) AND opened_at IS NULL AND checked = 0 AND blocked = 0");
$stmt->execute([$id, $case]);
if ($stmt->rowCount() === 0) {
    auditSuppress();
    jsonResponse(['success' => true, 'opened' => false]);
}
$mailed = ($cfg['report_mail_opened'] ?? '1') === '1' && sendUnderReviewNotification($db, $ids, $cfg);
jsonResponse(['success' => true, 'opened' => true, 'mailed' => $mailed]);
