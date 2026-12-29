<?php

function webUserName(): string {
    $known = function_exists('posix_getpwuid') && function_exists('posix_geteuid') ? posix_getpwuid(posix_geteuid()) : false;
    return (string)($known['name'] ?? get_current_user());
}

function trackerStatsFile(): string { return __DIR__ . '/../config/stats_cache.json'; }
function trackerStatsCopy(): array { return (array)json_decode((string)@file_get_contents(trackerStatsFile()), true); }

function readTrackerStatsCache(): ?array {
    $copy = trackerStatsCopy();
    return empty($copy['success']) ? null : $copy;
}

function trackerBootTime(): ?int {
    $cache = readTrackerStatsCache();
    if (!$cache) return null;
    $fetchedAt = (int)($cache['fetched_at'] ?? 0);
    $uptime    = (int)($cache['uptime_seconds'] ?? 0);
    if ($fetchedAt <= 0 || $uptime <= 0) return null;
    return $fetchedAt - $uptime;
}

function isServiceNameValid(string $name): bool {
    return preg_match('/^[A-Za-z0-9._@-]{1,128}$/', $name) === 1;
}

function classifyTrackerWarnings(int $pendingAdds, int $pendingDels, ?int $uptimeSeconds, array $cfg): array {
    $warnCount   = max(1, (int)($cfg['tracker_blacklist_warn_count'] ?? 1));
    $dangerCount = max($warnCount, (int)($cfg['tracker_blacklist_danger_count'] ?? 5));
    $warnDays    = max(1, (int)($cfg['tracker_uptime_warn_days'] ?? 14));
    $dangerDays  = max($warnDays, (int)($cfg['tracker_uptime_danger_days'] ?? 30));

    $rank  = ['none' => 0, 'warn' => 1, 'danger' => 2];
    $level = 'none';
    $items = [];
    $bump  = function (string $l) use (&$level, $rank) {
        if ($rank[$l] > $rank[$level]) $level = $l;
    };

    $pendingTotal = $pendingAdds + $pendingDels;
    if ($pendingTotal > 0) {
        $blLevel = $pendingTotal >= $dangerCount ? 'danger' : ($pendingTotal >= $warnCount ? 'warn' : 'none');
        if ($blLevel !== 'none') {
            $parts = [];
            if ($pendingAdds > 0) $parts[] = __('api.restart.warn_added', ['n' => $pendingAdds]);
            if ($pendingDels > 0) $parts[] = __('api.restart.warn_removed', ['n' => $pendingDels]);
            $detail = implode(' · ', $parts);
            $text = $blLevel === 'danger'
                ? __('api.restart.warn_blacklist_danger', ['n' => $pendingTotal, 'detail' => $detail])
                : __('api.restart.warn_blacklist_warn', ['detail' => $detail]);
            $items[] = ['level' => $blLevel, 'text' => $text];
            $bump($blLevel);
        }
    }

    if ($uptimeSeconds !== null && $uptimeSeconds > 0) {
        $days = intdiv($uptimeSeconds, 86400);
        if ($days >= $dangerDays) {
            $items[] = ['level' => 'danger', 'text' => __('api.restart.warn_uptime_danger', ['days' => $days])];
            $bump('danger');
        } elseif ($days >= $warnDays) {
            $items[] = ['level' => 'warn', 'text' => __('api.restart.warn_uptime_warn', ['days' => $days])];
            $bump('warn');
        }
    }

    return ['level' => $level, 'count' => count($items), 'items' => $items];
}

function getTrackerServiceWarnings(array $cfg): array {
    $boot   = trackerBootTime();
    $ref    = $boot ?? 0;
    $uptime = $boot !== null && time() - (int)(readTrackerStatsCache()['fetched_at'] ?? 0) <= 600 ? max(0, time() - $boot) : null;

    $adds = 0;
    $dels = 0;
    $file = blacklistChangesFile();
    if (is_file($file)) {
        $raw = @file_get_contents($file);
        $log = $raw ? (json_decode($raw, true) ?: []) : [];
        if (is_array($log)) {
            foreach ($log as $e) {
                if (!is_array($e) || (int)($e['t'] ?? 0) <= $ref) continue;
                if (($e['op'] ?? 'add') === 'del') $dels++; else $adds++;
            }
        }
    }

    if (function_exists('trackerMode') && trackerMode($cfg) === 'whitelist') {
        $res = classifyTrackerWarnings(0, 0, $uptime, $cfg);
        $db = $GLOBALS['db'] ?? null;
        if ($db instanceof PDO && function_exists('whitelistStatus')) {
            try {
                $ws = whitelistStatus($db, $cfg);
                foreach ($ws['warnings'] as $w) {
                    $res['items'][] = $w;
                    if ($w['level'] === 'danger') $res['level'] = 'danger';
                    elseif ($w['level'] === 'warn' && $res['level'] === 'none') $res['level'] = 'warn';
                }
                $res['count'] = count($res['items']);
                $res['whitelist'] = ['active' => $ws['counts']['active'], 'pending_reload' => (bool)$ws['state']['pending_reload'], 'regen_needed' => (bool)$ws['state']['regen_needed']];
            } catch (\Throwable $e) {
                error_log('[tracker] the whitelist\'s warnings could not be built: ' . $e->getMessage());
                $res['items'][] = ['level' => 'warn', 'text' => __('api.wl.warn_status_failed')];
                if ($res['level'] === 'none') $res['level'] = 'warn';
                $res['count'] = count($res['items']);
            }
        }
        $adds = 0; $dels = 0;
    } else {
        $res = classifyTrackerWarnings($adds, $dels, $uptime, $cfg);
    }
    if (function_exists('otClusterWarnings')) {
        foreach (otClusterWarnings($cfg) as $w) {
            $res['items'][] = $w;
            if ($w['level'] === 'danger') $res['level'] = 'danger';
            elseif ($w['level'] === 'warning' && $res['level'] === 'none') $res['level'] = 'warn';
        }
        $res['count'] = count($res['items']);
    }
    foreach (rateLimitHealth() as $p) {
        $res['items'][] = ['level' => 'warn', 'text' => rateLimitHealthText($p)];
        if ($res['level'] === 'none') $res['level'] = 'warn';
    }
    $state = trackerServiceState($cfg);
    if ($state !== null && $state !== 'active') {
        array_unshift($res['items'], ['level' => 'danger', 'text' => __($state === 'looping' ? 'api.restart.warn_looping' : 'api.schedule.not_running')]);
        $res['level'] = 'danger';
        $uptime = null;
    }
    $silent = ($state === null || $state === 'active') && function_exists('trackerPingProblem') ? trackerPingProblem($cfg) : null;
    if ($silent !== null) {
        array_unshift($res['items'], ['level' => 'danger', 'text' => $silent]);
        $res['level'] = 'danger';
    }
    $res['service_state'] = $state;
    $res['count'] = count($res['items']);
    $res['mode']           = function_exists('trackerMode') ? trackerMode($cfg) : 'blacklist';
    $res['pending_adds']   = $adds;
    $res['pending_dels']   = $dels;
    $res['uptime_seconds'] = $uptime;
    $res['uptime_string']  = $uptime !== null ? formatUptime($uptime) : null;
    return $res;
}

