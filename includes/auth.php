<?php

require_once __DIR__ . '/panelsessions.php';

function isLoggedIn(): bool {
    return !empty($_SESSION['loggedin']);
}

function siteReservedActions(array $cfg = [], string $for = ''): array {
    $other = array_diff_key(['admin_login_path' => 1, 'shout_page_action' => 1], [$for => 1]);
    return [...array_keys(siteRoutes()), ...adminPanelActions(), 'health', 'bridge', 'bridge_out', 'members', 'notfound', 'adminlogin',
            ...array_filter(array_map(fn($k) => strtolower(trim((string)($cfg[$k] ?? ''))), array_keys($other)))];
}

function adminPanelActions(): array {
    return ['admin', 'settings', 'admin-whitelist', 'admin-index', 'admin-users', 'admin-moderation', 'admin-images', 'admin-backups',
            'admin-traffic', 'admin-audit', 'admin-tags', 'admin-state'];
}

function adminNavItems(): array {
    require_once __DIR__ . '/reports.php';
    return [
        ['action' => 'admin',           'label' => 'Reports',   'icon' => 'bi-flag',        'anchor' => '',                  'perm' => 'panel.reports.view',
         'any' => ['panel.messages.view', ...array_map(static fn($kind) => contentReportPerm($kind, 'view'), array_keys(CONTENT_REPORT_KINDS))]],
        ['action' => 'admin-whitelist', 'label' => 'Whitelist', 'icon' => 'bi-list-check',  'anchor' => '',                  'perm' => 'panel.whitelist.view'],
        ['action' => 'admin-index',     'label' => 'Index',     'icon' => 'bi-collection',  'anchor' => '#section-index',    'perm' => 'panel.whitelist.view'],
        ['action' => 'admin-traffic',   'label' => 'Traffic',   'icon' => 'bi-speedometer2','anchor' => '#section-netlimit', 'perm' => 'panel.traffic.view'],
        ['action' => 'admin-state',     'label' => 'State',     'icon' => 'bi-heart-pulse', 'anchor' => '#section-digest',   'perm' => 'panel.state.view'],
        ['action' => 'admin-users',     'label' => 'Users',     'icon' => 'bi-people',      'anchor' => '#section-users',    'perm' => 'panel.users.view'],
        ['action' => 'admin-moderation', 'label' => 'Moderation', 'icon' => 'bi-shield-exclamation', 'anchor' => '#section-users', 'perm' => 'panel.moderation.view',
         'any' => ['panel.whitelist.content']],
        ['action' => 'admin-images',    'label' => 'Images',    'icon' => 'bi-image',       'anchor' => '#section-images',   'perm' => 'panel.images.view'],
        ['action' => 'admin-tags',      'label' => 'Tags',      'icon' => 'bi-tags',        'anchor' => '#section-facts',    'perm' => 'panel.tags.view'],
        ['action' => 'admin-backups',   'label' => 'Backups',   'icon' => 'bi-archive',     'anchor' => '#section-backups',  'perm' => 'panel.backups.view'],
        ['action' => 'admin-audit',     'label' => 'Log',       'icon' => 'bi-journal-text','anchor' => '',                  'perm' => 'panel.audit.view'],
    ];
}

function adminNavItemAllowed(PDO $db, array $cfg, array $item): bool {
    if (panelCan($db, $cfg, (string)$item['perm'])) return true;
    foreach ((array)($item['any'] ?? []) as $p) if (panelCan($db, $cfg, (string)$p)) return true;
    return false;
}

function adminNavItemsFor(PDO $db, array $cfg): array {
    return array_values(array_filter(adminNavItems(), fn($i) => adminNavItemAllowed($db, $cfg, $i)));
}

function adminPageAllowed(PDO $db, array $cfg, string $action): bool {
    if ($action === 'settings') return panelCan($db, $cfg, 'panel.settings.__never__');
    foreach (adminNavItems() as $i) {
        if ($i['action'] === $action) return adminNavItemAllowed($db, $cfg, $i);
    }
    return panelCan($db, $cfg, 'panel.unknown.__never__');
}

function adminLoginPath(array $cfg): string {
    $p = preg_replace('/[^a-z0-9_-]/', '', strtolower(trim((string)($cfg['admin_login_path'] ?? 'admin'))));
    if ($p === null || $p === '' || strlen($p) > 64) return 'admin';
    if (in_array($p, siteReservedActions($cfg, 'admin_login_path'), true)) return 'admin';
    return $p;
}

