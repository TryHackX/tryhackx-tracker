<?php
$input = readJsonBody();
if (!$input) {
    jsonResponse(['error' => __('api.common.invalid_input')], 400);
}

$id = (int)($input['id'] ?? 0);
if ($id < 1) {
    jsonResponse(['error' => __('api.appeal.invalid_id')], 400);
}

$stmt = $db->prepare("SELECT * FROM appeal_archives WHERE id = ?");
$stmt->execute([$id]);
$appeal = $stmt->fetch();
if (!$appeal) {
    jsonResponse(['error' => __('api.appeal.archived_not_found')], 404);
}
auditNote(['target_type' => 'appeal', 'target_id' => $id, 'detail' => ['hash' => $appeal['infoHash'], 'type' => $appeal['appeal_type'] ?? 'unblock']]);

$isBlock = ($appeal['appeal_type'] ?? 'unblock') === 'block';
$done = $appeal['status'] === 'accepted' && isHashBlocked($db, $cfg, $appeal['infoHash']) === $isBlock;
$back = null;
if ($done && !empty($input['put_back'])) {
    $back = $isBlock ? trackerUnblockHash($db, $cfg, $appeal['infoHash'])
        : trackerBlockHashes($db, $cfg, [$appeal['infoHash']], $appeal['report_id']
            ? ['source' => 'report', 'source_id' => (int)$appeal['report_id'], 'reason' => 'Report #' . (int)$appeal['report_id'] . ' blocked']
            : ['source' => 'appeal', 'source_id' => $id, 'reason' => 'Appeal #' . $id . ' reopened']);
    if (!$back['ok']) jsonResponse(['error' => __('api.appeal.list_not_changed', ['problem' => $back['problem']])], 409);
}

$db->beginTransaction();
try {
    $db->prepare(
        "INSERT INTO appeals (id, infoHash, report_id, name, email, message, appeal_type, status, admin_response, admin_response_format, ip, timestamp)
         VALUES (?, ?, ?, ?, ?, ?, ?, 'pending', ?, ?, ?, ?)"
    )->execute([
        $appeal['id'], $appeal['infoHash'], $appeal['report_id'], $appeal['name'],
        $appeal['email'], $appeal['message'], $appeal['appeal_type'] ?? 'unblock',
        $appeal['admin_response'], (string)($appeal['admin_response_format'] ?? 'plain'), $appeal['ip'], $appeal['timestamp'],
    ]);
    $db->prepare("DELETE FROM appeal_archives WHERE id = ?")->execute([$id]);
    if ($back !== null && $appeal['report_id']) {
        foreach (['reports', 'archives'] as $t) $db->prepare("UPDATE `$t` SET blocked = ? WHERE id = ?")->execute([$isBlock ? 0 : 1, (int)$appeal['report_id']]);
    }
    $db->commit();
} catch (PDOException $e) {
    $db->rollBack();
    error_log('[appeal] restore_appeal failed: ' . $e->getMessage());
    jsonResponse(['error' => __('api.appeal.restore_db_error')], 500);
}
appealMail($db, $appeal, 'reopened', $cfg);

$is = !$done ? '' : ($back !== null ? ($isBlock ? 'now_unblocked' : 'now_blocked') : ($isBlock ? 'still_blocked' : 'still_unblocked'));
jsonResponse([
    'success' => true,
    'message' => __('api.appeal.restored') . ($is !== '' ? ' ' . __('api.appeal.torrent_' . $is) : ''),
]);
