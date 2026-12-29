<?php
require_once __DIR__ . '/roothelper.php';
const BACKUP_DEFAULT_DIR   = '/var/backups/tracker';
const BACKUP_DEFAULT_CMD   = 'sudo -n /usr/local/sbin/tracker-backup.sh';
const BACKUP_DEFAULT_SCRIPT = '/usr/local/sbin/Backup-serwera.sh';
const BACKUP_KEEP_MAX      = 365;
const BACKUP_DAYS_MAX      = 3650;
const BACKUP_GB_MAX        = 10000;
const BACKUP_TOKEN_TTL     = 300;
const BACKUP_STATUS_TTL    = 2;
const BACKUP_RETRY_AFTER   = 900;
const BACKUP_RETRY_MAX     = 4;
const BACKUP_WATCH_EVERY   = 3600;
const BACKUP_GATE_ASK      = 10;
const BACKUP_GATE_LOST     = 120;
const BACKUP_PROFILES      = ['tracker-lekki', 'tracker-pelny', 'tracker-baza', 'tracker-baza-lekka', 'custom'];
const BACKUP_HELPER_PROFILES = ['tracker-lekki', 'tracker-pelny', 'tracker-baza', 'custom'];

function backupEnabled(array $cfg): bool { return (($cfg['backup_enabled'] ?? '0') === '1'); }
function backupVerifyAfter(array $cfg): bool { return (($cfg['backup_verify_after'] ?? '1') === '1'); }
function backupTrialEvery(array $cfg): int { return backupClampInt($cfg['backup_trial_days'] ?? null, 0, BACKUP_DAYS_MAX, 7); }
function backupNotify(array $cfg): bool { return (($cfg['backup_notify'] ?? '1') === '1'); }

function backupClampInt($v, int $min, int $max, int $default): int {
    $n = is_numeric($v) ? (int)$v : $default;
    return max($min, min($max, $n));
}

function backupDir(array $cfg): string {
    $d = preg_replace('/[\x00-\x1F\x7F]/', '', trim((string)($cfg['backup_dir'] ?? '')));
    if ($d === '') $d = BACKUP_DEFAULT_DIR;
    return $d === '/' ? '/' : rtrim($d, '/');
}

function backupProfile(array $cfg): string {
    $p = strtolower(trim((string)($cfg['backup_profile'] ?? '')));
    return in_array($p, BACKUP_PROFILES, true) ? $p : 'tracker-lekki';
}

function backupKeep(array $cfg): int      { return backupClampInt($cfg['backup_keep'] ?? null, 0, BACKUP_KEEP_MAX, 7); }
function backupKeepFull(array $cfg): int  { return backupClampInt($cfg['backup_keep_full'] ?? null, 0, BACKUP_KEEP_MAX, 2); }
function backupKeepDays(array $cfg): int  { return backupClampInt($cfg['backup_keep_days'] ?? null, 0, BACKUP_DAYS_MAX, 30); }
function backupMaxGb(array $cfg): int     { return backupClampInt($cfg['backup_max_size_gb'] ?? null, 0, BACKUP_GB_MAX, 20); }
function backupNice(array $cfg): int      { return backupClampInt($cfg['backup_nice'] ?? null, 0, 19, 15); }
function backupTimezone(array $cfg): string {
    $tz = trim((string)($cfg['backup_schedule_tz'] ?? ''));
    return tzValidName($tz) ? $tz : siteTimezone($cfg);
}

function backupDbName(array $cfg): string {
    $db = trim((string)($cfg['backup_db_name'] ?? ''));
    return preg_match('/^[A-Za-z0-9_]{1,64}$/', $db) ? $db : 'tracker';
}

function backupGpgRecipient(array $cfg): string {
    $r = trim((string)($cfg['backup_gpg_recipient'] ?? ''));
    return preg_match('/^[A-Za-z0-9@._+-]{1,128}$/', $r) ? $r : '';
}

function backupCommand(array $cfg): string {
    $cmd = trim((string)($cfg['backup_cmd'] ?? BACKUP_DEFAULT_CMD));
    return rootHelperCommandOk($cmd) ? $cmd : '';
}
function backupScriptPath(array $cfg): string {
    $p = trim((string)($cfg['backup_script_path'] ?? ''));
    if ($p === '') return '';
    return preg_match('#^/[A-Za-z0-9 _./-]{1,255}$#', $p) ? $p : '';
}

function backupTrackerItems(): array {
    return ['tracker-db', 'tracker-db-lekka', 'tracker-config', 'tracker-listy', 'tracker-opentracker',
            'tracker-binarki', 'tracker-worker', 'tracker-janitor', 'tracker-siec', 'tracker-sudoers'];
}

function backupSanitizeItems(string $raw): string {
    $names = preg_split('/[\s,;]+/', strtolower(trim($raw))) ?: [];
    return implode(',', array_unique(preg_grep('/^[a-z][a-z0-9-]{1,39}$/D', $names)));
}

