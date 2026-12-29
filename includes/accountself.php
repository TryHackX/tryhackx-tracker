<?php
require_once __DIR__ . '/accountdata.php';
require_once __DIR__ . '/audit.php';
require_once __DIR__ . '/moderation.php';

function accountExportOn(array $cfg): bool { return usersEnabled($cfg) && ($cfg['account_export_enabled'] ?? '1') === '1'; }

function accountDeleteDays(array $cfg): int { return max(0, min(60, (int)($cfg['account_delete_days'] ?? 7))); }

const ACCOUNT_EXPORT_USER = ['username', 'email', 'email_verified', 'pending_email', 'email_changed_at', 'status', 'banned_until', 'pm_muted_until', 'created_at', 'created_ip',
    'last_login_at', 'last_login_ip', 'language', 'timezone', 'bio', 'bio_updated_at', 'profile_listed', 'fav_public', 'fav_listed', 'lists_public', 'votes_public', 'votes_listed',
    'descriptions_public', 'images_public', 'content_credit_public', 'pm_who', 'comment_notify', 'bulk_optout', 'sound_prefs', 'delete_after'];

const ACCOUNT_EXPORT = [
    'groups' => "SELECT g.name AS `group`, t.granted_at, t.expires_at FROM user_group_members t JOIN user_groups g ON g.id = t.group_id WHERE t.user_id = :id ORDER BY t.id",
    'orders' => "SELECT t.order_id AS `order`, g.name AS `group`, t.action, t.new_expires_at AS until, t.created_at FROM user_group_orders t LEFT JOIN user_groups g ON g.id = t.group_id WHERE t.user_id = :id ORDER BY t.id",
    'devices' => "SELECT t.ua AS browser, t.ip AS address, t.first_at, COALESCE(t.seen_at, t.created_at) AS last_at FROM user_tokens t WHERE t.type = 'remember' AND t.used_at IS NULL AND t.user_id = :id ORDER BY t.id",
    'panel_sessions' => "SELECT t.ua AS browser, t.ip AS address, t.started_at, t.seen_at, t.ended_at FROM panel_sessions t WHERE t.user_id = :id ORDER BY t.id",
    'other_sites' => "SELECT t.provider AS site, t.external_id AS number_there, t.external_name AS name_there, t.external_email AS address_there, t.created_at, t.last_login_at FROM user_identities t WHERE t.user_id = :id ORDER BY t.id",
    'favourites' => "SELECT t.info_hash, COALESCE(w.name, i.name) AS torrent, t.created_at, IF(t.bell > 0, t.bell_at, NULL) AS waiting_since FROM user_favourites t LEFT JOIN whitelist w ON w.info_hash = t.info_hash LEFT JOIN index_hashes i ON i.info_hash = t.info_hash WHERE t.user_id = :id ORDER BY t.id",
    'saved_searches' => "SELECT t.query AS search, t.mail, t.created_at FROM saved_searches t WHERE t.user_id = :id ORDER BY t.id",
    'saved_search_hits' => "SELECT s.query AS search, t.info_hash, t.found_at FROM saved_search_hits t JOIN saved_searches s ON s.id = t.search_id WHERE s.user_id = :id ORDER BY t.search_id, t.found_at, t.info_hash",
    'favourite_tags' => "SELECT t.tag, t.created_at FROM tag_favourites t WHERE t.user_id = :id ORDER BY t.created_at, t.tag",
    'lists' => "SELECT t.name, t.description, t.visibility, t.created_at, t.updated_at FROM user_lists t WHERE t.user_id = :id ORDER BY t.id",
    'list_items' => "SELECT l.name AS list, t.info_hash, t.name AS torrent, t.added_at FROM user_list_items t JOIN user_lists l ON l.id = t.list_id WHERE l.user_id = :id ORDER BY t.id",
    'votes' => "SELECT t.info_hash, t.vote, t.scale, t.created_at, t.updated_at FROM hash_votes t WHERE t.voter_type = 'user' AND t.voter_key = ':id' ORDER BY t.id",
    'comments' => "SELECT t.info_hash, t.body AS text, t.status, t.created_at, t.edited_at, t.deleted_at, t.delete_reason FROM hash_comments t WHERE t.user_id = :id ORDER BY t.id",
    'shouts' => "SELECT t.body AS text, t.created_at, t.edited_at, t.deleted_at FROM shouts t WHERE t.is_system = 0 AND t.user_id = :id ORDER BY t.id",
    'descriptions' => "SELECT t.info_hash, t.name AS torrent, t.source_url, t.description AS text, t.content_status AS status FROM whitelist t WHERE t.content_user_id = :id ORDER BY t.id",
    'descriptions_in_the_index' => "SELECT t.info_hash, t.source_url, t.description AS text, t.content_status AS status FROM hash_content t WHERE t.content_user_id = :id ORDER BY t.id",
    'proposals' => "SELECT t.info_hash, t.source_url, t.description AS text, t.status, t.ip AS address, t.created_at, t.reviewed_at FROM wl_content_edits t WHERE t.user_id = :id ORDER BY t.id",
    'torrents' => "SELECT t.info_hash, t.name AS torrent, t.ip AS address, t.created_at FROM whitelist t WHERE t.submitter_id = :id ORDER BY t.id",
    'requests' => "SELECT t.info_hash, t.name AS torrent, t.note AS text, t.status, t.reply AS answer, t.created_at, t.decided_at FROM wl_requests t WHERE t.user_id = :id ORDER BY t.id",
    'requests_supported' => "SELECT r.info_hash, r.name AS torrent FROM wl_request_votes t JOIN wl_requests r ON r.id = t.request_id WHERE t.user_id = :id ORDER BY t.request_id",
    'tags' => "SELECT t.info_hash, t.tag, t.created_at FROM hash_tags t WHERE t.added_by = :id ORDER BY t.created_at, t.tag",
    'tag_suggestions' => "SELECT t.tag_slug AS tag, t.new_name AS new_category, t.status, t.created_at FROM tag_cat_suggestions t WHERE t.user_id = :id ORDER BY t.id",
    'messages_sent' => "SELECT u.username AS `to`, t.body AS text, t.created_at, t.read_at FROM user_messages t JOIN message_threads h ON h.id = t.thread_id LEFT JOIN users u ON u.id = IF(h.u_low = :id, h.u_high, h.u_low) WHERE t.sender_id = :id ORDER BY t.id",
    'friends' => "SELECT u.username AS name, t.status, IF(t.user_id = :id, 'you', 'they') AS asked_by, t.created_at, t.accepted_at FROM user_friends t JOIN users u ON u.id = IF(t.user_id = :id, t.friend_id, t.user_id) WHERE (t.user_id = :id OR t.friend_id = :id) ORDER BY t.id",
    'blocked' => "SELECT u.username AS name, t.hide_profile, t.created_at FROM user_blocks t JOIN users u ON u.id = t.blocked_id WHERE t.user_id = :id ORDER BY t.id",
    'notifications' => "SELECT t.title, IF(t.sender_id IS NULL, t.body, NULL) AS text, t.created_at, t.read_at FROM user_notifications t WHERE t.user_id = :id ORDER BY t.id",
    'warnings' => "SELECT t.action, t.reason, t.info_hash, t.created_at, t.revoked_at FROM user_warnings t WHERE t.loud = 1 AND t.user_id = :id ORDER BY t.id",
    'reports' => "SELECT t.kind, t.info_hash, t.reason, t.status, t.reply AS answer, t.created_at, t.handled_at FROM content_reports t WHERE t.reporter_id = :id ORDER BY t.id",
    'message_reports' => "SELECT t.reason, t.status, t.reply AS answer, t.created_at, t.handled_at FROM message_reports t WHERE t.reporter_id = :id ORDER BY t.id",
    'profile_pictures' => "SELECT t.kind, t.width, t.height, t.bytes, t.created_at FROM user_media t WHERE t.user_id = :id ORDER BY t.id",
    'images' => "SELECT t.id AS number, t.name, t.source_url, t.created_at FROM images t WHERE t.user_id = :id ORDER BY t.id",
    'emotes' => "SELECT t.code, t.name, t.created_at, t.approved_at FROM shout_emotes t WHERE t.uploaded_by = :id ORDER BY t.id",
    'mail_choices' => "SELECT t.type, t.enabled FROM email_preferences t JOIN users u ON u.email = t.email WHERE u.id = :id ORDER BY t.id",
];
const ACCOUNT_EXPORT_PORTION = 500;

