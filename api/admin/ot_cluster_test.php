<?php
$cmd = otClusterCommand($cfg);
$out = ['ok' => false, 'checks' => [], 'errors' => [], 'suggestions' => []];
$add = function (string $name, bool $ok, string $detail = '', bool $info = false) use (&$out) {
    $out['checks'][] = ['name' => $name, 'ok' => $ok, 'detail' => $detail, 'info' => $info];
};

$add(__('api.test.exec'), trackerExecAvailable(), trackerExecAvailable() ? '' : __('api.test.exec_off'));
if ($cmd === '') {
    $out['configured'] = false;
    $add(__('api.test.cmd'), false, __('api.test.cmd_empty'));
    $out['suggestions'][] = 'sudo install -m 0755 ' . escapeshellarg(dirname(__DIR__, 2) . '/tools/opentracker/tracker-cluster.sh') . ' /usr/local/sbin/tracker-cluster.sh';
    $out['suggestions'][] = rootHelperSudoLine('/usr/local/sbin/tracker-cluster.sh');
    $out['suggestions'][] = 'sudo chmod 0440 /etc/sudoers.d/tracker-cluster && sudo visudo -c -f /etc/sudoers.d/tracker-cluster';
    jsonResponse($out);
}
$add(__('api.test.cmd'), rootHelperCommandOk($cmd), $cmd);

if (trackerExecAvailable() && rootHelperCommandOk($cmd)) {
    $parts = preg_split('/\s+/', trim($cmd));
    $script = end($parts);
    $granted = rootHelperMayRun($script, $said);
    $add(__('api.test.cluster_sudo'), $granted, $granted ? $said : __('api.test.sudo_refused', ['why' => mb_substr($said, 0, 200)]));
}

$r = otClusterRun($cfg, ['check']);
$j = is_array($r['json']) ? $r['json'] : [];
$add(__('api.test.cluster_answers'), $r['json'] !== null, $r['json'] === null ? (string)$r['error'] : __('api.test.version', ['n' => (int)($j['version'] ?? 0)]));
if ($r['json'] !== null) {
    $add(__('api.test.root'), !empty($j['root']));
    $add(__('api.test.binary'), !empty($j['shared_binary']), empty($j['shared_binary']) ? __('api.test.binary_none') : '');
    $udp = (int)($j['primary_udp'] ?? 0);
    $add(__('api.test.ports'), $udp > 0, $udp > 0 ? 'UDP ' . $udp . ', TCP ' . (int)($j['primary_tcp'] ?? 0) : __('api.test.ports_none'));
    if (!empty($j['notes'])) $out['errors'][] = (string)$j['notes'];
}

$switchCmd = scheduleSwitchCommand($cfg);
if ($switchCmd !== '' && trackerExecAvailable()) {
    $rc = rootHelperExec($switchCmd, ['--version'], $lines);
    $ver = trim(implode(' ', $lines));
    $understands = $rc === 0 && str_contains($ver, 'tracker-mode.sh');
    $add(__('api.test.switch'), $understands, $understands ? $ver : __('api.test.switch_old', ['cmd' => $switchCmd]));
    if (!$understands) {
        $out['suggestions'][] = 'sudo install -m 0755 ' . escapeshellarg(dirname(__DIR__, 2) . '/tools/opentracker/tracker-mode.sh') . ' /usr/local/sbin/tracker-mode.sh';
    }
}

if (netlimitAutoEnabled($cfg)) {
    $out['errors'][] = __('api.test.limiter_on');
}

$blocking = array_filter($out['checks'], fn($c) => empty($c['ok']) && empty($c['info']));
$out['ok'] = count($blocking) === 0;
jsonResponse($out);
