<?php
require_once __DIR__ . '/roothelper.php';
const DBMEM_KEY_NAMES = ['innodb_buffer_pool_size', 'innodb_buffer_pool_size_max', 'innodb_log_file_size',
                         'max_connections', 'tmp_table_size', 'max_heap_table_size', 'table_open_cache'];

function dbmemKeyNames(): array { return DBMEM_KEY_NAMES; }
function dbmemCommand(array $cfg): string { return trim((string)($cfg['dbmem_cmd'] ?? '')); }
function dbmemEnabled(array $cfg): bool { return (($cfg['dbmem_enabled'] ?? '0') === '1') && dbmemCommand($cfg) !== ''; }

function dbmemRun(array $cfg, array $args): array {
    return rootHelperRun(dbmemCommand($cfg), $args, __('api.dbmem.run_no_helper'), 'dbmem_status');
}

function dbmemStatus(array $cfg, bool $fresh = false): array {
    return answerKept('dbmem_status', dbmemCommand($cfg), HELPER_STATUS_TTL, static function () use ($cfg): array {
        $r = dbmemRun($cfg, ['status']);
        return $r['ok'] ? $r['json'] : ['ok' => false, 'error' => $r['error'], 'output' => $r['output']];
    }, $fresh);
}

function dbmemStateFile(): string { return __DIR__ . '/../config/dbmem_state.json'; }
function dbmemStateLock(): string { return __DIR__ . '/../config/dbmem_state.lock'; }

function dbmemStateRead(): array {
    $f = dbmemStateFile();
    $d = [];
    if (is_file($f)) { $raw = @file_get_contents($f); $d = $raw ? (json_decode($raw, true) ?: []) : []; }
    return array_merge(['pending' => null, 'pending_at' => 0, 'last_apply' => null, 'last_restart' => null, 'last_error' => null],
                       is_array($d) ? $d : []);
}

function dbmemStateUpdate(callable $fn): array {
    $lh = @fopen(dbmemStateLock(), 'c');
    if ($lh) @flock($lh, LOCK_EX);
    try {
        $s = dbmemStateRead();
        if ($fn($s) !== false) stateFileWrite(dbmemStateFile(), $s);
        return $s;
    } finally {
        if ($lh) { @flock($lh, LOCK_UN); @fclose($lh); }
    }
}

function dbmemValidate(string $key, $value, array $st): string {
    if (!in_array($key, DBMEM_KEY_NAMES, true)) return __('api.dbmem.unknown_key', ['key' => $key]);
    $meta = $st['keys'][$key] ?? null;
    if (is_array($meta) && empty($meta['supported'])) return __('api.dbmem.unsupported', ['key' => $key]);
    if (!is_int($value) && !(is_string($value) && preg_match('/^\d{1,19}$/', $value))) return __('api.dbmem.not_a_number', ['key' => $key]);
    $v = (int)$value;
    $min = (int)($meta['min'] ?? 1); $max = (int)($meta['max'] ?? PHP_INT_MAX);
    if ($v < $min) return __('api.dbmem.below_min', ['key' => $key, 'min' => dbmemHumanValue($key, $min)]);
    if ($max > 0 && $v > $max) return __('api.dbmem.above_max', ['key' => $key, 'max' => dbmemHumanValue($key, $max)]);
    return '';
}

function dbmemUnit(string $key): string {
    return in_array($key, ['max_connections', 'table_open_cache'], true) ? 'count' : 'bytes';
}

function dbmemHumanBytes($bytes): string {
    $b = (float)$bytes;
    if ($b <= 0) return '0 B';
    $u = ['B', 'KiB', 'MiB', 'GiB', 'TiB']; $i = 0;
    while ($b >= 1024 && $i < count($u) - 1) { $b /= 1024; $i++; }
    return ($i === 0 ? (string)(int)$b : rtrim(rtrim(number_format($b, 2, '.', ''), '0'), '.')) . ' ' . $u[$i];
}

