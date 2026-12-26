<?php
$input = readJsonBody();
$op = (string)($input['op'] ?? '');
if (!in_array($op, ['status', 'plan', 'apply', 'revert'], true)) {
    jsonResponse(['error' => __('api.common.unknown_op')], 400);
}
if ($op === 'status' || $op === 'plan') auditSuppress();
if (!livesyncEnabled($cfg)) {
    jsonResponse(['error' => __('api.livesync.off')], 409);
}

if ($op === 'status') {
    $status = livesyncStatus($cfg, true);
    jsonResponse(['success' => true, 'status' => $status + ['differs' => livesyncDiffers($cfg, $status)], 'warnings' => livesyncWarnings($cfg)]);
}

$problems = livesyncValidate($cfg);
if ($problems && $op !== 'revert') {
    jsonResponse(['error' => $problems[0], 'problems' => $problems], 400);
}

if ($op === 'plan') {
    $r = livesyncRun($cfg, array_merge(['plan'], livesyncArgs($cfg)));
    if (!$r['ok']) jsonResponse(['error' => $r['error'] ?? __('api.livesync.helper_refused')], 400);
    jsonResponse(['success' => true] + (array)$r['json']);
}

requireAdminReauth((string)($input['password'] ?? ''), $cfg);

if ($op === 'revert') {
    $r = livesyncRun($cfg, ['revert']);
    livesyncStatus($cfg, true);
    if (!$r['ok']) jsonResponse(['error' => $r['error'] ?? __('api.livesync.helper_refused')], 500);
    jsonResponse(['success' => true, 'message' => __('api.livesync.reverted')] + (array)$r['json']);
}

$r = livesyncRun($cfg, array_merge(['apply'], livesyncArgs($cfg)));
livesyncStatus($cfg, true);
if (!$r['ok']) jsonResponse(['error' => $r['error'] ?? __('api.livesync.helper_refused')], 500);
jsonResponse(['success' => true,
              'message' => __('api.livesync.armed')] + (array)$r['json']);
