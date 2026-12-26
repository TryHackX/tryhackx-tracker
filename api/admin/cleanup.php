<?php
require_once __DIR__ . '/../../includes/cleanup.php';
auditSuppress();
$input = readJsonBody();
$op = strInput($input, 'op');
if (!in_array($op, ['count', 'start', 'step', 'undo'], true)) jsonResponse(['error' => __('api.common.unknown_op')], 400);

if ($op === 'step' || $op === 'undo') {
    $c = cleanupRow($db, (int)($input['cleanup'] ?? 0));
    if ($c === null) jsonResponse(['error' => __('api.cleanup.too_late'), 'code' => 'gone'], 404);
    if (cleanupTarget($db, $cfg, (int)$c['user_id']) === null) jsonResponse(['error' => __('api.cleanup.not_yours')], 403);
    if ($op === 'undo') {
        if (!cleanupUndo($db, $cfg, (int)$c['id'])) jsonResponse(['error' => __('api.cleanup.too_late'), 'code' => 'gone'], 409);
        $c = cleanupRow($db, (int)$c['id']);
    }
    $left = cleanupStep($db, $cfg, $c);
    jsonResponse(['success' => true, 'left' => $left, 'counts' => cleanupCounts($db, (int)$c['id'])]);
}

$user = cleanupTarget($db, $cfg, (int)($input['id'] ?? 0));
if ($user === null) jsonResponse(['error' => __('api.cleanup.not_yours')], 403);
$days = moderationDays($input['days'] ?? null) ?? 0;
if ($days < 1) jsonResponse(['error' => __('api.cleanup.days', ['max' => MODERATION_MAX_DAYS])], 400);
if ($op === 'count') {
    jsonResponse(['success' => true, 'counts' => array_map('count', cleanupPieces($db, (int)$user['id'], time() - $days * 86400, CLEANUP_KINDS))]);
}
$kinds = array_values(array_intersect(CLEANUP_KINDS, array_filter((array)($input['kinds'] ?? []), 'is_string')));
$reason = mb_substr(trim((string)preg_replace('/[\x00-\x1F\x7F]+/u', ' ', strInput($input, 'reason'))), 0, COMMENT_REASON_MAX);
$id = $kinds ? cleanupStart($db, $user, $days, $kinds, $reason !== '' ? $reason : __('api.cleanup.reason')) : null;
if ($id === null) jsonResponse(['error' => __('api.cleanup.nothing')], 409);
jsonResponse(['success' => true, 'cleanup' => $id, 'total' => array_sum(array_merge(...array_map('array_values', array_values(cleanupCounts($db, $id)))))]);