function dbmemHumanValue(string $key, $v): string {
    return dbmemUnit($key) === 'bytes' ? dbmemHumanBytes($v) : langNumber((int)$v);
}

function dbmemApply(array $cfg, array $pairs): array {
    $args = ['apply'];
    foreach ($pairs as $k => $v) $args[] = $k . '=' . (int)$v;
    $r = dbmemRun($cfg, $args);
    $j = is_array($r['json']) ? $r['json'] : [];
    $deferred = !empty($j['deferred']);
    dbmemStateUpdate(function (array &$s) use ($r, $j, $pairs, $deferred) {
        $s['last_apply'] = ['at' => time(), 'ok' => $r['ok'], 'deferred' => $deferred,
                            'applied' => is_array($j['applied'] ?? null) ? $j['applied'] : [], 'error' => $r['ok'] ? null : $r['error']];
        if ($r['ok']) {
            $waiting = array_diff_key((array)$s['pending'], $pairs);
            if ($deferred) $waiting = $pairs + $waiting;
            $s['pending'] = $waiting ?: null;
            $s['pending_at'] = $waiting ? time() : 0;
        }
        $s['last_error'] = $r['ok'] ? null : $r['error'];
        return true;
    });
    return $r;
}

function dbmemRestart(array $cfg): array {
    $r = dbmemRun($cfg, ['restart']);
    $j = is_array($r['json']) ? $r['json'] : [];
    dbmemStateUpdate(function (array &$s) use ($r, $j) {
        $s['last_restart'] = ['at' => time(), 'ok' => $r['ok'], 'seconds' => (int)($j['seconds'] ?? 0), 'error' => $r['ok'] ? null : $r['error']];
        return true;
    });
    return $r;
}

function dbmemTick(array $cfg): array {
    $out = ['did' => null, 'ok' => null, 'error' => null];
    if (PHP_SAPI !== 'cli') return $out;
    if (!dbmemEnabled($cfg)) return $out;
    $s = dbmemStateRead();
    $pending = is_array($s['pending'] ?? null) ? $s['pending'] : null;
    if (!$pending) return $out;
    $args = ['persist'];
    foreach ($pending as $k => $v) {
        if (!in_array((string)$k, DBMEM_KEY_NAMES, true)) continue;
        $args[] = $k . '=' . (int)$v;
    }
    if (count($args) === 1) { dbmemStateUpdate(function (array &$st) { $st['pending'] = null; return true; }); return $out; }
    $r = dbmemRun($cfg, $args);
    $persisted = $r['ok'] && !empty($r['json']['persisted']);
    dbmemStateUpdate(function (array &$st) use ($r, $persisted) {
        if ($persisted) { $st['pending'] = null; $st['pending_at'] = 0; $st['last_error'] = null; }
        else $st['last_error'] = $r['error'] ?? __('api.ot.write_failed');
        return true;
    });
    return ['did' => 'persist', 'ok' => $persisted, 'error' => $persisted ? null : ($r['error'] ?? __('api.ot.write_failed'))];
}

function dbmemTooBig(array $pairs, array $st): int {
    $grow = (int)($pairs['innodb_buffer_pool_size'] ?? 0) - (int)($st['vars']['innodb_buffer_pool_size'] ?? 0);
    return $grow > 0.8 * 1024 * (int)($st['mem_available_kb'] ?? 0) && isset($pairs['innodb_buffer_pool_size']) ? $grow : 0;
}

function dbmemRestartPending(array $st): array {
    $out = [];
    $lost = array_column(array_filter((array)($st['conflicts'] ?? []), fn($c) => !empty($c['wins'])), 'key');
    $file = is_array($st['file_values'] ?? null) ? $st['file_values'] : [];
    $vars = is_array($st['vars'] ?? null) ? $st['vars'] : [];
    foreach ($file as $k => $v) {
        if (!in_array((string)$k, DBMEM_KEY_NAMES, true)) continue;
        if (!array_key_exists($k, $vars) || in_array($k, $lost, true)) continue;
        if ((int)$vars[$k] !== (int)$v) $out[] = (string)$k;
    }
    return $out;
}

