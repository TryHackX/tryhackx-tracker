<?php
$cmd = livesyncCommand($cfg);
$out = ['ok' => false, 'checks' => [], 'errors' => [], 'suggestions' => []];
$add = function (string $key, bool $ok, string $detail = '') use (&$out) {
    $out['checks'][] = ['name' => __('api.livesync.check_' . $key), 'ok' => $ok, 'detail' => $detail];
};
$add('exec', trackerExecAvailable(), trackerExecAvailable() ? '' : __('api.helper.exec_disabled'));
if ($cmd === '') {
    $out['configured'] = false;
    $add('command', false, __('api.livesync.fix_command'));
    $out['suggestions'] = [
        'sudo install -m 0755 ' . escapeshellarg(dirname(__DIR__, 2) . '/tools/opentracker/tracker-livesync.sh') . ' /usr/local/sbin/tracker-livesync.sh',
        rootHelperSudoLine('/usr/local/sbin/tracker-livesync.sh'),
        'sudo chmod 0440 /etc/sudoers.d/tracker-livesync && sudo visudo -c -f /etc/sudoers.d/tracker-livesync',
    ];
    jsonResponse($out);
}
$add('command', rootHelperCommandOk($cmd), $cmd);

$problems = livesyncValidate($cfg);
$args = $problems ? [] : livesyncArgs($cfg);
if (trackerExecAvailable() && rootHelperCommandOk($cmd)) {
    $r = livesyncRun($cfg, array_merge(['check'], $args));
    if (!is_array($r['json'])) {
        $add('answers', false, (string)($r['error'] ?? ''));
    } elseif ((int)($r['json']['version'] ?? 0) < 2) {
        $add('answers', false, __('api.livesync.fix_old_helper'));
    } else {
        foreach ((array)($r['json']['checks'] ?? []) as $c) {
            $id = preg_replace('/[^a-z_]/', '', (string)($c['id'] ?? ''));
            $detail = (string)($c['detail'] ?? '');
            if (empty($c['ok']) && in_array($id, ['config', 'by_hand', 'build', 'tunnel', 'group'], true)) {
                $detail = __('api.livesync.fix_' . $id, ['detail' => $detail]);
            }
            $add($id, !empty($c['ok']), $detail);
        }
    }
}
if (!$problems) $add('addresses', true, livesyncBindIp($cfg) . ' → ' . livesyncPeerIp($cfg) . ', UDP ' . livesyncPort($cfg) . ', ' . livesyncGroup($cfg));
foreach ($problems as $problem) $add('addresses', false, $problem);

$out['ok'] = !in_array(false, array_column($out['checks'], 'ok'), true);
if (!$out['ok']) $out['suggestions'] = livesyncSetupHints($cfg);
jsonResponse($out);
