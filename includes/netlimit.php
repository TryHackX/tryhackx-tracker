<?php
require_once __DIR__ . '/iplist.php';
require_once __DIR__ . '/roothelper.php';
require_once __DIR__ . '/netlimit_state.php';
require_once __DIR__ . '/netlimit_stats.php';
require_once __DIR__ . '/netlimit_tick.php';

const NET_PPS_MIN        = 1000;
const NET_PPS_MAX        = 1000000;
const NET_TRUSTED_MAX = 256;
const NET_BURST_MIN      = 1;
const NET_BURST_MAX      = 65535;
const NET_BURST_DEFAULT = 660;
const NET_SAMPLE_MIN     = 30;
const NET_SAMPLE_MAX     = 600;
const NET_KEEP_MIN       = 1;
const NET_KEEP_MAX       = 365;
const NET_STATUS_TTL     = 3;
const NET_MANUAL_SCAN_TTL = 120;
const NET_PANIC_PPS      = 10000;
const NET_PANIC_MINUTES  = 15;
const NET_DEFAULT_CMD    = 'sudo -n /usr/local/sbin/tracker-netlimit.sh';

function netlimitMonitorEnabled(array $cfg): bool { return (($cfg['net_monitor_enabled'] ?? '0') === '1'); }
function netlimitEnabled(array $cfg): bool        { return (($cfg['net_limit_enabled'] ?? '0') === '1'); }
function netlimitAutoEnabled(array $cfg): bool    { return (($cfg['net_auto_enabled'] ?? '0') === '1'); }

function netlimitClampInt($v, int $min, int $max, int $default): int {
    $n = is_numeric($v) ? (int)$v : $default;
    return max($min, min($max, $n));
}

function netlimitCeiling(array $cfg): int { $c = (int)($cfg['net_limit_ceiling'] ?? 0); return $c > 0 ? max(NET_PPS_MIN, min(NET_PPS_MAX, $c)) : 0; }
function netlimitUnderCeiling(array $cfg, int $pps): int { $c = netlimitCeiling($cfg); return $c > 0 ? min($c, $pps) : $pps; }
function netlimitGuardEnabled(array $cfg): bool { return (($cfg['net_limit_guard'] ?? '1') === '1'); }
function netlimitPps(array $cfg): int    { return netlimitClampInt($cfg['net_limit_pps']   ?? null, NET_PPS_MIN, NET_PPS_MAX, 30000); }
function netlimitBurst(array $cfg): int  { return netlimitClampInt($cfg['net_limit_burst'] ?? null, NET_BURST_MIN, NET_BURST_MAX, NET_BURST_DEFAULT); }
function netlimitPort(array $cfg): int   { return netlimitClampInt($cfg['net_limit_port']  ?? null, 1, 65535, 6969); }
function netlimitSampleSeconds(array $cfg): int { return netlimitClampInt($cfg['net_sample_seconds'] ?? null, NET_SAMPLE_MIN, NET_SAMPLE_MAX, 60); }
function netlimitKeepDays(array $cfg): int      { return netlimitClampInt($cfg['net_keep_days'] ?? null, NET_KEEP_MIN, NET_KEEP_MAX, 14); }
function netlimitAutoMin(array $cfg): int       { return netlimitUnderCeiling($cfg, netlimitClampInt($cfg['net_auto_min'] ?? null, NET_PPS_MIN, NET_PPS_MAX, 10000)); }
function netlimitAutoTarget(array $cfg): int    { return netlimitClampInt($cfg['net_auto_target'] ?? null, NET_PPS_MIN, NET_PPS_MAX, 30000); }
function netlimitAutoTargetCpu(array $cfg): int { return netlimitClampInt($cfg['net_auto_target_cpu'] ?? null, 10, 100, 70); }

function netlimitAutoMax(array $cfg): int {
    return max(netlimitAutoMin($cfg), netlimitUnderCeiling($cfg, netlimitClampInt($cfg['net_auto_max'] ?? null, NET_PPS_MIN, NET_PPS_MAX, 80000)));
}

function netlimitCommand(array $cfg): string {
    $cmd = trim((string)($cfg['net_limit_cmd'] ?? NET_DEFAULT_CMD));
    return rootHelperCommandOk($cmd) ? $cmd : '';
}

function netlimitCpuCount(): int {
    if (is_readable('/proc/cpuinfo')) {
        $n = substr_count((string)@file_get_contents('/proc/cpuinfo'), 'processor');
        if ($n > 0) return $n;
    }
    return 0;
}

function netlimitRun(array $cfg, array $args): array {
    return rootHelperRun(netlimitCommand($cfg), $args, __('api.net.no_helper'));
}

