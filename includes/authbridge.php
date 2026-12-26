<?php
function authBridgeEnabled(array $cfg): bool {
    return usersEnabled($cfg) && (($cfg['auth_bridge_enabled'] ?? '0') === '1');
}

function authBridgeMayCreate(array $cfg): bool { return ($cfg['auth_bridge_create'] ?? '1') === '1'; }

function authBridgeMergeMode(array $cfg): string {
    $m = (string)($cfg['auth_bridge_merge'] ?? 'none');
    return in_array($m, ['none', 'email_verified'], true) ? $m : 'none';
}

function authBridgeTtl(array $cfg): int { return max(30, min(900, (int)($cfg['auth_bridge_ttl'] ?? 120))); }

function authBridgeReturnUrl(array $cfg): string { return authBridgeSafeUrl((string)($cfg['auth_bridge_return_url'] ?? '')); }

function authBridgeLoginUrl(array $cfg): string { return authBridgeSafeUrl((string)($cfg['auth_bridge_login_url'] ?? '')); }

function authBridgeLogoutBoth(array $cfg): bool { return ($cfg['auth_bridge_logout'] ?? '1') === '1'; }

function authBridgeSafeUrl(string $url): string {
    return safeHttpUrl($url, 500);
}

function authIdentityFind(PDO $db, int $clientId, string $externalId): ?array {
    $st = $db->prepare("SELECT * FROM user_identities WHERE client_id = ? AND external_id = ? LIMIT 1");
    $st->execute([$clientId, $externalId]);
    return $st->fetch(PDO::FETCH_ASSOC) ?: null;
}

function authIdentitiesForUser(PDO $db, int $userId): array {
    $st = $db->prepare("SELECT * FROM user_identities WHERE user_id = ? ORDER BY created_at ASC");
    $st->execute([$userId]);
    return $st->fetchAll(PDO::FETCH_ASSOC) ?: [];
}

function authIdentityLabel(PDO $db, int $userId): string {
    $rows = authIdentitiesForUser($db, $userId);
    $names = [];
    foreach ($rows as $r) {
        $n = trim((string)($r['provider'] ?? ''));
        if ($n !== '' && !in_array($n, $names, true)) $names[] = $n;
    }
    return implode(', ', $names);
}