function adminLoginPathCustom(array $cfg): bool { return adminLoginPath($cfg) !== 'admin'; }

function adminHiddenBehavior(array $cfg): string {
    $m = (string)($cfg['admin_hidden_behavior'] ?? 'home');
    return in_array($m, ['home', 'login', '404'], true) ? $m : 'home';
}

const ADMIN_RECHECK_RETRY_US = 200000;

function adminPanelStamp(string $hash): string { return substr(hash('sha256', $hash), 0, 16); }

function adminSessionLeft(array $cfg): array {
    $login = (int)($_SESSION['login_time'] ?? 0);
    $idle = max(0, (int)($cfg['admin_session_idle_minutes'] ?? 60)) * 60;
    $fixed = max(0, (int)($cfg['admin_session_absolute_hours'] ?? 12)) * 3600;
    $left = [];
    if ($idle > 0) $left['idle'] = (int)($_SESSION['last_activity'] ?? $login) + $idle - time();
    if ($fixed > 0 && $login > 0) $left['fixed'] = $login + $fixed - time();
    asort($left);
    return $left;
}

function adminSessionReap(array $cfg): void {
    if (empty($_SESSION['loggedin'])) return;
    $left = adminSessionLeft($cfg);
    $stale = empty($_SESSION['admin_via_user']) && !hash_equals(adminPanelStamp(ADMIN_PASSWORD_HASH), (string)($_SESSION['panel_stamp'] ?? ''));
    if ($stale || ($left && reset($left) <= 0)) adminPanelSessionExpire();
}

function adminSessionValid(array $cfg): bool {
    adminSessionReap($cfg);
    if (empty($_SESSION['loggedin'])) return false;

    if (!empty($_SESSION['admin_via_user']) && function_exists('getDb')) {
        for ($attempt = 1; ; $attempt++) {
            try {
                $db = getDb();
                $u = userFindById($db, (int)$_SESSION['admin_via_user']);
                $stillAllowed = $u && userIsActive($u)
                    && (int)($u['sessions_valid_from'] ?? 0) <= (int)($_SESSION['login_time'] ?? 0)
                    && (userIsAdminGroup($db, (int)$u['id'])
                        || userHasPanelAccess($db, (int)$u['id']));
                if (!$stillAllowed) {
                    adminPanelKeysDrop();
                    return false;
                }
                break;
            } catch (\Throwable $e) {
                if ($attempt < 2) { usleep(ADMIN_RECHECK_RETRY_US); continue; }
                error_log('[auth] the panel session of account #' . (int)$_SESSION['admin_via_user']
                          . ' could not be re-checked (' . $e->getMessage() . ') — refused for this request');
                $GLOBALS['__admin_session_unchecked'] = true;
                return false;
            }
        }
    }

    $idle = (string)($_SERVER['HTTP_X_PANEL_IDLE'] ?? '');
    $_SESSION['last_activity'] = max((int)($_SESSION['last_activity'] ?? 0), time() - (ctype_digit($idle) ? (int)$idle : 0));
    if (!panelSessionHere(getDb(), $cfg)) {
        adminPanelSessionExpire();
        return false;
    }
    foreach (adminSessionLeft($cfg) as $limit => $left) {
        if (!headers_sent()) header('X-Panel-Left: ' . $left . ' ' . $limit);
        break;
    }
    return true;
}

function adminPanelKeysDrop(): void {
    if (!empty($_SESSION['panel_row'])) {
        try { panelSessionEnd(getDb(), (int)$_SESSION['panel_row']); } catch (\Throwable $e) {}
    }
    unset($_SESSION['loggedin'], $_SESSION['login_time'], $_SESSION['last_activity'], $_SESSION['admin_via_user'], $_SESSION['panel_stamp'], $_SESSION['panel_row']);
}

function adminPanelSessionDrop(): void {
    if (!empty($_SESSION['admin_via_user'])) {
        adminPanelKeysDrop();
        return;
    }
    logout();
}

function adminPanelSessionExpire(): void {
    adminPanelKeysDrop();
    $_SESSION['panel_expired'] = true;
}

