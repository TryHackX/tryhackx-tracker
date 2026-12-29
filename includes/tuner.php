<?php
function tunerStateFile(): string {
    $env = getenv('TRACKER_TUNER_STATE');
    return is_string($env) && $env !== '' ? $env : __DIR__ . '/../config/tuner_state.json';
}
const TUNER_STALE_S = 300;
const TUNER_UNIT = 'tracker-probe';

function tunerEnabled(array $cfg): bool { return (($cfg['tuner_enabled'] ?? '0') === '1'); }

const TUNER_TARGETS_MAX = 4;
const TUNER_TARGETS_DEFAULT = '1.1.1.1 9.9.9.9';
const TUNER_RETRANS_MAX_MIN = 0.5;
const TUNER_RETRANS_MAX_MAX = 50.0;
const TUNER_RETRANS_MAX_DEFAULT = 5.0;
const TUNER_PING_LOSS_MAX_MIN = 1;
const TUNER_PING_LOSS_MAX_MAX = 100;
const TUNER_PING_LOSS_MAX_DEFAULT = 10;

function tunerValidTarget(string $t): bool {
    $t = trim($t);
    if ($t === '' || strlen($t) > 253 || $t[0] === '-') return false;
    if (filter_var($t, FILTER_VALIDATE_IP) !== false) return true;
    foreach (explode('.', rtrim($t, '.')) as $label) {
        if (!preg_match('/^(?!-)[A-Za-z0-9-]{1,63}(?<!-)$/', $label)) return false;
    }
    return true;
}

function tunerParseTargets(string $raw): array {
    $out = ['targets' => [], 'bad' => [], 'too_many' => false];
    foreach (preg_split('/[\s,;]+/', trim($raw), -1, PREG_SPLIT_NO_EMPTY) ?: [] as $t) {
        if (!tunerValidTarget($t)) { $out['bad'][] = $t; continue; }
        if (!in_array($t, $out['targets'], true)) $out['targets'][] = $t;
    }
    if (count($out['targets']) > TUNER_TARGETS_MAX) $out['too_many'] = true;
    return $out;
}

function tunerPython(array $cfg): string {
    $python = trim((string)($cfg['tuner_python'] ?? 'python3'));
    return preg_match('#^[A-Za-z0-9 _./-]{1,120}$#', $python) ? $python : 'python3';
}

function tunerStateRead(): array {
    $raw = @file_get_contents(tunerStateFile());
    if (!is_string($raw) || trim($raw) === '') return [];
    $j = json_decode($raw, true);
    return is_array($j) ? $j : [];
}

function tunerStateUpdate(callable $fn): array {
    $st = tunerStateRead();
    $fn($st);
    $st['panel_at'] = time();
    stateFileWrite(tunerStateFile(), $st);
    return $st;
}

function tunerIsAlive(array $st): bool {
    if (empty($st['running'])) return false;
    return (time() - (int)($st['updated_at'] ?? 0)) < TUNER_STALE_S;
}

function tunerBusy(): bool {
    $st = tunerStateRead();
    return tunerIsAlive($st) || !empty($st['requested']);
}

function tunerForgetRestore(): void {
    $st = tunerStateRead();
    if (empty($st['restore']) || tunerIsAlive($st)) return;
    tunerStateUpdate(function (array &$s) { unset($s['restore'], $s['restore_result']); });
}

function tunerMarkDead(array &$s, string $why): void {
    if (empty($s['running'])) return;
    $s['running'] = false;
    $s['phase'] = 'aborted';
    $s['finished_at'] = time();
    if (empty($s['error'])) { $s['error'] = $why; unset($s['error_part']); }
    unset($s['cancel']);
}

function tunerHelperConfigured(array $cfg): bool {
    return netlimitCommand($cfg) !== '';
}

function tunerUnderSystemd(): bool {
    $id = getenv('INVOCATION_ID');
    return is_string($id) && $id !== '';
}

