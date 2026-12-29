<?php
$input = readJsonBody();
$id = (int)($input['id'] ?? 0);
$victim = userFindById($db, $id);
if (!$victim) jsonResponse(['error' => __('api.users.not_found')], 404);
if (userIsRootAdmin($victim, $cfg)) jsonResponse(['error' => __('api.users.owner_cannot_delete')], 400);
if (($input['op'] ?? '') === 'count') {
    auditSuppress();
    jsonResponse(['success' => true, 'counts' => accountDataCounts($db, $id)]);
}
auditNote(['target_type' => 'user', 'target_id' => $victim['username']]);
requireAdminReauth((string)($input['confirm_password'] ?? ''), $cfg);
try {
    $gone = userDeleteCascade($db, $id, $cfg);
} catch (\Throwable $e) {
    error_log('[users] account #' . $id . ' was not deleted: ' . $e->getMessage());
    jsonResponse(['error' => __('api.users.delete_failed')], 503);
}
auditNote(['with' => ['name' => $victim['username']], 'detail' => ['id' => $id, 'removed' => $gone]]);
jsonResponse(['success' => true, 'removed' => $gone]);
