<?php
$input = readJsonBody();
$op = (string)($input['op'] ?? '');
if (!in_array($op, ['preview', 'arm', 'confirm', 'cancel', 'revert'], true)) {
    jsonResponse(['error' => __('api.common.unknown_op')], 400);
}
if ($op === 'preview') auditSuppress();
if (!sysctlEnabled($cfg)) {
    jsonResponse(['error' => __('api.sysctl.not_enabled')], 400);
}

function sysctlPairsFromInput(array $input): array {
    $out = [];
    $keys = sysctlKeys();
    foreach ((array)($input['values'] ?? []) as $k => $v) {
        $k = (string)$k;
        if (!isset($keys[$k])) continue;
        $v = trim((string)$v);
        if ($v === '') continue;
        $out[$k] = preg_replace('/\s+/', ' ', $v);
    }
    return $out;
}

function sysctlPairArgs(array $pairs): array {
    $args = [];
    foreach ($pairs as $k => $v) $args[] = $k . '=' . str_replace(' ', '_', $v);
    return $args;
}

$port = netlimitPort($cfg);

$state = sysctlState();
$armed = is_array($state['armed'] ?? null) ? $state['armed'] : null;
$waiting = (string)($state['request']['op'] ?? '');

if ($op === 'revert') {
    sysctlRequest('revert');
    jsonResponse([
        'success' => true,
        'queued'  => true,
        'message' => __('api.sysctl.revert_queued'),
    ]);
}

if ($op === 'cancel') {
    if (!$armed) {
        if ($waiting === '') jsonResponse(['error' => __('api.sysctl.nothing_armed')], 400);
        sysctlStateChange(function (array &$s) { unset($s['request']); });
        jsonResponse(['success' => true, 'message' => __('api.sysctl.request_dropped')]);
    }
    $r = sysctlRun($cfg, ['cancel']);
    if ($r['ok'] && empty($r['json']['deferred'])) {
        sysctlStateChange(function (array &$s) { unset($s['request']); sysctlTrialOver($s, 'cancel'); });
        jsonResponse(['success' => true, 'message' => __('api.sysctl.cancelled')]);
    }
    sysctlRequest('cancel');
    jsonResponse(['success' => true, 'queued' => true, 'message' => __('api.sysctl.cancel_queued')]);
}

if ($op === 'confirm') {
    if (!$armed) jsonResponse(['error' => __('api.sysctl.nothing_armed')], 400);
    requireAdminReauth((string)($input['password'] ?? ''), $cfg);
    if (empty($armed['all_landed'])) jsonResponse(['error' => __('api.sysctl.not_all_landed')], 409);
    if (time() > (int)$armed['deadline']) jsonResponse(['error' => __('api.sysctl.too_late')], 409);
    $r = sysctlRun($cfg, ['confirm', (string)$armed['nonce']]);
    if (!$r['ok']) jsonResponse(['error' => $r['error'] ?? __('api.helper.silent')], 409);
    $owed = !empty($r['json']['deferred']);
    sysctlStateChange(function (array &$s) use ($armed, $owed) {
        sysctlTrialOver($s, 'kept');
        unset($s['request']);
        if ($owed) $s['request'] = ['op' => 'confirm', 'nonce' => (string)$armed['nonce'], 'at' => time()];
    });
    jsonResponse(['success' => true, 'queued' => $owed, 'message' => __($owed ? 'api.sysctl.kept_file_later' : 'api.sysctl.kept')]);
}

$st = sysctlStatus($cfg, $port, true);
if (empty($st['ok'])) {
    jsonResponse(['error' => $st['error'] ?? __('api.helper.silent'),
                  'output' => mb_substr((string)($st['output'] ?? ''), 0, 600)], 500);
}

$pairs = sysctlPairsFromInput($input);
if (!$pairs) jsonResponse(['error' => __('api.sysctl.no_values')], 400);

$errors = [];
$warnings = [];
$needAck = [];
$keys = sysctlKeys();
$current = (array)($st['values'] ?? []);
foreach ($pairs as $k => $v) {
    $err = sysctlValidate($k, $v, $st);
    if ($err !== '') { $errors[] = $err; continue; }
    $cur = (string)($current[$k] ?? '');
    if ($cur !== '' && preg_replace('/\s+/', ' ', $cur) === $v) continue;
    if (!empty($keys[$k]['ack']) && (int)$v > (int)$cur) $needAck[] = $k;
    if (sysctlBigStep($k, $v, $cur)) {
        $warnings[] = __('api.sysctl.big_step', ['label' => $keys[$k]['label'], 'cur' => $cur, 'new' => $v]);
    }
}
if ($errors) jsonResponse(['error' => implode(' ', $errors), 'errors' => $errors], 400);

if ($op === 'preview') {
    $r = sysctlRun($cfg, array_merge(['preview'], sysctlPairArgs($pairs)));
    if (!$r['ok']) jsonResponse(['error' => $r['error'] ?? __('api.sysctl.preview_failed'), 'output' => $r['output']], 500);
    jsonResponse(['success' => true, 'file' => $r['json']['file'] ?? '', 'content' => $r['json']['content'] ?? '',
                  'warnings' => $warnings, 'need_ack' => $needAck]);
}

$password = (string)($input['password'] ?? '');
requireAdminReauth($password, $cfg);

if ($armed || $waiting !== '') jsonResponse(['error' => __('api.sysctl.one_at_a_time')], 409);
if (empty($st['netns_shared'])) {
    jsonResponse(['error' => __('api.sysctl.private_netns')], 409);
}
if (netlimitAutoEnabled($cfg)) {
    jsonResponse(['error' => __('api.sysctl.auto_limiter_on')], 409);
}
$ack = array_map('strval', (array)($input['ack'] ?? []));
foreach ($needAck as $k) {
    if (!in_array($k, $ack, true)) {
        jsonResponse(['error' => __('api.sysctl.need_ack', ['sysctl' => $keys[$k]['sysctl']]),
                      'need_ack' => $needAck], 409);
    }
}
if (empty($st['systemd_run']) && empty($input['ack_no_watchdog'])) {
    jsonResponse(['error' => __('api.sysctl.no_systemd_run'),
                  'need_ack_no_watchdog' => true], 409);
}

$seconds = sysctlConfirmSeconds($cfg);
$nonce = bin2hex(random_bytes(8));
sysctlRequest('arm', ['nonce' => $nonce, 'seconds' => $seconds, 'pairs' => sysctlPairArgs($pairs)]);

jsonResponse([
    'success' => true,
    'queued'  => true,
    'nonce'   => $nonce,
    'seconds' => $seconds,
    'warnings' => $warnings,
    'message' => __('api.sysctl.arm_queued', ['minutes' => floor($seconds / 60)]),
]);