function tunerBounds(int $arriving, int $limit, int $ceiling): array {
    $base = $arriving > 0 ? $arriving : ($limit ?: 50000);
    $cap = $ceiling ?: $limit;
    $top = $cap ? min($base * 1.35, $cap) : $base * 1.35;
    $low = min($base * 0.6, $top * 0.8, $limit ? $limit * 0.8 : INF);
    $top = max(1000, intdiv((int)$top, 1000) * 1000);
    return [min($top, max(1000, intdiv((int)$low, 1000) * 1000)), $top];
}

function tunerPlans(array $cfg): array {
    $net = netlimitStateRead();
    $now = is_array($net['status']) ? $net['status'] : ['mode' => 'limit', 'pps' => $net['last_apply_pps']];
    $limit = ($now['mode'] ?? '') === 'limit' ? (int)($now['pps'] ?? 0) : 0;
    $out = (int)($now['egress']['pps'] ?? 0);
    $ceiling = netlimitCeiling($cfg);
    return ['ceiling' => $ceiling, 'limit' => $limit, 'inbound' => tunerBounds((int)($net['live']['pps']['in_total'] ?? 0), $limit, $ceiling),
            'outbound' => $out > 0 ? tunerBounds($out, $out, $ceiling) : null];
}

function tunerBlocked(array $cfg): ?string {
    $st = tunerStateRead();
    return match (true) {
        !tunerEnabled($cfg) => __('api.tuner.disabled'),
        tunerIsAlive($st) => __('api.tuner.already_running'),
        !empty($st['restore']) => __('api.tuner.not_put_back'),
        netlimitAutoEnabled($cfg) => __('api.tuner.auto_on'),
        (int)netlimitStateRead()['panic']['until'] > 0 => __('api.tuner.window_on'),
        default => null,
    };
}

function tunerStatus(array $cfg): array {
    $st = tunerStateRead();
    $alive = tunerIsAlive($st);
    return [
        'enabled'    => tunerEnabled($cfg),
        'available'  => is_file(__DIR__ . '/../tools/tuner.py'),
        'helper'     => tunerHelperConfigured($cfg),
        'running'    => $alive,
        'requested'  => !empty($st['requested']) && !$alive,
        'stale'      => !empty($st['running']) && !$alive,
        'phase'      => (string)($st['phase'] ?? ''),
        'dry_run'    => !empty($st['dry_run']),
        'started_at' => (int)($st['started_at'] ?? 0),
        'updated_at' => max((int)($st['updated_at'] ?? 0), (int)($st['panel_at'] ?? 0)),
        'eta_s'      => (int)($st['eta_s'] ?? 0),
        'what'       => (string)($st['what'] ?? 'inbound'),
        'plan'       => $st['plan'] ?? [],
        'steps'      => $st['steps'] ?? [],
        'baseline'   => $st['baseline'] ?? null,
        'report'     => $st['report'] ?? null,
        'error'      => $st['error'] ?? null,
        'error_part' => $st['error_part'] ?? null,
        'has_restore' => !empty($st['restore']),
        'restore_result' => $st['restore_result'] ?? null,
        'restore_failed' => !$alive && !empty($st['restore']) && ($st['restore_result']['ok'] ?? null) === false,
        'plans'      => tunerPlans($cfg),
        'launch'     => is_array($st['launch'] ?? null) ? $st['launch'] : null,
        'unit'       => TUNER_UNIT,
        'server_time' => time(),
    ];
}

function tunerRequest(array $opts): array {
    if (tunerIsAlive(tunerStateRead())) return ['error' => __('api.tuner.already_running')];
    tunerStateUpdate(function (array &$s) use ($opts) {
        tunerMarkDead($s, __('api.tuner.reaped'));
        unset($s['cancel']);
        $s['requested'] = [
            'at'      => time(),
            'steps'   => max(2, min(12, (int)($opts['steps'] ?? 6))),
            'dwell'   => max(30, min(1800, (int)($opts['dwell'] ?? 180))),
            'dry_run' => !empty($opts['dry_run']),
            'what'    => in_array($opts['what'] ?? '', ['inbound', 'outbound', 'both'], true)
                         ? $opts['what'] : 'inbound',
        ];
        $s['phase'] = 'requested';
        unset($s['error'], $s['error_part'], $s['report']);
    });
    return ['ok' => true];
}