function backupProfileItems(string $profile, array $cfg): string {
    switch ($profile) {
        case 'tracker-pelny':
            return 'tracker-db,tracker-config,tracker-listy,tracker-opentracker,tracker-worker,tracker-janitor,tracker-siec,tracker-sudoers';
        case 'tracker-baza':
            return 'tracker-db';
        case 'tracker-baza-lekka':
            return 'tracker-db-lekka';
        case 'custom':
            $items = backupSanitizeItems((string)($cfg['backup_items'] ?? ''));
            if ($items !== '') return $items;
            return backupProfileItems('tracker-lekki', $cfg);
        case 'tracker-lekki':
        default:
            return 'tracker-db-lekka,tracker-config,tracker-listy,tracker-opentracker,tracker-worker,tracker-janitor,tracker-siec,tracker-sudoers';
    }
}

function backupProfileLabel(string $profile): string {
    $key = ['tracker-lekki' => 'light', 'tracker-pelny' => 'everything', 'tracker-baza' => 'db_full',
            'tracker-baza-lekka' => 'db_light', 'custom' => 'custom'][$profile] ?? null;
    return $key !== null ? __('api.backup.profile_' . $key) : $profile;
}

function backupValidateDir(string $path): array {
    $p = trim($path);
    $bad = fn(string $e, string $h = '') => ['ok' => false, 'error' => $e, 'hint' => $h];
    if ($p === '') return $bad(__('api.backup.dir_not_set'), __('api.backup.dir_not_set_hint', ['dir' => BACKUP_DEFAULT_DIR]));
    if ($p[0] !== '/') return $bad(__('api.backup.dir_not_absolute'), __('api.backup.dir_not_absolute_hint', ['dir' => BACKUP_DEFAULT_DIR]));
    if (preg_match('/[\x00-\x1F\x7F]/', $p)) return $bad(__('api.backup.dir_refused', ['path' => preg_replace('/[\x00-\x1F\x7F]/', '', $p)]), __('api.backup.dir_own_hint', ['dir' => BACKUP_DEFAULT_DIR]));
    $parts = array_values(array_filter(explode('/', $p), fn($x) => $x !== '' && $x !== '.'));
    if (in_array('..', $parts, true)) return $bad(__('api.backup.dir_dotdot'));
    if ($parts === []) return $bad(__('api.backup.dir_root'), __('api.backup.dir_own_hint', ['dir' => BACKUP_DEFAULT_DIR]));
    $p = '/' . implode('/', $parts);

    $itself = ['/home', '/root', '/srv', '/var', '/mnt', '/media', '/opt', '/var/backups'];
    $system = ['/bin', '/boot', '/dev', '/etc', '/lib', '/lib32', '/lib64', '/proc', '/run', '/sbin', '/sys', '/tmp', '/usr',
               '/var/lib', '/var/tmp', '/var/spool', '/var/run', '/var/cache', '/var/log'];
    foreach (['/var/www', '/srv/www', '/usr/share/nginx'] as $web) {
        if (str_starts_with($p . '/', $web . '/')) return $bad(__('api.backup.dir_webroot'), __('api.backup.dir_use_hint', ['dir' => BACKUP_DEFAULT_DIR]));
    }
    if (in_array($p, $itself, true) || array_filter($system, fn($s) => str_starts_with($p . '/', $s . '/'))) {
        return $bad(__('api.backup.dir_refused', ['path' => $p]), __('api.backup.dir_own_hint', ['dir' => BACKUP_DEFAULT_DIR]));
    }
    $docRoot = (string)($_SERVER['DOCUMENT_ROOT'] ?? '');
    foreach (array_filter([@realpath(__DIR__ . '/..'), $docRoot !== '' ? @realpath($docRoot) : '']) as $r) {
        $r = rtrim(str_replace('\\', '/', (string)$r), '/');
        if ($r !== '' && str_starts_with($p . '/', $r . '/')) return $bad(__('api.backup.dir_appdir', ['path' => $r]), __('api.backup.dir_use_hint', ['dir' => BACKUP_DEFAULT_DIR]));
    }
    return ['ok' => true, 'error' => null, 'hint' => null];
}

function backupValidId(string $id): bool {
    if ($id === '' || strlen($id) > 128) return false;
    return (bool)preg_match('/^(backup-tryhackx|tracker-db|before-restore-[A-Za-z0-9_]{1,64})-\d{8}-\d{6}$/D', $id);
}

function backupFormatBytes(int $b): string {
    $units = ['B', 'KB', 'MB', 'GB', 'TB'];
    $i = 0;
    $v = (float)max(0, $b);
    while ($v >= 1024 && $i < count($units) - 1) { $v /= 1024; $i++; }
    $s = number_format($v, $i === 0 ? 0 : 1, '.', '');
    if (str_ends_with($s, '.0')) $s = substr($s, 0, -2);
    return $s . ' ' . $units[$i];
}

const BACKUP_DAYS = ['mon', 'tue', 'wed', 'thu', 'fri', 'sat', 'sun'];

