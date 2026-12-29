<?php

const RATE_LIMIT_MAX_KEYS = 5000;
const RATE_LIMIT_MAX_HITS = 100000;
const RATE_LIMIT_SIGNIN_ACTIONS = ['user_login'];
const RATE_LIMIT_HEALTH_TTL = 60;
const RATE_LIMIT_BAD_KEEP_SECONDS = 604800;

function rateLimitDir(): string { return __DIR__ . '/../config/ratelimit'; }
function rateLimitIndexFile(): string { return __DIR__ . '/../config/rate_limits.json'; }

function rateLimitFile(string $action): string {
    $slug = trim((string)preg_replace('/[^a-z0-9_-]+/', '-', strtolower($action)), '-_');
    if ($slug === '' || strlen($slug) > 64 || $slug !== $action) {
        $slug = substr($slug !== '' ? $slug : 'action', 0, 40) . '-' . substr(sha1($action), 0, 12);
    }
    return rateLimitDir() . '/' . $slug . '.json';
}

function rateLimitEnsureDir(): bool {
    $d = rateLimitDir();
    if (is_dir($d)) return true;
    if (file_exists($d)) return false;
    return @mkdir($d, 0775, true) || is_dir($d);
}

function rateLimitReadJson(string $file, bool $locked): array {
    if (!file_exists($file)) return ['ok' => true, 'data' => [], 'bad' => false];
    if (!is_file($file)) return ['ok' => false, 'data' => [], 'bad' => false];
    $raw = @file_get_contents($file);
    if ($raw === false) return ['ok' => false, 'data' => [], 'bad' => false];
    if (trim($raw) === '') return ['ok' => true, 'data' => [], 'bad' => false];
    $d = json_decode($raw, true);
    if (is_array($d)) return ['ok' => true, 'data' => $d, 'bad' => false];
    if ($locked) rateLimitSetAside($file);
    return ['ok' => false, 'data' => [], 'bad' => true];
}

function rateLimitSetAside(string $file): void {
    static $said = [];
    $to = $file . '.bad.' . date('Ymd-His');
    $moved = @rename($file, $to);
    if (isset($said[$file])) return;
    $said[$file] = true;
    error_log('[ratelimit] ' . basename($file) . ' is not a JSON map — '
        . ($moved ? 'set aside as ' . basename($to) . ', counting starts over' : 'it could not be set aside; counting starts over'));
}

function rateLimitGenOf(mixed $v): string {
    $g = is_array($v) ? ($v[0] ?? null) : null;
    return (is_string($g) && preg_match('/^[0-9a-f]{8,32}$/', $g)) ? $g : '';
}

function rateLimitGeneration(string $action): string {
    $idx = rateLimitIndexFile();
    $key = $action . '|*';
    $g = rateLimitGenOf(rateLimitReadJson($idx, false)['data'][$key] ?? null);
    if ($g !== '') return $g;
    $h = @fopen($idx . '.lock', 'c');
    if ($h) @flock($h, LOCK_EX);
    try {
        $map = rateLimitReadJson($idx, true)['data'];
        $g = rateLimitGenOf($map[$key] ?? null);
        if ($g !== '') return $g;
        $g = bin2hex(random_bytes(4));
        $map[$key] = [$g, time()];
        rateLimitWrite($idx, $map);
        return $g;
    } finally {
        if ($h) { @flock($h, LOCK_UN); @fclose($h); }
    }
}

function rateLimitAllow(string $action, string $ip, int $max, int $windowSec = 3600, int $cost = 1): bool {
    if ($max <= 0) return true;
    $now = time();
    $gen = rateLimitGeneration($action);
    if (!rateLimitEnsureDir()) { rateLimitWriteFailed($action, null); return true; }
    $file = rateLimitFile($action);
    $lockH = @fopen($file . '.lock', 'c');
    if ($lockH) @flock($lockH, LOCK_EX);
    try {
        return rateLimitAllowLocked($file, $gen, $ip, $action, $now, $max, $windowSec, max(1, min($max, $cost)));
    } finally {
        if ($lockH) { @flock($lockH, LOCK_UN); @fclose($lockH); }
    }
}

