<?php

const USER_RESET_TTL_MIN   = 120;
const USER_VERIFY_TTL_H    = 72;
const USER_ECHANGE_TTL_H   = 24;
const USER_ECHANGE_AGAIN   = 600;

function usersEnabled(array $cfg): bool { return (($cfg['users_enabled'] ?? '0') === '1'); }
function userEmailVerifyRequired(array $cfg): bool { return usersEnabled($cfg) && (($cfg['users_require_email_verify'] ?? '1') === '1'); }
function userEmailChangeCooldownDays(array $cfg): int { return max(0, min(365, (int)($cfg['users_email_change_cooldown_days'] ?? 30))); }
function usersRegistrationEnabled(array $cfg): bool { return usersEnabled($cfg) && (($cfg['users_registration_enabled'] ?? '1') === '1'); }
function usersLinksVisible(array $cfg): bool { return usersEnabled($cfg) && (($cfg['users_links_visible'] ?? '1') === '1'); }
function usersDefaultGroupSlug(array $cfg): string { return trim((string)($cfg['users_default_group'] ?? 'member')) ?: 'member'; }

function siteLiveSeconds(array $cfg): int {
    $v = (int)($cfg['site_live_seconds'] ?? 60);
    return $v <= 0 ? 0 : max(10, min(300, $v));
}

function userValidUsername(string $u): bool { return (bool)preg_match('/^[A-Za-z0-9_.-]{3,32}$/', $u); }

const USER_RESERVED_NAMES = ['admin', 'administrator', 'moderator', 'support', 'system', 'root', 'guest'];

function userReservedNames(array $cfg): array {
    $names = preg_split('/[\s,;]+/', strtolower((string)($cfg['users_reserved_names'] ?? implode("\n", USER_RESERVED_NAMES))), -1, PREG_SPLIT_NO_EMPTY);
    $names[] = strtolower(trim((string)($cfg['admin_username'] ?? '')));
    return array_values(array_unique(array_filter($names)));
}

function userNameReserved(array $cfg, string $name): bool { return in_array(strtolower(trim($name)), userReservedNames($cfg), true); }
function userValidEmail(string $e): bool { return $e !== '' && strlen($e) <= 190 && filter_var($e, FILTER_VALIDATE_EMAIL) !== false; }

function userFindById(PDO $db, int $id): ?array {
    if ($id <= 0) return null;
    $st = $db->prepare("SELECT * FROM users WHERE id = ?");
    $st->execute([$id]);
    $u = $st->fetch(PDO::FETCH_ASSOC);
    return $u ?: null;
}

function userFindByLogin(PDO $db, string $login): ?array {
    $login = trim($login);
    if ($login === '' || strlen($login) > 190) return null;
    $st = $db->prepare("SELECT * FROM users WHERE username = ? OR (email IS NOT NULL AND email = ?) LIMIT 1");
    $st->execute([$login, $login]);
    $u = $st->fetch(PDO::FETCH_ASSOC);
    return $u ?: null;
}

function userIdByName(PDO $db, string $name): int {
    $st = $db->prepare("SELECT id FROM users WHERE username = ?");
    $st->execute([$name]);
    return (int)$st->fetchColumn();
}

function userFreeNames(PDO $db, array $cfg, string $base, int $n): array {
    $out = [];
    for ($i = 1; $i <= 200 && count($out) < $n; $i++) {
        $try = $i === 1 ? substr($base, 0, 32) : substr($base, 0, 32 - strlen((string)$i)) . $i;
        if (userValidUsername($try) && !userNameReserved($cfg, $try) && !userIdByName($db, $try)) $out[] = $try;
    }
    return $out;
}

function userCreateProblem(PDO $db, array $cfg, string $username, string $email, string $password): ?string {
    if (!userValidUsername($username)) return 'invalid_username';
    if ($email !== '' && !userValidEmail($email)) return 'invalid_email';
    if (passwordIssues($password, $cfg, [$username, $email])) return 'weak_password';
    if (userNameReserved($cfg, $username) || userIdByName($db, $username)) return 'username_taken';
    $st = $db->prepare("SELECT 1 FROM users WHERE email = ?");
    $st->execute([$email !== '' ? $email : null]);
    return $st->fetchColumn() ? 'email_taken' : null;
}

