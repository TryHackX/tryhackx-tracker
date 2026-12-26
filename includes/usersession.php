<?php

const USER_REMEMBER_COOKIE = 'thx_remember';
const USER_REMEMBER_DAYS   = 30;
const USER_REMEMBER_GRACE  = 60;

function userSessionChoices(): array {
    $w = fn(string $k, string $en): string => __($k);
    return [
        'forever' => [null, $w('login.session_forever', 'Forever (until you sign out)')],
        '1h'      => [3600, $w('login.session_1h', '1 hour')],
        '1d'      => [86400, $w('login.session_1d', '1 day')],
        '30d'     => [30 * 86400, $w('login.session_30d', '30 days')],
    ];
}

function userRememberIdleDays(array $cfg): int { return max(0, min(3650, (int)($cfg['users_remember_idle_days'] ?? 90))); }

function userSessionStart(PDO $db, array $user, string $ip = '', ?int $ttlSeconds = null): void {
    session_regenerate_id(true);
    if (!empty($_SESSION['admin_via_user']) && (int)$_SESSION['admin_via_user'] !== (int)$user['id']) adminPanelKeysDrop();
    unset($_SESSION['user_device'], $_SESSION['bridge_identity'], $_SESSION['bridge_login_at']);
    $_SESSION['user_id'] = (int)$user['id'];
    $_SESSION['user_login_time'] = time();
    if ($ttlSeconds !== null && $ttlSeconds > 0) $_SESSION['user_expires_at'] = time() + $ttlSeconds;
    else unset($_SESSION['user_expires_at']);
    $db->prepare("UPDATE users SET last_login_at = NOW(), last_login_ip = ? WHERE id = ?")
       ->execute([$ip !== '' ? $ip : null, (int)$user['id']]);
}

function userSignIn(PDO $db, array $user, string $ip, string $choice): string {
    $choices = userSessionChoices();
    if (!isset($choices[$choice])) $choice = 'forever';
    $ttl = $choices[$choice][0];
    userSessionStart($db, $user, $ip, $ttl);
    if ($ttl === null || $ttl >= 86400) userRememberIssue($db, (int)$user['id'], time() + ($ttl ?? 3650 * 86400));
    return $choice;
}

function userSessionDropKeys(): void {
    if (!empty($_SESSION['admin_via_user']) && (int)$_SESSION['admin_via_user'] === (int)($_SESSION['user_id'] ?? 0)) adminPanelSessionExpire();
    unset($_SESSION['user_id'], $_SESSION['user_login_time'], $_SESSION['user_expires_at'], $_SESSION['user_device'], $_SESSION['bridge_identity'], $_SESSION['bridge_login_at']);
}

function userSessionLogout(PDO $db): void {
    userRememberClear($db);
    if (!empty($_SESSION['bridge_identity'])) {
        $bcfg = $GLOBALS['cfg'] ?? [];
        if (authBridgeLogoutBoth(is_array($bcfg) ? $bcfg : [])) {
            try { authIdentityMarkLeft($db, (int)$_SESSION['bridge_identity']); } catch (\Throwable $e) {}
        }
    }
    userSessionDropKeys();
    unset($_SESSION['panel_expired']);
    $GLOBALS['__current_user_cache'] = null;
    $GLOBALS['__current_user_loaded'] = false;
}

function userPanelGate(PDO $db, array $cfg, array $user): string {
    require_once __DIR__ . '/user2fa.php';
    $id = (int)$user['id'];
    if (!userIsAdminGroup($db, $id) && !userHasPanelAccess($db, $id)) return 'none';
    if (!user2faRequiredFor($db, $cfg, $user)['required'] && !twofaEnabled()) return '';
    if (user2faEnabled($db, $id)) return '';
    return user2faFeatureEnabled($cfg) ? 'twofa' : 'twofa_off';
}

