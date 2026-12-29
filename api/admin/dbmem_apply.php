<?php
$input = readJsonBody();
$op = (string)($input['op'] ?? '');
if (!in_array($op, ['apply', 'restart'], true)) jsonResponse(['error' => __('api.common.unknown_op')], 400);
if (!dbmemEnabled($cfg)) jsonResponse(['error' => __('api.dbmem.not_enabled')], 400);
requireAdminReauth((string)($input['password'] ?? ''), $cfg);

if ($op === 'restart') {
    if (empty($input['ack'])) jsonResponse(['error' => __('api.dbmem.restart_ack')], 400);
    @set_time_limit(420);
    auditLog($db, 'dbmem.restart', ['target_type' => 'service', 'target_id' => 'mariadb']);
    auditSuppress();
    $r = dbmemRestart($cfg);
    if (!$r['ok']) jsonResponse(['error' => $r['error'], 'output' => mb_substr((string)$r['output'], 0, 600)], 500);
    jsonResponse(['ok' => true, 'result' => $r['json']]);
}

$st = dbmemStatus($cfg, true);
if (empty($st['ok'])) jsonResponse(['error' => $st['error'] ?? __('api.helper.silent')], 500);
$pairs = [];
foreach ((array)($input['values'] ?? []) as $k => $v) {
    $k = (string)$k;
    if (!in_array($k, dbmemKeyNames(), true)) continue;
    if ($v === '' || $v === null) continue;
    $err = dbmemValidate($k, is_int($v) ? $v : (string)$v, $st);
    if ($err !== '') jsonResponse(['error' => $err, 'key' => $k], 400);
    $pairs[$k] = (int)$v;
}
if (!$pairs) jsonResponse(['error' => __('api.dbmem.nothing_to_apply')], 400);
$grow = dbmemTooBig($pairs, $st);
if ($grow > 0 && empty($input['ack_ram'])) {
    jsonResponse(['error' => __('api.dbmem.too_big', ['grow' => dbmemHumanBytes($grow), 'free' => dbmemHumanBytes((int)$st['mem_available_kb'] * 1024)]), 'needs' => 'ack_ram'], 409);
}

$r = dbmemApply($cfg, $pairs);
auditNote(['target_type' => 'service', 'target_id' => 'mariadb', 'summary' => implode(', ', array_map(fn($k) => "$k=" . $pairs[$k], array_keys($pairs))), 'detail' => ['values' => $pairs, 'deferred' => !empty($r['json']['deferred'])]]);
if (!$r['ok']) jsonResponse(['error' => $r['error'], 'output' => mb_substr((string)$r['output'], 0, 600)], 500);
jsonResponse(['ok' => true, 'result' => $r['json'], 'restart_pending' => dbmemRestartPending(array_merge($st, array_filter(['vars' => $r['json']['vars'] ?? null, 'file_values' => $r['json']['file_values'] ?? null])))]);
