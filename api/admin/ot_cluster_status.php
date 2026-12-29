<?php
if (!otClusterEnabled($cfg)) {
    jsonResponse(['ok' => true, 'enabled' => false, 'configured' => ['cmd_set' => otClusterCommand($cfg) !== '']]);
}

$roster = otClusterRoster($cfg, true);
jsonResponse([
    'ok'          => empty($roster['error']),
    'enabled'     => true,
    'error'       => $roster['error'] ?? null,
    'server_time' => time(),
    'roster'      => $roster,
    'propose'     => otClusterProposePorts($cfg, $roster),
    'announce'    => otClusterAnnounceUrls($cfg),
    'warnings'    => otClusterWarnings($cfg),
    'waiting'     => array_map(fn($w) => ['op' => $w['op'], 'name' => $w['name']], otClusterWaiting()),
    'last_change' => otClusterState()['last_change'] ?? null,
    'auto_limiter_on' => netlimitAutoEnabled($cfg),
    'perf_scope_note' => __('api.cluster.perf_scope'),
]);