function backupParseSchedule(?string $json): ?array {
    $raw = json_decode((string)$json, true);
    if (!is_array($raw)) return null;
    $days = $raw['days'] ?? null;
    if (!is_array($days) || !$days) return null;
    $out = [];
    foreach ($days as $d) {
        if (!is_string($d)) return null;
        $d = strtolower(trim($d));
        if (!in_array($d, BACKUP_DAYS, true)) return null;
        if (!in_array($d, $out, true)) $out[] = $d;
    }
    usort($out, fn($a, $b) => array_search($a, BACKUP_DAYS, true) <=> array_search($b, BACKUP_DAYS, true));
    $time = (string)($raw['time'] ?? '');
    if (!preg_match('/^(\d{1,2}):(\d{2})$/', trim($time), $m)) return null;
    $h = (int)$m[1]; $mi = (int)$m[2];
    if ($h > 23 || $mi > 59) return null;
    return ['days' => $out, 'minutes' => $h * 60 + $mi];
}

function backupTz(string $tz): DateTimeZone {
    try { return new DateTimeZone($tz); } catch (\Throwable $e) { return new DateTimeZone('UTC'); }
}

function backupSlotFor(array $plan, string $tz, int $now): ?int {
    $zone = backupTz($tz);
    $local = (new DateTimeImmutable('@' . $now))->setTimezone($zone);
    $day = strtolower($local->format('D'));
    $day = ['mon' => 'mon', 'tue' => 'tue', 'wed' => 'wed', 'thu' => 'thu', 'fri' => 'fri', 'sat' => 'sat', 'sun' => 'sun'][$day] ?? null;
    if ($day === null || !in_array($day, $plan['days'], true)) return null;
    return backupMoment($local, $plan);
}

function backupMoment(DateTimeImmutable $day, array $plan): int {
    return $day->setTime(0, 0)->setTime(intdiv($plan['minutes'], 60), $plan['minutes'] % 60, 0)->getTimestamp();
}

function backupScheduleDue(?string $json, string $tz, int $lastRunAt, ?int $now = null): bool {
    $now = $now ?? time();
    $plan = backupParseSchedule($json);
    if ($plan === null) return false;
    $slot = backupSlotFor($plan, $tz, $now);
    if ($slot === null) return false;
    return $now >= $slot && $lastRunAt < $slot;
}

function backupSlotsBefore(?string $json, string $tz, int $now, int $count): array {
    $plan = backupParseSchedule($json);
    $out = [];
    if ($plan === null) return $out;
    $noon = (new DateTimeImmutable('@' . $now))->setTimezone(backupTz($tz))->setTime(12, 0);
    for ($i = 0; $i <= 7 * $count && count($out) < $count; $i++) {
        $slot = backupSlotFor($plan, $tz, $noon->modify("-$i days")->getTimestamp());
        if ($slot !== null && $slot <= $now) $out[] = $slot;
    }
    return $out;
}

function backupScheduleNext(?string $json, string $tz, ?int $now = null): ?int {
    $now = $now ?? time();
    $plan = backupParseSchedule($json);
    if ($plan === null) return null;
    $zone = backupTz($tz);
    $local = (new DateTimeImmutable('@' . $now))->setTimezone($zone);
    for ($i = 0; $i <= 7; $i++) {
        $day = $local->modify(sprintf('%+d days', $i));
        $name = strtolower($day->format('D'));
        if (!in_array($name, $plan['days'], true)) continue;
        $slot = backupMoment($day, $plan);
        if ($slot > $now) return $slot;
    }
    return null;
}

function backupScheduleDescribe(?string $json, string $tz): string {
    $plan = backupParseSchedule($json);
    if ($plan === null) return __('js.settings.no_auto_backups');
    $days = count($plan['days']) === 7 ? __('js.settings.every_day') : implode(', ', array_map(fn($d) => __("js.settings.day_$d"), $plan['days']));
    return __('js.settings.schedule_summary', ['days' => $days, 'time' => sprintf('%02d:%02d', intdiv($plan['minutes'], 60), $plan['minutes'] % 60), 'tz' => $tz]);
}

function backupMintToken(string $id, string $secret, ?int $now = null, ?string $nonce = null): string {
    $now = $now ?? time();
    $exp = $now + BACKUP_TOKEN_TTL;
    $nonce = ($nonce !== null && preg_match('/^[0-9a-f]{32}$/', $nonce)) ? $nonce : bin2hex(random_bytes(16));
    return $exp . '.' . $nonce . '.' . hash_hmac('sha256', $id . '|' . $exp . '|' . $nonce, $secret);
}

function backupTokenParts(mixed $token): ?array {
    if (!is_string($token) || !preg_match('/^(\d{1,12})\.([0-9a-f]{32})\.([0-9a-f]{64})$/', $token, $m)) return null;
    return ['exp' => (int)$m[1], 'nonce' => $m[2], 'sig' => $m[3]];
}

function backupVerifyToken(mixed $token, string $id, string $secret, ?int $now = null): bool {
    $now = $now ?? time();
    $p = backupTokenParts($token);
    if ($p === null || $secret === '') return false;
    if ($p['exp'] <= $now || $p['exp'] > $now + BACKUP_TOKEN_TTL) return false;
    return hash_equals(hash_hmac('sha256', $id . '|' . $p['exp'] . '|' . $p['nonce'], $secret), $p['sig']);
}

function backupStateFile(): string     { return __DIR__ . '/../config/backup_state.json'; }
function backupStateLockFile(): string { return __DIR__ . '/../config/backup_state.lock'; }

