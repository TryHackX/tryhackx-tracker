<?php
$cmd = dbmemCommand($cfg);
$out = ['ok' => false, 'checks' => [], 'errors' => [], 'suggestions' => []];
$add = function (string $name, bool $ok, string $detail = '') use (&$out) {
    $out['checks'][] = ['name' => $name, 'ok' => $ok, 'detail' => $detail];
};

$add(__('api.test.exec'), trackerExecAvailable(), trackerExecAvailable() ? '' : __('api.test.exec_off'));

if ($cmd === '') {
    $out['configured'] = false;
    $add(__('api.test.cmd'), false, __('api.test.cmd_empty'));
    $out['suggestions'][] = 'sudo install -m 0755 ' . escapeshellarg(dirname(__DIR__, 2) . '/tools/opentracker/tracker-dbmem.sh') . ' /usr/local/sbin/tracker-dbmem.sh';
    $out['suggestions'][] = rootHelperSudoLine('/usr/local/sbin/tracker-dbmem.sh');
    $out['suggestions'][] = 'sudo chmod 0440 /etc/sudoers.d/tracker-dbmem && sudo visudo -c -f /etc/sudoers.d/tracker-dbmem';
    $out['suggestions'][] = __('api.test.cmd_put', ['cmd' => 'sudo -n /usr/local/sbin/tracker-dbmem.sh']);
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
        $out['suggestions'][] = 'sudo chmod 0440 /etc/sudoers.d/tracker-dbmem && sudo visudo -c -f /etc/sudoers.d/tracker-dbmem';
    }
}

$r = dbmemRun($cfg, ['check']);
$j = is_array($r['json']) ? $r['json'] : [];
$add(__('api.test.answers'), $r['json'] !== null, $r['json'] === null ? (string)$r['error'] : (string)($j['client'] ?? ''));
if ($r['json'] !== null) {
    $add(__('api.test.engine'), !empty($j['ok']),
         !empty($j['ok']) ? trim((string)($j['engine'] ?? '') . ' ' . (string)($j['server_version'] ?? '')) : trim((string)($j['notes'] ?? '')));
    if (!empty($j['ok']) && trim((string)($j['notes'] ?? '')) !== '') {
        $out['checks'][] = ['name' => __('api.test.dropin'), 'ok' => false, 'info' => true, 'detail' => __('api.test.dropin_no', ['notes' => trim((string)$j['notes'])])];
    }
    $out['file'] = $j['file'] ?? null;
}
$out['ok'] = $r['json'] !== null && !empty($j['ok']);
if (!$out['ok'] && $r['json'] === null) $out['errors'][] = (string)$r['error'];
jsonResponse($out);