function rateLimitWriteFailed(string $action, ?int $hits): void {
    if (!in_array($action, RATE_LIMIT_SIGNIN_ACTIONS, true)) return;
    $n = $hits === null ? 3 : min(5, max(1, $hits));
    usleep(function_exists('adminReauthDelayUs') ? adminReauthDelayUs($n) : (int)(min(8.0, 0.25 * (2 ** $n)) * 1000000));
}

function rateLimitPeek(string $action, string $ip, int $max, int $windowSec = 3600): bool {
    if ($max <= 0) return true;
    $file = rateLimitFile($action);
    if (!is_file($file)) return true;
    $d = rateLimitReadJson($file, false)['data'];
    $gen = rateLimitGenOf(rateLimitReadJson(rateLimitIndexFile(), false)['data'][$action . '|*'] ?? null);
    if ($gen === '' || ($d['g'] ?? null) !== $gen || !is_array($d['h'] ?? null)) return true;
    $now  = time();
    $hits = array_filter((array)($d['h'][$ip] ?? []), fn($t) => ($now - (int)$t) < $windowSec);
    return count($hits) < $max;
}

function rateLimitAllowLocked(string $file, string $gen, string $subject, string $action, int $now, int $max, int $windowSec, int $cost = 1): bool {
    $r = rateLimitReadJson($file, true);
    $d = $r['data'];
    $same = ($d['g'] ?? null) === $gen && is_array($d['h'] ?? null);
    $h = $same ? $d['h'] : [];
    $changed = !$same && $d !== [];
    foreach ($h as $k => $times) {
        $keep = array_values(array_filter((array)$times, fn($t) => ($now - (int)$t) < $windowSec));
        if (count($keep) !== count((array)$times)) $changed = true;
        if ($keep) $h[$k] = $keep;
        else unset($h[$k]);
    }
    $hits = $h[$subject] ?? [];
    if (count($hits) + $cost > $max) {
        if ($changed) rateLimitWrite($file, ['a' => $action, 'g' => $gen, 'h' => (object)$h]);
        return false;
    }
    $h[$subject] = array_merge($hits, array_fill(0, $cost, $now));
    rateLimitCap($h);
    if (!rateLimitWrite($file, ['a' => $action, 'g' => $gen, 'h' => (object)$h])) {
        rateLimitWriteFailed($action, $r['ok'] ? count($hits) + $cost : null);
    }
    return true;
}

function rateLimitCap(array &$h): int {
    $keys = count($h);
    $total = 0;
    foreach ($h as $t) $total += count((array)$t);
    if ($keys <= RATE_LIMIT_MAX_KEYS && $total <= RATE_LIMIT_MAX_HITS) return 0;
    $last = [];
    foreach ($h as $k => $t) $last[$k] = $t ? (int)max((array)$t) : 0;
    asort($last);
    $dropped = 0;
    foreach (array_keys($last) as $k) {
        if ($keys <= RATE_LIMIT_MAX_KEYS && $total <= RATE_LIMIT_MAX_HITS) break;
        $total -= count((array)$h[$k]);
        $keys--;
        unset($h[$k]);
        $dropped++;
    }
    return $dropped;
}

function rateLimitRefuse(string $action, string $ip, int $max, int $windowSec = 3600): never {
    $wait = rateLimitWait($action, $ip, $max, $windowSec);
    header('Retry-After: ' . $wait);
    jsonResponse(['error' => 'rate_limit', 'retry_after' => $wait], 429);
}

function rateLimitWait(string $action, string $subject, int $max, int $windowSec = 3600): int {
    $hits = array_map('intval', (array)(rateLimitHits($action)[$subject] ?? []));
    sort($hits);
    return max(1, min($windowSec, ($hits[max(0, count($hits) - $max)] ?? time()) + $windowSec - time()));
}

function rateLimitHits(string $action): array {
    $d = rateLimitReadJson(rateLimitFile($action), false)['data'];
    $gen = rateLimitGenOf(rateLimitReadJson(rateLimitIndexFile(), false)['data'][$action . '|*'] ?? null);
    if ($gen === '' || ($d['g'] ?? null) !== $gen || !is_array($d['h'] ?? null)) return [];
    return $d['h'];
}

const RATE_LIMIT_KEEP_SECONDS = 3600;
const RATE_LIMIT_DAY_ACTIONS = ['email_taken', 'user_export'];

