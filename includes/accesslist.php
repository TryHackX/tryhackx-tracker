<?php

const WL_REGEN_EVERY_APPENDS   = 2000;
const WL_RELOAD_URGENT_INTERVAL = 15;
const WL_RELOAD_MAX_PER_5MIN   = 12;
const WL_RELOAD_FAIL_BACKOFF   = [45, 90, 180, 300];
const WL_TMP_MAX_AGE           = 3600;
const WL_REGEN_LOCK_TIMEOUT    = 10;
const WL_SERVED_SQL            = "banned = 0 AND probe_status IN ('none','probing','passed') AND review_status IN ('none','approved')";

function trackerMode(array $cfg): string {
    return (($cfg['tracker_mode'] ?? 'blacklist') === 'whitelist') ? 'whitelist' : 'blacklist';
}

function whitelistPath(array $cfg): string {
    return normalizeListPath((string)($cfg['whitelist_path'] ?? ''));
}

function normalizeListPath(string $path): string {
    return preg_replace('/[\x00-\x1F\x7F]/', '', trim($path));
}

function validateListPath(string $path, bool $linkOk = false): array {
    $path = normalizeListPath($path);
    if ($path === '') return ['ok' => false, 'error' => __('api.wl.path_empty')];
    if (!preg_match(PHP_OS_FAMILY === 'Windows' ? '#^([a-z]:)?[/\\\\]#i' : '#^/#', $path)) return ['ok' => false, 'error' => __('api.wl.path_not_absolute')];
    if (preg_match('/(\.(php\d*|phtml|phar)|\.?(htaccess|htpasswd)|\.user\.ini)$/i', basename($path))) return ['ok' => false, 'error' => __('api.wl.path_web_executable')];
    if ($linkOk && is_link($path)) {
        $behind = @realpath($path);
        return $behind === false ? ['ok' => false, 'error' => __('api.wl.path_dir_missing', ['dir' => (string)@readlink($path)])] : validateListPath($behind);
    }
    $dir = dirname($path);
    $realDir = @realpath($dir);
    if ($realDir === false) return ['ok' => false, 'error' => __('api.wl.path_dir_missing', ['dir' => $dir])];
    $docRoot = (string)($_SERVER['DOCUMENT_ROOT'] ?? '');
    foreach (array_filter([@realpath(__DIR__ . '/..'), $docRoot !== '' ? @realpath($docRoot) : false]) as $root) {
        if (str_starts_with($realDir . DIRECTORY_SEPARATOR, rtrim($root, '/\\') . DIRECTORY_SEPARATOR)) return ['ok' => false, 'error' => __('api.wl.path_inside_app', ['root' => $root])];
    }
    if (is_link($path)) return ['ok' => false, 'error' => __('api.wl.path_symlink')];
    return ['ok' => true, 'error' => null];
}

function listFileCheck(string $path, bool $replaced): array {
    $path = normalizeListPath($path);
    $dir = dirname($path);
    $user = webUserName();
    $windows = PHP_OS_FAMILY === 'Windows';
    $say = static fn(string $what, array $with = []) => __('api.listfile.' . $what, $with);
    $fits = validateListPath($path, !$replaced);
    if (!$fits['ok']) {
        $hints = $path === '' ? [$say('set_path')] : [];
        if ($fits['error'] === __('api.wl.path_dir_missing', ['dir' => $dir])) {
            $hints[] = $windows ? $say('win_dir') : $say('make_dir', ['cmd' => $replaced ? "sudo install -d -o tracker -g $user -m 2770 $dir" : "sudo install -d -o $user -g $user $dir"]);
        }
        return ['ok' => false, 'errors' => [$fits['error']], 'suggestions' => $hints];
    }
    $exists = file_exists($path);
    $errors = $hints = [];
    $wrong = static function (string $what, string $where, string $cmd) use (&$errors, &$hints, $say, $user, $windows) {
        $errors[] = $say($what, ['path' => $where, 'user' => $user]);
        $hints[] = $windows ? $say('win_rights') : $say('fix_rights', ['cmd' => $cmd]);
    };
    if ($exists && !is_readable($path)) $wrong('unreadable', $path, $replaced ? "sudo chmod 644 $path" : "sudo chown $user:$user $path && sudo chmod 664 $path");
    if ($exists && !$replaced && !is_writable($path)) $wrong('unwritable', $path, "sudo chown $user:$user $path && sudo chmod 664 $path");
    if ($replaced && !is_writable($dir)) $wrong('dir_unwritable', $dir, "sudo install -d -o tracker -g $user -m 2770 $dir");
    if (!$replaced && !$exists && !is_writable($dir)) $wrong('dir_no_file', $dir, "sudo chown $user:$user $dir && sudo chmod 775 $dir");
    if (!$errors && !$exists) $hints[] = $replaced ? $say('will_be_made', ['button' => __('a.wl.regen')]) : $say('will_be_made_bl');
    return ['ok' => !$errors, 'errors' => $errors, 'suggestions' => array_values(array_unique($hints))];
}

