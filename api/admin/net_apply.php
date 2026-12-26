<?php
$input = readJsonBody();
$op    = strtolower(trim((string)($input['op'] ?? 'apply')));
$known = ['apply', 'monitor', 'off', 'panic', 'restore', 'egress', 'preview'];
if (!in_array($op, $known, true)) {
    jsonResponse(['error' => __('api.admin.unknown_op_list', ['ops' => implode(', ', $known)])], 400);
}
if ($op === 'preview') auditSuppress();

if (netlimitCommand($cfg) === '') {
    jsonResponse(['error' => __('api.net.no_helper')], 400);
}
if (!trackerExecAvailable()) {
    jsonResponse(['error' => __('api.helper.exec_disabled')], 500);
}

if ($op !== 'preview') {
    $password = (string)($input['password'] ?? '');
    requireAdminReauth($password, $cfg);
}

if (!in_array($op, ['preview', 'panic'], true) && tunerBusy()) jsonResponse(['error' => __('api.tuner.busy')], 409);

$pps   = isset($input['pps'])   ? (int)$input['pps']   : netlimitPps($cfg);
$burst = isset($input['burst']) ? (int)$input['burst'] : netlimitBurst($cfg);
$port  = isset($input['port'])  ? (int)$input['port']  : netlimitPort($cfg);

$windowOver = static fn(bool $ended): string => $ended ? ' ' . __('api.net.window_over') : '';

switch ($op) {
    case 'preview':
        $r = netlimitApply($cfg, $pps, $burst, $port, true, 'preview');
        if (!$r['ok']) jsonResponse(['error' => $r['error'] ?? __('api.net.preview_failed'), 'output' => $r['output']], 400);
        jsonResponse(['success' => true, 'dry_run' => true, 'ruleset' => (string)($r['json']['ruleset'] ?? ''),
                      'pps' => (int)($r['json']['pps'] ?? $pps), 'burst' => (int)($r['json']['burst'] ?? $burst),
                      'port' => (int)($r['json']['port'] ?? $port), 'file' => (string)($r['json']['file'] ?? '')]);

    case 'monitor':
        $r = netlimitApplyMonitor($cfg, $port, false, 'admin');
        if (!$r['ok']) jsonResponse(['error' => $r['error'] ?? __('api.net.monitor_failed'), 'output' => $r['output']], 500);
        setSettings($db, ['net_monitor_enabled' => '1', 'net_limit_enabled' => '0',
                          'net_limit_port' => (string)netlimitClampInt($port, 1, 65535, 6969)]);
        jsonResponse(['success' => true, 'mode' => 'count', 'applied' => $r['json'],
                      'persistent' => !empty($r['json']['persistent']),
                      'message' => __('api.net.counting_started', ['port' => (int)($r['json']['port'] ?? $port)]) . $windowOver(netlimitDecided())]);

    case 'apply':
        if (netlimitUnderCeiling($cfg, $pps) < $pps) jsonResponse(['error' => __('api.net.over_ceiling', ['pps' => langNumber($pps), 'max' => langNumber(netlimitCeiling($cfg))])], 400);
        $r = netlimitApplyAndRemember($db, $cfg, $pps, $burst, $port, 'admin');
        if (!$r['ok']) jsonResponse(['error' => $r['error'] ?? __('api.net.apply_failed'), 'output' => $r['output']], 500);
        jsonResponse(['success' => true, 'message' => __('api.net.inbound_set', ['pps' => langNumber((int)($r['json']['pps'] ?? $pps))]) . $windowOver($r['panic_ended']),
                      'applied' => $r['json'], 'persistent' => !empty($r['json']['persistent'])]);

    case 'off':
        $r = netlimitOff($cfg, false, 'admin');
        if (!$r['ok']) jsonResponse(['error' => $r['error'] ?? __('api.net.off_failed'), 'output' => $r['output']], 500);
        setSettings($db, ['net_limit_enabled' => '0', 'net_auto_enabled' => '0']);
        jsonResponse(['success' => true, 'message' => __('api.net.inbound_removed') . $windowOver(netlimitDecided()), 'applied' => $r['json']]);

    case 'panic':
        $minutes = isset($input['minutes']) ? (int)$input['minutes'] : NET_PANIC_MINUTES;
        $panicPps = isset($input['pps']) ? (int)$input['pps'] : NET_PANIC_PPS;
        $r = netlimitPanic($db, $cfg, $minutes, $panicPps);
        if (empty($r['ok'])) jsonResponse(['error' => $r['error'] ?? __('api.net.panic_failed'), 'output' => $r['output'] ?? ''], 500);
        jsonResponse(['success' => true, 'until' => (int)($r['until'] ?? 0), 'restore_pps' => (int)($r['restore_pps'] ?? 0),
                      'message' => __('api.net.panic_set', ['pps' => langNumber((int)$r['pps']),
                                                              'minutes' => max(1, min(240, $minutes))])]);

    case 'restore':
        $r = netlimitPanicRestore($db, $cfg);
        if (empty($r['ok'])) jsonResponse(['error' => $r['error'] ?? __('api.net.restore_failed')], 500);
        if (!$r['restored']) jsonResponse(['success' => true, 'message' => __('api.net.no_panic')]);
        jsonResponse(['success' => true, 'message' => match ($r['mode']) {
            'limit' => __('api.net.previous_restored', ['pps' => langNumber((int)$r['pps'])]),
            'count' => __('api.net.counting_restored'),
            default => __('api.net.panic_lifted'),
        }]);

    case 'egress':
        $r = netlimitEgress($cfg, $pps, false);
        if (!$r['ok']) jsonResponse(['error' => $r['error'] ?? __('api.net.egress_failed'), 'output' => $r['output']], 500);
        jsonResponse(['success' => true, 'message' => __('api.net.egress_set', ['pps' => langNumber((int)($r['json']['pps'] ?? $pps))]),
                      'file_updated' => !empty($r['json']['file_updated']), 'applied' => $r['json']]);
}
