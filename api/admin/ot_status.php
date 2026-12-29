<?php
$out = [
    'ok' => true,
    'server_time' => time(),
    'configured' => [
        'cmd'          => otPerfCommand($cfg),
        'cmd_set'      => otPerfCommand($cfg) !== '',
        'nice'         => otNice($cfg),
        'cpu_weight'   => otCpuWeight($cfg),
        'cpu_affinity' => otCpuAffinity($cfg),
        'limit_nofile' => otLimitNofile($cfg),
        'udp_workers'  => otUdpWorkers($cfg),
    ],
    'exec_available' => trackerExecAvailable(),
    'status'  => null,
    'advice'  => [],
    'error'   => null,
];
if (!$out['configured']['cmd_set']) {
    $out['error'] = __('api.ot.no_helper');
} elseif (!trackerExecAvailable()) {
    $out['error'] = __('api.helper.exec_disabled');
} else {
    $st = otStatus($cfg, !empty($_GET['fresh']));
    if (empty($st['ok'])) {
        $out['error'] = (string)($st['error'] ?? __('api.helper.silent'));
        $out['helper_output'] = mb_substr((string)($st['output'] ?? ''), 0, 1000);
    } else {
        $out['status'] = $st;
        $out['advice'] = otAdvice($st);
        $out['in_sync'] = ((int)$st['nice'] === otNice($cfg))
            && ((int)$st['cpu_weight'] === otCpuWeight($cfg) || (int)$st['cpu_weight'] === 0)
            && otAffinitySet((string)$st['cpu_affinity']) === otAffinitySet(otCpuAffinity($cfg))
            && ((int)$st['limit_nofile'] === otLimitNofile($cfg));
        $out['pending'] = otPending();
        $out['after_restart'] = otWaitingForRestart($st);
        $out['workers_in_sync'] = otUdpWorkers($cfg) === 0 || (int)$st['workers'] === otUdpWorkers($cfg);
    }
}
jsonResponse($out);
