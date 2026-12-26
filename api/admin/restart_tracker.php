<?php
$input    = readJsonBody();
$password = (string)($input['password'] ?? '');

requireAdminReauth($password, $cfg);

$service = trim((string)($cfg['opentracker_service_name'] ?? ''));
if ($service === '') {
    jsonResponse(['error' => __('api.reload.no_service')], 400);
}
if (!isServiceNameValid($service)) {
    jsonResponse(['error' => __('api.reload.bad_service')], 400);
}

if (!trackerExecAvailable()) {
    jsonResponse(['error' => __('api.restart.exec_disabled')], 500);
}

$useSudo = (($cfg['opentracker_restart_use_sudo'] ?? '1') === '1');
$res    = runTrackerServiceCommand('restart', $cfg, true);
$outStr = $res['output'];
$ret    = $res['code'];

if ($res['ok']) {
    resetBlacklistChanges();
    whitelistNoteReloaded(true, $outStr ?? '');
    jsonResponse([
        'success' => true,
        'message' => __('api.restart.restarted', ['service' => $service]),
        'output'  => $outStr,
    ]);
}

if ($res['gone']) jsonResponse(['error' => __('api.restart.gone', ['service' => $service]), 'output' => $outStr], 500);

$hint = $useSudo
    ? __('api.restart.hint_sudo', ['service' => $service, 'user' => webAccount()])
    : __('api.restart.hint_nosudo', ['service' => $service]);

jsonResponse([
    'error'  => __('api.restart.failed', ['code' => (int)$ret, 'detail' => ($outStr !== '' ? $outStr : $hint)]),
    'output' => $outStr,
    'hint'   => $hint,
], 500);