function requireAuth(?array $cfg = null): void {
    $cfg = $cfg ?? ($GLOBALS['cfg'] ?? []);
    if (!adminSessionValid($cfg)) {
        if (!empty($GLOBALS['__admin_session_unchecked'])) {
            if (!headers_sent()) header('Retry-After: 5');
            jsonResponse(['error' => __('api.auth.recheck_failed'), 'code' => 'session_unchecked'], 503);
        }
        jsonResponse(['error' => __('api.auth.unauthorized')], 401);
    }
}

function adminCredentialsValid(string $username, string $password, array $cfg): bool {
    $adminUser = $cfg['admin_username'] ?? 'admin';
    $passOk = password_verify($password, ADMIN_PASSWORD_HASH);
    $userOk = hash_equals($adminUser, $username);
    return $userOk && $passOk;
}

function adminGrantSession(): void {
    session_regenerate_id(true);
    adminPanelKeysDrop();
    unset($_SESSION['2fa_pending'], $_SESSION['reauth_failures'], $_SESSION['panel_expired']);
    $_SESSION['loggedin'] = true;
    $_SESSION['login_time'] = time();
    $_SESSION['last_activity'] = time();
    $_SESSION['panel_stamp'] = adminPanelStamp(ADMIN_PASSWORD_HASH);
}

const TWOFA_PENDING_TTL = 300;

function twofaPendingStart(): void {
    session_regenerate_id(true);
    $_SESSION['2fa_pending'] = time();
}
function twofaPendingActive(): bool {
    $at = (int)($_SESSION['2fa_pending'] ?? 0);
    if ($at <= 0) return false;
    if (time() - $at > TWOFA_PENDING_TTL) { unset($_SESSION['2fa_pending']); return false; }
    return true;
}

function loginAttemptsFile(): string {
    return __DIR__ . '/../config/login_attempts.json';
}

function loginThrottleState(string $ip, int $windowSec): array {
    $file = loginAttemptsFile();
    $data = [];
    if (is_file($file)) {
        $raw  = @file_get_contents($file);
        $data = $raw ? json_decode($raw, true) : [];
        if (!is_array($data)) $data = [];
    }
    $now = time();
    foreach ($data as $k => $times) {
        $data[$k] = array_values(array_filter((array)$times, fn($t) => ($now - (int)$t) < $windowSec));
        if (empty($data[$k])) unset($data[$k]);
    }
    return [$data, $data[ipBucket($ip)] ?? []];
}

function loginLockWindowSec(array $cfg): int {
    return max(1, (int)($cfg['login_lockout_minutes'] ?? 15)) * 60;
}

function isLoginLocked(string $ip, array $cfg): bool {
    $max = max(1, (int)($cfg['login_lockout_attempts'] ?? 5));
    [, $times] = loginThrottleState($ip, loginLockWindowSec($cfg));
    return count($times) >= $max;
}

function loginAttemptsUpdate(callable $fn): bool {
    $file = loginAttemptsFile();
    $lock = $file . '.lock';
    $h = @fopen($lock, 'c');
    if ($h) @flock($h, LOCK_EX);
    try {
        $data = rateLimitReadJson($file, true)['data'];
        if ($fn($data) === false) return true;
        $tmp = $file . '.tmp.' . getmypid();
        if (@file_put_contents($tmp, json_encode($data)) === false) { @unlink($tmp); return false; }
        if (@rename($tmp, $file)) return true;
        @unlink($tmp);
        return false;
    } finally {
        if ($h) { @flock($h, LOCK_UN); @fclose($h); }
    }
}

function recordLoginFailure(string $ip, array $cfg): void {
    $window = loginLockWindowSec($cfg);
    $key = ipBucket($ip);
    $count = 0;
    $written = loginAttemptsUpdate(function (array &$data) use ($key, $window, &$count) {
        $cut = time() - $window;
        $times = array_values(array_filter((array)($data[$key] ?? []), fn($t) => (int)$t >= $cut));
        $times[] = time();
        $data[$key] = $times;
        $count = count($times);
        return true;
    });
    if (!$written) {
        $f = loginAttemptsFile();
        $readable = !file_exists($f) ? is_writable(dirname($f)) : (is_file($f) && is_readable($f));
        usleep(adminReauthDelayUs($readable ? min(5, max(1, $count)) : 3));
    }
}

function clearLoginFailures(string $ip): void {
    if (!is_file(loginAttemptsFile())) return;
    $key = ipBucket($ip);
    loginAttemptsUpdate(function (array &$data) use ($key) {
        if (!isset($data[$key])) return false;
        unset($data[$key]);
        return true;
    });
}

