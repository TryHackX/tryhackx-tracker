<?php
$phpUser = webUserName();

$cmd = netlimitCommand($cfg);
$raw = trim((string)($cfg['net_limit_cmd'] ?? ''));

$result = [
    'ok' => false, 'php_user' => $phpUser, 'os' => PHP_OS_FAMILY, 'command' => '', 'output' => '',
    'errors' => [], 'suggestions' => [], 'check' => null, 'cpus' => netlimitCpuCount(),
];

if ($raw !== '' && $cmd === '') {
    $result['errors'][]      = __('api.test.cmd_chars');
    $result['suggestions'][] = __('api.test.cmd_default', ['cmd' => 'sudo -n /usr/local/sbin/tracker-netlimit.sh']);
    jsonResponse($result);
}
if ($cmd === '') {
    $result['errors'][]      = __('api.test.fw_no_cmd');
    $result['suggestions'][] = __('api.test.cmd_use', ['cmd' => 'sudo -n /usr/local/sbin/tracker-netlimit.sh']);
    jsonResponse($result);
}
if (!trackerExecAvailable()) {
    $result['errors'][]      = __('api.helper.exec_disabled');
    $result['suggestions'][] = __('api.test.exec_fix');
    jsonResponse($result);
}

$parts  = preg_split('/\s+/', $cmd) ?: [];
$script = end($parts) ?: $cmd;
$usesSudo = ($parts[0] ?? '') === 'sudo';
$sudoersLine = $phpUser . ' ALL=(root) NOPASSWD: ' . $script;
$sudoersFix  = [
    __('api.test.fw_install'),
    'sudo install -m 0755 tools/opentracker/tracker-netlimit.sh ' . $script,
    "echo '" . $sudoersLine . "' | sudo tee /etc/sudoers.d/tracker-netlimit",
    'sudo chmod 440 /etc/sudoers.d/tracker-netlimit',
];

if (!@is_file($script)) {
    $result['errors'][]    = __('api.test.fw_no_script', ['script' => $script]);
    $result['suggestions'] = array_merge($result['suggestions'], $sudoersFix);
    jsonResponse($result);
}

if ($usesSudo) {
    $rc = rootHelperExec('sudo -n -l', [$script], $lines);
    $result['command'] = 'sudo -n -l ' . $script;
    $result['output']  = trim(implode("\n", $lines));
    if ($rc !== 0) {
        $result['errors'][] = __('api.test.fw_sudo_no', ['user' => $phpUser, 'script' => $script, 'rc' => (int)$rc]);
        if ($result['output'] !== '') $result['errors'][] = $result['output'];
        $result['suggestions'] = array_merge($result['suggestions'], $sudoersFix);
        jsonResponse($result);
    }
} else {
    $isRoot = function_exists('posix_geteuid') ? (posix_geteuid() === 0) : false;
    $result['command'] = $script . '  (' . __('api.test.direct') . ')';
    if (!$isRoot) {
        $result['errors'][]      = __('api.test.fw_not_root', ['user' => $phpUser]);
        $result['suggestions'][] = __('api.test.fw_use_sudo', ['cmd' => 'sudo -n ' . $script]);
        $result['suggestions']   = array_merge($result['suggestions'], $sudoersFix);
        jsonResponse($result);
    }
}

$r = netlimitRun($cfg, ['check']);
$result['output'] = $r['output'];
if (!is_array($r['json'])) {
    $result['errors'][]      = $r['error'] ?? __('api.helper.silent');
    $result['suggestions'][] = __('api.test.fw_by_hand', ['cmd' => 'sudo ' . $script . ' check']);
    jsonResponse($result);
}
$check = $r['json'];
$conf = (string)($check['conf'] ?? '/etc/nftables.conf');
$result['check'] = $check;

if (empty($check['nft'])) {
    $result['errors'][]      = __('api.test.fw_no_nft');
    $result['suggestions'][] = 'sudo apt install nftables && sudo systemctl enable --now nftables';
    jsonResponse($result);
}
if (empty($check['dir'])) {
    $result['errors'][]      = __('api.test.fw_no_dir', ['conf' => $conf]);
    $result['suggestions'][] = 'sudo install -d -m 0755 /etc/nftables.d';
}
if (empty($check['include_ok'])) {
    $result['errors'][]      = __('api.test.fw_lost', ['conf' => $conf]);
    $result['suggestions'][] = __('api.test.fw_append', ['conf' => $conf]);
    $result['suggestions'][] = 'include "/etc/nftables.d/*.nft"';
    $result['suggestions'][] = __('api.test.fw_reload', ['cmd' => 'sudo nft -f ' . $conf]);
}

if (!$result['errors']) {
    $result['ok'] = true;
    $result['suggestions'][] = __('api.test.fw_ok', ['user' => $phpUser]);
    $result['suggestions'][] = __('api.test.fw_undo', ['button' => __('a.traffic.remove_limit'), 'cmd' => 'sudo nft delete table inet ottrack_in && sudo rm /etc/nftables.d/ottrack-in.nft']);
}
jsonResponse($result);