function whitelistStateFile(): string { return __DIR__ . '/../config/whitelist_state.json'; }
function whitelistRegenLockFile(): string { return __DIR__ . '/../config/whitelist_regen.lock'; }
function whitelistStateLockFile(): string { return __DIR__ . '/../config/whitelist_state.lock'; }

function whitelistStateDefaults(): array {
    return [
        'generated_at' => 0, 'count' => 0, 'bytes' => 0, 'appended_since_regen' => 0,
        'regen_needed' => false, 'regen_needed_since' => 0, 'last_error' => null, 'last_error_at' => 0,
        'pending_reload' => false, 'urgent' => false, 'dirty_since' => 0,
        'last_reload_at' => 0, 'last_reload_ok' => null, 'last_reload_attempt_at' => 0,
        'last_reload_output' => '', 'fail_count' => 0, 'reloads' => [],
    ];
}

function whitelistStateRead(): array {
    $f = whitelistStateFile();
    $data = [];
    if (is_file($f)) {
        $raw = @file_get_contents($f);
        $data = $raw ? (json_decode($raw, true) ?: []) : [];
    }
    return array_merge(whitelistStateDefaults(), is_array($data) ? $data : []);
}

function whitelistStateUpdate(callable $fn): array {
    $lockH = @fopen(whitelistStateLockFile(), 'c');
    if ($lockH) @flock($lockH, LOCK_EX);
    try {
        $state = whitelistStateRead();
        $r = $fn($state);
        if ($r !== false) {
            stateFileWrite(whitelistStateFile(), $state);
        }
        return $state;
    } finally {
        if ($lockH) { @flock($lockH, LOCK_UN); @fclose($lockH); }
    }
}

function whitelistRegenLock(bool $exclusive, int $timeout = WL_REGEN_LOCK_TIMEOUT) {
    $h = @fopen(whitelistRegenLockFile(), 'c');
    if (!$h) return null;
    $flag = ($exclusive ? LOCK_EX : LOCK_SH) | LOCK_NB;
    $deadline = microtime(true) + $timeout;
    while (true) {
        if (@flock($h, $flag)) return $h;
        if (microtime(true) >= $deadline) { @fclose($h); return null; }
        usleep(100000);
    }
}

function whitelistRegenUnlock($h): void {
    if ($h) { @flock($h, LOCK_UN); @fclose($h); }
}