function tunerCancel(): array {
    $st = tunerStateRead();
    $alive = tunerIsAlive($st);
    tunerStateUpdate(function (array &$s) use ($alive) {
        unset($s['requested']);
        if ($alive) { $s['cancel'] = time(); return; }
        tunerMarkDead($s, __('api.tuner.reaped'));
        unset($s['cancel']);
    });
    return ['ok' => true];
}

function tunerSpawn(array $cfg): array {
    $st = tunerStateRead();
    $req = $st['requested'] ?? null;
    if (!$req || tunerIsAlive($st)) return ['started' => false];
    if (!tunerEnabled($cfg)) return ['started' => false, 'why' => 'disabled'];
    if (!trackerExecAvailable()) {
        return ['started' => false, 'why' => __('api.helper.exec_disabled')];
    }
    $python = tunerPython($cfg);
    $scriptPath = realpath(__DIR__ . '/../tools/tuner.py');
    if ($scriptPath === false) $scriptPath = __DIR__ . '/../tools/tuner.py';
    $what = in_array($req['what'] ?? '', ['inbound', 'outbound', 'both'], true) ? $req['what'] : 'inbound';
    $mode = !empty($req['dry_run']) ? '--dry-run' : '--run';
    $steps = (int)$req['steps'];
    $dwell = (int)$req['dwell'];

    tunerStateUpdate(function (array &$s) {
        unset($s['requested'], $s['cancel'], $s['launch']);
        $s['phase'] = 'starting';
    });

    $via = null; $error = null; $detail = '';
    if (tunerHelperConfigured($cfg)) {
        $r = netlimitRun($cfg, ['probe-start', $scriptPath, '--python', $python, $mode,
                                '--steps', $steps, '--dwell', $dwell, '--what', $what]);
        if (!empty($r['ok'])) {
            $via = 'unit';
        } else {
            $detail = (string)($r['error'] ?? '');
            $fallback = !empty($r['json']['no_systemd']) || stripos($detail, 'unknown action') !== false;
            if (!$fallback) $error = __('api.tuner.spawn_failed', ['error' => $detail]);
        }
    }
    if ($via === null && $error === null) {
        if (tunerUnderSystemd()) {
            $error = __('api.tuner.spawn_systemd') . ($detail !== '' ? ' (' . $detail . ')' : '');
        } else {
            $cmd = $python . ' ' . escapeshellarg($scriptPath) . ' ' . $mode
                 . ' --steps ' . $steps . ' --dwell ' . $dwell . ' --what ' . escapeshellarg($what)
                 . ' > /dev/null 2>&1 &';
            @exec($cmd);
            $via = 'background';
        }
    }
    if ($error !== null) {
        tunerStateUpdate(function (array &$s) use ($error) {
            $s['phase'] = 'failed';
            $s['running'] = false;
            $s['error'] = $error;
            unset($s['error_part']);
        });
        return ['started' => false, 'why' => $error];
    }
    tunerStateUpdate(function (array &$s) use ($via) {
        $s['launch'] = ['via' => $via, 'at' => time()];
    });
    return ['started' => true, 'via' => $via];
}

function tunerReap(array $cfg): array {
    $st = tunerStateRead();
    if (tunerIsAlive($st)) return ['reaped' => false];
    $stale = !empty($st['running']);
    $marker = !empty($st['restore']);
    if (!$stale && !$marker) return ['reaped' => false];
    $r = ['reaped' => true, 'restored' => false, 'rc' => null, 'out' => ''];
    if ($marker) {
        if (!trackerExecAvailable()) return ['reaped' => false];
        $python = tunerPython($cfg);
        @exec($python . ' ' . escapeshellarg(__DIR__ . '/../tools/tuner.py') . ' --restore 2>&1', $out, $rc);
        $r['restored'] = $rc === 0;
        $r['rc'] = $rc;
        $r['out'] = implode(' ', array_slice((array)$out, 0, 3));
    }
    tunerStateUpdate(function (array &$s) {
        tunerMarkDead($s, __('api.tuner.reaped'));
    });
    return $r;
}
