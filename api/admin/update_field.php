<?php
$input = readJsonBody();
$id = (int)($input['id'] ?? 0);
$field = $input['field'] ?? '';
$value = typedText(strInput($input, 'value'));
$table = $input['source'] ?? 'reports';

if ($id < 1) {
    jsonResponse(['error' => __('api.common.invalid_id')], 400);
}

$choices = ['hide_public', 'no_mail'];
$allowed = ['company', 'representative', ...$choices];
if (!in_array($field, $allowed, true)) {
    jsonResponse(['error' => __('api.report.field_not_editable')], 400);
}
if (in_array($field, $choices, true)) $value = $value === '1' ? '1' : '0';

$allowedTables = ['reports', 'archives'];
if (!in_array($table, $allowedTables, true)) {
    jsonResponse(['error' => __('api.report.invalid_source')], 400);
}

if (mb_strlen($value) > 255) {
    jsonResponse(['error' => __('api.report.value_length')], 400);
}

$stmt = $db->prepare("SELECT id, group_id FROM $table WHERE id = ?");
$stmt->execute([$id]);
$report = $stmt->fetch(PDO::FETCH_ASSOC);
if (!$report) {
    jsonResponse(['error' => __('api.report.record_not_found')], 404);
}
if ($report['group_id'] === null) $db->prepare("UPDATE $table SET $field = ? WHERE id = ?")->execute([$value, $id]);
else foreach ($allowedTables as $table) $db->prepare("UPDATE $table SET $field = ? WHERE group_id = ?")->execute([$value, $report['group_id']]);

auditNote(['target_type' => 'report', 'target_id' => $id, 'with' => ['id' => $id], 'detail' => ['field' => $field, 'in' => $table]]);
jsonResponse(['success' => true, 'value' => $value]);