function whitelistRegenerate(PDO $db, array $cfg): array {
    $t0 = microtime(true);
    $path = whitelistPath($cfg);
    $perm = listFileCheck($path, true);
    if (!$perm['ok']) {
        $err = implode(' ', $perm['errors']);
        whitelistStateUpdate(function (&$s) use ($err) { $s['regen_needed'] = true; if (!$s['regen_needed_since']) $s['regen_needed_since'] = time(); $s['last_error'] = $err; $s['last_error_at'] = time(); });
        return ['ok' => false, 'count' => 0, 'bytes' => 0, 'ms' => 0, 'error' => $err, 'busy' => false, 'errors' => $perm['errors'], 'suggestions' => $perm['suggestions']];
    }
    $lock = whitelistRegenLock(true);
    if (!$lock) {
        whitelistStateUpdate(function (&$s) { $s['regen_needed'] = true; if (!$s['regen_needed_since']) $s['regen_needed_since'] = time(); });
        return ['ok' => false, 'count' => 0, 'bytes' => 0, 'ms' => 0, 'error' => 'busy', 'busy' => true];
    }
    $tmp = $path . '.tmp.' . getmypid();
    $fh = null;
    try {
        $fh = @fopen($tmp, 'wb');
        if (!$fh) {
            $err = __('api.wl.regen_tmp_failed', ['dir' => dirname($path)]);
            whitelistStateUpdate(function (&$s) use ($err) { $s['regen_needed'] = true; $s['last_error'] = $err; $s['last_error_at'] = time(); });
            return ['ok' => false, 'count' => 0, 'bytes' => 0, 'ms' => 0, 'error' => $err, 'busy' => false];
        }
        $count = 0; $bytes = 0; $last = ''; $writeFailed = false;
        $put = function (string $buf) use (&$fh, &$bytes, &$writeFailed): bool {
            $n = @fwrite($fh, $buf);
            if ($n === false || $n !== strlen($buf)) { $writeFailed = true; return false; }
            $bytes += $n; return true;
        };
        $stmt = $db->prepare("SELECT info_hash FROM whitelist WHERE " . WL_SERVED_SQL . " AND info_hash > ? ORDER BY info_hash LIMIT 50000");
        while (!$writeFailed) {
            $stmt->execute([$last]);
            $rows = $stmt->fetchAll(PDO::FETCH_COLUMN);
            if (!$rows) break;
            $buf = '';
            foreach ($rows as $h) {
                $h = strtolower($h);
                if (strlen($h) !== 40) continue;
                $buf .= $h . "\n";
                $count++;
                if (strlen($buf) >= 65536) { if (!$put($buf)) break; $buf = ''; }
            }
            if (!$writeFailed && $buf !== '') $put($buf);
            $last = end($rows);
            if (count($rows) < 50000) break;
        }
        if (!$writeFailed && @fflush($fh) === false) $writeFailed = true;
        if (@fclose($fh) === false) $writeFailed = true;
        $fh = null;
        clearstatcache(true, $tmp);
        if ($writeFailed || $bytes !== $count * 41 || @filesize($tmp) !== $bytes) {
            @unlink($tmp);
            $err = __('api.wl.regen_write_failed');
            whitelistStateUpdate(function (&$s) use ($err) { $s['regen_needed'] = true; if (!$s['regen_needed_since']) $s['regen_needed_since'] = time(); $s['last_error'] = $err; $s['last_error_at'] = time(); });
            return ['ok' => false, 'count' => $count, 'bytes' => $bytes, 'ms' => (int)((microtime(true) - $t0) * 1000), 'error' => $err, 'busy' => false];
        }
        if ($count === 0) {
            @unlink($tmp);
            $err = __('api.wl.regen_empty_refused');
            whitelistStateUpdate(function (&$s) use ($err) { $s['regen_needed'] = true; if (!$s['regen_needed_since']) $s['regen_needed_since'] = time(); $s['last_error'] = $err; $s['last_error_at'] = time(); });
            return ['ok' => false, 'count' => 0, 'bytes' => 0, 'ms' => (int)((microtime(true) - $t0) * 1000), 'error' => $err, 'busy' => false];
        }
        @chmod($tmp, 0644);
        if (!@rename($tmp, $path)) {
            @unlink($tmp);
            $err = __('api.wl.regen_rename_failed', ['path' => $path]);
            whitelistStateUpdate(function (&$s) use ($err) { $s['regen_needed'] = true; if (!$s['regen_needed_since']) $s['regen_needed_since'] = time(); $s['last_error'] = $err; $s['last_error_at'] = time(); });
            return ['ok' => false, 'count' => $count, 'bytes' => $bytes, 'ms' => (int)((microtime(true) - $t0) * 1000), 'error' => $err, 'busy' => false];
        }
        $ms = (int)((microtime(true) - $t0) * 1000);
        whitelistStateUpdate(function (&$s) use ($count, $bytes) {
            $s['generated_at'] = time(); $s['count'] = $count; $s['bytes'] = $bytes;
            $s['appended_since_regen'] = 0; $s['regen_needed'] = false; $s['regen_needed_since'] = 0;
            $s['last_error'] = null;
        });
        return ['ok' => true, 'count' => $count, 'bytes' => $bytes, 'ms' => $ms, 'error' => null, 'busy' => false];
    } finally {
        if ($fh) { @fclose($fh); @unlink($tmp); }
        whitelistRegenUnlock($lock);
    }
}

