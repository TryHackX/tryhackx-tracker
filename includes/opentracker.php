<?php
require_once __DIR__ . '/roothelper.php';
const OT_NICE_MIN = -20;
const OT_NICE_MAX = 19;
const OT_WEIGHT_MIN = 1;
const OT_WEIGHT_MAX = 10000;
const OT_NOFILE_MIN = 1024;
const OT_NOFILE_MAX = 1048576;
const OT_WORKERS_MAX = 64;
function otPerfCommand(array $cfg): string { return trim((string)($cfg['ot_perf_cmd'] ?? '')); }
function otNice(array $cfg): int { return netlimitClampInt((int)($cfg['ot_nice'] ?? -2), OT_NICE_MIN, OT_NICE_MAX, -2); }
function otCpuWeight(array $cfg): int { return netlimitClampInt((int)($cfg['ot_cpu_weight'] ?? 100), OT_WEIGHT_MIN, OT_WEIGHT_MAX, 100); }
function otLimitNofile(array $cfg): int { return netlimitClampInt((int)($cfg['ot_limit_nofile'] ?? 65536), OT_NOFILE_MIN, OT_NOFILE_MAX, 65536); }
function otCpuAffinity(array $cfg): string { return trim((string)($cfg['ot_cpu_affinity'] ?? '')); }
function otUdpWorkers(array $cfg): int {
    $v = trim((string)($cfg['ot_udp_workers'] ?? ''));
    if ($v === '' || !ctype_digit($v)) return 0;
    return netlimitClampInt((int)$v, 1, OT_WORKERS_MAX, 0);
}

function otValidAffinity(string $a): bool {
    $a = trim($a);
    if ($a === '') return true;
    if (!preg_match('/^[0-9]+(-[0-9]+)?([ ,][0-9]+(-[0-9]+)?)*$/', $a)) return false;
    foreach (preg_split('/[ ,]+/', $a) as $part) {
        if ($part === '') continue;
        $bits = explode('-', $part);
        $lo = (int)$bits[0];
        $hi = (int)($bits[1] ?? $bits[0]);
        if ($hi < $lo) return false;
    }
    return true;
}

function otAffinitySet(string $a): array {
    $cores = [];
    foreach (preg_split('/[\s,]+/', trim($a), -1, PREG_SPLIT_NO_EMPTY) ?: [] as $part) {
        [$lo, $hi] = array_map('intval', explode('-', $part, 2) + [1 => $part]);
        for ($c = $lo; $c <= $hi && $c < 4096; $c++) $cores[$c] = $c;
    }
    ksort($cores);
    return array_values($cores);
}

function otRun(array $cfg, array $args): array {
    return rootHelperRun(otPerfCommand($cfg), $args, __('api.ot.no_helper'), 'ot_status');
}

function otStatus(array $cfg, bool $fresh = false, ?int $now = null): array {
    $port = (string)netlimitPort($cfg);
    return answerKept('ot_status', otPerfCommand($cfg) . ' ' . $port, HELPER_STATUS_TTL, static function () use ($cfg, $port): array {
        $r = otRun($cfg, ['status', $port]);
        return $r['ok'] ? $r['json'] : ['ok' => false, 'error' => $r['error'] ?? __('api.common.unknown_error'), 'output' => $r['output']];
    }, $fresh, $now);
}

function otCheck(array $cfg): array {
    $r = otRun($cfg, ['check']);
    if (is_array($r['json'])) return $r['json'];
    return ['ok' => false, 'error' => $r['error'] ?? __('api.common.unknown_error'), 'output' => $r['output']];
}

function otApply(array $cfg, bool $dryRun = false): array {
    $args = ['apply', (string)otNice($cfg), (string)otCpuWeight($cfg), otCpuAffinity($cfg), (string)otLimitNofile($cfg)];
    if ($dryRun) $args[] = '--dry-run';
    return otRun($cfg, $args);
}

function otWorkers(array $cfg, int $n, bool $dryRun = false): array {
    $args = ['workers', (string)netlimitClampInt($n, 1, OT_WORKERS_MAX, 4)];
    if ($dryRun) $args[] = '--dry-run';
    return otRun($cfg, $args);
}

function otReset(array $cfg, bool $dryRun = false): array {
    $args = ['reset'];
    if ($dryRun) $args[] = '--dry-run';
    return otRun($cfg, $args);
}

function otRestart(array $cfg): array {
    return otRun($cfg, ['restart']);
}