function userCreate(PDO $db, array $cfg, string $username, string $email, string $password, string $ip = '', string $grantedBy = 'registration',
                    bool $byOwner = false): array {
    $username = trim($username);
    $email = trim($email);
    $problem = userCreateProblem($db, ($byOwner ? ['users_reserved_names' => ''] : []) + $cfg, $username, $email, $password);
    if ($problem !== null) return ['error' => $problem];
    $hash = password_hash($password, PASSWORD_DEFAULT);
    try {
        $st = $db->prepare("INSERT INTO users (username, email, pass_hash, created_ip) VALUES (?, ?, ?, ?)");
        $st->execute([$username, $email !== '' ? $email : null, $hash, $ip !== '' ? $ip : null]);
    } catch (PDOException $e) {
        if ((int)$e->errorInfo[1] === 1062) {
            return ['error' => userIdByName($db, $username) ? 'username_taken' : 'email_taken'];
        }
        throw $e;
    }
    $id = (int)$db->lastInsertId();
    $slugs = [usersDefaultGroupSlug($cfg)];
    $groups = $db->query("SELECT id, slug FROM user_groups WHERE is_default = 1")->fetchAll(PDO::FETCH_ASSOC);
    foreach ($groups as $g) $slugs[] = $g['slug'];
    foreach (array_unique($slugs) as $slug) {
        if ($slug === 'guest') continue;
        $g = userGroupBySlug($db, $slug);
        if ($g && !userGroupOpensPanel($g)) userGrantGroup($db, $id, (int)$g['id'], null, $grantedBy, 'default group', false);
    }
    userSyncVerifiedGroup($db, $id, $cfg);
    return ['user' => userFindById($db, $id)];
}

function userIsActive(array $u): bool {
    $status = (string)($u['status'] ?? '');
    if ($status === 'active') return true;
    if ($status !== 'banned') return false;
    $until = $u['banned_until'] ?? null;
    return $until !== null && (string)$until !== '' && strtotime((string)$until) <= time();
}

function userPasswordStore(PDO $db, int $userId, string $password): void {
    $db->prepare("UPDATE users SET pass_hash = ?, pass_set = 1 WHERE id = ?")->execute([password_hash($password, PASSWORD_DEFAULT), $userId]);
}

function userActiveSql(string $alias = 'u'): string {
    return "($alias.status = 'active' OR ($alias.status = 'banned' AND $alias.banned_until <= NOW()))";
}

function userAuthenticate(PDO $db, string $login, string $password): ?array {
    $u = userFindByLogin($db, $login);
    $hash = (string)($u['pass_hash'] ?? '');
    $cost = (int)(password_get_info($hash)['options']['cost'] ?? 0);
    if ($u && password_verify($password, $hash)) {
        if ($cost < PASSWORD_BCRYPT_DEFAULT_COST) {
            $db->prepare("UPDATE users SET pass_hash = ? WHERE id = ? AND pass_hash = ?")->execute([password_hash($password, PASSWORD_DEFAULT), (int)$u['id'], $hash]);
        }
        return $u;
    }
    for ($c = max(4, $cost); $c < PASSWORD_BCRYPT_DEFAULT_COST; $c++) password_hash('nobody', PASSWORD_BCRYPT, ['cost' => $c]);
    return null;
}