function dbmemAdvice(array $st): array {
    $adv = [];
    $s = is_array($st['status'] ?? null) ? $st['status'] : [];
    $v = is_array($st['vars'] ?? null) ? $st['vars'] : [];
    $total = (int)($s['Innodb_buffer_pool_pages_total'] ?? 0);
    $free  = (int)($s['Innodb_buffer_pool_pages_free'] ?? 0);
    $reads = (float)($s['Innodb_buffer_pool_reads'] ?? 0);
    $reqs  = (float)($s['Innodb_buffer_pool_read_requests'] ?? 0);
    $uptime = (int)($s['Uptime'] ?? 0);
    if ($total > 0 && $uptime > 3600) {
        $usedPct = (int)round(100 * ($total - $free) / $total);
        $diskPct = $reqs > 0 ? 100 * $reads / $reqs : 0.0;
        if ($usedPct >= 97 && $diskPct >= 1.0) {
            $adv[] = ['level' => 'warn', 'text' => __('api.dbmem.adv_pool_full', ['pct' => $usedPct, 'disk' => number_format($diskPct, 2)])];
        } elseif ($usedPct < 60) {
            $adv[] = ['level' => 'info', 'text' => __('api.dbmem.adv_pool_spare', ['pct' => $usedPct])];
        } else {
            $adv[] = ['level' => 'info', 'text' => __('api.dbmem.adv_pool_ok', ['pct' => $usedPct, 'disk' => number_format($diskPct, 2)])];
        }
    }
    $tmpAll = (int)($s['Created_tmp_tables'] ?? 0); $tmpDisk = (int)($s['Created_tmp_disk_tables'] ?? 0);
    if ($tmpAll > 1000) {
        $pct = (int)round(100 * $tmpDisk / $tmpAll);
        if ($pct >= 25) $adv[] = ['level' => 'warn', 'text' => __('api.dbmem.adv_tmp_disk', ['pct' => $pct])];
    }
    $limit = (int)($v['max_connections'] ?? 0); $peak = (int)($s['Max_used_connections'] ?? 0);
    if ($limit > 0 && $peak >= (int)($limit * 0.8)) {
        $adv[] = ['level' => 'warn', 'text' => __('api.dbmem.adv_conn_high', ['peak' => $peak, 'limit' => $limit])];
    }
    $availKb = (int)($st['mem_available_kb'] ?? 0); $totalKb = (int)($st['mem_total_kb'] ?? 0);
    if ($totalKb > 0 && $availKb > 0 && $availKb < (int)($totalKb * 0.12)) {
        $adv[] = ['level' => 'warn', 'text' => __('api.dbmem.adv_ram_low', ['avail' => dbmemHumanBytes($availKb * 1024)])];
    }
    $rs = trim((string)($s['Innodb_buffer_pool_resize_status'] ?? ''));
    if ($rs !== '' && !preg_match('/completed|not started|^$/i', $rs)) {
        $adv[] = ['level' => 'info', 'text' => __('api.dbmem.adv_resizing', ['status' => $rs])];
    }
    $pending = dbmemRestartPending($st);
    if ($pending) $adv[] = ['level' => 'warn', 'text' => __('api.dbmem.adv_restart_pending', ['keys' => implode(', ', $pending)])];
    foreach ([true => 'adv_conflict_wins', false => 'adv_conflicts'] as $wins => $text) {
        $names = [];
        foreach ((array)($st['conflicts'] ?? []) as $c) if (!empty($c['wins']) === (bool)$wins) $names[] = basename((string)($c['file'] ?? '?')) . ': ' . (string)($c['key'] ?? '?');
        if ($names) $adv[] = ['level' => $wins ? 'warn' : 'info', 'text' => __('api.dbmem.' . $text, ['list' => implode(', ', array_unique($names))])];
    }
    return $adv;
}
