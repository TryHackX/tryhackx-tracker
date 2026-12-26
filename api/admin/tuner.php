<?php
$input = readJsonBody();
$op = (string)($input['op'] ?? 'status');
if (!in_array($op, ['status', 'start', 'cancel', 'apply'], true)) {
    jsonResponse(['error' => __('api.common.unknown_op')], 400);
}

if ($op === 'status') {
    auditSuppress();
    jsonResponse(['success' => true] + tunerStatus($cfg));
}

if (!panelIsOwner($db)) jsonResponse(['error' => __('api.common.owner_only'), 'code' => 'owner_only'], 403);
requireAdminReauth((string)($input['password'] ?? ''), $cfg);

if ($op === 'cancel') {
    $r = tunerCancel();
    jsonResponse(['success' => true, 'message' => __('api.tuner.cancel_requested')] + tunerStatus($cfg));
}

if ($op === 'apply') {
    if (tunerBusy()) jsonResponse(['error' => __('api.tuner.busy')], 409);
    $pps = (int)($input['pps'] ?? 0);
    if ($pps < 1000 || $pps > 5000000) jsonResponse(['error' => __('api.tuner.unusable_limit')], 400);
    $st = tunerStatus($cfg);
    $tried = array_map(fn($s) => (int)($s['limit_pps'] ?? 0), (array)($st['steps'] ?? []));
    if (!in_array($pps, $tried, true)) {
        jsonResponse(['error' => __('api.tuner.not_a_step')], 400);
    }
    if (!empty($st['report']['inconclusive'])) {
        jsonResponse(['error' => __('api.tuner.inconclusive')], 409);
    }

    $what = (string)($st['what'] ?? 'inbound');
    if ($what === 'both') {
        jsonResponse(['error' => __('api.tuner.both_limits')], 400);
    }
    $r = $what === 'outbound'
        ? netlimitEgress($cfg, $pps, false)
        : netlimitApplyAndRemember($db, $cfg, $pps, netlimitBurst($cfg), netlimitPort($cfg), 'probe');
    if (empty($r['ok'])) jsonResponse(['error' => $r['error'] ?? __('api.tuner.helper_refused')], 500);
    auditNote(['target_type' => 'limit', 'target_id' => $what === 'outbound' ? 'net_egress_pps' : 'net_pps', 'detail' => ['pps' => $pps, 'what' => $what]]);
    jsonResponse(['success' => true, 'message' => __($what === 'outbound' ? 'api.tuner.reply_budget_set' : 'api.tuner.inbound_set', ['pps' => langNumber($pps)])] + tunerStatus($cfg));
}

$blocked = tunerBlocked($cfg);
if ($blocked !== null) jsonResponse(['error' => $blocked], 409);
$r = tunerRequest([
    'steps'   => (int)($input['steps'] ?? 6),
    'dwell'   => (int)($input['dwell'] ?? 180),
    'dry_run' => !empty($input['dry_run']),
    'what'    => (string)($input['what'] ?? 'inbound'),
]);
if (!empty($r['error'])) jsonResponse(['error' => $r['error']], 409);

auditNote(['target_type' => 'probe', 'target_id' => (string)($input['what'] ?? 'inbound'), 'detail' => ['steps' => (int)($input['steps'] ?? 6), 'dwell' => (int)($input['dwell'] ?? 180), 'dry_run' => !empty($input['dry_run'])]]);
jsonResponse(['success' => true,
    'message' => __('api.tuner.requested')] + tunerStatus($cfg));
