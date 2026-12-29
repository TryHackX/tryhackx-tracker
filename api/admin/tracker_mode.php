<?php
$input = readJsonBody();
$op = (string)($input['op'] ?? 'status');
if (!in_array($op, ['status', 'switch'], true)) jsonResponse(['error' => __('api.common.unknown_op')], 400);

if ($op === 'status') {
    auditSuppress();
    $agree = scheduleModeAgreement($cfg, true);
    jsonResponse(['success' => $agree['known'], 'message' => scheduleAgreementText($agree)] + $agree);
}

$mode = (string)($input['mode'] ?? '');
if (!in_array($mode, ['whitelist', 'blacklist'], true)) {
    jsonResponse(['error' => __('api.schedule.mode_invalid')], 400);
}
requireAdminReauth((string)($input['password'] ?? ''), $cfg);

auditNote(['target_type' => 'setting', 'target_id' => 'tracker_mode']);
if (scheduleSwitchCommand($cfg) === '') {
    jsonResponse(['error' => __('api.schedule.no_switch_cmd_switch')], 409);
}

$out = ['ok' => true, 'changed' => false, 'from' => trackerMode($cfg), 'to' => $mode,
        'error' => null, 'output' => '', 'notes' => [], 'skipped' => null];
if (!scheduleSwitchTo($db, $cfg, $mode, $out)) {
    jsonResponse(['error' => $out['error'] ?? __('api.schedule.switch_failed_short'), 'output' => $out['output'],
                  'notes' => $out['notes']], 500);
}
scheduleRecordResult($out);
auditNote(['say' => 'api.schedule.now_in_mode', 'with' => ['mode' => $mode], 'detail' => ['from' => $out['from'], 'to' => $mode, 'notes' => $out['notes']]]);

$agree = scheduleModeAgreement($cfg, true);
jsonResponse([
    'success' => true,
    'message' => ($agree['known'] ? __('api.schedule.now_in_mode_confirmed', ['mode' => $mode]) : __('api.schedule.now_in_mode', ['mode' => $mode]))
               . ($out['notes'] ? ' ' . implode(' · ', $out['notes']) : ''),
    'mode' => $mode,
    'notes' => $out['notes'],
    'output' => $out['output'],
    'agreement' => $agree,
]);