function backupStateDefaults(): array {
    return [
        'last_run_at' => 0, 'last_run_id' => '', 'last_run_source' => '', 'last_run_result' => null,
        'last_schedule_at' => 0, 'last_error' => null, 'last_error_at' => 0,
        'status' => null, 'status_at' => 0, 'known' => [], 'used_tokens' => [], 'minted_tokens' => [],
        'last_trial_at' => 0, 'last_trial' => '', 'last_tried' => '', 'retry_at' => 0, 'retry_count' => 0, 'problem' => null, 'watched_at' => 0, 'watch_plan' => '', 'watch_since' => 0, 'restored' => null,
    ];
}

function backupStateRead(): array {
    $f = backupStateFile();
    $data = [];
    if (is_file($f)) {
        $raw = @file_get_contents($f);
        $data = $raw ? (json_decode($raw, true) ?: []) : [];
    }
    return array_replace(backupStateDefaults(), is_array($data) ? $data : []);
}

function backupStateUpdate(callable $fn): array {
    $lockH = @fopen(backupStateLockFile(), 'c');
    if ($lockH) @flock($lockH, LOCK_EX);
    try {
        $state = backupStateRead();
        $r = $fn($state);
        if ($r !== false) {
            stateFileWrite(backupStateFile(), $state);
        }
        return $state;
    } finally {
        if ($lockH) { @flock($lockH, LOCK_UN); @fclose($lockH); }
    }
}

function backupIssueToken(string $id, string $secret, ?int $now = null): ?string {
    $now = $now ?? time();
    $token = backupMintToken($id, $secret, $now);
    $p = backupTokenParts($token);
    $ok = false;
    backupStateUpdate(function (array &$s) use ($p, $id, $now, &$ok) {
        $s['minted_tokens'] = backupTokensPruned((array)($s['minted_tokens'] ?? []), $now);
        $s['minted_tokens'][hash('sha256', $p['nonce'])] = ['id' => $id, 'exp' => $p['exp']];
        $ok = true;
        return true;
    });
    $kept = (array)(backupStateRead()['minted_tokens'] ?? []);
    return ($ok && isset($kept[hash('sha256', $p['nonce'])])) ? $token : null;
}

function backupTokensPruned(array $list, int $now): array {
    $out = [];
    foreach ($list as $k => $v) {
        if (is_array($v)) { if ((int)($v['exp'] ?? 0) > $now) $out[$k] = $v; }
        elseif ((int)$v > $now - BACKUP_TOKEN_TTL * 2) $out[$k] = (int)$v;
    }
    return $out;
}

function backupRedeemToken(string $token, string $id, ?int $now = null): string {
    $now = $now ?? time();
    $p = backupTokenParts($token);
    if ($p === null) return 'unknown';
    $key = hash('sha256', $p['nonce']);
    $res = 'unknown';
    backupStateUpdate(function (array &$s) use ($key, $id, $now, &$res) {
        $minted = backupTokensPruned((array)($s['minted_tokens'] ?? []), $now);
        $used = backupTokensPruned((array)($s['used_tokens'] ?? []), $now);
        if (isset($used[$key])) {
            $res = 'used';
        } elseif (isset($minted[$key]) && hash_equals((string)($minted[$key]['id'] ?? ''), $id)) {
            unset($minted[$key]);
            $used[$key] = $now;
            $res = 'ok';
        }
        $s['minted_tokens'] = $minted;
        $s['used_tokens'] = $used;
        return true;
    });
    if ($res === 'ok') {
        $after = backupStateRead();
        if (!isset(((array)($after['used_tokens'] ?? []))[$key])) return 'unrecorded';
    }
    return $res;
}

function backupRun(array $cfg, array $args): array {
    $script = backupScriptPath($cfg);
    return rootHelperRun(backupCommand($cfg), $script !== '' ? ['--script', $script, ...$args] : $args, __('api.backup.no_helper'));
}

function backupCheck(array $cfg): array {
    $rec = backupGpgRecipient($cfg);
    $r = backupRun($cfg, array_merge(['check', backupDir($cfg)], $rec !== '' ? [$rec] : []));
    return is_array($r['json']) ? $r['json'] + ['output' => $r['output']] : ['ok' => false, 'error' => $r['error'], 'output' => $r['output']];
}

function backupTestPath(array $cfg, string $dir): array {
    $own = backupValidateDir($dir);
    if (!$own['ok']) {
        return ['ok' => false, 'path' => $dir, 'errors' => [$own['error']], 'suggestions' => array_filter([$own['hint']]), 'local' => true];
    }
    $r = backupRun($cfg, ['test-path', $dir]);
    if (!is_array($r['json'])) return ['ok' => false, 'path' => $dir, 'errors' => [$r['error'] ?? __('api.helper.silent')], 'suggestions' => [], 'output' => $r['output']];
    return $r['json'];
}

function backupList(array $cfg): array {
    $r = backupRun($cfg, ['list', backupDir($cfg)]);
    return is_array($r['json']) ? $r['json'] : ['ok' => false, 'error' => $r['error'], 'archives' => [], 'output' => $r['output']];
}