function userMaybeOpenPanelSession(PDO $db, array $user, string $how = 'account'): string {
    $gate = userPanelGate($db, is_array($GLOBALS['cfg'] ?? null) ? $GLOBALS['cfg'] : [], $user);
    if ($gate !== '') return $gate;
    adminPanelKeysDrop();
    unset($_SESSION['panel_expired']);
    $_SESSION['loggedin'] = true;
    $_SESSION['login_time'] = time();
    $_SESSION['last_activity'] = time();
    $_SESSION['admin_via_user'] = (int)$user['id'];
    panelSessionOpen($db, is_array($GLOBALS['cfg'] ?? null) ? $GLOBALS['cfg'] : [], $user);
    auditLog($db, 'login.ok', ['target_type' => 'user', 'target_id' => $user['username'], 'say' => 'login.ok.' . $how]);
    return '';
}

function userPanelLoginFailed(PDO $db, ?array $user, string $why): void {
    if ($user === null) return;
    register_shutdown_function(static function () use ($db, $user, $why): void {
        if (function_exists('fastcgi_finish_request')) fastcgi_finish_request();
        if (!userIsAdminGroup($db, (int)$user['id']) && !userHasPanelAccess($db, (int)$user['id'])) return;
        auditLog($db, 'login.fail', ['ok' => false, 'say' => 'login.fail.' . $why, 'target_type' => 'user', 'target_id' => $user['username'],
                                     'actor' => ['type' => 'user', 'id' => (int)$user['id'], 'name' => (string)$user['username']]]);
    });
}

