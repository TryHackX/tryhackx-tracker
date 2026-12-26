<?php

const NET_AUTO_HYSTERESIS = 3;
const NET_AUTO_STEP      = 0.10;
const NET_AUTO_MIN_INTERVAL = 120;
const NET_GUARD_EVERY    = 600;
const NET_PRUNE_EVERY    = 3600;

function netlimitAutoDecide(array $autoState, int $observedPps, int $currentPps, array $cfg, ?float $loadPerCore = null, ?int $now = null): array {
    $now = $now ?? time();
    $min = netlimitAutoMin($cfg);
    $max = netlimitAutoMax($cfg);
    $target = netlimitAutoTarget($cfg);
    $cpuTarget = netlimitAutoTargetCpu($cfg) / 100;
    $over  = (int)($autoState['over'] ?? 0);
    $under = (int)($autoState['under'] ?? 0);
    $lastMove = (int)($autoState['last_move_at'] ?? 0);

    $cpuHot = $loadPerCore !== null && $loadPerCore > $cpuTarget;
    if ($observedPps > $target || $cpuHot) { $over++; $under = 0; }
    elseif ($observedPps < (int)round($target * 0.8)) { $under++; $over = 0; }
    else { $over = 0; $under = 0; }

    $out = [
        'action' => 'hold', 'pps' => $currentPps, 'reason' => '',
        'state'  => ['over' => $over, 'under' => $under, 'last_move_at' => $lastMove,
                     'last_move' => $autoState['last_move'] ?? null, 'note' => (string)($autoState['note'] ?? ''),
                     'note_part' => $autoState['note_part'] ?? null],
    ];

    $ready = ($over >= NET_AUTO_HYSTERESIS) || ($under >= NET_AUTO_HYSTERESIS);
    if (!$ready) {
        $out['reason'] = $over || $under
            ? sprintf('%s for %d of %d samples', $over ? 'above target' : 'below target', max($over, $under), NET_AUTO_HYSTERESIS)
            : 'within the target band';
        return $out;
    }
    if ($now - $lastMove < NET_AUTO_MIN_INTERVAL) {
        $out['reason'] = 'waiting out the ' . NET_AUTO_MIN_INTERVAL . ' s cool-down after the last move';
        return $out;
    }

    if ($over >= NET_AUTO_HYSTERESIS) {
        $want = max($min, min($max, (int)round($currentPps * (1 - NET_AUTO_STEP))));
        $why = $cpuHot
            ? sprintf('load %.2f per core is over the %d %% target', $loadPerCore, netlimitAutoTargetCpu($cfg))
            : sprintf('%s pps reaching the tracker is over the %s pps target', number_format($observedPps), number_format($target));
        $part = $cpuHot ? ['key' => 'api.net.auto_over_cpu', 'vars' => ['load' => round($loadPerCore, 2), 'target' => netlimitAutoTargetCpu($cfg)]]
            : ['key' => 'api.net.auto_over_pps', 'vars' => ['pps' => (int)$observedPps, 'target' => (int)$target]];
        if ($want >= $currentPps) { $out['reason'] = $why . ', but the limit is already at the floor (' . number_format($min) . ' pps)'; return $out; }
        $out['action'] = 'down'; $out['pps'] = $want;
        $out['reason'] = $why;
    } else {
        $want = max($min, min($max, (int)round($currentPps * (1 + NET_AUTO_STEP))));
        $why = sprintf('%s pps is comfortably under the %s pps target', number_format($observedPps), number_format($target));
        $part = ['key' => 'api.net.auto_under', 'vars' => ['pps' => (int)$observedPps, 'target' => (int)$target]];
        if ($want <= $currentPps) { $out['reason'] = $why . ', but the limit is already at the ceiling (' . number_format($max) . ' pps)'; return $out; }
        $out['action'] = 'up'; $out['pps'] = $want;
        $out['reason'] = $why;
    }
    $out['state']['over'] = 0;
    $out['state']['under'] = 0;
    $out['state']['last_move_at'] = $now;
    $out['state']['last_move'] = $out['action'];
    $out['state']['note'] = $out['reason'];
    $out['state']['note_part'] = $part;
    return $out;
}

function netlimitGuard(PDO $db, array $cfg, array $status, int $now): ?array {
    $state = netlimitStateRead();
    $there = ($status['mode'] ?? '') === 'limit';
    if ($there && $state['guard_mailed']) netlimitStateUpdate(function (array &$s) { $s['guard_mailed'] = false; return true; });
    $lost = (int)$state['last_apply_pps'];
    if ($there || $lost <= 0 || !netlimitGuardEnabled($cfg) || !netlimitEnabled($cfg) || $now - (int)$state['guard_at'] < NET_GUARD_EVERY) return null;
    netlimitStateUpdate(function (array &$s) use ($now) { $s['guard_at'] = $now; return true; });
    $r = netlimitApply($cfg, $lost, netlimitBurst($cfg), netlimitPort($cfg), false, 'guard');
    if (!$state['guard_mailed']) {
        $site = (string)($cfg['site_name'] ?? 'Tracker');
        $said = $r['ok'] ? __('mail.limit_back', ['pps' => langNumber((int)($r['json']['pps'] ?? $lost))]) : __('mail.limit_not_back', ['error' => (string)$r['error']]);
        if (ownerMail($db, $cfg, __('mail.limit_subject', ['site' => $site]), [__('mail.limit_gone'), $said], '?action=admin-traffic', __('mail.limit_open'))) {
            netlimitStateUpdate(function (array &$s) { $s['guard_mailed'] = true; return true; });
        }
    }
    return ['ok' => (bool)$r['ok'], 'error' => $r['error'] ?? null];
}