function backupStatus(array $cfg, bool $fresh = false, ?int $now = null): array {
    $now = $now ?? time();
    $state = backupStateRead();
    if (!$fresh && is_array($state['status']) && ($now - (int)$state['status_at']) < BACKUP_STATUS_TTL) {
        return $state['status'] + ['cached' => true];
    }
    $r = backupRun($cfg, ['status', backupDir($cfg)]);
    if (!is_array($r['json'])) {
        return ['state' => 'unknown', 'running' => false, 'error' => $r['error'], 'output' => $r['output'], 'cached' => false];
    }
    $st = $r['json'];
    backupStateUpdate(function (array &$s) use ($st, $now) { $s['status'] = $st; $s['status_at'] = $now; return true; });
    return $st + ['cached' => false];
}

function backupStart(array $cfg, string $profile = '', string $source = 'admin'): array {
    $profile = $profile !== '' ? $profile : backupProfile($cfg);
    if (!in_array($profile, BACKUP_PROFILES, true)) $profile = backupProfile($cfg);
    $dir = backupDir($cfg);
    $args = ['run', $dir, $profile,
             '--nice', (string)backupNice($cfg),
             '--keep', (string)backupKeep($cfg),
             '--keep-full', (string)backupKeepFull($cfg),
             '--keep-days', (string)backupKeepDays($cfg),
             '--max-gb', (string)backupMaxGb($cfg),
             '--db', backupDbName($cfg)];
    if (!in_array($profile, BACKUP_HELPER_PROFILES, true)) {
        $args[2] = 'custom';
        $args[] = '--items';
        $args[] = backupProfileItems($profile, $cfg);
    } elseif ($profile === 'custom') {
        $args[] = '--items';
        $args[] = backupProfileItems('custom', $cfg);
    }
    if (backupVerifyAfter($cfg)) $args[] = '--verify';
    $rec = backupGpgRecipient($cfg);
    if ($rec !== '') { $args[] = '--gpg-recipient'; $args[] = $rec; }

    $r = backupRun($cfg, $args);
    backupStateUpdate(function (array &$s) use ($r, $source) {
        $s['status'] = null; $s['status_at'] = 0;
        if ($r['ok']) {
            $s['last_run_at'] = time();
            $s['last_run_id'] = (string)($r['json']['id'] ?? '');
            $s['last_run_source'] = $source;
            $s['last_run_result'] = 'started';
            $s['last_error'] = null;
        } else {
            $s['last_error'] = $r['error'] ?? __('api.common.unknown_error');
            $s['last_error_at'] = time();
        }
        return true;
    });
    $r['profile'] = $profile;
    return $r;
}

function backupCancel(array $cfg): array   { return backupRun($cfg, ['cancel', backupDir($cfg)]); }
function backupDelete(array $cfg, string $id): array { return backupRun($cfg, ['delete', backupDir($cfg), $id]); }
function backupVerify(array $cfg, string $id, bool $deep = false): array {
    $args = ['verify', backupDir($cfg), $id];
    if ($deep) $args[] = '--deep';
    return backupRun($cfg, $args);
}
function backupTrial(array $cfg, string $id): array {
    $r = backupRun($cfg, ['trial', backupDir($cfg), $id, '--db', backupDbName($cfg)]);
    if ($r['ok']) backupStateUpdate(function (array &$s) { $s['status'] = null; $s['status_at'] = 0; return true; });
    return $r;
}
function backupPrune(array $cfg, bool $dryRun = false): array {
    $args = ['prune', backupDir($cfg), (string)backupKeep($cfg), (string)backupKeepDays($cfg), (string)backupMaxGb($cfg), '--keep-full', (string)backupKeepFull($cfg)];
    if ($dryRun) $args[] = '--dry-run';
    return backupRun($cfg, $args);
}
function backupRestore(array $cfg, string $id, string $items, bool $dryRun = false): array {
    $args = ['restore', backupDir($cfg), $id, '--items', $items];
    if ($dryRun) $args[] = '--dry-run';
    return backupRun($cfg, $args);
}
function backupRestoreDb(array $cfg, string $id, string $db, string $confirm, bool $dryRun = false, array $by = []): array {
    $args = ['restore-db', backupDir($cfg), $id, '--db', $db, '--confirm', $confirm];
    if ($dryRun) return backupRun($cfg, [...$args, '--dry-run']);
    if (is_file(backupGateFile())) return ['ok' => false, 'json' => null, 'output' => '', 'code' => null, 'error' => __('api.backup.restore_busy')];
    $now = time();
    $gate = ['cfg' => array_intersect_key($cfg, array_flip(['backup_cmd', 'backup_script_path', 'backup_dir'])), 'id' => $id, 'db' => $db, 'by' => $by,
             'step' => 'starting', 'bytes' => 0, 'loaded' => 0, 'since' => $now, 'asked_at' => $now, 'heard_at' => $now];
    if (!backupGateWrite($gate)) return ['ok' => false, 'json' => null, 'output' => '', 'code' => null, 'error' => __('api.backup.state_unwritable')];
    $r = backupRun($cfg, $args);
    if (!$r['ok']) @unlink(backupGateFile());
    backupStateUpdate(function (array &$s) { $s['status'] = null; $s['status_at'] = 0; return true; });
    return $r;
}