function trackerExecAvailable(): bool {
    $disabled = array_map('trim', explode(',', strtolower((string)ini_get('disable_functions'))));
    return function_exists('exec') && !in_array('exec', $disabled, true);
}

function trackerServiceCommand(string $verb, array $cfg): ?string {
    if ($verb !== 'restart' && $verb !== 'reload') return null;
    $service = trim((string)($cfg['opentracker_service_name'] ?? ''));
    if ($service === '' || !isServiceNameValid($service)) return null;
    if (!trackerExecAvailable()) return null;
    $useSudo = (($cfg['opentracker_restart_use_sudo'] ?? '1') === '1');
    return ($useSudo ? 'sudo -n ' : '') . 'systemctl ' . $verb . ' ' . escapeshellarg($service) . ' 2>&1';
}

function trackerServiceState(array $cfg, bool $fresh = false): ?string {
    $service = trim((string)($cfg['opentracker_service_name'] ?? ''));
    if ($service === '' || !isServiceNameValid($service) || !trackerExecAvailable() || !function_exists('whitelistStateRead')) return null;
    $kept = whitelistStateRead();
    if (!$fresh && time() - (int)($kept['service_state_at'] ?? 0) < 30) return $kept['service_state'] ?? null;
    $lines = []; $rc = null;
    @exec('systemctl show ' . escapeshellarg($service) . ' -p LoadState -p ActiveState -p NRestarts 2>&1', $lines, $rc);
    $said = [];
    foreach ($rc === 0 ? $lines : [] as $l) { [$k, $v] = array_pad(explode('=', trim($l), 2), 2, ''); $said[$k] = $v; }
    $state = match (true) {
        ($said['LoadState'] ?? '') !== 'loaded' => null,
        in_array($said['ActiveState'] ?? '', ['active', 'reloading'], true) => 'active',
        ($said['ActiveState'] ?? '') === 'activating' => (int)($said['NRestarts'] ?? 0) > 0 ? 'looping' : 'active',
        default => 'stopped',
    };
    whitelistStateUpdate(function (&$s) use ($state) { $s['service_state'] = $state; $s['service_state_at'] = time(); });
    return $state;
}

function runTrackerServiceCommand(string $verb, array $cfg, bool $wait = false): array {
    $cmd = trackerServiceCommand($verb, $cfg);
    if ($cmd === null) {
        return ['ok' => false, 'output' => '', 'code' => -1, 'cmd' => ''];
    }
    $output = [];
    $ret    = null;
    @exec($cmd, $output, $ret);
    $ok = $ret === 0;
    $gone = false;
    if ($ok) {
        if ($wait) usleep(1200000);
        $service = trim((string)($cfg['opentracker_service_name'] ?? ''));
        $chk = []; $crc = null;
        @exec('systemctl is-active --quiet ' . escapeshellarg($service) . ' 2>&1', $chk, $crc);
        $gone = $crc !== 0 || ($wait && $verb === 'restart' && trackerServiceRestarts($service) > 0);
        if ($gone) {
            $ok = false;
            $why = [];
            @exec('systemctl status ' . escapeshellarg($service) . ' -n 3 --no-pager 2>&1', $why);
            $output = array_merge($output, array_slice(array_filter($why, fn($l) => trim($l) !== ''), -3));
        }
        if (function_exists('whitelistStateUpdate')) whitelistStateUpdate(function (&$s) { $s['service_state_at'] = 0; });
    }
    return ['ok' => $ok, 'output' => trim(implode("\n", $output)), 'code' => (int)$ret, 'cmd' => $cmd, 'gone' => $gone];
}

function trackerServiceRestarts(string $service): int {
    $lines = [];
    @exec('systemctl show ' . escapeshellarg($service) . ' -p NRestarts --value 2>&1', $lines);
    return ctype_digit(trim((string)($lines[0] ?? ''))) ? (int)trim($lines[0]) : 0;
}