function accountExport(PDO $db, array $cfg, array $user, callable $out): void {
    $json = static fn(mixed $v): string => (string)json_encode($v, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE);
    $clean = static function (array $row): array {
        foreach ($row as $key => $v) if ($v !== null && preg_match('/(_at|_until|^until|_after)$/', $key)) $row[$key] = date('c', (int)dbInstant($v));
        return $row;
    };
    $out('{"site":' . $json((string)($cfg['site_name'] ?? 'Tracker')) . ',"made_at":' . $json(date('c')) . ',"note":' . $json(__('api.account.export_note'))
        . ",\n\"account\":" . $json($clean(array_intersect_key($user, array_flip(ACCOUNT_EXPORT_USER)))));
    foreach (ACCOUNT_EXPORT as $name => $sql) {
        $out(",\n" . $json($name) . ':[');
        $sql = accountDataSql($sql, (int)$user['id']) . ' LIMIT ? OFFSET ?';
        $st = null;
        $sep = "\n";
        for ($at = 0, $n = ACCOUNT_EXPORT_PORTION; $n === ACCOUNT_EXPORT_PORTION; $at += $n) {
            try {
                $st ??= $db->prepare($sql);
                $st->bindValue(1, ACCOUNT_EXPORT_PORTION, PDO::PARAM_INT);
                $st->bindValue(2, $at, PDO::PARAM_INT);
                $st->execute();
                $rows = $st->fetchAll(PDO::FETCH_ASSOC);
            } catch (PDOException $e) {
                if (!dbMissing($e)) throw $e;
                $rows = [];
            }
            $n = count($rows);
            foreach ($rows as $row) {
                $out($sep . $json($clean($row)));
                $sep = ",\n";
            }
        }
        $out(']');
    }
    $out(",\n\"complete\":true}\n");
}