function backupGateFile(): string { return __DIR__ . '/../config/db_restore.json'; }

function backupGateWrite(array $gate): bool {
    $tmp = backupGateFile() . '.tmp.' . getmypid();
    return @file_put_contents($tmp, json_encode($gate), LOCK_EX) !== false && @rename($tmp, backupGateFile());
}

function backupGate(?int $now = null): ?array {
    $file = backupGateFile();
    if (!is_file($file)) return null;
    $now = $now ?? time();
    $gate = json_decode((string)@file_get_contents($file), true);
    if (!is_array($gate) || !is_array($gate['cfg'] ?? null)) { @unlink($file); return null; }
    if ($now - (int)$gate['asked_at'] >= BACKUP_GATE_ASK && ($lock = @fopen(__DIR__ . '/../config/db_restore.lock', 'c')) !== false) {
        if (flock($lock, LOCK_EX | LOCK_NB)) {
            $gate = backupGateAsk($gate, $now);
            if ($gate !== null) backupGateWrite($gate); else @unlink($file);
            flock($lock, LOCK_UN);
        }
        fclose($lock);
    }
    return $gate !== null && in_array($gate['step'], ['closing', 'loading', 'undoing'], true) ? $gate : null;
}

function backupGateAsk(array $gate, int $now): ?array {
    $st = backupRun($gate['cfg'], ['status', backupDir($gate['cfg'])])['json'];
    $gate['asked_at'] = $now;
    if (!is_array($st)) return $now - (int)$gate['heard_at'] > BACKUP_GATE_LOST ? null : $gate;
    if (empty($st['running'])) {
        backupStateUpdate(function (array &$s) use ($gate, $st, $now) {
            $s['restored'] = ['id' => (string)$gate['id'], 'db' => (string)$gate['db'], 'by' => $gate['by'] ?? [], 'ok' => ($st['state'] ?? '') === 'done', 'error' => (string)($st['error'] ?? ''), 'at' => $now];
            $s['status'] = null;
            return true;
        });
        return null;
    }
    return array_replace($gate, ['step' => (string)($st['step'] ?? ''), 'bytes' => (int)($st['bytes'] ?? 0), 'loaded' => (int)($st['loaded'] ?? 0), 'heard_at' => $now]);
}

function backupGateProgress(array $gate): array {
    $bytes = (int)$gate['bytes'];
    return ['step' => (string)$gate['step'], 'percent' => $bytes > 0 ? min(100, (int)floor(100 * (int)$gate['loaded'] / $bytes)) : 0, 'since' => (int)$gate['since']];
}

function backupAfterRestore(PDO $db): bool {
    $done = backupStateRead()['restored'];
    if (!is_array($done)) return false;
    backupStateUpdate(function (array &$s) { $s['restored'] = null; return true; });
    if ($done['ok']) whitelistStateUpdate(function (array &$s) { $s['regen_needed'] = true; $s['regen_needed_since'] = $s['regen_needed_since'] ?: time(); return true; });
    auditLog($db, 'backup.restore', ['actor' => $done['by'] ?: null, 'ok' => $done['ok'], 'target_type' => 'backup', 'target_id' => $done['id'],
        'summary' => $done['ok'] ? '' : (string)$done['error'], 'say' => 'backup.restored_db', 'with' => ['db' => $done['db']], 'detail' => ['db' => $done['db']]]);
    return true;
}

function backupStream(array $cfg, string $id, callable $start): ?string {
    $cmd = backupCommand($cfg);
    if ($cmd === '' || !function_exists('proc_open')) return __('api.backup.dl_no_helper');
    $script = backupScriptPath($cfg);
    $full = $cmd . ($script !== '' ? ' --script ' . escapeshellarg($script) : '')
          . ' cat ' . escapeshellarg(backupDir($cfg)) . ' ' . escapeshellarg($id);
    $pipes = [];
    $proc = @proc_open($full, [1 => ['pipe', 'w'], 2 => ['file', DIRECTORY_SEPARATOR === '\\' ? 'NUL' : '/dev/null', 'w']], $pipes);
    if (!is_resource($proc)) return __('api.backup.dl_read_failed');
    $chunk = (string)fread($pipes[1], 262144);
    if ($chunk === '' || $chunk[0] === '{') {
        $said = json_decode($chunk . stream_get_contents($pipes[1]), true);
        fclose($pipes[1]);
        proc_close($proc);
        return is_array($said) && !empty($said['error']) ? (string)$said['error'] : __('api.backup.dl_read_failed');
    }
    $start();
    while ($chunk !== '' && $chunk !== false && !connection_aborted()) {
        echo $chunk;
        flush();
        $chunk = fread($pipes[1], 262144);
    }
    $whole = feof($pipes[1]);
    fclose($pipes[1]);
    $code = proc_close($proc);
    if ($whole && $code !== 0) error_log("[backup] the download of $id broke off: the helper ended with code $code");
    return null;
}

const BACKUP_KNOWN_SECONDS = 60;

