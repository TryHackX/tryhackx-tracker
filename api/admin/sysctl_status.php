<?php
if (!sysctlEnabled($cfg)) {
    jsonResponse(['ok' => true, 'enabled' => false]);
}

$port = netlimitPort($cfg);
$state = sysctlState();
$st = sysctlStatus($cfg, $port, !empty($state['armed']) || !empty($state['request']));
if (empty($st['ok'])) {
    jsonResponse(['ok' => false, 'enabled' => true, 'error' => $st['error'] ?? __('api.helper.silent'),
                  'output' => mb_substr((string)($st['output'] ?? ''), 0, 600)]);
}

$armed = is_array($state['armed'] ?? null) ? $state['armed'] : null;
if ($armed && array_key_exists('armed', $st) && $st['armed'] === null) {
    $nonce = $armed['nonce'];
    $state = sysctlStateChange(function (array &$s) use ($nonce) { if (($s['armed']['nonce'] ?? '') === $nonce) sysctlTrialOver($s, 'not_confirmed'); });
    $armed = is_array($state['armed'] ?? null) ? $state['armed'] : null;
}

jsonResponse([
    'ok'        => true,
    'enabled'   => true,
    'server_time' => time(),
    'status'    => $st,
    'armed'     => $armed,
    'request'   => is_array($state['request'] ?? null) ? $state['request'] : null,
    'last_error' => $state['last_error'] ?? null,
    'last_revert_at' => $state['last_revert_at'] ?? null,
    'last_revert_reason' => $state['last_revert_reason'] ?? null,
    'keys'      => sysctlKeys(),
    'verdict'   => sysctlSocketVerdict($st),
    'suggest'   => sysctlSuggest($st),
    'advice'    => sysctlAdvice($st, $cfg),
    'confirm_seconds' => sysctlConfirmSeconds($cfg),
    'auto_limiter_on' => netlimitAutoEnabled($cfg),
]);