function accountDeleteRefusal(PDO $db, array $cfg, array $user): string {
    if (!usersEnabled($cfg) || accountDeleteDays($cfg) === 0) return 'off';
    if (userIsRootAdmin($user, $cfg) || moderationIsStaff($db, (int)$user['id'])) return 'staff';
    $now = moderationState($user, time());
    if ($now['ban'] || $now['mute']) return 'restricted';
    if ((int)($user['pass_set'] ?? 1) === 0) return 'no_password';
    return (int)$user['email_verified'] === 1 && trim((string)$user['email']) !== '' ? '' : 'no_address';
}

function accountDeleteAsk(PDO $db, array $cfg, array $user): string {
    $token = userTokenIssue($db, (int)$user['id'], 'delete', 86400);
    $lang = recipientLang($cfg, $user);
    return userNotifyMail($db, $cfg, $user, langFor($lang, 'mail.delete_subject', ['site' => $cfg['site_name'] ?? 'Tracker']),
        langFor($lang, 'mail.delete_body', ['name' => (string)$user['username']]) . "\n\n" . langFor($lang, 'mail.delete_not_you'),
        ['title' => langFor($lang, 'mail.delete_title'), 'action_url' => mailAbsoluteUrl($cfg, '?action=deleteaccount&token=' . $token),
         'action_label' => langFor($lang, 'mail.delete_button'), 'transactional' => true, 'once' => true, 'lang' => $lang]);
}