function netlimitStatus(array $cfg, bool $fresh = false, ?int $now = null): array {
    $now = $now ?? time();
    $state = netlimitStateRead();
    $applyAt = (int)($state['last_apply_at'] ?? 0);
    if (!$fresh && is_array($state['status']) && ($now - (int)$state['status_at']) < NET_STATUS_TTL && (int)$state['status_at'] > $applyAt) {
        return $state['status'] + ['cached' => true];
    }
    $startedAt = $now;
    $lastFull = (int)($state['manual_at'] ?? 0);
    $brief = ($now - $lastFull) < NET_MANUAL_SCAN_TTL && isset($state['manual_rules']);
    $r = netlimitRun($cfg, $brief ? ['status', '--brief'] : ['status']);
    if (!$r['ok'] || !is_array($r['json'])) {
        $err = $r['error'] ?? __('api.common.unknown_error');
        netlimitStateUpdate(function (array &$s) use ($err, $now) { $s['last_error'] = $err; $s['last_error_at'] = $now; return true; });
        return ['ok' => false, 'error' => $err, 'output' => $r['output'], 'cached' => false];
    }
    $status = $r['json'];
    if (!array_key_exists('manual_rules', $status)) $status['manual_rules'] = (array)($state['manual_rules'] ?? []);
    netlimitStateUpdate(function (array &$s) use ($status, $now, $startedAt, $brief) {
        $s['last_ok_at'] = $now;
        if (!$brief) { $s['manual_rules'] = $status['manual_rules']; $s['manual_at'] = $now; }
        if ((int)($s['last_apply_at'] ?? 0) >= $startedAt) return !$brief;
        $s['status'] = $status; $s['status_at'] = $now;
        return true;
    });
    return $status + ['cached' => false];
}

/** @return list<string> */
function netlimitTrusted(array $cfg): array {
    return netlimitAddressBox((string)($cfg['net_limit_trusted'] ?? ''));
}

/** @return list<string> */
function netlimitBlocked(array $cfg): array {
    return netlimitAddressBox((string)($cfg['net_limit_blocked'] ?? ''));
}

function netlimitAddressBox(string $raw): array {
    $items = array_filter(preg_split('/[\s,;]+/', $raw, -1, PREG_SPLIT_NO_EMPTY) ?: [], 'netlimitValidAddress');
    return array_slice(ipListMerge(array_values(array_unique($items))), 0, NET_TRUSTED_MAX);
}

