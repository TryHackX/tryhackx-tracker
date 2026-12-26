<?php
$input = readJsonBody();
$op = (string)($input['op'] ?? '');
if (!in_array($op, ['plan', 'create', 'remove', 'restart', 'reload'], true)) {
    jsonResponse(['error' => __('api.common.unknown_op')], 400);
}
if ($op === 'plan') auditSuppress();
if (!otClusterEnabled($cfg)) {
    jsonResponse(['error' => __('api.cluster.not_enabled')], 400);
}

$name = trim((string)($input['name'] ?? ''));
$udp  = (int)($input['udp'] ?? 0);
$tcp  = (int)($input['tcp'] ?? 0);

if (in_array($op, ['plan', 'create', 'remove', 'restart'], true) && !otClusterValidName($name)) {
    jsonResponse(['error' => __('api.cluster.bad_name')], 400);
}

if ($op === 'plan') {
    $r = otClusterRun($cfg, ['plan', $name, (string)$udp, (string)$tcp]);
    jsonResponse(['success' => $r['ok'], 'result' => $r['json'], 'error' => $r['ok'] ? null : $r['error']]);
}

if ($op === 'reload') {
    $r = otClusterRun($cfg, ['reload', '--all']);
    jsonResponse(['success' => $r['ok'], 'result' => $r['json'],
                  'message' => $r['ok'] ? __('api.cluster.reloaded') : null,
                  'error' => $r['ok'] ? null : $r['error']]);
}

$password = (string)($input['password'] ?? '');
requireAdminReauth($password, $cfg);

if ($op === 'create') {
    if (netlimitAutoEnabled($cfg)) {
        jsonResponse(['error' => __('api.cluster.auto_limiter_on')], 409);
    }
    $affinity = trim((string)($input['affinity'] ?? ''));
    if ($affinity !== '' && !otValidAffinity($affinity)) {
        jsonResponse(['error' => __('api.cluster.bad_affinity')], 400);
    }
    $workers = max(0, min(64, (int)($input['workers'] ?? 0)));
    $r = otClusterRun($cfg, ['create', $name, (string)$udp, (string)$tcp, $affinity, (string)$workers]);
    if ($r['ok'] && !empty($r['json']['deferred'])) {
        otClusterQueue(['op' => 'create', 'name' => $name, 'udp' => $udp, 'tcp' => $tcp, 'affinity' => $affinity, 'workers' => $workers]);
        jsonResponse(['success' => true, 'deferred' => true, 'message' => __('api.cluster.create_queued', ['name' => $name])]);
    }
    otClusterRoster($cfg, true);
    jsonResponse(['success' => $r['ok'], 'result' => $r['json'], 'error' => $r['ok'] ? null : $r['error'],
                  'output' => $r['ok'] ? null : mb_substr($r['output'], 0, 600),
                  'message' => $r['ok'] ? __('api.cluster.created', ['name' => $name, 'udp' => $udp]) : null]);
}

if ($op === 'remove') {
    $r = otClusterRun($cfg, ['remove', $name]);
    if ($r['ok'] && !empty($r['json']['deferred'])) {
        otClusterQueue(['op' => 'remove', 'name' => $name]);
        jsonResponse(['success' => true, 'deferred' => true, 'message' => __('api.cluster.remove_queued', ['name' => $name])]);
    }
    otClusterRoster($cfg, true);
    jsonResponse(['success' => $r['ok'], 'result' => $r['json'], 'error' => $r['ok'] ? null : $r['error'],
                  'message' => $r['ok'] ? __('api.cluster.removed', ['name' => $name]) : null]);
}

$r = otClusterRun($cfg, ['restart', $name]);
otClusterRoster($cfg, true);
jsonResponse(['success' => $r['ok'], 'result' => $r['json'], 'error' => $r['ok'] ? null : $r['error'],
              'message' => $r['ok'] ? __('api.cluster.restarted', ['name' => $name]) : null]);