function backupKnown(array $cfg, string $what, callable $ask): array {
    $about = md5(json_encode([backupCommand($cfg), backupScriptPath($cfg), backupDir($cfg), backupGpgRecipient($cfg)]));
    $state = backupStateRead();
    $kept = $state['known'][$what] ?? null;
    $ended = (int)($state['status']['finished_at'] ?? 0);
    if (is_array($kept) && ($kept['about'] ?? '') === $about && (int)$kept['at'] > $ended && abs(time() - (int)$kept['at']) < BACKUP_KNOWN_SECONDS) return $kept['says'];
    $says = $ask();
    if (empty($says['error'])) {
        backupStateUpdate(function (array &$s) use ($what, $about, $says) { $s['known'][$what] = ['about' => $about, 'at' => time(), 'says' => $says]; return true; });
    }
    return $says;
}
function backupForget(): void {
    if (!empty(backupStateRead()['known'])) backupStateUpdate(function (array &$s) { $s['known'] = []; return true; });
}

function backupScheduleBegins(array $was, array $is, ?int $now = null): void {
    $of = fn(array $c) => [backupEnabled($c), trim((string)($c['backup_schedule'] ?? '')), backupTimezone($c)];
    if ($of($was) === $of($is) || !backupEnabled($is)) return;
    $now ??= time();
    if (!backupScheduleDue((string)($is['backup_schedule'] ?? ''), backupTimezone($is), (int)backupStateRead()['last_schedule_at'], $now)) return;
    backupStateUpdate(function (array &$s) use ($now) { $s['last_schedule_at'] = $now; return true; });
}

function backupTick(PDO $db, array $cfg, ?int $now = null): array {
    $now = $now ?? time();
    $out = ['enabled' => false, 'started' => false, 'id' => null, 'error' => null, 'skipped' => null, 'mailed' => false];
    if (!backupEnabled($cfg)) return $out;
    $plan = (string)($cfg['backup_schedule'] ?? '');
    if (backupParseSchedule($plan) === null) { $out['skipped'] = 'no schedule'; return $out; }
    $out['enabled'] = true;
    try {
        $out['error'] = backupFollow($cfg, $now);
        if ($out['error'] === null) $out['error'] = backupTrialFollow($cfg, $now);
        $state = backupStateRead();
        $due = backupScheduleDue($plan, backupTimezone($cfg), (int)$state['last_schedule_at'], $now);
        $again = (int)$state['retry_at'] > 0 && $now >= (int)$state['retry_at'];
        if (!$due && !$again) {
            $out['skipped'] = 'not due';
            if ($out['error'] === null) $out['error'] = backupTrialBegin($cfg, $now);
            backupWatch($cfg, $plan, $now);
        } else {
            backupStateUpdate(function (array &$s) use ($now, $due) {
                $s['retry_at'] = 0;
                if ($due) { $s['last_schedule_at'] = $now; $s['retry_count'] = 0; }
                return true;
            });
            $r = backupStart($cfg, backupProfile($cfg), 'schedule');
            $out['started'] = (bool)$r['ok'];
            $out['id'] = $r['json']['id'] ?? null;
            if (!$r['ok']) { $out['error'] = $r['error']; backupFailed((string)$r['error'], $now); }
        }
        $out['mailed'] = backupTell($db, $cfg, $now);
    } catch (\Throwable $e) {
        $out['error'] = $e->getMessage();
        error_log('[backup] ' . $e->getMessage());
    }
    return $out;
}

function backupFollow(array $cfg, int $now): ?string {
    $state = backupStateRead();
    if ($state['last_run_source'] !== 'schedule' || $state['last_run_result'] !== 'started') return null;
    $st = backupStatus($cfg, true, $now);
    $how = $st['state'] ?? '';
    if (!empty($st['running']) || !in_array($how, ['done', 'failed'], true) || in_array($st['mode'] ?? '', ['restore-db', 'trial'], true)) return null;
    if ($how === 'done') {
        backupStateUpdate(function (array &$s) { $s['last_run_result'] = 'done'; $s['retry_at'] = $s['retry_count'] = 0; $s['problem'] = null; return true; });
        return null;
    }
    $error = !empty($st['cancelled']) ? '' : (string)($st['error'] ?? '');
    if ($error === '') { backupStateUpdate(function (array &$s) { $s['last_run_result'] = 'cancelled'; return true; }); return null; }
    backupFailed($error, $now);
    return $error;
}

function backupTrialFollow(array $cfg, int $now): ?string {
    $id = (string)backupStateRead()['last_trial'];
    if ($id === '') return null;
    $st = backupStatus($cfg, true, $now);
    if (!empty($st['running'])) return null;
    backupStateUpdate(function (array &$s) { $s['last_trial'] = ''; return true; });
    $error = ($st['mode'] ?? '') === 'trial' && ($st['id'] ?? '') === $id && ($st['state'] ?? '') === 'failed' && empty($st['cancelled']) ? (string)$st['error'] : '';
    if ($error === '') return null;
    backupStateUpdate(function (array &$s) use ($error, $now) { $s['problem'] = ['kind' => 'trial', 'error' => $error, 'since' => $now, 'final' => true, 'mailed' => false]; return true; });
    return $error;
}