function rateLimitPrune(?int $now = null): int {
    $now = $now ?? time();
    $dropped = 0;
    $idx = rateLimitIndexFile();
    $dir = rateLimitDir();
    if (is_file($idx)) {
        $lockH = @fopen($idx . '.lock', 'c');
        if ($lockH) @flock($lockH, LOCK_EX);
        try {
            $r = rateLimitReadJson($idx, true);
            $map = $r['data'];
            $changed = false;
            foreach ($map as $k => $v) {
                $k = (string)$k;
                if (!str_ends_with($k, '|*') || rateLimitGenOf($v) === '') {
                    foreach ((array)$v as $t) if (is_int($t) || (is_string($t) && ctype_digit($t))) $dropped++;
                    unset($map[$k]);
                    $changed = true;
                    continue;
                }
                if (!is_file(rateLimitFile(substr($k, 0, -2))) && ($now - (int)($v[1] ?? 0)) >= RATE_LIMIT_KEEP_SECONDS) {
                    unset($map[$k]);
                    $changed = true;
                }
            }
            if ($changed) rateLimitWrite($idx, $map);
        } finally {
            if ($lockH) { @flock($lockH, LOCK_UN); @fclose($lockH); }
        }
    }
    if (is_dir($dir)) {
        foreach (glob($dir . '/*.json') ?: [] as $file) {
            if (str_starts_with(basename($file), '_')) continue;
            $lockH = @fopen($file . '.lock', 'c');
            if ($lockH) @flock($lockH, LOCK_EX);
            try {
                $d = rateLimitReadJson($file, true)['data'];
                $action = (string)($d['a'] ?? '');
                if ($action === '' || rateLimitFile($action) !== $file) continue;
                $h = is_array($d['h'] ?? null) ? $d['h'] : [];
                $gen = rateLimitGenOf(rateLimitReadJson($idx, false)['data'][$action . '|*'] ?? null);
                if ($gen === '' || ($d['g'] ?? null) !== $gen) {
                    foreach ($h as $t) $dropped += count((array)$t);
                    @unlink($file);
                    continue;
                }
                $changed = false;
                $for = in_array($action, RATE_LIMIT_DAY_ACTIONS, true) ? 86400 : RATE_LIMIT_KEEP_SECONDS;
                foreach ($h as $k => $times) {
                    $keep = array_values(array_filter((array)$times, fn($t) => ($now - (int)$t) < $for));
                    if (count($keep) === count((array)$times)) continue;
                    $dropped += count((array)$times) - count($keep);
                    $changed = true;
                    if ($keep) $h[$k] = $keep;
                    else unset($h[$k]);
                }
                if (!$h) @unlink($file);
                elseif ($changed) rateLimitWrite($file, ['a' => $action, 'g' => $gen, 'h' => (object)$h]);
            } finally {
                if ($lockH) { @flock($lockH, LOCK_UN); @fclose($lockH); }
            }
        }
        foreach (glob($dir . '/*.json.lock') ?: [] as $lock) {
            if (is_file(substr($lock, 0, -5)) || ($now - (int)@filemtime($lock)) < RATE_LIMIT_KEEP_SECONDS) continue;
            $lh = @fopen($lock, 'c');
            if ($lh && @flock($lh, LOCK_EX | LOCK_NB)) {
                @flock($lh, LOCK_UN);
                @fclose($lh);
                if (!is_file(substr($lock, 0, -5))) @unlink($lock);
            } elseif ($lh) {
                @fclose($lh);
            }
        }
    }
    $root = dirname($dir);
    foreach (array_merge(glob($dir . '/*.tmp.*') ?: [], glob($root . '/rate_limits.json.tmp.*') ?: []) as $tmp) {
        if (($now - (int)@filemtime($tmp)) >= 3600) @unlink($tmp);
    }
    foreach (rateLimitSetAsideFiles() as $bad) {
        if (($now - (int)@filemtime($bad)) >= RATE_LIMIT_BAD_KEEP_SECONDS) @unlink($bad);
    }
    return $dropped;
}

function rateLimitSetAsideFiles(): array {
    $dir = rateLimitDir();
    $root = dirname($dir);
    return array_merge(is_dir($dir) ? (glob($dir . '/*.bad.*') ?: []) : [],
                       glob($root . '/rate_limits.json.bad.*') ?: [], glob($root . '/login_attempts.json.bad.*') ?: []);
}