function whitelistAppendHashes(PDO $db, array $cfg, array $hashes): array {
    $hashes = array_values(array_unique(array_filter(array_map('strtolower', $hashes), 'isValidInfoHash')));
    if (!$hashes) return ['ok' => true, 'mode' => 'skipped', 'error' => null];
    $path = whitelistPath($cfg);
    if ($path === '') return ['ok' => false, 'mode' => 'skipped', 'error' => __('api.wl.path_not_configured')];
    $needRegen = !is_file($path) || @filesize($path) === 0 || !is_writable($path);
    if (!$needRegen) {
        $lock = whitelistRegenLock(false, 5);
        if ($lock) {
            try {
                if (appendHashLines($path, $hashes)) {
                    $n = count($hashes);
                    $state = whitelistStateUpdate(function (&$s) use ($n) {
                        $s['appended_since_regen'] = (int)$s['appended_since_regen'] + $n;
                        $s['count'] = (int)$s['count'] + $n;
                        if ($s['appended_since_regen'] >= WL_REGEN_EVERY_APPENDS) { $s['regen_needed'] = true; if (!$s['regen_needed_since']) $s['regen_needed_since'] = time(); }
                    });
                    whitelistRegenUnlock($lock); $lock = null;
                    if (!empty($state['regen_needed'])) whitelistRegenerate($db, $cfg);
                    return ['ok' => true, 'mode' => 'append', 'error' => null];
                }
            } finally {
                if ($lock) whitelistRegenUnlock($lock);
            }
        }
    }
    $r = whitelistRegenerate($db, $cfg);
    return ['ok' => $r['ok'], 'mode' => 'regen', 'error' => $r['error']];
}

function whitelistMarkDirty(bool $urgent = false): void {
    whitelistStateUpdate(function (&$s) use ($urgent) {
        $s['pending_reload'] = true;
        if ($urgent) $s['urgent'] = true;
        if (!$s['dirty_since']) $s['dirty_since'] = time();
    });
}

function whitelistSecondsToNextReload(array $cfg): int {
    $s = whitelistStateRead();
    $min = max(10, (int)($cfg['whitelist_reload_min_interval'] ?? 45));
    $next = (int)$s['last_reload_at'] + $min;
    return max(0, $next - time());
}

function whitelistReloadsItself(array $cfg): bool {
    $service = trim((string)($cfg['opentracker_service_name'] ?? ''));
    return ($cfg['opentracker_auto_reload'] ?? '1') === '1' && $service !== '' && isServiceNameValid($service) && trackerExecAvailable();
}

function whitelistMaybeReload(array $cfg, bool $force = false): ?array {
    if (!whitelistReloadsItself(($force ? ['opentracker_auto_reload' => '1'] : []) + $cfg)) return null;

    $now = time();
    $min = max(10, (int)($cfg['whitelist_reload_min_interval'] ?? 45));
    $go = false;
    whitelistStateUpdate(function (&$s) use (&$go, $now, $min, $force) {
        if (!$force && !$s['pending_reload']) return false;
        $s['reloads'] = array_values(array_filter((array)$s['reloads'], fn($t) => ($now - (int)$t) < 300));
        if (!$force) {
            if ($s['fail_count'] > 0) {
                $idx = min((int)$s['fail_count'], count(WL_RELOAD_FAIL_BACKOFF)) - 1;
                if (($now - (int)$s['last_reload_attempt_at']) < WL_RELOAD_FAIL_BACKOFF[$idx]) return false;
            }
            $since = $now - (int)$s['last_reload_at'];
            if ($s['urgent']) {
                if ($since < WL_RELOAD_URGENT_INTERVAL) return false;
                if (count($s['reloads']) >= WL_RELOAD_MAX_PER_5MIN) return false;
            } else {
                if ($since < $min) return false;
            }
        }
        $go = true;
        $s['last_reload_attempt_at'] = $now;
        return true;
    });
    if (!$go) return null;

    $res = runTrackerServiceCommand('reload', $cfg);
    whitelistNoteReloaded($res['ok'], $res['output']);
    if ($res['ok']) resetBlacklistChanges();
    return ['attempted' => true, 'ok' => $res['ok'], 'output' => $res['output']];
}

