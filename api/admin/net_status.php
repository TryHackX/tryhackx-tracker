<?php
require_once __DIR__ . '/../../includes/procstat.php';

$now = time();
$out = [
    'ok'            => true,
    'server_time'   => $now,
    'configured'    => [
        'monitor'    => netlimitMonitorEnabled($cfg),
        'limit'      => netlimitEnabled($cfg),
        'auto'       => netlimitAutoEnabled($cfg),
        'pps'        => netlimitPps($cfg),
        'ceiling'    => netlimitCeiling($cfg),
        'guard'      => netlimitGuardEnabled($cfg),
        'burst'      => netlimitBurst($cfg),
        'port'       => netlimitPort($cfg),
        'auto_min'   => netlimitAutoMin($cfg),
        'auto_max'   => netlimitAutoMax($cfg),
        'auto_target' => netlimitAutoTarget($cfg),
        'tracker_mode' => trackerMode($cfg),
    ],
    'cpus'          => netlimitCpuCount(),
    'procs'         => procstatUsage(),
    'load_per_core' => netlimitLoadPerCore(),
    'firewall'      => null,
    'live'          => null,
    'panic'         => null,
    'auto_state'    => null,
    'last_apply'    => null,
    'error'         => null,
];

if (netlimitCommand($cfg) === '') {
    $out['error'] = __('api.net.no_helper');
} elseif (!trackerExecAvailable()) {
    $out['error'] = __('api.helper.exec_disabled');
} else {
    $status = netlimitStatus($cfg);
    if (empty($status['ok'])) {
        $out['error'] = (string)($status['error'] ?? __('api.net.helper_no_answer'));
    } else {
        $out['firewall'] = $status;
        if (empty($status['cached'])) $out['live'] = netlimitLive($status, $now);
    }
}

$state = netlimitStateRead();
if ($out['live'] === null) {
    $live = (array)($state['live'] ?? []);
    if (!empty($live['ts'])) $out['live'] = ['ts' => (int)$live['ts'], 'span' => (int)($live['span'] ?? 0),
                                             'pps' => (array)($live['pps'] ?? []), 'epps' => (array)($live['epps'] ?? []), 'stale' => true];
}
$panicUntil = (int)($state['panic']['until'] ?? 0);
if ($panicUntil > 0) {
    $out['panic'] = ['until' => $panicUntil, 'seconds_left' => max(0, $panicUntil - $now),
                     'restore_pps' => (int)($state['panic']['restore_pps'] ?? 0),
                     'restore_enabled' => (int)($state['panic']['restore_enabled'] ?? 0) === 1,
                     'restore_mode' => (string)$state['panic']['restore_mode']];
}
$out['probe'] = tunerBusy();
$out['auto_state'] = ['over' => (int)($state['auto']['over'] ?? 0), 'under' => (int)($state['auto']['under'] ?? 0),
                      'last_move_at' => (int)($state['auto']['last_move_at'] ?? 0),
                      'last_move' => $state['auto']['last_move'] ?? null,
                      'note' => (string)($state['auto']['note'] ?? ''),
                      'hysteresis' => NET_AUTO_HYSTERESIS];
if ((int)($state['last_apply_at'] ?? 0) > 0) {
    $src = (string)($state['last_apply_source'] ?? '');
    $out['last_apply'] = ['at' => (int)$state['last_apply_at'], 'pps' => (int)($state['last_apply_pps'] ?? 0),
                          'source' => $src, 'words' => netlimitSourceWords($src)];
}
$days = max(1, min(30, (int)($_GET['days'] ?? 7)));
$past = netlimitHistory($db, $cfg, $days, $now);
$out['load_curve'] = $past['load_curve'];
$lossHour = null;
try { $lossHour = netlimitLossHour($db, $now); } catch (\Throwable $e) { $lossHour = null; }
$out['outside_loss'] = netlimitOutsideLoss(is_array($state['tcp_retrans_now'] ?? null) ? $state['tcp_retrans_now'] : null,
                                           $lossHour, $now, netlimitSampleSeconds($cfg));
$out['persist_deferred'] = !empty($state['persist_deferred']);
$out['unpersist_deferred'] = !empty($state['unpersist_deferred']) && !netlimitEnabled($cfg);
$out['boxes_state'] = netlimitBoxesState($cfg);
$lastErrAt = (int)($state['last_error_at'] ?? 0);
$lastOkAt  = (int)($state['last_ok_at'] ?? 0);
$out['last_error'] = $lastErrAt > $lastOkAt ? ($state['last_error'] ?? null) : null;
$out['last_error_at'] = $lastErrAt;
$out['apply_error'] = is_array($state['apply_error']) ? $state['apply_error'] + ['words' => netlimitSourceWords((string)$state['apply_error']['source'])] : null;
$out['last_tick_at'] = (int)($state['last_tick_at'] ?? 0);

try {
    $rec = $past['recommend'] ?? throw new RuntimeException($past['error']);
    $fw = $out['firewall'] ?? [];
    $flood = is_array($fw) && (($fw['mode'] ?? '') === 'count' || !empty($fw['manual_rules']));
    $passedNow = (int)(($out['live']['pps']['in_passed'] ?? 0));
    $limitInForce = (is_array($fw) && !empty($fw['table']) && ($fw['mode'] ?? '') !== 'count' && (int)($fw['pps'] ?? 0) > 0)
        ? (int)$fw['pps'] : (netlimitEnabled($cfg) ? netlimitPps($cfg) : 0);
    $lossBase = netlimitLossBase($limitInForce, $passedNow > 0 ? $passedNow : (int)($lossHour['passed'] ?? 0));
    $safeCap = empty($out['outside_loss']['guard']) ? $past['safe_cap'] : null;
    $rec = netlimitRecommendGuard($rec, $out['outside_loss'], $lossBase, $safeCap);
    $rec['parts'] = netlimitRecommendParts($rec, $flood, $passedNow);
    $rec['text'] = netlimitSayParts($rec['parts']);
    $rec['flood'] = $flood;
    try { $rec['burst_hint'] = netlimitBurstHint($db, $cfg, $now, isset($fw['burst']) && is_numeric($fw['burst']) ? (int)$fw['burst'] : null); }
    catch (\Throwable $e) { $rec['burst_hint'] = null; }
    $out['recommend'] = $rec;
} catch (\Throwable $e) {
    $out['recommend'] = null;
}

try { $out['handshakes'] = netlimitHandshakes($db, $cfg, $now); }
catch (\Throwable $e) { $out['handshakes'] = null; }

jsonResponse($out);
