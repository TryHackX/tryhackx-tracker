<?php
$input = readJsonBody();
$rows = array_values(array_filter(reportsAsked($db, $input, 'reports'), static fn(array $r): bool => !$r['blocked']));
if (!$rows) jsonResponse(['error' => __('api.report.already_blocked_2')], 409);

$newChecked = array_key_exists('checked', $input) ? (int)!empty($input['checked']) : ($rows[0]['checked'] ? 0 : 1);
$stmt = $db->prepare("UPDATE reports SET checked = ?, checked_at = IF(? = 1, NOW(), NULL), opened_at = COALESCE(opened_at, NOW()) WHERE id = ? AND checked <> ?");
$changed = [];
foreach ($rows as $r) {
    $stmt->execute([$newChecked, $newChecked, $r['id'], $newChecked]);
    if ($stmt->rowCount()) $changed[] = (int)$r['id'];
}
if ($changed) sendStatusNotification($db, $changed, $newChecked ? 'checked' : 'opened', $cfg);
else auditSuppress();

jsonResponse([
    'success' => true,
    'checked' => $newChecked,
    'message' => $newChecked ? __('api.report.marked_checked') : __('api.report.unchecked'),
]);