function otMarkPending(string $what): void {
    netlimitStateUpdate(function (array &$s) use ($what) { $s['ot_apply_pending'] = $what; return true; });
}
function otPending(): string {
    $what = netlimitStateRead()['ot_apply_pending'] ?? '';
    return $what === true ? 'apply' : (in_array($what, ['apply', 'reset'], true) ? $what : '');
}

function otTick(array $cfg): array {
    $what = otPerfCommand($cfg) === '' ? '' : otPending();
    $out = ['pending' => $what !== '', 'applied' => false, 'error' => null];
    if ($what === '') return $out;
    $r = $what === 'reset' ? otReset($cfg) : otApply($cfg);
    if (!$r['ok']) { $out['error'] = $r['error'] ?? __('api.ot.write_failed'); return $out; }
    if (!empty($r['json']['deferred'])) return $out;
    $out['applied'] = true;
    netlimitStateUpdate(function (array &$s) use ($what) { if (in_array($s['ot_apply_pending'] ?? '', [$what, true], true)) $s['ot_apply_pending'] = ''; return true; });
    return $out;
}

function otWaitingForRestart(array $st): array {
    $run = is_array($st['running'] ?? null) ? $st['running'] : null;
    if ($run === null) return [];
    $out = [];
    if (isset($run['workers']) && (int)($st['workers'] ?? 0) > 0 && (int)$run['workers'] !== (int)$st['workers']) $out[] = ['key' => 'workers', 'now' => (int)$run['workers'], 'next' => (int)$st['workers']];
    if (isset($run['limit_nofile']) && (int)$run['limit_nofile'] !== (int)($st['limit_nofile'] ?? 0)) $out[] = ['key' => 'limit_nofile', 'now' => (int)$run['limit_nofile'], 'next' => (int)$st['limit_nofile']];
    if (isset($run['nice']) && (int)$run['nice'] !== (int)($st['nice'] ?? 0)) $out[] = ['key' => 'nice', 'now' => (int)$run['nice'], 'next' => (int)$st['nice']];
    $all = range(0, max(1, (int)($st['cpus'] ?? 1)) - 1);
    if (($run['cpu_affinity'] ?? '') !== '' && otAffinitySet($run['cpu_affinity']) !== (otAffinitySet((string)($st['cpu_affinity'] ?? '')) ?: $all)) {
        $out[] = ['key' => 'cpu_affinity', 'now' => (string)$run['cpu_affinity'], 'next' => (string)$st['cpu_affinity']];
    }
    return $out;
}

function otAdvice(array $st): array {
    $num = static fn(int $n): string => langNumber($n);
    $out = [];
    $cpus = max(1, (int)($st['cpus'] ?? 1));
    $workers = (int)($st['workers'] ?? 0);
    if ($workers > 0 && $workers < $cpus) {
        $out[] = ['level' => 'info', 'text' => __('api.ot.adv_workers_few', ['workers' => $workers, 'cpus' => $cpus])];
    } elseif ($workers > $cpus) {
        $out[] = ['level' => 'warn', 'text' => __('api.ot.adv_workers_many', ['workers' => $workers, 'cpus' => $cpus])];
    }
    if (empty($st['workers_consistent'])) {
        $out[] = ['level' => 'warn', 'text' => __('api.ot.adv_workers_disagree')];
    }
    $rmem = (int)($st['rmem_max'] ?? 0);
    $drops = (int)($st['socket_drops'] ?? 0);
    if ($rmem > 0 && $rmem < 1048576) {
        $out[] = ['level' => $drops > 0 ? 'warn' : 'info', 'text' => $drops > 0
            ? __('api.ot.adv_rmem_drops', ['bytes' => $num($rmem), 'drops' => $num($drops)])
            : __('api.ot.adv_rmem', ['bytes' => $num($rmem)])];
    }
    $lost = []; $by = [];
    foreach ((array)($st['overridden'] ?? []) as $o) {
        if (!is_array($o) || trim((string)($o['key'] ?? '')) === '') continue;
        $lost[(string)$o['key']] = true;
        foreach ((array)($o['by'] ?? []) as $f) $by[(string)$f] = true;
    }
    if ($lost) {
        $keys = implode(', ', array_keys($lost));
        $out[] = ['level' => 'warn', 'text' => $by
            ? __('api.ot.adv_overridden', ['keys' => $keys, 'files' => implode(', ', array_keys($by))])
            : __('api.ot.adv_overridden_other', ['keys' => $keys])];
    }
    if (!empty($st['other_dropins'])) {
        $out[] = ['level' => 'info', 'text' => __('api.ot.adv_dropins', ['files' => implode(', ', array_map('strval', (array)$st['other_dropins']))])];
    }
    return $out;
}
