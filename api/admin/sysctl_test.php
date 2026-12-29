<?php
$cmd = sysctlCommand($cfg);
$out = ['ok' => false, 'checks' => [], 'errors' => [], 'suggestions' => []];
$add = function (string $name, bool $ok, string $detail = '') use (&$out) {
    $out['checks'][] = ['name' => $name, 'ok' => $ok, 'detail' => $detail];
};

$add(__('api.test.exec'), trackerExecAvailable(), trackerExecAvailable() ? '' : __('api.test.exec_off'));

if ($cmd === '') {
    $out['configured'] = false;
    $add(__('api.test.cmd'), false, __('api.test.cmd_empty'));
    $out['suggestions'][] = 'sudo install -m 0755 ' . escapeshellarg(dirname(__DIR__, 2) . '/tools/opentracker/tracker-sysctl.sh') . ' /usr/local/sbin/tracker-sysctl.sh';
    $out['suggestions'][] = rootHelperSudoLine('/usr/local/sbin/tracker-sysctl.sh');
    $out['suggestions'][] = 'sudo chmod 0440 /etc/sudoers.d/tracker-sysctl && sudo visudo -c -f /etc/sudoers.d/tracker-sysctl';
    $out['suggestions'][] = __('api.test.cmd_put', ['cmd' => 'sudo -n /usr/local/sbin/tracker-sysctl.sh']);
    jsonResponse($out);
}
$add(__('api.test.cmd'), rootHelperCommandOk($cmd), rootHelperCommandOk($cmd) ? $cmd : __('api.test.cmd_bad'));

if (trackerExecAvailable() && rootHelperCommandOk($cmd)) {
    $parts = preg_split('/\s+/', trim($cmd));
    $script = end($parts);
    $granted = rootHelperMayRun($script, $said);
    $add(__('api.test.sudo'), $granted, $granted ? $said : __('api.test.sudo_refused', ['why' => mb_substr($said, 0, 200)]));
    if (!$granted) {
        $out['errors'][] = __('api.test.sudo_rule');
        $out['suggestions'][] = rootHelperSudoLine($script);
        $out['suggestions'][] = 'sudo chmod 0440 /etc/sudoers.d/tracker-sysctl && sudo visudo -c -f /etc/sudoers.d/tracker-sysctl';
    }
}

$r = sysctlRun($cfg, ['check']);
$j = is_array($r['json']) ? $r['json'] : [];
$add(__('api.test.answers'), $r['json'] !== null, $r['json'] === null ? (string)$r['error'] : __('api.test.version', ['n' => (int)($j['version'] ?? 0)]));
if ($r['json'] !== null) {
    $add(__('api.test.root'), !empty($j['root']));
    $add(__('api.test.net_stack'), !empty($j['netns_shared']), empty($j['netns_shared']) ? __('api.test.net_private') : '');
    $add(__('api.test.undo'), !empty($j['systemd_run']), empty($j['systemd_run']) ? __('api.test.undo_none') : '');

    $out['checks'][] = ['name' => __('api.test.proc'), 'ok' => !empty($j['proc_writable']), 'info' => true, 'detail' => __(empty($j['proc_writable']) ? 'api.test.proc_no' : 'api.test.yes')];
    $out['checks'][] = ['name' => __('api.test.etc'), 'ok' => !empty($j['dir_writable']), 'info' => true, 'detail' => __(empty($j['dir_writable']) ? 'api.test.etc_no' : 'api.test.yes')];
    if (!empty($j['notes'])) $out['errors'][] = (string)$j['notes'];
}

$blocking = array_filter($out['checks'], fn($c) => empty($c['ok']) && empty($c['info']));
$out['ok'] = count($blocking) === 0;
jsonResponse($out);
