<?php
const PROC_USAGE_FILE = __DIR__ . '/../config/proc_usage.json';

function procstatGroups(): array {
    return [
        'mariadb'     => ['label' => 'MariaDB',     'comm' => ['mariadbd', 'mysqld']],
        'opentracker' => ['label' => 'opentracker', 'comm' => ['opentracker']],
        'php-fpm'     => ['label' => 'php-fpm',     'comm' => ['php-fpm'], 'comm_re' => '/^php-fpm\d+\.\d+$/'],
        'worker'      => ['label' => __('api.net.proc_worker'), 'comm' => ['python3', 'python'], 'cmdline' => 'worker.py'],
    ];
}

function procstatIs(array $group, string $comm): bool {
    return in_array($comm, $group['comm'], true) || (isset($group['comm_re']) && preg_match($group['comm_re'], $comm) === 1);
}

function procstatSnapshot(): array {
    $groups = procstatGroups();
    $out = [];
    foreach ($groups as $k => $g) $out[$k] = ['ticks' => 0, 'rss' => 0, 'procs' => 0];
    $dirs = @glob('/proc/[0-9]*', GLOB_NOSORT) ?: [];
    foreach ($dirs as $d) {
        $comm = trim((string)@file_get_contents($d . '/comm'));
        if ($comm === '') continue;
        foreach ($groups as $k => $g) {
            if (!procstatIs($g, $comm)) continue;
            if (!empty($g['cmdline'])) {
                $cl = (string)@file_get_contents($d . '/cmdline');
                if ($cl === '' || strpos($cl, $g['cmdline']) === false) continue;
            }
            $stat = (string)@file_get_contents($d . '/stat');
            $p = strrpos($stat, ') ');
            if ($p === false) continue;
            $f = preg_split('/\s+/', trim(substr($stat, $p + 2)));
            if (count($f) < 13) continue;
            $out[$k]['ticks'] += (int)$f[11] + (int)$f[12];
            $status = (string)@file_get_contents($d . '/status');
            if (preg_match('/^VmRSS:\s+(\d+) kB/m', $status, $m)) $out[$k]['rss'] += (int)$m[1] * 1024;
            $out[$k]['procs']++;
            break;
        }
    }
    return $out;
}

function procstatUsage(?int $now = null): array {
    if (!is_dir('/proc') || !is_readable('/proc/self/stat')) return [];
    $now = $now ?? time();
    $snap = procstatSnapshot();
    $prev = null;
    if (is_file(PROC_USAGE_FILE)) {
        $raw = @file_get_contents(PROC_USAGE_FILE);
        $prev = $raw ? json_decode($raw, true) : null;
        if (!is_array($prev) || !isset($prev['ts'], $prev['groups'])) $prev = null;
    }
    if ($prev && isset($prev['rows']) && $now - (int)$prev['ts'] >= 0 && $now - (int)$prev['ts'] < 2) return (array)$prev['rows'];
    $hz = 100;
    $dt = $prev ? $now - (int)$prev['ts'] : 0;
    $rows = [];
    foreach (procstatGroups() as $k => $g) {
        $cur = $snap[$k];
        $cpu = null;
        if (isset($prev['groups'][$k]['ticks']) && $dt >= 2 && $dt <= 3600) {
            $dticks = $cur['ticks'] - (int)$prev['groups'][$k]['ticks'];
            if ($dticks >= 0) $cpu = round($dticks / $hz / $dt * 100, 1);
        }
        $rows[$k] = ['label' => $g['label'], 'procs' => $cur['procs'], 'rss_bytes' => $cur['rss'], 'cpu_pct' => $cpu, 'secs' => $dt];
    }
    $tmp = PROC_USAGE_FILE . '.tmp.' . getmypid();
    if (@file_put_contents($tmp, json_encode(['ts' => $now, 'groups' => $snap, 'rows' => $rows])) !== false) @rename($tmp, PROC_USAGE_FILE);
    return $rows;
}
