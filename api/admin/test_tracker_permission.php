<?php
$op   = strtolower(trim(strInput($_GET, 'op', 'restart')));
$verb = $op === 'reload' ? 'reload' : 'restart';

$phpUser = webUserName();
$sudo = __('settings.ot_sudo');

$service = trim((string)($cfg['opentracker_service_name'] ?? ''));
$useSudo = (($cfg['opentracker_restart_use_sudo'] ?? '1') === '1');

$result = [
    'ok'          => false,
    'op'          => $verb,
    'service'     => $service,
    'use_sudo'    => $useSudo,
    'php_user'    => $phpUser,
    'os'          => PHP_OS_FAMILY,
    'command'     => '',
    'output'      => '',
    'return_code' => null,
    'errors'      => [],
    'suggestions' => [],
];

$sudoersLine = $phpUser . ' ALL=(root) NOPASSWD: /usr/bin/systemctl restart ' . $service . ', /usr/bin/systemctl reload ' . $service;
$sudoersFix  = [
    __('api.test.svc_rule'),
    "echo '" . $sudoersLine . "' | sudo tee /etc/sudoers.d/tracker-restart",
    "sudo chmod 440 /etc/sudoers.d/tracker-restart && sudo visudo -cf /etc/sudoers.d/tracker-restart",
];
if ($verb === 'reload') {
    $sudoersFix[] = __('api.test.svc_reload');
}

if ($service === '') {
    $result['errors'][]      = __('api.test.svc_no_name');
    $result['suggestions'][] = __('api.test.svc_set_name');
    jsonResponse($result);
}
if (!isServiceNameValid($service)) {
    $result['errors'][]      = __('api.test.svc_bad_name');
    $result['suggestions'][] = __('api.test.svc_name_chars');
    jsonResponse($result);
}
if (!trackerExecAvailable()) {
    $result['errors'][]      = __('api.test.svc_exec_off');
    $result['suggestions'][] = __('api.test.exec_fix');
    jsonResponse($result);
}

if ($useSudo) {
    $cmd = 'sudo -n -l systemctl ' . $verb . ' ' . escapeshellarg($service) . ' 2>&1';
    $output = [];
    $ret    = null;
    @exec($cmd, $output, $ret);
    $outStr = trim(implode("\n", $output));

    $result['command']     = $cmd;
    $result['output']      = $outStr;
    $result['return_code'] = (int)$ret;

    if ($ret === 0) {
        $result['ok']            = true;
        $result['suggestions'][] = __('api.test.svc_ok', ['user' => $phpUser, 'cmd' => "systemctl $verb $service"]);
    } else {
        $result['errors'][] = __('api.test.svc_no', ['user' => $phpUser, 'cmd' => "sudo systemctl $verb $service", 'rc' => (int)$ret]);
        if ($outStr !== '') $result['errors'][] = $outStr;
        $result['suggestions'] = array_merge($result['suggestions'], $sudoersFix);
    }
} else {
    $isRoot = function_exists('posix_geteuid') ? (posix_geteuid() === 0) : false;
    $result['command'] = 'systemctl ' . $verb . ' ' . escapeshellarg($service) . '  (' . __('api.test.direct') . ')';
    if ($isRoot) {
        $result['ok']            = true;
        $result['suggestions'][] = __('api.test.svc_root', ['cmd' => "systemctl $verb $service", 'sudo' => $sudo]);
    } else {
        $result['errors'][]      = __('api.test.svc_not_root', ['user' => $phpUser, 'sudo' => $sudo]);
        $result['suggestions'][] = __('api.test.svc_use_sudo', ['sudo' => $sudo]);
        $result['suggestions']   = array_merge($result['suggestions'], $sudoersFix);
    }
}

jsonResponse($result);
