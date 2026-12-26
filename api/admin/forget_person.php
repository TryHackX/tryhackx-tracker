<?php
$input = readJsonBody();
$id = (int)($input['id'] ?? 0);
$table = ['report' => 'archives', 'appeal' => 'appeal_archives'][is_string($input['kind'] ?? null) ? $input['kind'] : ''] ?? null;
if ($id < 1 || $table === null) jsonResponse(['error' => __('api.common.invalid_id')], 400);

$st = $db->prepare("SELECT * FROM `$table` WHERE id = ?");
$st->execute([$id]);
$row = $st->fetch(PDO::FETCH_ASSOC);
if (!$row) jsonResponse(['error' => __($table === 'archives' ? 'api.report.archived_not_found' : 'api.appeal.archived_not_found')], 404);

if ($table === 'archives') {
    archiveForgetPeople($db, $table, '(id = ? OR group_id = ?)', [$id, reportCase($row)]);
    $gone = $db->prepare('DELETE FROM sent_emails WHERE report_id = ?');
    foreach (reportCaseRows($db, $row) as $r) if ($r['archived']) $gone->execute([$r['id']]);
} else archiveForgetPeople($db, $table, 'id = ?', [$id]);
auditNote(['target_type' => $input['kind'], 'target_id' => $id, 'say' => 'report.forget.' . $input['kind'], 'with' => ['id' => $id]]);
jsonResponse(['success' => true]);