function authIdentityLink(PDO $db, int $userId, array $client, array $ext): array {
    $st = $db->prepare("INSERT INTO user_identities
            (user_id, client_id, provider, external_id, external_name, external_email, last_login_at)
            VALUES (?, ?, ?, ?, ?, ?, NOW())
        ON DUPLICATE KEY UPDATE external_name = VALUES(external_name),
                                external_email = VALUES(external_email),
                                provider = VALUES(provider),
                                last_login_at = NOW()");
    $st->execute([
        $userId, (int)$client['id'], mb_substr((string)($client['label'] ?? ''), 0, 64),
        (string)$ext['external_id'],
        isset($ext['name']) && $ext['name'] !== '' ? mb_substr((string)$ext['name'], 0, 191) : null,
        isset($ext['email']) && $ext['email'] !== '' ? mb_substr((string)$ext['email'], 0, 191) : null,
    ]);
    return authIdentityFind($db, (int)$client['id'], (string)$ext['external_id']) ?? [];
}

function authIdentityMarkLogout(PDO $db, int $identityId): void {
    $db->prepare("UPDATE user_identities SET logout_at = NOW() WHERE id = ?")->execute([$identityId]);
}

function authIdentityMarkLeft(PDO $db, int $identityId): void {
    $db->prepare("UPDATE user_identities SET left_at = NOW() WHERE id = ?")->execute([$identityId]);
}

function authIdentityTell(PDO $db, array $cfg, array $user, string $provider, bool $linked, string $by = 'partner'): void {
    $lang = recipientLang($cfg, $user);
    $what = $linked ? 'linked' : 'unlinked';
    userNotify($db, (int)$user['id'], 'account', langFor($lang, 'notify.bridge_' . $what, ['name' => $provider]), langFor($lang, 'notify.bridge_' . $what . '_body', ['name' => $provider]));
    userAlert($db, $cfg, $user, $what, ['name' => $provider], $by);
}

function authIdentityUnlink(PDO $db, array $identity): void {
    $db->prepare("DELETE FROM user_identities WHERE id = ?")->execute([(int)$identity['id']]);
    $db->prepare("UPDATE auth_handoffs SET used_at = NOW() WHERE user_id = ? AND client_id = ? AND used_at IS NULL")
       ->execute([(int)$identity['user_id'], (int)$identity['client_id']]);
}

function authBridgeJustArrived(): bool {
    return !empty($_SESSION['bridge_identity']) && time() - (int)($_SESSION['bridge_login_at'] ?? 0) <= 600;
}

function authBridgeUsername(PDO $db, array $cfg, string $preferred, string $externalId): string {
    $base = preg_replace('/[^A-Za-z0-9_.-]/', '', $preferred);
    $base = trim((string)$base, '.-_');
    if (strlen($base) < 3) $base = 'user' . preg_replace('/[^A-Za-z0-9]/', '', substr($externalId, 0, 12));
    if (strlen($base) < 3) $base = 'user';
    return userFreeNames($db, $cfg, substr($base, 0, 28), 1)[0] ?? substr($base, 0, 24) . bin2hex(random_bytes(3));
}

function authHandoffMint(PDO $db, int $userId, int $clientId, string $direction, int $ttl, string $ip = ''): string {
    $token = bin2hex(random_bytes(32));
    $db->prepare("INSERT INTO auth_handoffs (token_hash, user_id, client_id, direction, expires_at, created_ip)
                  VALUES (?, ?, ?, ?, DATE_ADD(NOW(), INTERVAL ? SECOND), ?)")
       ->execute([hash('sha256', $token), $userId, $clientId, $direction === 'out' ? 'out' : 'in',
                  max(30, $ttl), $ip !== '' ? substr($ip, 0, 45) : null]);
    return $token;
}

function authHandoffLook(PDO $db, string $token, string $direction): ?array {
    if (!preg_match('/^[0-9a-f]{64}$/', $token)) return null;
    $st = $db->prepare("SELECT * FROM auth_handoffs WHERE token_hash = ? AND direction = ? AND used_at IS NULL AND expires_at > NOW()");
    $st->execute([hash('sha256', $token), $direction === 'out' ? 'out' : 'in']);
    return $st->fetch(PDO::FETCH_ASSOC) ?: null;
}

function authHandoffRedeem(PDO $db, string $token, string $direction): ?array {
    if (authHandoffLook($db, $token, $direction) === null) return null;
    $hash = hash('sha256', $token);
    $st = $db->prepare("UPDATE auth_handoffs SET used_at = NOW()
                         WHERE token_hash = ? AND direction = ? AND used_at IS NULL AND expires_at > NOW()");
    $st->execute([$hash, $direction === 'out' ? 'out' : 'in']);
    if ($st->rowCount() !== 1) return null;
    $sel = $db->prepare("SELECT * FROM auth_handoffs WHERE token_hash = ? LIMIT 1");
    $sel->execute([$hash]);
    return $sel->fetch(PDO::FETCH_ASSOC) ?: null;
}

function authHandoffPrune(PDO $db, ?int $now = null, int $limit = 5000): int {
    $st = $db->prepare("DELETE FROM auth_handoffs
                         WHERE expires_at < DATE_SUB(COALESCE(FROM_UNIXTIME(?), NOW()), INTERVAL 1 HOUR)
                            OR (used_at IS NOT NULL AND used_at < DATE_SUB(COALESCE(FROM_UNIXTIME(?), NOW()), INTERVAL 1 HOUR))
                         LIMIT " . max(1, $limit));
    $st->execute([$now, $now]);
    return $st->rowCount();
}

function authBridgeResolve(PDO $db, array $cfg, array $client, array $ext): array {
    if (!usersEnabled($cfg)) return ['error' => 'users_off'];
    if (!authBridgeEnabled($cfg)) return ['error' => 'bridge_off'];
    if (safeHttpUrl((string)($cfg['site_url'] ?? '')) === '') return ['error' => 'bridge_needs_site_url'];
    $externalId = trim((string)($ext['external_id'] ?? ''));
    if ($externalId === '' || strlen($externalId) > 191) return ['error' => 'invalid_external_id'];
    $ext['external_id'] = $externalId;
    $email = trim((string)($ext['email'] ?? ''));
    $name = trim((string)($ext['name'] ?? ''));

    $identity = authIdentityFind($db, (int)$client['id'], $externalId);
    if ($identity) {
        $user = userFindById($db, (int)$identity['user_id']);
        if (!$user) return ['error' => 'no_account'];
        if (!userIsActive($user)) return ['error' => 'account_suspended'];
        $identity = authIdentityLink($db, (int)$user['id'], $client, $ext);
        return ['user' => $user, 'identity' => $identity, 'created' => false, 'merged' => false];
    }

    if ($email !== '' && authBridgeMergeMode($cfg) === 'email_verified' && userValidEmail($email)) {
        $st = $db->prepare("SELECT * FROM users WHERE email = ? AND email_verified = 1 LIMIT 1");
        $st->execute([$email]);
        $cand = $st->fetch(PDO::FETCH_ASSOC) ?: null;
        if ($cand) {
            if (!userIsActive($cand)) return ['error' => 'account_suspended'];
            if (authBridgeTooImportant($db, $cfg, $cand)) return ['error' => 'account_opens_panel'];
            $ex = $db->prepare("SELECT 1 FROM user_identities WHERE user_id = ? AND client_id = ? LIMIT 1");
            $ex->execute([(int)$cand['id'], (int)$client['id']]);
            if ($ex->fetchColumn()) return ['error' => 'merge_ambiguous'];
            $identity = authIdentityLink($db, (int)$cand['id'], $client, $ext);
            authIdentityTell($db, $cfg, $cand, (string)$client['label'], true);
            auditLog($db, 'auth.bridge.merge', ['target_type' => 'user', 'target_id' => $cand['username'], 'with' => ['site' => $client['label'], 'name' => $cand['username']],
                'detail' => ['client_id' => (int)$client['id'], 'external_id' => $externalId, 'matched_on' => 'email_verified']]);
            return ['user' => $cand, 'identity' => $identity, 'created' => false, 'merged' => true];
        }
    }

    if (!authBridgeMayCreate($cfg)) return ['error' => 'no_account'];
    $made = dbOneAtATime($db, 'bridge|' . $client['id'] . '|' . $externalId, function () use ($db, $cfg, $client, $ext, $externalId, $name, $email): array {
        if (authIdentityFind($db, (int)$client['id'], $externalId)) return authBridgeResolve($db, $cfg, $client, $ext) + ['done' => true];
        for ($i = 0; $i < 3; $i++) {
            $username = authBridgeUsername($db, $cfg, $name !== '' ? $name : $externalId, $externalId);
            $r = userCreate($db, $cfg, $username, userValidEmail($email) ? $email : '', bin2hex(random_bytes(24)) . 'aZ9!',
                            getClientIp($cfg), 'bridge:' . $client['label']);
            if (($r['error'] ?? '') !== 'username_taken') break;
        }
        if (isset($r['error'])) return ['error' => 'create_failed:' . $r['error'], 'done' => true];
        $db->prepare("UPDATE users SET pass_set = 0 WHERE id = ?")->execute([(int)$r['user']['id']]);
        return ['user' => $r['user'], 'identity' => authIdentityLink($db, (int)$r['user']['id'], $client, $ext)];
    });
    if (!empty($made['done'])) return array_diff_key($made, ['done' => 1]);
    ['user' => $user, 'identity' => $identity] = $made;
    userVerifySend($db, $cfg, $user);
    auditLog($db, 'auth.bridge.create', ['target_type' => 'user', 'target_id' => $user['username'], 'with' => ['site' => $client['label'], 'name' => $user['username']],
        'detail' => ['client_id' => (int)$client['id'], 'external_id' => $externalId]]);
    return ['user' => $user, 'identity' => $identity, 'created' => true, 'merged' => false];
}

function authBridgeTooImportant(PDO $db, array $cfg, array $user): bool {
    return userIsRootAdmin($user, $cfg) || moderationIsStaff($db, (int)$user['id']);
}

function authBridgeSessionEnded(PDO $db): bool {
    if (empty($_SESSION['bridge_identity']) || empty($_SESSION['bridge_login_at'])) return false;
    $st = $db->prepare("SELECT logout_at IS NOT NULL AND UNIX_TIMESTAMP(logout_at) >= ? AS ended
                          FROM user_identities WHERE id = ? LIMIT 1");
    $st->execute([(int)$_SESSION['bridge_login_at'], (int)$_SESSION['bridge_identity']]);
    $row = $st->fetch(PDO::FETCH_ASSOC);
    if (!$row) return true;
    return (int)$row['ended'] === 1;
}

function authBridgeMarkSession(PDO $db, int $identityId): void {
    $st = $db->prepare("SELECT UNIX_TIMESTAMP(logout_at) FROM user_identities WHERE id = ?");
    $st->execute([$identityId]);
    $_SESSION['bridge_identity'] = $identityId;
    $_SESSION['bridge_login_at'] = max(time(), (int)$st->fetchColumn() + 1);
}

function authBridgeNext(string $raw, string $baseUrl): string {
    $raw = trim($raw);
    if ($raw === '' || $raw[0] !== '/' || str_starts_with($raw, '//') || strlen($raw) > 1000) {
        return $baseUrl;
    }
    if (strpbrk($raw, "\r\n\t\\") !== false) return $baseUrl;
    return $raw;
}

const USER_DOORS = ['login', 'register', 'reset', 'verify', 'emailchange', 'notme', 'deleteaccount', 'unsubscribe'];

function userReturnPath(string $raw): string {
    $path = authBridgeNext($raw, '');
    parse_str((string)parse_url($path, PHP_URL_QUERY), $query);
    return in_array(strInput($query, 'action'), USER_DOORS, true) ? '' : $path;
}

function userDoorUrl(string $baseUrl, string $door = 'login', ?string $next = null): string {
    $next = userReturnPath($next ?? (string)($_SERVER['REQUEST_URI'] ?? ''));
    return $baseUrl . '?action=' . $door . ($next !== '' ? '&next=' . rawurlencode($next) : '');
}

function authBridgeAppendParam(string $url, string $key, string $value): string {
    return $url . (str_contains($url, '?') ? '&' : '?') . rawurlencode($key) . '=' . rawurlencode($value);
}

function authBridgeOutClient(PDO $db, int $userId): ?array {
    $st = $db->prepare("SELECT c.* FROM user_identities i JOIN api_clients c ON c.id = i.client_id
                         WHERE i.user_id = ? AND c.enabled = 1 ORDER BY i.last_login_at DESC LIMIT 1");
    $st->execute([$userId]);
    $row = $st->fetch(PDO::FETCH_ASSOC);
    if ($row) return $row;
    $all = $db->query("SELECT * FROM api_clients WHERE enabled = 1 AND scope IN ('users','all')")->fetchAll(PDO::FETCH_ASSOC);
    return count($all) === 1 ? $all[0] : null;
}

function authBridgeProviderName(PDO $db, array $cfg): string {
    $all = $db->query("SELECT label FROM api_clients WHERE enabled = 1 AND scope IN ('users','all')")->fetchAll(PDO::FETCH_ASSOC);
    if (count($all) === 1) {
        $l = trim((string)$all[0]['label']);
        if ($l !== '') return $l;
    }
    return __('bridge.provider_default');
}

function authBridgeHandleRoute(PDO $db, array $cfg, string $action, string $baseUrl): ?array {
    if ($action !== 'bridge' && $action !== 'bridge_out') return null;
    $home = rtrim($baseUrl, '/') . '/';
    if (!authBridgeEnabled($cfg)) { header('Location: ' . $home, true, 302); exit; }

    if ($action === 'bridge') {
        $token = strInput($_GET, 'token');
        $row = authHandoffLook($db, $token, 'in');
        $user = $row ? userFindById($db, (int)$row['user_id']) : null;
        $me = $user ? currentUser($db) : null;
        if ($me && (int)$me['id'] !== (int)$user['id'] && userIsActive($user)
            && !($_SERVER['REQUEST_METHOD'] === 'POST' && verifyCsrfToken($_POST['csrf_token'] ?? null))) {
            return ['me' => $me, 'them' => $user];
        }
        if (!$user || !userIsActive($user) || !authHandoffRedeem($db, $token, 'in')) {
            header('Location: ' . authBridgeAppendParam($home . '?action=login', 'bridge', 'failed'), true, 302);
            exit;
        }
        if ($me && (int)$me['id'] !== (int)$user['id']) userSessionLogout($db);
        $st = $db->prepare("SELECT * FROM user_identities WHERE user_id = ? AND client_id = ? LIMIT 1");
        $st->execute([(int)$user['id'], (int)$row['client_id']]);
        $identity = $st->fetch(PDO::FETCH_ASSOC) ?: null;

        userSessionStart($db, $user, getClientIp($cfg), null);
        if ($identity) {
            $db->prepare("UPDATE user_identities SET last_login_at = NOW() WHERE id = ?")->execute([(int)$identity['id']]);
            authBridgeMarkSession($db, (int)$identity['id']);
        }
        $st = $db->prepare("SELECT label FROM api_clients WHERE id = ?");
        $st->execute([(int)$row['client_id']]);
        auditLog($db, 'auth.bridge.login', ['target_type' => 'user', 'target_id' => $user['username'], 'with' => ['site' => (string)$st->fetchColumn(), 'name' => $user['username']], 'detail' => ['client_id' => (int)$row['client_id']]]);
        header('Location: ' . authBridgeNext(strInput($_GET, 'next'), $home), true, 302);
        exit;
    }

    $me = currentUser($db);
    $return = authBridgeReturnUrl($cfg);
    if (!$me || $return === '') { header('Location: ' . $home, true, 302); exit; }
    $client = authBridgeOutClient($db, (int)$me['id']);
    if (!$client) { header('Location: ' . $home, true, 302); exit; }
    $token = authHandoffMint($db, (int)$me['id'], (int)$client['id'], 'out', authBridgeTtl($cfg), getClientIp($cfg));
    authHandoffPrune($db);
    header('Location: ' . authBridgeAppendParam($return, 'thx_token', $token), true, 302);
    exit;
}
