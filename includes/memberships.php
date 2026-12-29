<?php

function userMembership(PDO $db, int $userId, int $groupId): ?array {
    $st = $db->prepare("SELECT id, granted_at, expires_at, granted_by, note FROM user_group_members
                         WHERE user_id = ? AND group_id = ?");
    $st->execute([$userId, $groupId]);
    return $st->fetch(PDO::FETCH_ASSOC) ?: null;
}

function userMembershipChange(PDO $db, int $userId, callable $change): mixed {
    $db->exec('SET TRANSACTION ISOLATION LEVEL READ COMMITTED');
    $db->beginTransaction();
    try {
        $db->prepare("SELECT id FROM users WHERE id = ? FOR UPDATE")->execute([$userId]);
        $db->prepare("SELECT id FROM user_group_members WHERE user_id = ? FOR UPDATE")->execute([$userId]);
        $out = $change();
        $db->commit();
        return $out;
    } catch (\Throwable $e) {
        if ($db->inTransaction()) $db->rollBack();
        throw $e;
    }
}

function userGrantGroup(PDO $db, int $userId, int $groupId, ?string $expiresAt, string $grantedBy = '', string $note = '', bool $notify = true, ?string $grantedAt = null): array {
    $db->prepare(
        "INSERT INTO user_group_members (user_id, group_id, granted_at, expires_at, granted_by, note)
         VALUES (?, ?, COALESCE(?, NOW()), ?, ?, ?)
         ON DUPLICATE KEY UPDATE granted_at = VALUES(granted_at), expires_at = VALUES(expires_at),
                                 granted_by = VALUES(granted_by), note = VALUES(note), warned_at = NULL")
       ->execute([$userId, $groupId, $grantedAt, $expiresAt, mb_substr($grantedBy, 0, 64), mb_substr($note, 0, 255)]);
    userPermissionsForget($userId);
    $g = $db->prepare("SELECT name, slug FROM user_groups WHERE id = ?");
    $g->execute([$groupId]);
    $group = $g->fetch(PDO::FETCH_ASSOC) ?: ['name' => '?', 'slug' => '?'];
    if ($notify) {
        $cfg = getSettings($db);
        $member = userFindById($db, $userId) ?? [];
        $lang = recipientLang($cfg, $member);
        userNotify($db, $userId, 'group-granted', langFor($lang, 'notify.group_granted', ['group' => userGroupSaid($group, $lang)['name']]),
            userGrantSentence($cfg, $member, $grantedAt, $expiresAt, $note));
    }
    return ['group' => $group['slug'], 'granted_at' => $grantedAt, 'expires_at' => $expiresAt];
}

function userGrantSentence(array $cfg, array $user, ?string $grantedAt, ?string $expiresAt, string $note = '', bool $mail = false): string {
    $lang = recipientLang($cfg, $user);
    $key = 'notify.group_granted_' . ($grantedAt !== null ? 'from_' : '') . ($expiresAt === null ? 'permanent' : 'until');
    $s = langFor($lang, $key, ['from' => userWhen($cfg, $user, $grantedAt, $mail), 'until' => userWhen($cfg, $user, $expiresAt, $mail)]);
    return $note !== '' ? $s . ($mail ? "\n" : ' ') . langFor($lang, 'notify.group_note', ['note' => $note]) : $s;
}

function userWhen(array $cfg, array $user, ?string $datetime, bool $mail = false): string {
    return userDisplayAt($datetime, $user, $cfg, $mail ? 'Y-m-d H:i T' : 'Y-m-d H:i');
}

function userRevokeGroup(PDO $db, int $userId, int $groupId, bool $notify = true): bool {
    $g = $db->prepare("SELECT name, slug FROM user_groups WHERE id = ?");
    $g->execute([$groupId]);
    $group = $g->fetch(PDO::FETCH_ASSOC) ?: ['name' => '?', 'slug' => '?'];
    $st = $db->prepare("DELETE FROM user_group_members WHERE user_id = ? AND group_id = ?");
    $st->execute([$userId, $groupId]);
    userPermissionsForget($userId);
    if ($st->rowCount() > 0 && $notify) {
        $lang = recipientLangOf($db, null, $userId);
        userNotify($db, $userId, 'group-revoked', langFor($lang, 'notify.group_revoked', ['group' => userGroupSaid($group, $lang)['name']]));
        return true;
    }
    return $st->rowCount() > 0;
}

const USER_DURATIONS = ['1d' => 'P1D', '7d' => 'P7D', '14d' => 'P14D', '1m' => 'P1M', '3m' => 'P3M', '6m' => 'P6M', '1y' => 'P1Y', 'permanent' => ''];

function userDurationExpiry(PDO $db, int $userId, int $groupId, string $duration): ?string {
    if ($duration === 'permanent') return null;
    if (!isset(USER_DURATIONS[$duration])) return '';
    $st = $db->prepare("SELECT expires_at FROM user_group_members WHERE user_id = ? AND group_id = ?");
    $st->execute([$userId, $groupId]);
    $row = $st->fetch(PDO::FETCH_ASSOC);
    if ($row && $row['expires_at'] === null) return null;
    $base = new DateTime();
    if ($row && $row['expires_at'] !== null) {
        $curDt = new DateTime((string)$row['expires_at']);
        if ($curDt > $base) $base = $curDt;
    }
    $base->add(new DateInterval(USER_DURATIONS[$duration]));
    return $base->format('Y-m-d H:i:s');
}

function userApiTarget(PDO $db, array $client, array $payload): array {
    $bad = inputNotText($payload, 'login', 'user_id', 'external_id');
    if ($bad !== '') return ['error' => 'invalid_' . $bad, 'status' => 422];
    $login = trim(strInput($payload, 'login'));
    $uid   = (int)strInput($payload, 'user_id');
    $ext   = trim(strInput($payload, 'external_id'));
    $given = ($login !== '' ? 1 : 0) + ($uid > 0 ? 1 : 0) + ($ext !== '' ? 1 : 0);
    if ($given === 0) return ['error' => 'identity_required', 'status' => 422];
    if ($given > 1)   return ['error' => 'identity_ambiguous', 'status' => 422];
    if ($login !== '') {
        $u = userFindByLogin($db, $login);
    } elseif ($uid > 0) {
        $u = userFindById($db, $uid);
    } else {
        $ident = authIdentityFind($db, (int)($client['id'] ?? 0), $ext);
        $u = $ident ? userFindById($db, (int)$ident['user_id']) : null;
    }
    if (!$u) return ['error' => 'user_not_found', 'status' => 404];
    return ['user' => $u];
}

function userGrantEffective(PDO $db, array $cfg, array $u): array {
    if (!userIsActive($u)) return ['effective' => false, 'reason' => 'banned'];
    if (userEmailVerifyRequired($cfg) && !userIsEmailTrusted($db, (int)$u['id'])) {
        return ['effective' => false, 'reason' => 'email_unverified'];
    }
    return ['effective' => true, 'reason' => ''];
}

function userOrderFind(PDO $db, int $clientId, string $orderId): ?array {
    if ($clientId <= 0 || $orderId === '') return null;
    $st = $db->prepare("SELECT * FROM user_group_orders WHERE client_id = ? AND order_id = ? LIMIT 1");
    $st->execute([$clientId, $orderId]);
    return $st->fetch(PDO::FETCH_ASSOC) ?: null;
}

function userOrderClaim(PDO $db, array $row): bool {
    $ins = $db->prepare(
        "INSERT IGNORE INTO user_group_orders
            (client_id, order_id, user_id, group_id, action, duration, `until`, prev_member, prev_expires_at, new_expires_at)
         VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)");
    $ins->execute([
        (int)$row['client_id'], (string)$row['order_id'], (int)$row['user_id'], (int)$row['group_id'],
        (string)($row['action'] ?? 'grant'), mb_substr((string)($row['duration'] ?? ''), 0, 16),
        $row['until'] ?? null, !empty($row['prev_member']) ? 1 : 0,
        $row['prev_expires_at'] ?? null, $row['new_expires_at'] ?? null,
    ]);
    return $ins->rowCount() === 1;
}

function userValidOrderId(string $id): bool {
    return $id !== '' && strlen($id) <= 64 && preg_match('/^[\x21-\x7e][\x20-\x7e]{0,62}[\x21-\x7e]$|^[\x21-\x7e]$/', $id) === 1;
}

function usersTick(PDO $db, array $cfg, ?int $now = null): array {
    $out = ['enabled' => usersEnabled($cfg), 'expired' => 0, 'warned' => 0, 'pruned' => 0, 'deleted' => 0,
            'unbanned' => 0, 'unmuted' => 0, 'error' => null];
    if (!$out['enabled']) return $out;
    try {
        $lift = userLiftExpiredPunishments($db);
        $out['unbanned'] = $lift['unbanned'];
        $out['unmuted'] = $lift['unmuted'];
        $out['deleted'] = accountDeleteTick($db, $cfg);
        $st = $db->query(
            "SELECT m.id, m.user_id, g.name, g.slug FROM user_group_members m JOIN user_groups g ON g.id = m.group_id
             WHERE m.expires_at IS NOT NULL AND m.expires_at < NOW() LIMIT 500");
        $drop = $db->prepare("DELETE FROM user_group_members WHERE id = ? AND expires_at IS NOT NULL AND expires_at < NOW()");
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $m) {
            $drop->execute([(int)$m['id']]);
            if ($drop->rowCount() === 0) continue;
            userPermissionsForget((int)$m['user_id']);
            if ($m['slug'] === 'verified') {
                userSyncVerifiedGroup($db, (int)$m['user_id'], $cfg);
                if (userMembership($db, (int)$m['user_id'], (int)userGroupBySlug($db, 'verified')['id'])) continue;
            }
            $lang = recipientLangOf($db, $cfg, (int)$m['user_id']);
            userNotify($db, (int)$m['user_id'], 'group-expired', langFor($lang, 'notify.group_expired', ['group' => userGroupSaid($m, $lang)['name']]));
            $out['expired']++;
        }
        $days = usersNotifyExpiryDays($cfg);
        if ($days > 0) {
            $st = $db->prepare(
                "SELECT m.id, m.user_id, m.expires_at, g.name, g.slug FROM user_group_members m JOIN user_groups g ON g.id = m.group_id
                 WHERE m.expires_at IS NOT NULL AND m.warned_at IS NULL
                   AND m.expires_at >= NOW() AND m.expires_at < NOW() + INTERVAL ? DAY LIMIT 500");
            $st->execute([$days]);
            foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $m) {
                $db->prepare("UPDATE user_group_members SET warned_at = NOW() WHERE id = ?")->execute([(int)$m['id']]);
                $u = userFindById($db, (int)$m['user_id']);
                $lang = recipientLang($cfg, $u);
                $m = userGroupSaid($m, $lang);
                userNotify($db, (int)$m['user_id'], 'group-expiring', langFor($lang, 'notify.group_expiring', ['group' => $m['name']]),
                    langFor($lang, 'notify.group_expiring_body', ['until' => userWhen($cfg, $u ?: [], $m['expires_at'])]));
                if ($u) userNotifyMail($db, $cfg, $u, langFor($lang, 'mail.group_expiring_subject', ['site' => $cfg['site_name'] ?? 'Tracker', 'group' => $m['name']]),
                    langFor($lang, 'mail.group_expiring_body', ['group' => $m['name'], 'until' => userWhen($cfg, $u, $m['expires_at'], true)]), ['lang' => $lang]);
                $out['warned']++;
            }
        }
        $stateFile = __DIR__ . '/../config/users_state.json';
        $state = is_file($stateFile) ? (json_decode((string)@file_get_contents($stateFile), true) ?: []) : [];
        $now = $now ?? time();
        if ($now - (int)($state['last_prune_at'] ?? 0) >= 3600) {
            $out['pruned'] += (int)$db->exec("DELETE FROM user_notifications WHERE read_at IS NOT NULL AND created_at < NOW() - INTERVAL 90 DAY LIMIT 5000");
            $out['pruned'] += (int)$db->exec("DELETE FROM user_notifications WHERE created_at < NOW() - INTERVAL 365 DAY LIMIT 5000");
            $idle = userRememberIdleDays($cfg);
            $st = $db->prepare("DELETE FROM user_tokens WHERE expires_at < NOW() OR (type IN ('remember','reset') AND used_at < NOW() - INTERVAL 5 MINUTE)
                                   OR (? > 0 AND type = 'remember' AND COALESCE(seen_at, created_at) < NOW() - INTERVAL ? DAY)");
            $st->execute([$idle, $idle]);
            $out['pruned'] += $st->rowCount();
            @file_put_contents($stateFile, json_encode(['last_prune_at' => $now]), LOCK_EX);
        }
    } catch (\Throwable $e) {
        $out['error'] = $e->getMessage();
        error_log('[users tick] ' . $e->getMessage());
    }
    return $out;
}
