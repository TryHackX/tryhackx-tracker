<?php
$input = readJsonBody();
if (!$input) {
    jsonResponse(['error' => __('api.common.invalid_input')], 400);
}

$id = (int)($input['id'] ?? 0);
$newStatus = $input['status'] ?? '';
$adminResponse = reportTextClean($input['admin_response'] ?? '', REPORT_TEXT_MAX + 1);
$responseFormat = reportTextFormat($input['admin_response_format'] ?? 'plain', $cfg);
if (($why = reportTextValidate($adminResponse, $responseFormat, $cfg)) !== null) {
    jsonResponse(['error' => $why], 400);
}

if ($id < 1) {
    jsonResponse(['error' => __('api.appeal.invalid_id')], 400);
}

if (!in_array($newStatus, ['accepted', 'rejected'], true)) {
    jsonResponse(['error' => __('api.appeal.status_invalid')], 400);
}

$stmt = $db->prepare("SELECT * FROM appeals WHERE id = ?");
$stmt->execute([$id]);
$appeal = $stmt->fetch();
if (!$appeal) {
    jsonResponse(['error' => __('api.appeal.not_found')], 404);
}

$appealType = $appeal['appeal_type'] ?? 'unblock';

$free = $appealType === 'unblock' && $newStatus === 'accepted' && !empty($input['unblock']);
$block = $appealType === 'block' && $newStatus === 'accepted' && !empty($input['do_block']);
$listChange = null;
if ($free) $listChange = trackerUnblockHash($db, $cfg, $appeal['infoHash']);
if ($block) $listChange = trackerBlockHashes($db, $cfg, [$appeal['infoHash']], ['source' => 'appeal', 'source_id' => $id, 'reason' => 'Block request #' . $id . ' accepted']);
if ($listChange !== null && !$listChange['ok']) jsonResponse(['error' => __('api.appeal.list_not_changed', ['problem' => $listChange['problem']])], 409);

$stmt = $db->prepare("UPDATE appeals SET status = ?, admin_response = ?, admin_response_format = ? WHERE id = ?");
$stmt->execute([$newStatus, $adminResponse !== '' ? $adminResponse : null, $adminResponse !== '' ? $responseFormat : 'plain', $id]);

$unblocked = false;
$blocked = false;

if ($free) {
    $unblocked = true;
}

if ($block) {
    $db->prepare("UPDATE archives SET blocked = 1, checked = 1 WHERE id = ? AND infoHash = ?")->execute([(int)$appeal['report_id'], $appeal['infoHash']]);
    closeBlockedReports($db, $cfg, $appeal['infoHash'], [(int)$appeal['report_id']]);

    $blocked = true;
}

appealMail($db, $appeal, $newStatus, $cfg, [
    'listed' => $appealType === 'block' ? $blocked : $unblocked,
    'response' => $adminResponse,
    'response_format' => $responseFormat,
]);

$stmt = $db->prepare("SELECT * FROM appeals WHERE id = ?");
$stmt->execute([$id]);
$updatedAppeal = $stmt->fetch();
$archived = false;
if ($updatedAppeal) {
    $archived = archiveAppeal($db, $updatedAppeal);
}

$autoClosed = $listChange !== null ? closeFulfilledAppeals($db, $appeal['infoHash'], $appealType, $id, $cfg) : 0;

auditNote(['target_type' => 'appeal', 'target_id' => $id, 'say' => 'appeal.' . $newStatus, 'with' => ['id' => $id],
           'detail' => ['hash' => $appeal['infoHash'], 'type' => $appealType, 'unblocked' => $unblocked, 'blocked' => $blocked, 'auto_closed' => $autoClosed]]);
$response = [
    'success' => true,
    'message' => __('api.appeal.resolved', ['status' => $newStatus]),
    'unblocked' => $unblocked,
    'blocked' => $blocked,
    'auto_closed' => $autoClosed,
];
if (!empty($listChange['reload'])) $response['reload'] = $listChange['reload'];
if (!empty($listChange['warning'])) $response['blacklist_warning'] = $listChange['warning'];
jsonResponse($response);