function whitelistNoteReloaded(bool $ok, string $output = ''): void {
    whitelistStateUpdate(function (&$s) use ($ok, $output) {
        $now = time();
        $s['last_reload_attempt_at'] = $now;
        $s['last_reload_ok'] = $ok;
        $s['last_reload_output'] = mb_substr($output, 0, 500);
        if ($ok) {
            $s['last_reload_at'] = $now;
            $s['pending_reload'] = false; $s['urgent'] = false; $s['dirty_since'] = 0; $s['fail_count'] = 0;
            $r = array_values(array_filter((array)$s['reloads'], fn($t) => ($now - (int)$t) < 300));
            $r[] = $now; $s['reloads'] = $r;
        } else {
            $s['fail_count'] = (int)$s['fail_count'] + 1;
        }
    });
}

function whitelistJanitor(PDO $db, array $cfg): void {
    static $done = false;
    if ($done) return;
    $done = true;
    try {
        $s = whitelistStateRead();
        $white = trackerMode($cfg) === 'whitelist';
        if ($white && !empty($s['regen_needed'])) {
            $r = whitelistRegenerate($db, $cfg);
            if ($r['ok']) whitelistMarkDirty(true);
            $s = whitelistStateRead();
        }
        if (!empty($s['pending_reload'])) whitelistMaybeReload($cfg);
        if (!$white) return;
        $path = whitelistPath($cfg);
        if ($path !== '' && is_dir(dirname($path)) && mt_rand(1, 20) === 1) {
            foreach ((array)@glob($path . '.tmp.*') as $tmp) {
                if (@filemtime($tmp) < time() - WL_TMP_MAX_AGE) @unlink($tmp);
            }
        }
    } catch (\Throwable $e) {
        error_log('[whitelist janitor] ' . $e->getMessage());
    }
}

function isHashInBlacklist(string $hash, string $blacklistPath): bool {
    static $read = ['', ''];
    $path = normalizeListPath($blacklistPath);
    clearstatcache(true, $path);
    if (empty($path) || !is_file($path) || !is_readable($path) || !isValidInfoHash($hash)) return false;
    $now = $path . '|' . filemtime($path) . '|' . filesize($path);
    if ($read[0] !== $now) $read = [$now, (string)@file_get_contents($path)];
    return preg_match('/^[ \t]*' . $hash . '[ \t]*\r?$/mi', $read[1]) === 1;
}

function withBlacklistLock(string $blacklistPath, callable $fn) {
    $lock = @fopen($blacklistPath . '.lock', 'c');
    if ($lock === false) return $fn();
    try {
        @flock($lock, LOCK_EX);
        return $fn();
    } finally {
        @flock($lock, LOCK_UN);
        @fclose($lock);
    }
}

function appendHashLines(string $path, array $hashes): bool {
    if (!$hashes) return true;
    $fh = @fopen($path, 'c+b');
    if (!$fh) return false;
    @flock($fh, LOCK_EX);
    try {
        $size = (int)(fstat($fh)['size'] ?? 0);
        $open = $size > 0 && fseek($fh, $size - 1) === 0 && fread($fh, 1) !== "\n";
        fseek($fh, 0, SEEK_END);
        $text = ($open ? "\n" : '') . implode("\n", $hashes) . "\n";
        $done = @fwrite($fh, $text) === strlen($text) && @fflush($fh);
        if (!$done) @ftruncate($fh, $size);
        return $done;
    } finally {
        @flock($fh, LOCK_UN);
        @fclose($fh);
    }
}