function netlimitSampleDue(array $state, array $cfg, int $now): bool {
    $every = netlimitSampleSeconds($cfg);
    return $now - (int)($state['sample']['ts'] ?? 0) >= $every - min(5, intdiv($every, 4));
}

function netlimitTick(PDO $db, array &$cfg, ?int $now = null): array {
    $now = $now ?? time();
    $state = netlimitStateRead();
    $panicPending = (int)($state['panic']['until'] ?? 0) > 0;
    $out = ['enabled' => false, 'sampled' => false, 'auto' => null, 'panic' => null, 'pruned' => 0, 'persisted' => false, 'error' => null];
    if (!empty($state['unpersist_deferred']) && !netlimitEnabled($cfg) && !$panicPending) {
        $out['enabled'] = true;
        $gone = netlimitRun($cfg, ['off']);
        if ($gone['ok']) netlimitStateUpdate(function (array &$s) use ($gone) { $s['unpersist_deferred'] = !empty($gone['json']['unpersist_deferred']); return true; });
        else $out['error'] = $gone['error'];
    }
    if (!empty($state['persist_deferred'])) {
        $pr = netlimitPersist($cfg);
        $out['enabled'] = true;
        $out['persisted'] = $pr['ok'] && !empty($pr['json']['saved']);
        if (!$pr['ok']) $out['error'] = $pr['error'] ?? __('api.net.save_failed');
    }
    $guarded = netlimitEnabled($cfg) && netlimitGuardEnabled($cfg);
    if (!netlimitMonitorEnabled($cfg) && !netlimitAutoEnabled($cfg) && !$panicPending && !$guarded) return $out;
    $out['enabled'] = true;
    $busy = tunerBusy();

    try {
        if ($panicPending && (int)$state['panic']['until'] <= $now) {
            $res = netlimitPanicRestore($db, $cfg);
            $cfg = getSettings($db, true);
            $out['panic'] = $res;
            if (!$res['ok']) $out['error'] = $res['error'];
            $state = netlimitStateRead();
        }

        if (!netlimitMonitorEnabled($cfg) && !netlimitAutoEnabled($cfg) && !$guarded) return $out;

        $status = netlimitStatus($cfg, true, $now);
        if (empty($status['ok'])) {
            $out['error'] = (string)($status['error'] ?? __('api.net.no_reason'));
            return $out;
        }

        if (!$busy && ($guard = netlimitGuard($db, $cfg, $status, $now)) !== null) {
            $out['guard'] = $guard;
            if (!$guard['ok']) $out['error'] = $guard['error'];
            $status = netlimitStatus($cfg, true, $now);
            $state = netlimitStateRead();
        }

        $rates = null;
        if (netlimitMonitorEnabled($cfg) && netlimitSampleDue($state, $cfg, $now)) {
            $s = netlimitStoreSample($db, $cfg, $status, $now);
            $out['sampled'] = $s['stored'];
            $rates = $s['pps'];
        }

        $egDrift = isset($status['egress']['file_matches']) && $status['egress']['file_matches'] === false
                   && !empty($status['egress']['table']);
        if (!$out['persisted'] && (($egDrift)
            || (!empty($status['table']) && array_key_exists('file_matches', $status) && !$status['file_matches']))) {
            $pr = netlimitPersist($cfg);
            $out['persisted'] = $pr['ok'] && !empty($pr['json']['saved']);
            if (!$pr['ok']) $out['error'] = $pr['error'] ?? __('api.net.save_failed');
        }

        if (($now - (int)($state['last_prune_at'] ?? 0)) >= NET_PRUNE_EVERY) {
            $out['pruned'] = netlimitPrune($db, $cfg, $now);
            netlimitStateUpdate(function (array &$s) use ($now) { $s['last_prune_at'] = $now; return true; });
        }

        if (netlimitAutoEnabled($cfg) && netlimitEnabled($cfg) && $rates !== null && !empty($status['table']) && !$busy && (int)netlimitStateRead()['panic']['until'] === 0) {
            $current = (int)($status['pps'] ?? netlimitPps($cfg));
            $d = netlimitAutoDecide((array)$state['auto'], (int)$rates['in_passed'], $current, $cfg, netlimitLoadPerCore(), $now);
            $applied = false;
            if ($d['action'] !== 'hold') {
                $r = netlimitApply($cfg, $d['pps'], netlimitBurst($cfg), netlimitPort($cfg), false, 'auto');
                $applied = (bool)$r['ok'];
                if ($applied) { setSettings($db, ['net_limit_pps' => (string)$d['pps']]); $cfg['net_limit_pps'] = (string)$d['pps']; }
                else { $d['reason'] .= ' — apply failed: ' . (string)($r['error'] ?? ''); $out['error'] = $r['error'] ?? null; }
            }
            $newAuto = $d['state'];
            if (!$applied && $d['action'] !== 'hold') { $newAuto['last_move_at'] = (int)($state['auto']['last_move_at'] ?? 0); }
            netlimitStateUpdate(function (array &$s) use ($newAuto) { $s['auto'] = $newAuto; return true; });
            $out['auto'] = ['action' => $applied ? $d['action'] : 'hold', 'pps' => $d['pps'], 'reason' => $d['reason']];
        }

        netlimitStateUpdate(function (array &$s) use ($now) { $s['last_tick_at'] = $now; return true; });
    } catch (\Throwable $e) {
        $out['error'] = $e->getMessage();
        error_log('[netlimit] ' . $e->getMessage());
    }
    return $out;
}