function netlimitValidAddress(string $item): bool {
    $addr = $item; $bits = null;
    if (str_contains($item, '/')) {
        [$addr, $b] = explode('/', $item, 2);
        if ($b === '' || !ctype_digit($b)) return false;
        $bits = (int)$b;
    }
    if (filter_var($addr, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false) {
        return $bits === null || ($bits >= 0 && $bits <= 32);
    }
    if (filter_var($addr, FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) !== false) {
        return $bits === null || ($bits >= 0 && $bits <= 128);
    }
    return false;
}

function netlimitTrustedRejected(array $cfg): array {
    return netlimitAddressBoxRejected((string)($cfg['net_limit_trusted'] ?? ''));
}

function netlimitBlockedRejected(array $cfg): array {
    return netlimitAddressBoxRejected((string)($cfg['net_limit_blocked'] ?? ''));
}

function netlimitAddressBoxRejected(string $raw): array {
    $items = preg_split('/[\s,;]+/', $raw, -1, PREG_SPLIT_NO_EMPTY) ?: [];
    $good = array_values(array_unique(array_filter($items, 'netlimitValidAddress')));
    return array_merge(array_values(array_diff($items, $good)), array_slice(ipListMerge($good), NET_TRUSTED_MAX));
}

function netlimitBoxesSum(array $cfg): string {
    $trusted = netlimitTrusted($cfg); $blocked = netlimitBlocked($cfg);
    sort($trusted); sort($blocked);
    return substr(hash('sha256', json_encode([$trusted, $blocked])), 0, 16);
}

function netlimitBoxesState(array $cfg): string {
    if (!netlimitEnabled($cfg)) return 'off';
    $loaded = (string)netlimitStateRead()['loaded_boxes'];
    return $loaded === '' ? 'unknown' : ($loaded === netlimitBoxesSum($cfg) ? 'loaded' : 'waiting');
}

function netlimitTook(string $source, int $pps, array $reply, bool $recount = true, string $boxes = ''): void {
    netlimitStateUpdate(function (array &$s) use ($source, $pps, $reply, $recount, $boxes) {
        $s['last_apply_at'] = time();
        $s['last_apply_pps'] = $pps;
        $s['last_apply_source'] = $source;
        $s['status'] = null; $s['status_at'] = 0;
        if ($recount) {
            $s['live'] = ['ts' => 0, 'counters' => [], 'egress' => [], 'pps' => [], 'epps' => []];
            $s['sample'] = ['ts' => 0, 'counters' => []];
        }
        $s['apply_error'] = null;
        $s['persist_deferred'] = !empty($reply['persist_deferred']);
        $s['unpersist_deferred'] = !empty($reply['unpersist_deferred']);
        $s['loaded_boxes'] = $boxes;
        return true;
    });
}

function netlimitRefused(string $source, ?string $error): void {
    netlimitStateUpdate(function (array &$s) use ($source, $error) {
        $s['apply_error'] = ['text' => (string)($error ?? __('api.net.no_reason')), 'at' => time(), 'source' => $source];
        return true;
    });
}

function netlimitApply(array $cfg, int $pps, int $burst, int $port, bool $dryRun = false, string $source = 'admin'): array {
    $pps   = netlimitUnderCeiling($cfg, netlimitClampInt($pps, NET_PPS_MIN, NET_PPS_MAX, 30000));
    $burst = netlimitClampInt($burst, NET_BURST_MIN, NET_BURST_MAX, NET_BURST_DEFAULT);
    $port  = netlimitClampInt($port, 1, 65535, 6969);
    $args  = ['set', (string)$pps, (string)$burst, (string)$port];
    $trusted = netlimitTrusted($cfg);
    if ($trusted) $args[] = '--trusted=' . implode(',', $trusted);
    $blocked = netlimitBlocked($cfg);
    if ($blocked) $args[] = '--blocked=' . implode(',', $blocked);
    if (is_file(ipListSetsFile())) $args[] = '--sets=' . ipListSetsFile();
    if ($dryRun) $args[] = '--dry-run';
    $r = netlimitRun($cfg, $args);
    if ($dryRun) return $r;
    if ($r['ok']) netlimitTook($source, $pps, (array)$r['json'], ($r['json']['mode'] ?? 'reload') !== 'replace', netlimitBoxesSum($cfg));
    else netlimitRefused($source, $r['error']);
    return $r;
}

function netlimitInForce(array $cfg): array {
    $now = netlimitStatus($cfg, true);
    if (empty($now['ok']) || ($now['mode'] ?? '') !== 'limit' || (int)($now['pps'] ?? 0) <= 0) return [netlimitPps($cfg), netlimitBurst($cfg), netlimitPort($cfg)];
    return [(int)$now['pps'], (int)($now['burst'] ?? 0) ?: netlimitBurst($cfg), (int)($now['port'] ?? 0) ?: netlimitPort($cfg)];
}

function netlimitApplyAndRemember(PDO $db, array $cfg, int $pps, int $burst, int $port, string $source): array {
    $r = netlimitApply($cfg, $pps, $burst, $port, false, $source);
    if (!$r['ok']) return $r;
    setSettings($db, ['net_limit_enabled' => '1', 'net_limit_pps' => (string)(int)($r['json']['pps'] ?? $pps),
                      'net_limit_burst' => (string)netlimitClampInt($burst, NET_BURST_MIN, NET_BURST_MAX, NET_BURST_DEFAULT), 'net_limit_port' => (string)netlimitClampInt($port, 1, 65535, 6969)]);
    $r['panic_ended'] = netlimitDecided();
    return $r;
}

function netlimitPersist(array $cfg): array {
    $r = netlimitRun($cfg, ['persist']);
    netlimitStateUpdate(function (array &$s) use ($r) {
        if ($r['ok']) {
            $s['persist_deferred'] = false;
            if (!empty($r['json']['saved'])) {
                $s['last_persist_at'] = time();
                $s['status'] = null; $s['status_at'] = 0;
            }
            $s['apply_error'] = ($s['apply_error']['source'] ?? '') === 'persist' ? null : $s['apply_error'];
        } else {
            $s['apply_error'] = ['text' => (string)($r['error'] ?? __('api.net.save_failed')), 'at' => time(), 'source' => 'persist'];
        }
        return true;
    });
    return $r;
}

function netlimitApplyMonitor(array $cfg, ?int $port = null, bool $dryRun = false, string $source = 'admin'): array {
    $port = netlimitClampInt($port ?? netlimitPort($cfg), 1, 65535, 6969);
    $args = ['monitor', (string)$port];
    if ($dryRun) $args[] = '--dry-run';
    $r = netlimitRun($cfg, $args);
    if ($dryRun) return $r;
    if ($r['ok']) netlimitTook($source . ':count', 0, (array)$r['json']);
    else netlimitRefused($source, $r['error']);
    return $r;
}

function netlimitOff(array $cfg, bool $dryRun = false, string $source = 'admin'): array {
    $r = netlimitRun($cfg, $dryRun ? ['off', '--dry-run'] : ['off']);
    if ($dryRun) return $r;
    if ($r['ok']) netlimitTook($source . ':off', 0, (array)$r['json']);
    else netlimitRefused($source, $r['error']);
    return $r;
}

function netlimitEgress(array $cfg, int $pps, bool $dryRun = false): array {
    $pps = netlimitClampInt($pps, NET_PPS_MIN, NET_PPS_MAX, 50000);
    $args = ['egress', (string)$pps];
    if ($dryRun) $args[] = '--dry-run';
    $r = netlimitRun($cfg, $args);
    if ($dryRun) return $r;
    if (!$r['ok']) { netlimitRefused('egress', $r['error']); return $r; }
    netlimitStateUpdate(function (array &$s) use ($r) {
        if (!empty($r['json']['persist_deferred'])) $s['persist_deferred'] = true;
        $s['status'] = null; $s['status_at'] = 0;
        return true;
    });
    return $r;
}

function netlimitPanicForget(): bool {
    $had = (int)netlimitStateRead()['panic']['until'] > 0;
    if ($had) netlimitStateUpdate(function (array &$s) { $s['panic'] = netlimitStateDefaults()['panic']; return true; });
    return $had;
}

function netlimitDecided(): bool {
    tunerForgetRestore();
    return netlimitPanicForget();
}

function netlimitPanic(PDO $db, array $cfg, int $minutes = NET_PANIC_MINUTES, int $pps = NET_PANIC_PPS): array {
    $minutes = max(1, min(240, $minutes));
    $pps = netlimitClampInt($pps, NET_PPS_MIN, NET_PPS_MAX, NET_PANIC_PPS);
    $before = netlimitStateRead()['panic'];
    if ((int)$before['until'] <= 0) {
        $status = netlimitStatus($cfg, true);
        $mode = (string)($status['mode'] ?? '');
        $before = ['restore_pps' => netlimitPps($cfg), 'restore_enabled' => netlimitEnabled($cfg) ? 1 : 0,
                   'restore_mode' => netlimitEnabled($cfg) ? 'limit' : ($mode === 'count' ? 'count' : 'none')];
    }
    if ((int)$before['restore_enabled'] === 1) $pps = min($pps, max(NET_PPS_MIN, (int)$before['restore_pps']));
    if (tunerBusy()) tunerCancel();
    $r = netlimitApply($cfg, $pps, netlimitBurst($cfg), netlimitPort($cfg), false, 'panic');
    if (!$r['ok']) return $r;
    netlimitDecided();
    $until = time() + $minutes * 60;
    netlimitStateUpdate(function (array &$s) use ($until, $before) { $s['panic'] = ['until' => $until] + $before; return true; });
    setSettings($db, ['net_limit_enabled' => '1', 'net_limit_pps' => (string)$pps]);
    return $r + ['until' => $until, 'pps' => $pps, 'restore_pps' => (int)$before['restore_pps']];
}

function netlimitPanicRestore(PDO $db, array $cfg): array {
    $panic = netlimitStateRead()['panic'];
    if ((int)$panic['until'] === 0) return ['ok' => true, 'restored' => false, 'error' => null];
    $pps = netlimitUnderCeiling($cfg, netlimitClampInt($panic['restore_pps'] ?: null, NET_PPS_MIN, NET_PPS_MAX, 30000));
    $mode = $panic['restore_mode'] ?: ((int)$panic['restore_enabled'] === 1 ? 'limit' : 'none');
    $r = match ($mode) {
        'limit' => netlimitApply($cfg, $pps, netlimitBurst($cfg), netlimitPort($cfg), false, 'panic-restore'),
        'count' => netlimitApplyMonitor($cfg, null, false, 'panic-restore'),
        default => netlimitOff($cfg, false, 'panic-restore'),
    };
    if ($r['ok']) {
        netlimitPanicForget();
        setSettings($db, ['net_limit_enabled' => $mode === 'limit' ? '1' : '0', 'net_limit_pps' => (string)$pps]);
    }
    return ['ok' => (bool)$r['ok'], 'restored' => true, 'enabled' => $mode === 'limit', 'mode' => $mode, 'pps' => $pps, 'error' => $r['error'] ?? null];
}