function addHashesToBlacklist(array $hashes, string $blacklistPath, ?int &$added = null): bool {
    $added = 0;
    $path = normalizeListPath($blacklistPath);
    if (empty($path) || !validateListPath($path, true)['ok']) return false;
    return withBlacklistLock($path, static function () use ($path, $hashes, &$added): bool {
        clearstatcache();
        if (is_file($path) ? !is_writable($path) || !is_readable($path) : !is_writable(dirname($path))) return false;
        $have = is_file($path) ? array_flip(array_map(static fn(string $l): string => strtolower(trim($l)), file($path, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [])) : [];
        $new = array_values(array_filter(array_unique($hashes), static fn(string $h): bool => isValidInfoHash($h) && !isset($have[$h])));
        if (!appendHashLines($path, $new)) return false;
        $added = count($new);
        recordBlacklistChange('add', $added);
        return true;
    });
}

function removeHashesFromBlacklist(array $hashes, string $blacklistPath, ?int &$removed = null): bool {
    $removed = 0;
    $path = normalizeListPath($blacklistPath);
    if (empty($path) || !file_exists($path)) return true;
    if (!validateListPath($path, true)['ok']) return false;
    return withBlacklistLock($path, static function () use ($path, $hashes, &$removed): bool {
        $lines = is_file($path) && is_readable($path) ? @file($path, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) : false;
        if ($lines === false) return false;
        $gone = array_flip($hashes);
        $left = array_filter($lines, static fn(string $line): bool => !isset($gone[strtolower(trim($line))]));
        if (count($left) === count($lines)) return true;
        $payload = $left ? implode("\n", $left) . "\n" : '';
        $tmp = $path . '.tmp.' . getmypid();
        $written = is_writable(dirname($path)) && @file_put_contents($tmp, $payload, LOCK_EX) === strlen($payload) && @chmod($tmp, 0664) && @rename($tmp, $path);
        if (!$written) {
            @unlink($tmp);
            $written = is_writable($path) && @file_put_contents($path, $payload, LOCK_EX) === strlen($payload);
        }
        if (!$written) return false;
        $removed = count($lines) - count($left);
        recordBlacklistChange('del', $removed);
        return true;
    });
}

function blacklistChangesFile(): string {
    return __DIR__ . '/../config/blacklist_changes.json';
}

function recordBlacklistChange(string $op, int $n = 1): void {
    if ($n < 1) return;
    $op   = ($op === 'del') ? 'del' : 'add';
    $file = blacklistChangesFile();
    $data = [];
    if (is_file($file)) {
        $raw  = @file_get_contents($file);
        $data = $raw ? (json_decode($raw, true) ?: []) : [];
    }
    if (!is_array($data)) $data = [];
    $data = array_merge($data, array_fill(0, min($n, 1000), ['t' => time(), 'op' => $op]));
    $cutoff = time() - 90 * 86400;
    $data = array_values(array_filter($data, fn($e) => is_array($e) && (int)($e['t'] ?? 0) >= $cutoff));
    if (count($data) > 1000) $data = array_slice($data, -1000);
    @file_put_contents($file, json_encode($data), LOCK_EX);
}

function resetBlacklistChanges(): void {
    $file = blacklistChangesFile();
    if (is_file($file)) @unlink($file);
}

function scheduleSyncBansToBlacklist(PDO $db, array $cfg): array {
    $out = ['ok' => true, 'added' => 0, 'error' => null];
    $path = normalizeListPath((string)($cfg['blacklist_path'] ?? ''));
    try {
        $banned = $db->query("SELECT info_hash FROM banned_hashes")->fetchAll(PDO::FETCH_COLUMN) ?: [];
    } catch (\Throwable $e) {
        return ['ok' => false, 'added' => 0, 'error' => 'DB: ' . $e->getMessage()];
    }
    if (!$banned) return $out;
    if ($path === '') return ['ok' => false, 'added' => 0, 'error' => __('api.schedule.bl_path_missing')];
    $fits = validateListPath($path, true);
    if (!$fits['ok']) return ['ok' => false, 'added' => 0, 'error' => $fits['error']];
    return withBlacklistLock($path, function () use ($path, $banned, $out) {
    $present = [];
    if (is_file($path)) {
        if (!is_readable($path)) return ['ok' => false, 'added' => 0, 'error' => __('api.schedule.bl_not_readable', ['path' => $path])];
        foreach ((array)@file($path, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) as $l) $present[strtolower(trim($l))] = true;
        if (!is_writable($path)) return ['ok' => false, 'added' => 0, 'error' => __('api.schedule.bl_not_writable', ['path' => $path])];
    } elseif (!is_writable(dirname($path))) {
        return ['ok' => false, 'added' => 0, 'error' => __('api.schedule.bl_dir_not_writable', ['path' => dirname($path)])];
    }
    $missing = [];
    foreach ($banned as $h) {
        $h = strtolower(trim((string)$h));
        if (isValidInfoHash($h) && !isset($present[$h])) { $missing[] = $h; $present[$h] = true; }
    }
    if (!$missing) return $out;
    if (!appendHashLines($path, $missing)) return ['ok' => false, 'added' => 0, 'error' => __('api.schedule.bl_write_failed', ['path' => $path])];
    $out['added'] = count($missing);
    recordBlacklistChange('add', count($missing));
    return $out;
    });
}