function loginAttemptsPrune(array $cfg, ?int $now = null): int {
    if (!is_file(loginAttemptsFile())) return 0;
    $cut = ($now ?? time()) - loginLockWindowSec($cfg);
    $dropped = 0;
    loginAttemptsUpdate(function (array &$data) use ($cut, &$dropped) {
        $changed = false;
        foreach ($data as $ip => $times) {
            $keep = array_values(array_filter((array)$times, fn($t) => (int)$t >= $cut));
            if ($keep && count($keep) === count((array)$times)) continue;
            $dropped += count((array)$times) - count($keep);
            $changed = true;
            if ($keep) $data[$ip] = $keep;
            else unset($data[$ip]);
        }
        return $changed;
    });
    return $dropped;
}

function adminReauthMaxAttempts(array $cfg): int {
    return max(1, min(20, (int)($cfg['admin_reauth_max_attempts'] ?? 5) ?: 5));
}

function adminReauthDelayUs(int $failuresSoFar): int {
    if ($failuresSoFar <= 0) return 0;
    return (int)(min(8.0, 0.25 * (2 ** $failuresSoFar)) * 1000000);
}

function adminReauth(string $password, array $cfg): array {
    $max = adminReauthMaxAttempts($cfg);
    $failed = (int)($_SESSION['reauth_failures'] ?? 0);

    if ($password === '' || ADMIN_PASSWORD_HASH === '') {
        return ['ok' => false, 'error' => __('api.auth.password_required'), 'left' => max(0, $max - $failed),
                'locked_out' => false, 'code' => 403];
    }
    $helper = (int)($_SESSION['admin_via_user'] ?? 0);
    if (isLoginLocked(getClientIp(), $cfg) || ($helper > 0 && !rateLimitPeek('panel_owner_password', 'u' . $helper, 10))) {
        return ['ok' => false, 'error' => __('api.login.locked'), 'left' => max(0, $max - $failed), 'locked_out' => false, 'code' => 429];
    }
    if (password_verify($password, ADMIN_PASSWORD_HASH)) {
        unset($_SESSION['reauth_failures']);
        return ['ok' => true, 'error' => '', 'left' => $max, 'locked_out' => false, 'code' => 200];
    }
    if ($helper > 0) rateLimitAllow('panel_owner_password', 'u' . $helper, 10);
    return adminReauthFailed($cfg);
}

function adminReauthFailed(array $cfg, string $error = ''): array {
    $max = adminReauthMaxAttempts($cfg);
    $failed = (int)($_SESSION['reauth_failures'] ?? 0) + 1;
    $_SESSION['reauth_failures'] = $failed;
    recordLoginFailure(getClientIp(), $cfg);
    usleep(adminReauthDelayUs($failed));

    if ($failed >= $max) {
        userRememberClear(getDb());
        logout();
        return ['ok' => false, 'left' => 0, 'locked_out' => true, 'code' => 401,
                'error' => __('api.auth.locked_out', ['n' => $failed])];
    }
    $left = $max - $failed;
    return ['ok' => false, 'left' => $left, 'locked_out' => false, 'code' => 403,
            'error' => $error !== '' ? $error : __($left === 1 ? 'api.auth.wrong_password_one' : 'api.auth.wrong_password_many', ['n' => $left])];
}

function requireAdminReauth(string $password, array $cfg, bool $keepSession = false): void {
    if ($password === '') auditSuppress();
    $r = adminReauth($password, $cfg);
    if (!$r['ok']) adminReauthRefuse($r);
    if (!$keepSession && session_status() === PHP_SESSION_ACTIVE) session_write_close();
}

function adminReauthRefuse(array $r): void {
    jsonResponse(['error' => $r['error'], 'signed_out' => $r['locked_out'], 'attempts_left' => $r['left']], $r['code']);
}

function logout(): void {
    adminPanelKeysDrop();
    $_SESSION = [];
    if (ini_get('session.use_cookies')) {
        $p = session_get_cookie_params();
        setcookie(session_name(), '', [
            'expires'  => time() - 42000,
            'path'     => $p['path'],
            'domain'   => $p['domain'],
            'secure'   => $p['secure'],
            'httponly' => $p['httponly'],
            'samesite' => $p['samesite'] ?: 'Lax',
        ]);
    }
    session_destroy();
}