function accountDeleteLook(PDO $db, array $cfg, string $token): array {
    $row = userLinkLook($db, ['delete'], $token);
    $u = $row ? userFindById($db, (int)$row['user_id']) : null;
    if ($u === null) return ['state' => 'invalid', 'user' => null];
    if ($u['delete_after'] !== null) return ['state' => 'waiting', 'user' => $u];
    if ($row['spent']) return ['state' => 'invalid', 'user' => $u];
    $why = accountDeleteRefusal($db, $cfg, $u);
    return ['state' => $why === '' ? 'ready' : 'refused', 'why' => $why, 'user' => $u, 'id' => (int)$row['id']];
}

function accountDeleteSet(PDO $db, array $cfg, string $token): ?int {
    $look = accountDeleteLook($db, $cfg, $token);
    if ($look['state'] !== 'ready') return null;
    $u = $look['user'];
    $spend = $db->prepare("UPDATE user_tokens SET used_at = NOW() WHERE id = ? AND used_at IS NULL");
    $spend->execute([$look['id']]);
    if ($spend->rowCount() !== 1) return null;
    $at = time() + accountDeleteDays($cfg) * 86400;
    $db->prepare("UPDATE users SET delete_after = ? WHERE id = ?")->execute([dbDatetime($at), (int)$u['id']]);
    auditLog($db, 'user.delete_asked', ['target_type' => 'user', 'target_id' => $u['username'], 'with' => ['name' => $u['username'], 'until' => dbDatetime($at)],
        'actor' => ['type' => 'user', 'id' => (int)$u['id'], 'name' => (string)$u['username']]]);
    $lang = recipientLang($cfg, $u);
    userNotify($db, (int)$u['id'], 'account', langFor($lang, 'notify.deleting'), langFor($lang, 'notify.deleting_body', ['when' => userWhen($cfg, $u, dbDatetime($at))]));
    userAlert($db, $cfg, $u, 'deleting', ['when' => timeWithZone($at, $cfg, $u)]);
    return $at;
}

function accountDeleteCancel(PDO $db, int $userId): bool {
    $st = $db->prepare("UPDATE users SET delete_after = NULL WHERE id = ? AND delete_after IS NOT NULL");
    $st->execute([$userId]);
    if ($st->rowCount() !== 1) return false;
    $u = userFindById($db, $userId);
    auditLog($db, 'user.delete_kept', ['target_type' => 'user', 'target_id' => (string)$u['username'], 'with' => ['name' => (string)$u['username']]]);
    return true;
}

function accountDeleteTick(PDO $db, array $cfg): int {
    if (accountDeleteDays($cfg) === 0) return 0;
    $n = 0;
    foreach ($db->query("SELECT * FROM users WHERE delete_after <= NOW() ORDER BY delete_after LIMIT 50")->fetchAll(PDO::FETCH_ASSOC) as $u) {
        if (in_array(accountDeleteRefusal($db, $cfg, $u), ['staff', 'restricted'], true)) continue;
        try {
            $gone = userDeleteCascade($db, (int)$u['id'], $cfg);
        } catch (\Throwable $e) {
            error_log('[users] account #' . (int)$u['id'] . ' was not deleted at its owner\'s wish: ' . $e->getMessage());
            continue;
        }
        $n++;
        auditLog($db, 'user.delete_own', ['target_type' => 'user', 'target_id' => $u['username'], 'with' => ['name' => $u['username']], 'detail' => ['removed' => $gone],
            'actor' => ['type' => 'user', 'id' => null, 'name' => (string)$u['username']]]);
        $lang = recipientLang($cfg, $u);
        userNotifyMail($db, $cfg, ['id' => null] + $u, langFor($lang, 'mail.deleted_subject', ['site' => $cfg['site_name'] ?? 'Tracker']), langFor($lang, 'mail.deleted_body', ['name' => (string)$u['username']]),
            ['title' => langFor($lang, 'mail.deleted_title'), 'transactional' => true, 'lang' => $lang]);
    }
    return $n;
}