function userLiftExpiredPunishments(PDO $db): array {
    $out = ['unbanned' => 0, 'unmuted' => 0];
    try {
        $st = $db->prepare("UPDATE users SET status = 'active', banned_until = NULL
                             WHERE status = 'banned' AND banned_until IS NOT NULL AND banned_until < NOW() LIMIT 500");
        $st->execute();
        $out['unbanned'] = $st->rowCount();
        $st2 = $db->prepare("UPDATE users SET pm_muted_until = NULL
                              WHERE pm_muted_until IS NOT NULL AND pm_muted_until < NOW() LIMIT 500");
        $st2->execute();
        $out['unmuted'] = $st2->rowCount();
    } catch (\Throwable $e) {}
    return $out;
}

function userIpShort(?string $ip): string {
    $ip = trim((string)$ip);
    if ($ip === '') return '';
    $bin = @inet_pton($ip);
    if ($bin === false) return '—';
    if (strlen($bin) === 16 && substr($bin, 0, 12) === str_repeat("\0", 10) . "\xff\xff") $bin = substr($bin, 12);
    if (strlen($bin) === 4) return (string)inet_ntop(substr($bin, 0, 3) . "\0") . '/24';
    return (string)inet_ntop(substr($bin, 0, 6) . str_repeat("\0", 10)) . '/48';
}

function whitelistRowForStaff(array $row, bool $full): array {
    if ($full) return $row;
    $row['ip'] = userIpShort($row['ip'] ?? '');
    unset($row['ip_bucket'], $row['submitter_id']);
    return $row;
}

function userEmailDomainList(string $raw): array {
    $out = [];
    foreach (preg_split('/[\s,;]+/', mb_strtolower($raw)) ?: [] as $d) {
        $d = trim($d, " \t.@*");
        if ($d !== '' && preg_match('/^(?:[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?\.)+[a-z0-9-]{2,63}$/', $d)) $out[$d] = true;
    }
    return array_keys($out);
}

function userEmailDomainCheck(array $cfg, string $email): ?string {
    $at = strrpos($email, '@');
    if ($at === false) return null;
    $domain = rtrim(mb_strtolower(trim(substr($email, $at + 1))), '.');
    if ($domain === '') return null;
    $hit = static function (array $list) use ($domain): bool {
        foreach ($list as $d) if ($domain === $d || str_ends_with($domain, '.' . $d)) return true;
        return false;
    };
    if (($cfg['users_email_deny_enabled'] ?? '0') === '1' && $hit(userEmailDomainList((string)($cfg['users_email_deny'] ?? '')))) {
        return 'email_domain_blocked';
    }
    if (($cfg['users_email_allow_enabled'] ?? '0') === '1') {
        $allow = userEmailDomainList((string)($cfg['users_email_allow'] ?? ''));
        if ($allow && !$hit($allow)) return 'email_domain_not_allowed';
    }
    return null;
}

function ownerAccount(PDO $db, array $cfg): ?array { return userFindById($db, (int)($cfg['owner_user_id'] ?? 0)); }

function ownerToTell(PDO $db, array $cfg): array {
    require_once __DIR__ . '/digest.php';
    $owner = ownerAccount($db, $cfg) ?? [];
    if (trim((string)($owner['email'] ?? '')) === '') $owner['email'] = digestAddress($cfg);
    return $owner;
}

function ownerAccountProblem(PDO $db, array $cfg): string {
    if (ownerAccount($db, $cfg) !== null) return '';
    $name = trim((string)($cfg['admin_username'] ?? ''));
    if (!userValidUsername($name)) return 'name';
    return userIdByName($db, $name) ? 'foreign' : 'missing';
}

function ownerAccountEnsure(PDO $db, array $cfg, string $hash, string $grantedBy): int {
    $id = (int)(ownerAccount($db, $cfg)['id'] ?? 0);
    if ($id === 0) {
        $name = trim((string)($cfg['admin_username'] ?? ''));
        if (!userValidUsername($name)) return 0;
        $id = userIdByName($db, $name);
        if ($id > 0 && !userIsAdminGroup($db, $id)) {
            error_log('[owner] the account "' . $name . '" (#' . $id . ') has the name of the panel\'s sign-in and is not the owner\'s: it was given nothing. '
                      . 'Change the name of the sign-in in Settings.');
            return 0;
        }
        if ($id === 0) {
            if ($hash === '') return 0;
            $mail = trim((string)($cfg['site_email'] ?? ''));
            $free = $db->prepare("SELECT 1 FROM users WHERE email = ?");
            $free->execute([$mail]);
            if (!userValidEmail($mail) || $free->fetchColumn()) $mail = '';
            $db->prepare("INSERT INTO users (username, email, pass_hash, email_verified) VALUES (?, ?, ?, ?)")
               ->execute([$name, $mail !== '' ? $mail : null, $hash, $mail !== '' ? 1 : 0]);
            $id = (int)$db->lastInsertId();
        }
        $db->prepare("INSERT INTO settings (`key`, `value`) VALUES ('owner_user_id', ?) ON DUPLICATE KEY UPDATE `value` = VALUES(`value`)")->execute([(string)$id]);
    }
    $db->prepare("INSERT IGNORE INTO user_group_members (user_id, group_id, granted_by, note)
                  SELECT ?, id, ?, 'panel admin' FROM user_groups WHERE slug = 'admin'")->execute([$id, $grantedBy]);
    userPermissionsForget($id);
    return $id;
}

function panelCredentialsSave(PDO $db, array $cfg, ?string $name, ?string $password): void {
    $file = dirname(__DIR__) . '/config/hash.txt';
    $was = (string)@file_get_contents($file);
    $hash = $password !== null ? password_hash($password, PASSWORD_BCRYPT) : null;
    $waiting = $hash !== null ? $file . '.tmp.' . getmypid() : null;
    $placed = false;
    try {
        if ($waiting !== null) {
            if (@file_put_contents($waiting, $hash) !== strlen($hash)) throw new RuntimeException('config/hash.txt cannot be written');
            @chmod($waiting, is_file($file) ? (int)fileperms($file) & 0777 : 0600);
            @chgrp($waiting, (int)@filegroup($file));
        }
        $db->beginTransaction();
        if ($name !== null) {
            setSettings($db, ['admin_username' => $name]);
            $cfg['admin_username'] = $name;
        }
        $owner = ownerAccountEnsure($db, $cfg, $hash ?? trim($was), 'panel');
        if ($owner > 0 && $name !== null) $db->prepare("UPDATE users SET username = ? WHERE id = ?")->execute([$name, $owner]);
        if ($owner > 0 && $hash !== null) $db->prepare("UPDATE users SET pass_hash = ?, sessions_valid_from = ? WHERE id = ?")->execute([$hash, time(), $owner]);
        if ($waiting !== null && !($placed = @rename($waiting, $file))) throw new RuntimeException('config/hash.txt cannot be replaced');
        $db->commit();
    } catch (\Throwable $e) {
        if ($db->inTransaction()) $db->rollBack();
        if ($placed) @file_put_contents($file, $was, LOCK_EX);
        elseif ($waiting !== null) @unlink($waiting);
        throw $e;
    } finally {
        getSettings($db, true);
    }
}

function userTokenIssue(PDO $db, int $userId, string $type, int $seconds, bool $replaces = true, ?string $data = null): string {
    $token = bin2hex(random_bytes(32));
    if ($replaces) $db->prepare("DELETE FROM user_tokens WHERE type = ? AND user_id = ?")->execute([$type, $userId]);
    $db->prepare("INSERT INTO user_tokens (user_id, type, token_hash, expires_at, data) VALUES (?, ?, ?, NOW() + INTERVAL ? SECOND, ?)")
       ->execute([$userId, $type, hash('sha256', $token), $seconds, $data]);
    return $token;
}

function userResetCreate(PDO $db, int $userId): string { return userTokenIssue($db, $userId, 'reset', USER_RESET_TTL_MIN * 60); }

function userResetSend(PDO $db, array $cfg, ?array $u): bool {
    if (!$u || !userIsActive($u) || trim((string)($u['email'] ?? '')) === '') return false;
    $reset = userResetCreate($db, (int)$u['id']);
    $link = mailAbsoluteUrl($cfg, '?action=reset&token=' . $reset);
    $lang = recipientLang($cfg, $u);
    userNotifyMail($db, $cfg, $u, langFor($lang, 'mail.reset_subject', ['site' => $cfg['site_name'] ?? 'Tracker']),
        langFor($lang, 'mail.reset_body', ['minutes' => USER_RESET_TTL_MIN]) . "\n" . langFor($lang, 'mail.reset_ignore'),
        ['title' => langFor($lang, 'mail.reset_title'), 'action_url' => $link, 'action_label' => langFor($lang, 'mail.reset_button'),
         'transactional' => true, 'lang' => $lang]);
    return true;
}

function userResetConsume(PDO $db, string $token, bool $burn): ?int {
    if (!preg_match('/^[a-f0-9]{64}$/', $token)) return null;
    $st = $db->prepare("SELECT id, user_id FROM user_tokens WHERE type = 'reset' AND token_hash = ? AND expires_at >= NOW() AND used_at IS NULL");
    $st->execute([hash('sha256', $token)]);
    $row = $st->fetch(PDO::FETCH_ASSOC);
    if (!$row) return null;
    if ($burn) $db->prepare("UPDATE user_tokens SET used_at = NOW() WHERE id = ?")->execute([(int)$row['id']]);
    return (int)$row['user_id'];
}

function userVerifyCreate(PDO $db, int $userId): string { return userTokenIssue($db, $userId, 'verify', USER_VERIFY_TTL_H * 3600); }

function userLinkLook(PDO $db, array $types, string $token): ?array {
    if (!preg_match('/^[a-f0-9]{64}$/', $token)) return null;
    $in = implode(', ', array_fill(0, count($types), '?'));
    $st = $db->prepare("SELECT id, user_id, type, used_at IS NOT NULL AS spent FROM user_tokens
                         WHERE type IN ($in) AND token_hash = ? AND expires_at >= NOW()");
    $st->execute([...$types, hash('sha256', $token)]);
    return $st->fetch(PDO::FETCH_ASSOC) ?: null;
}

function userVerifyLook(PDO $db, string $token): array {
    $row = userLinkLook($db, ['verify'], $token);
    $u = $row ? userFindById($db, (int)$row['user_id']) : null;
    if ($u === null || trim((string)$u['email']) === '') return ['state' => 'invalid', 'user' => null];
    if ((int)$u['email_verified'] === 1) return ['state' => 'done', 'user' => $u];
    return ['state' => $row['spent'] ? 'invalid' : 'ready', 'user' => $u];
}

function userVerifyConsume(PDO $db, string $token): ?int {
    $row = userLinkLook($db, ['verify'], $token);
    if ($row === null || $row['spent']) return null;
    $db->prepare("UPDATE user_tokens SET used_at = NOW() WHERE id = ?")->execute([(int)$row['id']]);
    $db->prepare("UPDATE users SET email_verified = 1 WHERE id = ? AND email <> ''")->execute([(int)$row['user_id']]);
    userSyncVerifiedGroup($db, (int)$row['user_id']);
    userPermissionsForget((int)$row['user_id']);
    return (int)$row['user_id'];
}

function userVerifySend(PDO $db, array $cfg, array $user): string {
    $email = trim((string)($user['email'] ?? ''));
    if ($email === '') return 'no_address';
    if (!accountMailAllow($cfg, (int)$user['id'], $email, false)) return 'limit';
    $token = userVerifyCreate($db, (int)$user['id']);
    $link = mailAbsoluteUrl($cfg, '?action=verify&token=' . $token);
    $site = $cfg['site_name'] ?? 'Tracker';
    $lang = recipientLang($cfg, $user);
    $say = langFor($lang, 'mail.verify_body', ['site' => $site, 'hours' => USER_VERIFY_TTL_H]);
    $text = langFor($lang, 'mail.hello', ['name' => $user['username']]) . "\n\n" . $say . "\n\n" . $link;
    try {
        $html = buildEmailHtml(['title' => langFor($lang, 'mail.verify_title'),
            'greeting' => langFor($lang, 'mail.hello', ['name' => sanitize($user['username'])]),
            'body' => langFor($lang, 'mail.verify_body', ['site' => sanitize($site), 'hours' => USER_VERIFY_TTL_H]),
            'action_url' => $link, 'action_label' => langFor($lang, 'mail.verify_button'),
            'details' => [], 'unsubscribe_url' => '', 'lang' => $lang], $cfg);
        if (@sendEmail($email, langFor($lang, 'mail.verify_subject', ['site' => $site]), $text, $html, $cfg, '')) return 'sent';
    } catch (\Throwable $e) {
        error_log('[mail] ' . $e->getMessage());
    }
    $db->prepare("DELETE FROM user_tokens WHERE type = 'verify' AND token_hash = ?")->execute([hash('sha256', $token)]);
    return 'failed';
}

function userVerifyPending(PDO $db, int $userId): bool {
    $st = $db->prepare("SELECT 1 FROM user_tokens WHERE type = 'verify' AND user_id = ? AND used_at IS NULL AND expires_at >= NOW() LIMIT 1");
    $st->execute([$userId]);
    return (bool)$st->fetchColumn();
}

function userEmailChangeState(PDO $db, array $user): ?array {
    if (($user['pending_email'] ?? null) === null) return null;
    $st = $db->prepare("SELECT type FROM user_tokens WHERE user_id = ? AND type IN ('echange_old','echange_new') AND expires_at >= NOW() AND used_at IS NULL ORDER BY id DESC LIMIT 1");
    $st->execute([(int)$user['id']]);
    $type = $st->fetchColumn();
    if (!$type) return null;
    return ['pending_email' => (string)$user['pending_email'], 'stage' => $type === 'echange_old' ? 'old' : 'new'];
}

function userEmailChangeCancel(PDO $db, int $userId): void {
    $db->prepare("UPDATE users SET pending_email = NULL WHERE id = ?")->execute([$userId]);
    $db->prepare("DELETE FROM user_tokens WHERE user_id = ? AND type IN ('echange_old','echange_new')")->execute([$userId]);
}

function userCredentialsChanged(PDO $db, int $userId, bool $keepEmailChange = false): void {
    if (!$keepEmailChange) userEmailChangeCancel($db, $userId);
    $db->prepare("DELETE FROM user_tokens WHERE user_id = ? AND type IN ('reset', 'delete')")->execute([$userId]);
    accountDeleteCancel($db, $userId);
}

function userSetTimezone(PDO $db, int $userId, string $tz): bool {
    $tz = trim($tz);
    if ($userId <= 0 || ($tz !== '' && !tzValidName($tz))) return false;
    $db->prepare("UPDATE users SET timezone = ? WHERE id = ?")->execute([$tz === '' ? null : $tz, $userId]);
    return true;
}

function userEmailChangeStart(PDO $db, array $cfg, array $user, string $newEmail): array {
    $id = (int)$user['id'];
    $newEmail = trim($newEmail);
    if ($newEmail !== '' && !userValidEmail($newEmail)) return ['error' => 'invalid_email'];
    $old = trim((string)($user['email'] ?? ''));
    if ($newEmail === $old) return ['error' => 'same_email'];
    $confirmed = $old !== '' && (int)$user['email_verified'] === 1;
    $days = userEmailChangeCooldownDays($cfg);
    if ($confirmed && $days > 0 && !empty($user['email_changed_at'])) {
        $until = strtotime((string)$user['email_changed_at']) + $days * 86400;
        if (time() < $until) return ['error' => 'cooldown', 'until' => $until];
    }
    if ($newEmail !== '') {
        if (!rateLimitPeek('email_taken', 'u' . $id, 5, 86400)) return ['error' => 'taken_limit'];
        $dup = $db->prepare("SELECT 1 FROM users WHERE email = ? AND id <> ?");
        $dup->execute([$newEmail, $id]);
        if ($dup->fetchColumn()) {
            rateLimitAllow('email_taken', 'u' . $id, 5, 86400);
            return ['error' => 'email_taken'];
        }
    }
    if (!$confirmed) {
        if ($newEmail !== '' && !accountMailAllow($cfg, $id, $newEmail, false, false)) return ['error' => 'mail_limit'];
        try {
            $db->prepare("UPDATE users SET email = ?, email_verified = 0, pending_email = NULL WHERE id = ?")->execute([$newEmail === '' ? null : $newEmail, $id]);
        } catch (PDOException $e) {
            return ['error' => 'email_taken'];
        }
        mailChoicesMove($db, $old, $newEmail);
        $db->prepare("DELETE FROM user_tokens WHERE user_id = ? AND type IN ('verify','reset','echange_old','echange_new')")->execute([$id]);
        userSyncVerifiedGroup($db, $id);
        return ['stage' => 'done_direct'];
    }
    if (($user['pending_email'] ?? null) === $newEmail) {
        $st = $db->prepare("SELECT type FROM user_tokens WHERE user_id = ? AND type IN ('echange_old','echange_new') AND used_at IS NULL
                              AND created_at >= NOW() - INTERVAL " . USER_ECHANGE_AGAIN . " SECOND ORDER BY id DESC LIMIT 1");
        $st->execute([$id]);
        if ($type = $st->fetchColumn()) return ['stage' => $type === 'echange_old' ? 'old' : 'new', 'again' => true];
    }
    if (!accountMailAllow($cfg, $id, $old, true)) return ['error' => 'mail_limit'];
    $db->prepare("UPDATE users SET pending_email = ? WHERE id = ?")->execute([$newEmail, $id]);
    $db->prepare("DELETE FROM user_tokens WHERE user_id = ? AND type IN ('echange_old','echange_new')")->execute([$id]);
    $lang = recipientLang($cfg, $user);
    $sent = userNotifyMail($db, $cfg, $user, langFor($lang, 'mail.echange_subject', ['site' => $cfg['site_name'] ?? 'Tracker']),
        ($newEmail === '' ? langFor($lang, 'mail.echange_body_removal') : langFor($lang, 'mail.echange_body_to', ['email' => $newEmail]))
        . "\n" . langFor($lang, 'mail.echange_step1', ['hours' => USER_ECHANGE_TTL_H]) . "\n" . langFor($lang, 'mail.echange_not_you'),
        ['title' => langFor($lang, 'mail.echange_title'), 'action_url' => mailAbsoluteUrl($cfg, '?action=emailchange&token=' . userEmailChangeToken($db, $id, 'echange_old')),
         'action_label' => langFor($lang, 'mail.echange_button'), 'transactional' => true, 'once' => true, 'lang' => $lang]);
    if ($sent !== 'sent') {
        userEmailChangeCancel($db, $id);
        return ['error' => 'mail_failed'];
    }
    return ['stage' => 'old'];
}

function userEmailChangeToken(PDO $db, int $userId, string $type): string { return userTokenIssue($db, $userId, $type, USER_ECHANGE_TTL_H * 3600, false); }

function userEmailChangeLook(PDO $db, string $token): array {
    $row = userLinkLook($db, ['echange_old', 'echange_new'], $token);
    $u = $row ? userFindById($db, (int)$row['user_id']) : null;
    if ($u === null) return ['state' => 'invalid', 'user' => null];
    $pending = $u['pending_email'] ?? null;
    $out = ['user' => $u, 'step' => $row['type'] === 'echange_old' ? 'old' : 'new', 'pending' => (string)$pending];
    if ($row['spent']) return ['state' => $pending === null ? 'done' : ($out['step'] === 'old' ? 'step1_done' : 'invalid')] + $out;
    return ['state' => $pending === null ? 'invalid' : 'ready'] + $out;
}

function userEmailChangeConsume(PDO $db, array $cfg, string $token): array {
    $row = userLinkLook($db, ['echange_old', 'echange_new'], $token);
    $u = $row && !$row['spent'] ? userFindById($db, (int)$row['user_id']) : null;
    if ($u === null || ($u['pending_email'] ?? null) === null) return ['error' => 'invalid'];
    $id = (int)$u['id'];
    $spend = fn() => $db->prepare("UPDATE user_tokens SET used_at = NOW() WHERE id = ?")->execute([(int)$row['id']]);
    $pending = (string)$u['pending_email'];
    $site = $cfg['site_name'] ?? 'Tracker';
    $lang = recipientLang($cfg, $u);
    if ($row['type'] === 'echange_old') {
        if ($pending === '') {
            $spend();
            $db->prepare("UPDATE users SET email = NULL, email_verified = 0, pending_email = NULL, email_changed_at = NOW() WHERE id = ?")->execute([$id]);
            userCredentialsChanged($db, $id, true);
            userSyncVerifiedGroup($db, $id);
            userPermissionsForget($id);
            userNotify($db, $id, 'account', langFor($lang, 'notify.email_removed'), langFor($lang, 'notify.email_removed_body'));
            userAlert($db, $cfg, $u, 'email_removed');
            return ['stage' => 'removed'];
        }
        if (!accountMailAllow($cfg, $id, $pending, false)) return ['error' => 'mail_limit'];
        $sent = userNotifyMail($db, $cfg, array_merge($u, ['email' => $pending]), langFor($lang, 'mail.echange_new_subject', ['site' => $site]),
            langFor($lang, 'mail.echange_new_body') . "\n" . langFor($lang, 'mail.echange_step2', ['hours' => USER_ECHANGE_TTL_H]),
            ['title' => langFor($lang, 'mail.echange_new_title'), 'action_url' => mailAbsoluteUrl($cfg, '?action=emailchange&token=' . userEmailChangeToken($db, $id, 'echange_new')),
             'action_label' => langFor($lang, 'mail.echange_new_button'), 'transactional' => true, 'once' => true, 'lang' => $lang]);
        if ($sent !== 'sent') {
            $db->prepare("DELETE FROM user_tokens WHERE user_id = ? AND type = 'echange_new'")->execute([$id]);
            return ['error' => 'mail_failed'];
        }
        $spend();
        return ['stage' => 'old_ok', 'pending' => $pending];
    }
    try {
        $db->prepare("UPDATE users SET email = ?, email_verified = 1, pending_email = NULL, email_changed_at = NOW() WHERE id = ?")->execute([$pending, $id]);
    } catch (PDOException $e) {
        return ['error' => 'email_taken'];
    }
    $spend();
    mailChoicesMove($db, (string)$u['email'], $pending);
    userCredentialsChanged($db, $id, true);
    userSyncVerifiedGroup($db, $id);
    userPermissionsForget($id);
    userNotify($db, $id, 'account', langFor($lang, 'notify.email_changed'), langFor($lang, 'notify.email_changed_body', ['email' => $pending]));
    userAlert($db, $cfg, $u, 'email', ['email' => $pending]);
    userNotifyMail($db, $cfg, array_merge($u, ['email' => $pending]), langFor($lang, 'mail.echange_done_new_subject', ['site' => $site]),
        langFor($lang, 'mail.echange_done_new_body'),
        ['transactional' => true, 'lang' => $lang]);
    return ['stage' => 'done', 'email' => $pending];
}

const USER_CHANGES_PER_HOUR = 240;
const USER_ASKS_PER_HOUR = 1200;

function userRateSpend(string $action, int $uid, int $perHour = USER_CHANGES_PER_HOUR, int $cost = 1): void {
    if (!rateLimitAllow($action, 'u' . $uid, $perHour, 3600, $cost)) rateLimitRefuse($action, 'u' . $uid, $perHour);
}

function userNotMeLook(PDO $db, array $cfg, string $token): array {
    $row = userLinkLook($db, ['notme'], $token);
    $u = $row ? userFindById($db, (int)$row['user_id']) : null;
    if ($u === null) return ['state' => 'invalid', 'user' => null];
    $st = $db->prepare("SELECT data, created_at FROM user_tokens WHERE id = ?");
    $st->execute([(int)$row['id']]);
    $was = $st->fetch(PDO::FETCH_ASSOC);
    $data = (array)json_decode((string)$was['data'], true);
    $lately = [(int)$u['id'], max(1, userAlertDays($cfg))];
    $st = $db->prepare("SELECT 1 FROM user_twofa WHERE user_id = ? AND enabled = 1 AND confirmed_at >= NOW() - INTERVAL ? DAY");
    $st->execute($lately);
    $twofa = (bool)$st->fetchColumn();
    $st = $db->prepare("SELECT * FROM user_identities WHERE user_id = ? AND created_at >= NOW() - INTERVAL ? DAY");
    $st->execute($lately);
    $email = (string)($data['email'] ?? '');
    return ['state' => $row['spent'] ? 'done' : 'ready', 'user' => $u, 'id' => (int)$row['id'],
            'what' => __(USER_ALERTS[$data['kind'] ?? ''] ?? 'notify.password_changed', (array)($data['with'] ?? [])), 'at' => dbInstant($was['created_at']),
            'email' => strcasecmp($email, trim((string)$u['email'])) === 0 ? '' : $email, 'twofa' => $twofa, 'links' => $st->fetchAll(PDO::FETCH_ASSOC)];
}

function userNotMe(PDO $db, array $cfg, string $token): ?array {
    $look = userNotMeLook($db, $cfg, $token);
    if ($look['state'] !== 'ready') return null;
    $u = $look['user'];
    $id = (int)$u['id'];
    $db->beginTransaction();
    try {
        $spend = $db->prepare("UPDATE user_tokens SET used_at = NOW() WHERE id = ? AND used_at IS NULL");
        $spend->execute([$look['id']]);
        if ($spend->rowCount() !== 1) { $db->rollBack(); return null; }
        $db->prepare("DELETE FROM user_tokens WHERE user_id = ? AND (type = 'verify' OR (type = 'notme' AND id > ?))")->execute([$id, $look['id']]);
        $back = true;
        if ($look['email'] !== '') {
            $st = $db->prepare("SELECT id, email_verified FROM users WHERE email = ? AND id <> ? FOR UPDATE");
            $st->execute([$look['email'], $id]);
            $holder = $st->fetch(PDO::FETCH_ASSOC) ?: null;
            if ($holder && (int)$holder['email_verified'] !== 1) {
                $db->prepare("UPDATE users SET email = NULL WHERE id = ?")->execute([(int)$holder['id']]);
                $holder = null;
            }
            $back = $holder === null;
            $db->prepare("UPDATE users SET email = ?, email_verified = ?, email_changed_at = NULL WHERE id = ?")->execute([$back ? $look['email'] : null, $back ? 1 : 0, $id]);
            if ($back) mailChoicesMove($db, trim((string)$u['email']), $look['email']);
        }
        $db->prepare("UPDATE users SET pass_hash = ?, pass_set = 0 WHERE id = ?")->execute([password_hash(bin2hex(random_bytes(32)), PASSWORD_DEFAULT), $id]);
        userSignOutOthers($db, $id, false);
        userCredentialsChanged($db, $id);
        if ($look['twofa']) $db->prepare("DELETE FROM user_twofa WHERE user_id = ?")->execute([$id]);
        foreach ($look['links'] as $link) authIdentityUnlink($db, $link);
        userSyncVerifiedGroup($db, $id, $cfg);
        $reset = userResetCreate($db, $id);
        $db->commit();
    } catch (\Throwable $e) {
        if ($db->inTransaction()) $db->rollBack();
        throw $e;
    }
    $lang = recipientLang($cfg, $u);
    userNotify($db, $id, 'account', langFor($lang, 'notify.not_me'), langFor($lang, 'notify.not_me_body'));
    auditLog($db, 'user.not_me', ['target_type' => 'user', 'target_id' => $u['username'], 'with' => ['name' => $u['username']],
        'actor' => ['type' => 'user', 'id' => $id, 'name' => (string)$u['username']],
        'detail' => ['address' => $look['email'] === '' ? 'unchanged' : ($back ? 'back' : 'taken'), 'second_factor' => $look['twofa'] ? 'off' : 'unchanged', 'unlinked' => array_column($look['links'], 'provider')]]);
    return ['reset' => $reset, 'email' => $back];
}