function rateLimitWrite(string $file, array $data): bool {
    $json = json_encode($data, JSON_INVALID_UTF8_SUBSTITUTE | JSON_UNESCAPED_SLASHES);
    if ($json === false) return false;
    $tmp = $file . '.tmp.' . getmypid();
    if (@file_put_contents($tmp, $json) === strlen($json) && @rename($tmp, $file)) return true;
    @unlink($tmp);
    return false;
}

function rateLimitHealth(bool $fresh = false): array {
    $dir = rateLimitDir();
    $root = dirname($dir);
    $cache = $dir . '/_health.json';
    $now = time();
    if (!$fresh && is_file($cache) && ($now - (int)@filemtime($cache)) < RATE_LIMIT_HEALTH_TTL) {
        $c = json_decode((string)@file_get_contents($cache), true);
        if (is_array($c) && is_array($c['problems'] ?? null)) return $c['problems'];
    }
    $rel = fn(string $p): string => 'config/' . ltrim(str_replace('\\', '/', substr($p, strlen($root))), '/');
    $problems = [];
    if (!is_dir($root) || !is_writable($root)) $problems[] = ['what' => 'dir', 'path' => 'config/'];
    if (file_exists($dir) && (!is_dir($dir) || !is_writable($dir))) $problems[] = ['what' => 'dir', 'path' => 'config/ratelimit/'];
    $files = [rateLimitIndexFile(), function_exists('loginAttemptsFile') ? loginAttemptsFile() : $root . '/login_attempts.json'];
    if (is_dir($dir)) foreach (glob($dir . '/*.json') ?: [] as $f) if (!str_starts_with(basename($f), '_')) $files[] = $f;
    foreach ($files as $f) {
        if (!file_exists($f)) continue;
        if (!is_file($f) || !is_readable($f) || !is_writable($f)) $problems[] = ['what' => 'file', 'path' => $rel($f)];
    }
    foreach (rateLimitSetAsideFiles() as $b) $problems[] = ['what' => 'bad', 'path' => $rel($b)];
    if (is_dir($dir) && is_writable($dir)) rateLimitWrite($cache, ['t' => $now, 'problems' => $problems]);
    return $problems;
}

function rateLimitHealthText(array $p): string {
    $path = (string)($p['path'] ?? '');
    return match ((string)($p['what'] ?? '')) {
        'dir'   => __('api.ratelimit.health_dir', ['path' => $path]),
        'bad'   => __('api.ratelimit.health_bad', ['path' => $path]),
        default => __('api.ratelimit.health_file', ['path' => $path]),
    };
}

const CONFIRM_MAIL_CAP_DEFAULT = 200;
const CONFIRM_MAIL_CAP_MAX = 100000;

function confirmMailDailyCap(array $cfg): int {
    $v = $cfg['confirm_mail_daily_cap'] ?? CONFIRM_MAIL_CAP_DEFAULT;
    $n = is_numeric($v) ? (int)$v : CONFIRM_MAIL_CAP_DEFAULT;
    return max(0, min(CONFIRM_MAIL_CAP_MAX, $n));
}

function confirmMailFile(): string { return rateLimitDir() . '/_confirm_mail.json'; }

function confirmMailAllow(array $cfg, ?int $now = null): bool {
    return mailDayAllow(confirmMailFile(), confirmMailDailyCap($cfg), $now);
}

function mailDayAllow(string $file, int $cap, ?int $now = null): bool {
    if ($cap <= 0 || !rateLimitEnsureDir()) return false;
    $day = date('Y-m-d', $now ?? time());
    $h = @fopen($file . '.lock', 'c');
    if (!$h) return false;
    if (!@flock($h, LOCK_EX)) { @fclose($h); return false; }
    try {
        $r = rateLimitReadJson($file, true);
        if (!$r['ok'] && !$r['bad']) return false;
        $d = $r['data'];
        $n = (($d['day'] ?? '') === $day) ? max(0, (int)($d['n'] ?? 0)) : 0;
        if ($n >= $cap) return false;
        return rateLimitWrite($file, ['day' => $day, 'n' => $n + 1]);
    } finally {
        @flock($h, LOCK_UN);
        @fclose($h);
    }
}

function confirmMailSentToday(?int $now = null): int {
    $d = rateLimitReadJson(confirmMailFile(), false)['data'];
    return (($d['day'] ?? '') === date('Y-m-d', $now ?? time())) ? max(0, (int)($d['n'] ?? 0)) : 0;
}
