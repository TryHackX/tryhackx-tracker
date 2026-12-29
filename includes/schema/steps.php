<?php
function schemaSteps(PDO $db, array $cfg): void {
    require_once dirname(__DIR__) . '/facts.php';
    require_once dirname(__DIR__) . '/tags.php';
    if (schemaOnce($db, 'v56_pm_notifications')) $db->exec("DELETE FROM `user_notifications` WHERE `type` = 'pm'");
    $db->exec("INSERT IGNORE INTO `user_groups` (`slug`, `name`, `description`, `priority`, `is_default`, `is_system`, `permissions`) VALUES
        ('admin', 'Admin', 'Site administrators — members pass every permission check.', 1000, 0, 1,
         '{\"index.view\":true,\"index.browse\":true,\"index.search\":true,\"index.files\":true,\"index.files_all\":true,\"index.magnet\":true,\"whitelist.view\":true,\"whitelist.add\":true,\"stats.view\":true,\"stats.timeline\":true,\"home.stats\":true}')");
    $db->exec("UPDATE `user_groups` SET is_system = 1 WHERE slug IN ('guest','member','admin')");
    $db->prepare("UPDATE `user_groups` SET description = ? WHERE slug = 'guest' AND description = ?")
       ->execute(['Permissions of anonymous (not signed-in) visitors.', 'Baseline permissions for every visitor (anonymous included).']);
    $db->exec("INSERT IGNORE INTO `user_groups` (`slug`, `name`, `description`, `color`, `priority`, `is_default`, `is_system`, `permissions`) VALUES
        ('moderator', 'Moderator', 'Works the queues: reports, appeals, the whitelist and submitted descriptions. Settings, backups, the machine controls and anything needing the owner password stay out of reach.', '#4a9eff', 500, 0, 1,
         '{\"panel.access\":true,\"panel.reports.view\":true,\"panel.reports.status\":true,\"panel.reports.block\":true,\"panel.reports.email\":true,\"panel.reports.archive\":true,\"panel.appeals.resolve\":true,\"panel.whitelist.view\":true,\"panel.whitelist.add\":true,\"panel.whitelist.ban\":true,\"panel.whitelist.meta\":true,\"panel.whitelist.content\":true,\"panel.users.view\":true,\"panel.users.notify\":true,\"index.view\":true,\"index.browse\":true,\"index.search\":true,\"index.files\":true,\"index.magnet\":true,\"whitelist.view\":true,\"whitelist.add\":true,\"stats.view\":true,\"stats.timeline\":true,\"home.stats\":true,\"rating.vote\":true,\"content.submit\":true,\"content.propose\":true}')");
    $db->exec("UPDATE `user_groups` SET is_system = 1 WHERE slug = 'moderator'");

    schemaGrantOnce($db, 'v42_index_files_all', [
        'member' => ['index.files_all'],
    ]);

    schemaGrantOnce($db, 'v47_favourites', [
        'member' => ['favourites.use', 'favourites.public', 'favourites.view_others', 'uploads.public'],
    ]);

    schemaGrantOnce($db, 'v51_lists', [
        'member' => ['lists.use', 'lists.public'],
    ]);

    schemaGrantOnce($db, 'v52_people', [
        'member' => ['pm.send', 'pm.report', 'friends.use', 'directory.view'],
    ]);

    schemaGrantOnce($db, 'v57_hash_check', [
        'member' => ['status.hash_check'],
    ]);

    schemaGrantOnce($db, 'v58_content_view', [
        'member' => ['content.view'],
    ]);

    schemaGrantOnce($db, 'v61_sounds', [
        'member' => ['sounds.use'],
    ]);

    schemaGrantOnce($db, 'v63_shout', [
        'member'    => ['shout.view', 'shout.post', 'shout.delete_own'],
        'moderator' => ['shout.view', 'shout.post', 'shout.delete_own', 'shout.moderate'],
    ]);

    schemaGrantOnce($db, 'v69_profile_media', [
        'member' => ['profile.avatar', 'profile.cover'],
    ]);

    if (schemaOnce($db, 'v71_group_matrix')) {
        $db->exec("INSERT IGNORE INTO `user_groups` (`slug`, `name`, `description`, `color`, `priority`, `is_default`, `is_system`, `permissions`) VALUES
            ('premium', 'Premium', 'Granted by hand or bought: a profile cover and emotes of their own, on top of an ordinary membership. Uploads still wait for a moderator.', '#e3a008', 100, 0, 1,
             '{\"profile.cover\":true,\"shout.upload_emote\":true}')");
        $db->exec("UPDATE `user_groups` SET is_system = 1 WHERE slug = 'premium'");

        $memberMatrix = ['index.view', 'index.files', 'index.files_all', 'index.magnet',
                         'whitelist.view', 'whitelist.add', 'stats.view', 'stats.timeline', 'home.stats',
                         'rating.vote', 'content.submit', 'content.propose', 'content.view',
                         'status.hash_check', 'sounds.use',
                         'favourites.use', 'favourites.public', 'favourites.view_others', 'uploads.public',
                         'lists.use', 'lists.public',
                         'pm.send', 'pm.report', 'friends.use', 'directory.view',
                         'shout.view', 'shout.post', 'shout.delete_own', 'profile.avatar'];
        $st = $db->prepare("SELECT id, permissions FROM user_groups WHERE slug = ?");
        $st->execute(['member']);
        $mg = $st->fetch(PDO::FETCH_ASSOC);
        if ($mg) {
            $cur = json_decode((string)$mg['permissions'], true);
            if (!is_array($cur)) $cur = [];
            foreach ($memberMatrix as $p) if (!array_key_exists($p, $cur)) $cur[$p] = true;
            unset($cur['profile.cover'], $cur['shout.upload_emote']);
            $db->prepare("UPDATE user_groups SET permissions = ? WHERE id = ?")
               ->execute([json_encode($cur, JSON_UNESCAPED_SLASHES), (int)$mg['id']]);
        }
        $st->execute(['moderator']);
        $modg = $st->fetch(PDO::FETCH_ASSOC);
        if ($modg) {
            $cur = json_decode((string)$modg['permissions'], true);
            if (!is_array($cur)) $cur = [];
            foreach (['content.view'] as $p) if (!array_key_exists($p, $cur)) $cur[$p] = true;
            $db->prepare("UPDATE user_groups SET permissions = ? WHERE id = ?")
               ->execute([json_encode($cur, JSON_UNESCAPED_SLASHES), (int)$modg['id']]);
        }
    }

    schemaGrantOnce($db, 'v72_shout_edit', [
        'member'    => ['shout.edit_own'],
        'moderator' => ['shout.edit_any'],
    ]);

    schemaGrantOnce($db, 'v74_profile_bio', [
        'member' => ['profile.bio'],
    ]);

    schemaGrantOnce($db, 'v75_rating_public', [
        'member' => ['rating.public'],
    ]);

    schemaGrantOnce($db, 'v81_content', [
        'member'    => ['content.delete_own', 'content.public'],
        'moderator' => ['content.delete_any'],
    ]);

    schemaGrantOnce($db, 'v83_comments', [
        'member'    => ['comment.view', 'comment.post', 'comment.edit_own', 'comment.delete_own'],
        'moderator' => ['comment.view', 'comment.post', 'comment.moderate'],
    ]);

    schemaGrantOnce($db, 'v84_reports', [
        'member'    => ['content.report'],
        'moderator' => ['panel.reports.comments.view', 'panel.reports.comments.handle',
                        'panel.reports.descriptions.view', 'panel.reports.descriptions.handle',
                        'panel.reports.shouts.view', 'panel.reports.shouts.handle'],
    ]);

    schemaGrantOnce($db, 'v94_moderation', [
        'moderator' => ['panel.moderation.view', 'panel.moderation.handle'],
    ]);
    if (schemaOnce($db, 'v94_auto_rules') && !(int)$db->query("SELECT COUNT(*) FROM auto_penalty_rules")->fetchColumn()) {
        $seed = $db->prepare("INSERT INTO auto_penalty_rules (warnings, window_days, action, duration_days, enabled, sort) VALUES (?, ?, ?, ?, 1, ?)");
        foreach ([[3, 30, 'mute', 3], [5, 60, 'mute', 14], [7, 90, 'ban', 30]] as $i => [$w, $d, $a, $dur]) {
            $seed->execute([$w, $d, $a, $dur, ($i + 1) * 10]);
        }
    }

    schemaGrantOnce($db, 'v96_images', [
        'member'    => ['content.images', 'comment.images'],
        'moderator' => ['panel.images.view', 'panel.images.manage'],
    ]);
    schemaGrantOnce($db, 'v99_info_resize', ['member' => ['info.resize']]);
    schemaGrantOnce($db, 'v100_images_public', ['member' => ['images.public']]);
    schemaGrantOnce($db, 'v103_image_reports', ['moderator' => ['panel.reports.images.view', 'panel.reports.images.handle']]);
    schemaGrantOnce($db, 'v107_tags', ['member' => ['tags.add', 'tags.create'], 'moderator' => ['tags.add', 'tags.create', 'tags.moderate', 'panel.tags.view']]);
    schemaGrantOnce($db, 'v110_tag_favourites', ['member' => ['tags.favourite'], 'moderator' => ['tags.favourite']]);
    schemaGrantOnce($db, 'v112_image_places', ['member' => ['images.upload', 'images.link'], 'moderator' => ['images.upload', 'images.link']]);
    schemaGrantOnce($db, 'v114_tag_categorize', ['member' => ['tags.categorize'], 'moderator' => ['tags.categorize']]);
    schemaGrantOnce($db, 'v114_wl_request', ['member' => ['whitelist.request'], 'moderator' => ['whitelist.request']]);
    schemaGrantOnce($db, 'v115_torrent_reports', ['moderator' => ['panel.reports.torrents.view', 'panel.reports.torrents.handle']]);
    foreach (['v109_base_tags', 'v113_base_tags'] as $mark) if (schemaOnce($db, $mark)) tagsSeedBase($db);
    if (schemaTableExists($db, 'tag_forum_map') && schemaOnce($db, 'v114_forum_lang')) {
        foreach (['x:pl' => 'l:audio_pl', 'x:en' => 'l:audio_en'] as $from => $to) {
            $db->prepare("UPDATE tag_forum_map SET target = ? WHERE target = ?")->execute([$to, $from]);
            if (schemaTableExists($db, 'tag_favourites')) {
                $db->prepare("INSERT IGNORE INTO tag_favourites (user_id, tag, created_at) SELECT user_id, ?, created_at FROM tag_favourites WHERE tag = ?")->execute([$to, $from]);
                $db->prepare("DELETE FROM tag_favourites WHERE tag = ?")->execute([$from]);
            }
        }
    }
    if (schemaOnce($db, 'v114_tag_categories')) tagsCatSeed($db);
    if (schemaOnce($db, 'v100_image_recheck')) {
        $db->exec("UPDATE image_remote r JOIN images i ON i.id = r.image_id
                      SET r.bytes_sha = i.blob_sha, r.checked_at = COALESCE(r.done_at, NOW()),
                          r.check_after = NOW() + INTERVAL FLOOR(1 + RAND() * 168) HOUR
                    WHERE r.status = 'done' AND r.bytes_sha = ''");
    }
    if (schemaOnce($db, 'v101_vote_scale')) {
        $now = (string)($cfg['rep_mode'] ?? 'thumbs') === 'stars' ? 'stars' : 'thumbs';
        $sql = match ($now) {
            'stars' => "UPDATE hash_votes SET scale = CASE WHEN vote = -1 THEN 'thumbs' ELSE 'stars' END",
            default => "UPDATE hash_votes SET scale = CASE WHEN vote >= 2 THEN 'stars' ELSE 'thumbs' END",
        };
        $db->exec($sql);
    }
    if (schemaOnce($db, 'v100_forum_imported')) {
        $db->exec("UPDATE forum_descs SET imported_at = COALESCE(forum_at, updated_at) WHERE import_sha IS NOT NULL AND imported_at IS NULL");
    }

    if (schemaOnce($db, 'v95_formats')) {
        $base = [];
        if (($cfg['desc_allow_bbcode'] ?? '1') === '1') $base[] = 'bbcode';
        if (($cfg['desc_allow_markdown'] ?? '1') === '1') $base[] = 'markdown';
        if (!$base) $base[] = 'bbcode';
        $base[] = 'flarum';
        $ins = $db->prepare("INSERT IGNORE INTO settings (`key`, `value`) VALUES (?, ?)");
        foreach (['message', 'list', 'shout', 'report', 'page', 'mail'] as $place) {
            $ins->execute(['rt_formats_' . $place, implode(',', $base)]);
        }
    }

    schemaGrantOnce($db, 'v88_replies', [
        'member'    => ['comment.reply'],
        'moderator' => ['comment.reply'],
    ]);

    if (schemaOnce($db, 'v72_shout_order_bottom')) {
        $db->exec("UPDATE settings SET `value` = 'bottom' WHERE `key` = 'shout_order' AND `value` = 'top'");
    }

    if (schemaOnce($db, 'v72_account_sides')) {
        $st = $db->prepare("SELECT `value` FROM settings WHERE `key` = 'account_media_side' LIMIT 1");
        $st->execute();
        $old = $st->fetchColumn();
        if ($old !== false && (string)$old === 'left') {
            $ins = $db->prepare("INSERT IGNORE INTO settings (`key`, `value`) VALUES (?, 'left')");
            $ins->execute(['account_picture_side']);
            $ins->execute(['account_cover_side']);
        }
        $db->exec("DELETE FROM settings WHERE `key` = 'account_media_side'");
    }

    require_once dirname(__DIR__) . '/shout.php';
    if (schemaOnce($db, 'v64_emotes')) {
        $seedDir = shoutEmoteSeedDir();
        foreach (is_dir($seedDir) ? (scandir($seedDir) ?: []) : [] as $f) {
            if (!preg_match('/^([a-z0-9_]{2,32})\.svg$/', $f, $m)) continue;
            $bytes = @file_get_contents($seedDir . '/' . $f);
            if ($bytes === false || $bytes === '') continue;
            $kind = shoutEmoteSniff($bytes);
            if ($kind === null) continue;
            $st = $db->prepare("INSERT IGNORE INTO shout_emotes (code, name, mime, bytes, width, height, is_sticker, enabled, uploaded_by, approved_at, sha1, data)
                                VALUES (?, ?, ?, ?, ?, ?, 0, 1, NULL, NOW(), ?, ?)");
            $st->bindValue(1, $m[1]);
            $st->bindValue(2, shoutEmotePrettyName($m[1]));
            $st->bindValue(3, $kind['mime']);
            $st->bindValue(4, strlen($bytes), PDO::PARAM_INT);
            $st->bindValue(5, $kind['w'] > 0 ? $kind['w'] : null, $kind['w'] > 0 ? PDO::PARAM_INT : PDO::PARAM_NULL);
            $st->bindValue(6, $kind['h'] > 0 ? $kind['h'] : null, $kind['h'] > 0 ? PDO::PARAM_INT : PDO::PARAM_NULL);
            $st->bindValue(7, sha1($bytes));
            $st->bindValue(8, $bytes, PDO::PARAM_LOB);
            $st->execute();
        }
    }

    if (schemaOnce($db, 'v65_emote_approved')) {
        $db->exec("UPDATE shout_emotes SET approved_at = created_at WHERE approved_at IS NULL");
    }

    require_once dirname(__DIR__) . '/users.php';
    $owner = ownerAccountEnsure($db, $cfg, defined('ADMIN_PASSWORD_HASH') ? ADMIN_PASSWORD_HASH : '', 'migration');
    if ($owner > 0 && defined('ADMIN_PASSWORD_HASH') && ADMIN_PASSWORD_HASH !== '' && schemaOnce($db, 'v62_mirror_hash')) {
        $db->prepare("UPDATE users SET pass_hash = ? WHERE id = ? AND pass_hash <> ?")->execute([ADMIN_PASSWORD_HASH, $owner, ADMIN_PASSWORD_HASH]);
    }

    schemaGrantOnce($db, 'v24_content_rating', [
        'guest'  => ['rating.vote', 'content.submit', 'content.propose'],
        'member' => ['rating.vote', 'content.submit', 'content.propose'],
    ]);

    schemaAdminGrant($db);

    if (schemaOnce($db, 'v91_account_orphans')) {
        schemaAccountOrphans($db, $cfg);
    }

    if (schemaOnce($db, 'v93_notify_senders')) {
        schemaNotifySenders($db, $cfg);
    }

    if (schemaOnce($db, 'v116_verified_group')) {
        schemaVerifiedGroup($db, $cfg);
    }
    if (schemaOnce($db, 'v117_index_browse')) {
        schemaGrantBrowse($db);
    }
    if (schemaOnce($db, 'v118_account_traces')) schemaAccountTraces($db);
    if (schemaOnce($db, 'v118_api_ban_twins')) schemaApiBanTwins($db);
    if (schemaTableExists($db, 'reports') && schemaTableExists($db, 'archives') && schemaOnce($db, 'v118_report_states')) {
        $db->exec("UPDATE reports SET opened_at = timestamp, checked_at = timestamp WHERE checked = 1");
        $db->exec("UPDATE archives SET checked = 1, opened_at = timestamp, checked_at = timestamp");
    }
    if (schemaOnce($db, 'v118_report_texts')) schemaReportTexts($db, true);
    if (schemaOnce($db, 'v118_dead_marks')) $db->exec("UPDATE whitelist SET dead_since = NULL WHERE dead_since IS NOT NULL");
    if (schemaOnce($db, 'v119_archive_markers')) foreach (glob(dirname(__DIR__, 2) . '/config/archive_*.marker') ?: [] as $f) @unlink($f);
    if (schemaOnce($db, 'v119_covers_own')) {
        foreach (['wl' => 'whitelist', 'idx' => 'hash_content'] as $src => $table) {
            $keys = $db->query("SELECT DISTINCT r.src_key FROM image_refs r JOIN images i ON i.id = r.image_id AND i.source = 'upload' WHERE r.src = '$src'")->fetchAll(PDO::FETCH_COLUMN);
            foreach (array_chunk(array_map('intval', $keys), 500) as $ids) {
                $db->exec("UPDATE desc_facts SET ver = 0 WHERE info_hash IN (SELECT info_hash FROM `$table` WHERE id IN (" . implode(',', $ids) . "))");
            }
        }
    }
    if (schemaOnce($db, 'v119_list_words_age')) $db->exec("UPDATE user_lists SET desc_updated_at = updated_at, updated_at = updated_at WHERE desc_updated_at IS NULL");
    if (schemaOnce($db, 'v119_list_names')) {
        require_once dirname(__DIR__) . '/lists.php';
        $put = $db->prepare("UPDATE user_lists SET name = ?, updated_at = updated_at WHERE id = ?");
        foreach ($db->query("SELECT id, name FROM user_lists")->fetchAll(PDO::FETCH_KEY_PAIR) as $id => $name) {
            $clean = listNameClean((string)$name);
            if ($clean === '') $clean = ($cfg['default_language'] ?? '') === 'pl' ? 'Lista' : 'List';
            if ($clean !== (string)$name) $put->execute([$clean, $id]);
        }
    }
    if (schemaOnce($db, 'v119_two_settings_less')) {
        $was = $db->query("SELECT `key`, value FROM settings WHERE `key` IN ('wl_content_autopublish', 'language_auto')")->fetchAll(PDO::FETCH_KEY_PAIR);
        if (($was['wl_content_autopublish'] ?? '0') === '1') setSetting($db, 'wl_content_review', '0');
        if (($was['language_auto'] ?? '0') === '1') setSetting($db, 'default_language', 'auto');
        $db->exec("DELETE FROM settings WHERE `key` IN ('wl_content_autopublish', 'language_auto')");
    }
    if (schemaOnce($db, 'v123_wallets')) {
        $s = getSettings($db, true);
        $old = array_filter(array_map(fn(string $k): string => trim((string)($s[$k] ?? '')), ['Monero (XMR)' => 'wallet_xmr', 'Bitcoin (BTC)' => 'wallet_btc', 'Ethereum (ETH)' => 'wallet_eth']));
        if ($old && !json_decode((string)($s['donation_fields'] ?? ''), true)) {
            setSetting($db, 'donation_fields', json_encode(array_map(fn(string $label): array => ['label' => $label, 'value' => $old[$label]], array_keys($old)), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));
        }
        $db->exec("DELETE FROM settings WHERE `key` IN ('wallet_btc', 'wallet_eth', 'wallet_xmr')");
    }
    if (schemaOnce($db, 'v121_unread_settings')) $db->exec("DELETE FROM settings WHERE `key` IN ('index_fetched_backfilled_at', 'captcha_pts_login_fail')");
    if (schemaOnce($db, 'v118_audit_lines')) schemaAuditLines($db);
    if (schemaOnce($db, 'v118_message_report_copies')) {
        $db->exec("UPDATE message_reports r JOIN user_messages m ON m.id = r.message_id SET r.snapshot = m.body, r.snapshot_format = m.body_format WHERE r.status = 'open' AND r.snapshot IS NULL");
    }
    if (schemaOnce($db, 'v118_report_limits')) $db->exec("DELETE FROM settings WHERE `key` IN ('delete_captcha_attempts', 'delete_lockout_attempts', 'delete_lockout_minutes')");
    if (schemaOnce($db, 'v118_pass_set')) {
        $db->exec("UPDATE users u SET u.pass_set = 0 WHERE u.sessions_valid_from = 0
                      AND EXISTS (SELECT 1 FROM user_group_members m WHERE m.user_id = u.id AND m.granted_by LIKE 'bridge:%')
                      AND EXISTS (SELECT 1 FROM user_identities i WHERE i.user_id = u.id)");
    }
}

function schemaGrantOnce(PDO $db, string $marker, array $bySlug): int {
    $ins = $db->prepare("INSERT IGNORE INTO settings (`key`, `value`) VALUES (?, ?)");
    $ins->execute(['schema_grant_' . $marker, (string)time()]);
    if ($ins->rowCount() !== 1) return 0;

    $changed = 0;
    foreach ($bySlug as $slug => $perms) {
        $st = $db->prepare("SELECT id, permissions FROM user_groups WHERE slug = ?");
        $st->execute([$slug]);
        $g = $st->fetch(PDO::FETCH_ASSOC);
        if (!$g) continue;
        $cur = json_decode((string)$g['permissions'], true);
        if (!is_array($cur)) $cur = [];
        $before = count($cur);
        foreach ($perms as $perm) if (!array_key_exists($perm, $cur)) $cur[$perm] = true;
        if (count($cur) === $before) continue;
        $db->prepare("UPDATE user_groups SET permissions = ? WHERE id = ?")
           ->execute([json_encode($cur, JSON_UNESCAPED_SLASHES), (int)$g['id']]);
        $changed++;
    }
    schemaAdminGrant($db, array_merge(...array_values(array_map(fn($p) => (array)$p, $bySlug))));
    return $changed;
}

function schemaAdminGrant(PDO $db, ?array $ids = null): array {
    require_once dirname(__DIR__) . '/users.php';
    $caps = userCapabilityPermissions();
    $want = $ids === null ? $caps : array_values(array_intersect($caps, array_map('strval', $ids)));
    if (!$want) return [];
    $st = $db->prepare("SELECT id, permissions FROM user_groups WHERE slug = 'admin'");
    $st->execute();
    $g = $st->fetch(PDO::FETCH_ASSOC);
    if (!$g) return [];
    $cur = json_decode((string)$g['permissions'], true);
    if (!is_array($cur)) $cur = [];
    $added = [];
    foreach ($want as $p) {
        if (empty($cur[$p])) { $cur[$p] = true; $added[] = $p; }
    }
    if (!$added) return [];
    $db->prepare("UPDATE user_groups SET permissions = ? WHERE id = ?")
       ->execute([json_encode($cur, JSON_UNESCAPED_SLASHES), (int)$g['id']]);
    return $added;
}

function schemaReportTexts(PDO $db, bool $write): array {
    $report = ['name', 'representative', 'company', 'objectTitle', 'add_message'];
    $out = [];
    foreach (['reports' => $report, 'archives' => $report, 'appeals' => ['name', 'message'], 'appeal_archives' => ['name', 'message']] as $table => $columns) {
        if (!schemaTableExists($db, $table)) continue;
        $rows = $db->query("SELECT id, " . implode(', ', $columns) . " FROM `$table` WHERE CONCAT_WS(' ', " . implode(', ', $columns) . ") LIKE '%&%'"
                         . ($columns === $report ? ' AND api_client_id IS NULL' : '') . ' ORDER BY id')->fetchAll(PDO::FETCH_ASSOC);
        foreach ($rows as $row) {
            foreach ($columns as $column) {
                $was = (string)$row[$column];
                $is = htmlspecialchars_decode($was, ENT_QUOTES);
                while (in_array($column, ['company', 'representative'], true) && ($next = htmlspecialchars_decode($is, ENT_QUOTES)) !== $is) $is = $next;
                if ($is === $was) continue;
                $out[] = [$table, (int)$row['id'], $column, $was, $is];
                if ($write) $db->prepare("UPDATE `$table` SET `$column` = ? WHERE id = ?")->execute([$is, (int)$row['id']]);
            }
        }
    }
    return $out;
}

function schemaApiBanTwins(PDO $db): void {
    $db->exec("UPDATE api_bans b JOIN (SELECT ip_bucket, MAX(id) AS kept, MAX(expires_at) AS until FROM api_bans
                                        WHERE lifted_at IS NULL AND expires_at > NOW() GROUP BY ip_bucket HAVING COUNT(*) > 1) t ON t.ip_bucket = b.ip_bucket
                  SET b.expires_at = IF(b.id = t.kept, t.until, b.expires_at), b.lifted_at = IF(b.id = t.kept, NULL, NOW()), b.lifted_by = IF(b.id = t.kept, NULL, 'one per address')
                WHERE b.lifted_at IS NULL AND b.expires_at > NOW()");
}

function schemaAuditLines(PDO $db): void {
    require_once dirname(__DIR__) . '/audit.php';
    $put = $db->prepare("UPDATE audit_log SET action_group = ? WHERE action = ? AND action_group <> ?");
    foreach ($db->query("SELECT DISTINCT action FROM audit_log")->fetchAll(PDO::FETCH_COLUMN) as $action) {
        $group = auditGroupOf((string)$action);
        $put->execute([$group, $action, $group]);
    }
    $db->exec("UPDATE audit_log SET actor_type = 'guest', actor_name = '' WHERE actor_type = 'system' AND actor_name = 'system' AND action = 'login.fail'");
    $put = $db->prepare("UPDATE audit_log SET actor_id = NULL, actor_name = '', ip = '', summary = ?, detail = ? WHERE id = ?");
    $lines = $db->query("SELECT id, action, actor_id, actor_name, ip, target_type, detail FROM audit_log WHERE actor_name <> '' AND action IN ('" . implode("', '", AUDIT_REPORTED) . "')");
    foreach ($lines->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $said = auditSay((string)$r['action'], $r['action'] === 'pm.report' ? null : 'creport.file.' . $r['target_type'], []);
        $put->execute([auditWords($said, null, true), json_encode(['_say' => $said, 'reporter' => ['id' => $r['actor_id'], 'name' => $r['actor_name'], 'ip' => $r['ip']]]
            + (array)json_decode((string)$r['detail'], true), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), (int)$r['id']]);
    }
    foreach ($db->query("SELECT id, summary FROM audit_log WHERE action LIKE 'pm.%' AND action <> 'pm.report' AND summary LIKE '% → %'")->fetchAll(PDO::FETCH_KEY_PAIR) as $id => $summary) {
        $db->prepare("UPDATE audit_log SET summary = ? WHERE id = ?")->execute([trim(explode(' → ', $summary, 2)[1]), $id]);
    }
}

function schemaAccountTraces(PDO $db): void {
    $db->exec("UPDATE whitelist w LEFT JOIN users u ON u.id = CAST(JSON_UNQUOTE(JSON_EXTRACT(w.source_ref, '$.id')) AS UNSIGNED)
                                                   AND u.username = JSON_UNQUOTE(JSON_EXTRACT(w.source_ref, '$.user'))
                  SET w.submitter_id = u.id, w.ip = IF(u.id IS NULL, '', w.ip), w.ip_bucket = IF(u.id IS NULL, '', w.ip_bucket)
                WHERE w.source = 'web' AND w.source_ref LIKE '{\"user\":%' AND w.submitter_id IS NULL");
    $db->exec("UPDATE whitelist SET source_ref = NULL WHERE source = 'web' AND source_ref LIKE '{\"user\":%'");
    $db->exec("UPDATE wl_requests SET note = NULL WHERE user_id = 0");
    $db->exec("UPDATE mail_queue q LEFT JOIN users u ON u.id = q.user_id SET q.email = '', q.user_id = NULL WHERE q.user_id IS NOT NULL AND u.id IS NULL AND q.status <> 'queued'");
    $db->exec("UPDATE forum_descs f LEFT JOIN users u ON u.id = f.author_user_id SET f.author_user_id = NULL, f.author_name = NULL, f.author_ext_id = NULL
                WHERE f.author_user_id IS NOT NULL AND u.id IS NULL");
    foreach (['tags' => 'created_by', 'tag_categories' => 'created_by', 'tag_cat_suggestions' => 'decided_by', 'hash_tag_blocks' => 'blocked_by', 'wl_requests' => 'decided_by'] as $table => $column) {
        $db->exec("UPDATE `$table` t LEFT JOIN users u ON u.id = t.`$column` SET t.`$column` = NULL WHERE t.`$column` IS NOT NULL AND u.id IS NULL");
    }
    $db->exec("UPDATE users u JOIN user_group_members m ON m.user_id = u.id AND m.granted_by = 'admin' AND m.note = 'default group' SET u.created_ip = NULL");
    $put = $db->prepare("UPDATE audit_log SET detail = ? WHERE id = ?");
    foreach ($db->query("SELECT id, detail FROM audit_log WHERE action = 'user.create'")->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $d = json_decode((string)$r['detail'], true);
        if (!is_array($d) || !filter_var($d['email'] ?? '', FILTER_VALIDATE_EMAIL)) continue;
        $d['email'] = maskEmail((string)$d['email']);
        $put->execute([json_encode($d, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), (int)$r['id']]);
    }
}

function schemaGrantBrowse(PDO $db): void {
    $put = $db->prepare("UPDATE user_groups SET permissions = ? WHERE id = ?");
    foreach ($db->query("SELECT id, permissions FROM user_groups")->fetchAll(PDO::FETCH_ASSOC) as $g) {
        $p = json_decode((string)$g['permissions'], true);
        if (!is_array($p) || empty($p['index.search']) || array_key_exists('index.browse', $p)) continue;
        $p['index.browse'] = true;
        $put->execute([json_encode($p, JSON_UNESCAPED_SLASHES), (int)$g['id']]);
    }
}

function schemaVerifiedGroup(PDO $db, array $cfg): void {
    $read = static function (PDO $db, string $slug): array {
        $st = $db->prepare("SELECT permissions FROM user_groups WHERE slug = ?");
        $st->execute([$slug]);
        $p = json_decode((string)($st->fetchColumn() ?: ''), true);
        return is_array($p) ? $p : [];
    };
    $json = static fn(array $p): string => json_encode($p ?: new stdClass(), JSON_UNESCAPED_SLASHES);
    $member = $read($db, 'member');
    $put = $db->prepare("UPDATE user_groups SET permissions = ? WHERE id = ?");
    foreach ($db->query("SELECT id, permissions FROM user_groups")->fetchAll(PDO::FETCH_ASSOC) as $g) {
        $p = json_decode((string)$g['permissions'], true);
        if (!is_array($p) || empty($p['index.view']) || array_key_exists('index.search', $p)) continue;
        $p['index.search'] = true;
        $put->execute([$json($p), (int)$g['id']]);
    }
    $guest = $read($db, 'guest');
    $verified = $member;
    if (!empty($verified['index.view'])) $verified['index.search'] = true;
    $db->prepare("INSERT IGNORE INTO user_groups (slug, name, description, color, priority, is_default, is_system, permissions)
                  VALUES ('verified', 'Member verified', ?, '#2e9e5b', 2, 0, 1, ?)")
       ->execute(['Members whose e-mail address is confirmed (every account while the e-mail check is off): added when they open the link from the mail, or by hand.', $json($verified)]);
    $base = $guest;
    if (!empty($member['index.view'])) $base['index.view'] = true;
    $db->prepare("UPDATE user_groups SET permissions = ? WHERE slug = 'member'")->execute([$json($base)]);
    $gid = (int)($db->query("SELECT id FROM user_groups WHERE slug = 'verified'")->fetchColumn() ?: 0);
    if ($gid > 0) {
        $db->prepare("INSERT IGNORE INTO user_group_members (user_id, group_id, granted_by, note)
                      SELECT id, ?, 'system', 'e-mail confirmed' FROM users WHERE email_verified = 1 AND TRIM(COALESCE(email, '')) <> ''")
           ->execute([$gid]);
        if (($cfg['users_require_email_verify'] ?? '1') !== '1') {
            $db->prepare("INSERT IGNORE INTO user_group_members (user_id, group_id, granted_by, note)
                          SELECT id, ?, 'system', 'e-mail check off' FROM users")->execute([$gid]);
        }
    }
}

function schemaAccountOrphans(PDO $db, array $cfg): array {
    $out = ['user_twofa' => 0, 'message_typing' => 0, 'mail_queue' => 0, 'hash_votes' => 0, 'recounted' => 0];
    $steps = [
        'user_twofa'     => "DELETE t FROM user_twofa t LEFT JOIN users u ON u.id = t.user_id WHERE u.id IS NULL",
        'message_typing' => "DELETE y FROM message_typing y LEFT JOIN users u ON u.id = y.user_id WHERE u.id IS NULL",
        'mail_queue'     => "UPDATE mail_queue q LEFT JOIN users u ON u.id = q.user_id
                                SET q.status = 'skipped', q.last_error = 'account deleted'
                              WHERE q.status = 'queued' AND q.user_id IS NOT NULL AND u.id IS NULL",
    ];
    foreach ($steps as $table => $sql) {
        if (schemaTableExists($db, $table)) $out[$table] = (int)$db->exec($sql);
    }
    if (schemaTableExists($db, 'hash_votes')) {
        $hashes = $db->query("SELECT DISTINCT v.info_hash FROM hash_votes v
                                LEFT JOIN users u ON u.id = CAST(v.voter_key AS UNSIGNED)
                               WHERE v.voter_type = 'user' AND u.id IS NULL")->fetchAll(PDO::FETCH_COLUMN);
        if ($hashes) {
            $out['hash_votes'] = (int)$db->exec("DELETE v FROM hash_votes v
                                                   LEFT JOIN users u ON u.id = CAST(v.voter_key AS UNSIGNED)
                                                  WHERE v.voter_type = 'user' AND u.id IS NULL");
            require_once dirname(__DIR__) . '/reputation.php';
            foreach ($hashes as $h) { repRecount($db, (string)$h, $cfg); $out['recounted']++; }
        }
    }
    return $out;
}

function schemaNotifySenders(PDO $db, array $cfg): array {
    $out = ['linked' => 0, 'deleted' => 0, 'unread' => 0];
    if (!schemaTableExists($db, 'user_notifications') || !schemaColumnExists($db, 'user_notifications', 'sender_id')) return $out;
    require_once dirname(__DIR__) . '/lang.php';
    $codes = array_keys(langAvailable());
    $patterns = [];
    foreach (['friend_request', 'friend_accepted'] as $type) {
        foreach ($codes as $code) {
            $sentence = langFor($code, 'notify.' . $type);
            if (substr_count($sentence, ':user') !== 1) continue;
            [$before, $after] = explode(':user', $sentence, 2);
            $patterns[$type][] = '/^' . preg_quote($before, '/') . '(.+?)' . preg_quote($after, '/') . '$/u';
        }
        $patterns[$type] = array_values(array_unique($patterns[$type] ?? []));
    }
    $rows = $db->query("SELECT id, type, title FROM user_notifications
                         WHERE type IN ('friend_request', 'friend_accepted') AND sender_id IS NULL
                         ORDER BY id LIMIT 100000")->fetchAll(PDO::FETCH_ASSOC);
    $find = $db->prepare("SELECT id FROM users WHERE username = ?");
    $link = $db->prepare("UPDATE user_notifications SET sender_id = ? WHERE id = ? AND sender_id IS NULL");
    $drop = $db->prepare("DELETE FROM user_notifications WHERE id = ? AND sender_id IS NULL");
    $known = [];
    foreach ($rows as $r) {
        $name = null;
        foreach ($patterns[(string)$r['type']] ?? [] as $re) {
            if (preg_match($re, (string)$r['title'], $m)) { $name = $m[1]; break; }
        }
        if ($name === null) { $out['unread']++; continue; }
        if (!array_key_exists($name, $known)) {
            $find->execute([$name]);
            $known[$name] = (int)($find->fetchColumn() ?: 0);
        }
        if ($known[$name] > 0) {
            $link->execute([$known[$name], (int)$r['id']]);
            $out['linked'] += $link->rowCount();
        } else {
            $drop->execute([(int)$r['id']]);
            $out['deleted'] += $drop->rowCount();
        }
    }
    return $out;
}