function userRememberIssue(PDO $db, int $userId, ?int $expiresAt = null, ?array $was = null): void {
    $expiresAt = $expiresAt ?? (time() + USER_REMEMBER_DAYS * 86400);
    $token = bin2hex(random_bytes(32));
    $device = (string)($was['device'] ?? '') ?: bin2hex(random_bytes(8));
    $db->prepare("INSERT INTO user_tokens (user_id, type, token_hash, expires_at, device, first_at, ip, ua)
                  VALUES (?, 'remember', ?, FROM_UNIXTIME(?), ?, IF(?, NOW(), ?), ?, ?)")
       ->execute([$userId, hash('sha256', $token), $expiresAt, $device, $was === null ? 1 : 0, $was['first_at'] ?? null,
                  mb_substr((string)getClientIp($GLOBALS['cfg'] ?? []), 0, 45) ?: null,
                  mb_substr((string)($_SERVER['HTTP_USER_AGENT'] ?? ''), 0, 255) ?: null]);
    setcookie(USER_REMEMBER_COOKIE, $userId . '.' . $token, cookieBaseParams(null, ['expires' => $expiresAt]));
    if (session_status() === PHP_SESSION_ACTIVE && (int)($_SESSION['user_id'] ?? 0) === $userId) $_SESSION['user_device'] = $device;
}

function userDeviceHere(PDO $db, int $userId, string $device): bool {
    $st = $db->prepare("SELECT MAX(COALESCE(seen_at, created_at)) < NOW() - INTERVAL 1 HOUR FROM user_tokens WHERE user_id = ? AND type = 'remember' AND device = ?");
    $st->execute([$userId, $device]);
    $stale = $st->fetchColumn();
    if ($stale === null || $stale === false) return false;
    if ($stale) $db->prepare("UPDATE user_tokens SET seen_at = NOW() WHERE user_id = ? AND type = 'remember' AND device = ? AND used_at IS NULL")->execute([$userId, $device]);
    return true;
}

function userSignOutDevice(PDO $db, int $userId, int $id): ?string {
    $st = $db->prepare("SELECT device, ua FROM user_tokens WHERE id = ? AND user_id = ? AND type = 'remember'");
    $st->execute([$id, $userId]);
    $row = $st->fetch(PDO::FETCH_ASSOC);
    if (!$row) return null;
    $db->prepare("DELETE FROM user_tokens WHERE user_id = ? AND type = 'remember' AND (id = ? OR device = ?)")->execute([$userId, $id, $row['device']]);
    return userAgentName((string)$row['ua']);
}

function userRememberClear(PDO $db): void {
    $raw = strInput($_COOKIE, USER_REMEMBER_COOKIE);
    if ($raw !== '' && preg_match('/^(\d{1,10})\.([a-f0-9]{64})$/', $raw, $m)) {
        $db->prepare("DELETE FROM user_tokens WHERE type = 'remember' AND user_id = ? AND token_hash = ?")
           ->execute([(int)$m[1], hash('sha256', $m[2])]);
    }
    if ($raw !== '') {
        setcookie(USER_REMEMBER_COOKIE, '', cookieBaseParams(null, ['expires' => time() - 3600]));
        unset($_COOKIE[USER_REMEMBER_COOKIE]);
    }
}

function userTryRememberLogin(PDO $db): ?array {
    $raw = strInput($_COOKIE, USER_REMEMBER_COOKIE);
    if ($raw === '' || !preg_match('/^(\d{1,10})\.([a-f0-9]{64})$/', $raw, $m)) return null;
    $idle = userRememberIdleDays(is_array($GLOBALS['cfg'] ?? null) ? $GLOBALS['cfg'] : []);
    $st = $db->prepare("SELECT id, device, first_at, UNIX_TIMESTAMP(expires_at) AS exp, UNIX_TIMESTAMP(created_at) AS born FROM user_tokens
                         WHERE type = 'remember' AND user_id = ? AND token_hash = ? AND expires_at >= NOW()
                           AND (used_at IS NULL OR used_at >= NOW() - INTERVAL " . USER_REMEMBER_GRACE . " SECOND)
                           AND (? = 0 OR COALESCE(seen_at, created_at) >= NOW() - INTERVAL ? DAY)");
    $st->execute([(int)$m[1], hash('sha256', $m[2]), $idle, $idle]);
    $tok = $st->fetch(PDO::FETCH_ASSOC);
    if (!$tok) return null;
    $u = userFindById($db, (int)$m[1]);
    if (!$u || !userIsActive($u)) return null;
    if ((int)($u['sessions_valid_from'] ?? 0) > (int)$tok['born']) return null;
    $st = $db->prepare("UPDATE user_tokens SET used_at = NOW() WHERE id = ? AND used_at IS NULL");
    $st->execute([(int)$tok['id']]);
    $burnt = $st->rowCount() === 1;
    if (!headers_sent() && session_status() === PHP_SESSION_ACTIVE) session_regenerate_id(true);
    $_SESSION['user_id'] = (int)$u['id'];
    $_SESSION['user_login_time'] = time();
    $_SESSION['user_expires_at'] = (int)$tok['exp'];
    if ($burnt && !headers_sent()) userRememberIssue($db, (int)$u['id'], (int)$tok['exp'], $tok);
    elseif (!$burnt && $tok['device'] !== null) $_SESSION['user_device'] = $tok['device'];
    return $u;
}

function userAgentName(string $ua): string {
    $first = static function (array $marks) use ($ua): string {
        foreach ($marks as $mark => $name) if (str_contains($ua, $mark)) return $name;
        return '';
    };
    return implode(' · ', array_filter([
        $first(['Edg' => 'Edge', 'OPR/' => 'Opera', 'OPT/' => 'Opera', 'SamsungBrowser/' => 'Samsung Internet', 'FxiOS/' => 'Firefox', 'Firefox/' => 'Firefox',
                'CriOS/' => 'Chrome', 'Chrome/' => 'Chrome', 'Safari/' => 'Safari']),
        $first(['iPhone' => 'iPhone', 'iPad' => 'iPad', 'Android' => 'Android', 'Windows' => 'Windows', 'CrOS' => 'ChromeOS', 'Mac OS X' => 'macOS', 'Linux' => 'Linux']),
    ]));
}

function userSessionList(PDO $db, int $userId): array
{
    $mine = '';
    $raw = strInput($_COOKIE, USER_REMEMBER_COOKIE);
    if ($raw !== '' && preg_match('/^(\d{1,10})\.([a-f0-9]{64})$/', $raw, $m) && (int)$m[1] === $userId) {
        $mine = hash('sha256', $m[2]);
    }
    $st = $db->prepare("SELECT id, token_hash, ip, ua, first_at, COALESCE(seen_at, created_at) AS last_at, expires_at
                          FROM user_tokens
                         WHERE user_id = ? AND type = 'remember' AND used_at IS NULL AND expires_at >= NOW()
                         ORDER BY last_at DESC LIMIT 50");
    $st->execute([$userId]);
    $out = [];
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $out[] = [
            'id'      => (int)$r['id'],
            'current' => $mine !== '' && hash_equals((string)$r['token_hash'], $mine),
            'ip'      => $r['ip'] !== null ? (string)$r['ip'] : null,
            'device'  => userAgentName((string)$r['ua']),
            'first'   => dbInstant($r['first_at']),
            'last'    => dbInstant($r['last_at']),
            'expires' => dbInstant($r['expires_at']),
        ];
    }
    return $out;
}

function userSignOutOthers(PDO $db, int $userId, bool $keepCurrent = true): int
{
    $keepHash = '';
    $raw = strInput($_COOKIE, USER_REMEMBER_COOKIE);
    if ($keepCurrent && $raw !== '' && preg_match('/^(\d{1,10})\.([a-f0-9]{64})$/', $raw, $m) && (int)$m[1] === $userId) {
        $keepHash = hash('sha256', $m[2]);
    }
    if ($keepHash !== '') {
        $st = $db->prepare("DELETE FROM user_tokens WHERE user_id = ? AND type = 'remember' AND token_hash <> ?");
        $st->execute([$userId, $keepHash]);
    } else {
        $st = $db->prepare("DELETE FROM user_tokens WHERE user_id = ? AND type = 'remember'");
        $st->execute([$userId]);
    }
    $gone = $st->rowCount();
    $now = time();
    if ($keepCurrent && $keepHash === '') unset($_SESSION['user_device']);
    $db->prepare("UPDATE users SET sessions_valid_from = ? WHERE id = ?")->execute([$now, $userId]);
    panelSessionsEnd($db, $userId, $keepCurrent && (int)($_SESSION['admin_via_user'] ?? 0) === $userId ? (int)($_SESSION['panel_row'] ?? 0) : 0);
    if ($keepCurrent && session_status() === PHP_SESSION_ACTIVE && (int)($_SESSION['user_id'] ?? 0) === $userId) {
        $_SESSION['user_login_time'] = $now;
        if ((int)($_SESSION['admin_via_user'] ?? 0) === $userId) $_SESSION['login_time'] = $now;
    }
    if ($keepHash !== '') {
        $st = $db->prepare("SELECT device, first_at, UNIX_TIMESTAMP(expires_at) AS exp FROM user_tokens WHERE user_id = ? AND type = 'remember' AND token_hash = ?");
        $st->execute([$userId, $keepHash]);
        $kept = $st->fetch(PDO::FETCH_ASSOC) ?: [];
        $db->prepare("UPDATE user_tokens SET used_at = NOW() WHERE user_id = ? AND type = 'remember' AND token_hash = ?")->execute([$userId, $keepHash]);
        if ((int)($kept['exp'] ?? 0) > $now) userRememberIssue($db, $userId, (int)$kept['exp'], $kept);
    }
    return $gone;
}

function currentUser(PDO $db): ?array {
    if (!empty($GLOBALS['__current_user_loaded'])) return $GLOBALS['__current_user_cache'];
    $GLOBALS['__current_user_loaded'] = true;
    $GLOBALS['__current_user_cache'] = null;
    if (session_status() !== PHP_SESSION_ACTIVE) return null;
    $u = null;
    if (!empty($_SESSION['user_expires_at']) && time() > (int)$_SESSION['user_expires_at']) {
        userSessionDropKeys();
    }
    if (!empty($_SESSION['user_id'])) {
        $u = userFindById($db, (int)$_SESSION['user_id']);
        if ($u && !userIsActive($u)) { userSessionDropKeys(); $u = null; }
        if ($u && (int)($u['sessions_valid_from'] ?? 0) > (int)($_SESSION['user_login_time'] ?? 0)) {
            userSessionDropKeys();
            $u = null;
        }
        if ($u && !empty($_SESSION['user_device']) && !userDeviceHere($db, (int)$u['id'], (string)$_SESSION['user_device'])) {
            userSessionDropKeys();
            $u = null;
        }
        if ($u && !empty($_SESSION['bridge_identity'])
            && authBridgeSessionEnded($db)) {
            userSessionDropKeys();
            $u = null;
        }
    }
    if ($u === null) $u = userTryRememberLogin($db);
    $GLOBALS['__current_user_cache'] = $u;
    return $u;
}