function backupTrialBegin(array $cfg, int $now): ?string {
    $state = backupStateRead();
    $id = (string)$state['last_run_id'];
    $every = backupTrialEvery($cfg);
    if ($every === 0 || $state['last_trial'] !== '' || $id === $state['last_tried'] || $state['last_run_source'] !== 'schedule' || $state['last_run_result'] !== 'done') return null;
    if ($now - (int)$state['last_trial_at'] < $every * 86400 - 3600) return null;
    if (backupGpgRecipient($cfg) !== '' || !in_array('tracker-db-lekka', explode(',', backupProfileItems(backupProfile($cfg), $cfg)), true)) return null;
    $r = backupTrial($cfg, $id);
    backupStateUpdate(function (array &$s) use ($now, $id, $r) { $s['last_trial_at'] = $now; $s['last_tried'] = $id; $s['last_trial'] = $r['ok'] ? $id : ''; return true; });
    return $r['ok'] ? null : (string)$r['error'];
}

function backupFailed(string $error, int $now): void {
    backupStateUpdate(function (array &$s) use ($error, $now) {
        $more = (int)$s['retry_count'] < BACKUP_RETRY_MAX;
        $s['last_run_result'] = 'failed';
        $s['last_error'] = $error;
        $s['last_error_at'] = $now;
        $s['retry_at'] = $more ? $now + BACKUP_RETRY_AFTER : 0;
        $s['retry_count'] = (int)$s['retry_count'] + ($more ? 1 : 0);
        $s['problem'] = ['kind' => 'failed', 'error' => $error, 'since' => (int)($s['problem']['since'] ?? $now), 'final' => !$more, 'mailed' => !empty($s['problem']['mailed'])];
        return true;
    });
}

function backupWatch(array $cfg, string $plan, int $now): void {
    $state = backupStateRead();
    $key = $plan . '|' . backupTimezone($cfg);
    if ($state['watch_plan'] !== $key) {
        backupStateUpdate(function (array &$s) use ($key, $now) { $s['watch_plan'] = $key; $s['watch_since'] = $now; return true; });
        return;
    }
    if ($now - (int)$state['watched_at'] < BACKUP_WATCH_EVERY || in_array($state['problem']['kind'] ?? '', ['failed', 'trial'], true)) return;
    $list = backupList($cfg);
    $two = backupSlotsBefore($plan, backupTimezone($cfg), $now, 2);
    $newest = 0;
    foreach ($list['archives'] ?? [] as $a) if (($a['verified'] ?? null) !== false) $newest = max($newest, (int)$a['ts']);
    $late = count($two) === 2 && $two[1] >= (int)$state['watch_since'] && $newest < $two[1];
    backupStateUpdate(function (array &$s) use ($late, $newest, $now, $list) {
        $s['watched_at'] = $now;
        if (!empty($list['ok'])) $s['problem'] = $late ? ['kind' => 'late', 'error' => '', 'newest' => $newest, 'since' => (int)($s['problem']['since'] ?? $now), 'final' => true, 'mailed' => !empty($s['problem']['mailed'])] : null;
        return true;
    });
}

function backupProblem(array $cfg): ?string {
    if (!backupEnabled($cfg) || backupParseSchedule((string)($cfg['backup_schedule'] ?? '')) === null) return null;
    $p = backupStateRead()['problem'];
    if (!is_array($p)) return null;
    return $p['kind'] === 'late' ? 'no backup since ' . ((int)$p['newest'] > 0 ? timeWithZone((int)$p['newest'], $cfg) : 'the schedule was switched on') : ($p['kind'] === 'trial' ? 'the last backup could not be restored in a trial: ' : 'the last backup failed: ') . $p['error'];
}

function backupProblemText(array $cfg): ?string {
    if (backupProblem($cfg) === null) return null;
    $p = backupStateRead()['problem'];
    if ($p['kind'] === 'late') return (int)$p['newest'] > 0 ? __('mail.backup_late', ['when' => timeWithZone((int)$p['newest'], $cfg)]) : __('mail.backup_never');
    return __($p['kind'] === 'trial' ? 'mail.backup_trial_failed' : 'api.state.copies_failed') . ' ' . $p['error'];
}

function backupTell(PDO $db, array $cfg, int $now): bool {
    $p = backupStateRead()['problem'];
    if (!is_array($p) || empty($p['final']) || !empty($p['mailed']) || !backupNotify($cfg)) return false;
    $site = (string)($cfg['site_name'] ?? 'Tracker');
    $lines = $p['kind'] === 'late'
        ? [(int)$p['newest'] > 0 ? __('mail.backup_late', ['when' => timeWithZone((int)$p['newest'], $cfg)]) : __('mail.backup_never')]
        : [$p['kind'] === 'trial' ? __('mail.backup_trial_failed') : __('mail.backup_failed', ['n' => BACKUP_RETRY_MAX + 1]), (string)$p['error']];
    $sent = ownerMail($db, $cfg, __('mail.backup_subject', ['site' => $site]), $lines, '?action=admin-backups', __('mail.backup_open'));
    if ($sent) backupStateUpdate(function (array &$s) { if (is_array($s['problem'])) $s['problem']['mailed'] = true; return true; });
    return $sent;
}
