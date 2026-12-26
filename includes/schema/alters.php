<?php
const SCHEMA_LEFT_COLUMNS = [['user_blocks', 'note', 123], ['antispam_state', 'next_at', 123]];

function schemaAlters(PDO $db): array {
    $out = [];
    foreach (['index_polls' => 'idx_ipoll_ts', 'wl_content_edits' => 'idx_edits_hc', 'hash_votes' => 'idx_votes_hash', 'user_identities' => 'idx_ident_user', 'shouts' => 'idx_shouts_edited_by'] as $table => $index) {
        if (schemaIndexExists($db, $table, $index)) $out[] = "ALTER TABLE `$table` DROP INDEX `$index`";
    }
    if (schemaIndexExists($db, 'hash_votes', 'idx_votes_voter', 'created_at')) {
        $out[] = "ALTER TABLE `hash_votes` DROP INDEX `idx_votes_voter`, ADD KEY `idx_votes_voter` (`voter_type`, `voter_key`, `updated_at`, `id`)";
    }
    if (str_starts_with(schemaColumnCollation($db, 'desc_facts', 'info_hash'), 'ascii')) $out[] = "ALTER TABLE `desc_facts` MODIFY `info_hash` CHAR(40) NOT NULL";
    if (schemaColumnExists($db, 'shouts', 'ip_bucket')) $out[] = "ALTER TABLE `shouts` DROP COLUMN `ip_bucket`";
    $was = (int)$db->query("SELECT `value` FROM settings WHERE `key` = 'schema_version'")->fetchColumn();
    foreach (SCHEMA_LEFT_COLUMNS as [$table, $column, $since]) {
        if ($was >= $since && schemaColumnExists($db, $table, $column)) $out[] = "ALTER TABLE `$table` DROP COLUMN `$column`";
    }
    if (schemaTableExists($db, 'user_favourites') && !schemaColumnExists($db, 'user_favourites', 'bell')) {
        $out[] = "ALTER TABLE `user_favourites` ADD COLUMN `bell` TINYINT NOT NULL DEFAULT 0, ADD COLUMN `bell_at` DATETIME DEFAULT NULL, ADD KEY `idx_fav_bell` (`bell`)";
    }
    if (schemaTableExists($db, 'image_blobs') && !schemaColumnExists($db, 'image_blobs', 'data_thumb')) $out[] = "ALTER TABLE `image_blobs` ADD COLUMN `data_thumb` BLOB DEFAULT NULL";
    if (schemaTableExists($db, 'desc_facts') && !schemaColumnExists($db, 'desc_facts', 'obitrate')) {
        $out[] = "ALTER TABLE `desc_facts` ADD COLUMN `vbitrate_max` INT UNSIGNED DEFAULT NULL, ADD COLUMN `vmode` CHAR(1) CHARACTER SET ascii DEFAULT NULL,
                  ADD COLUMN `obitrate` INT UNSIGNED DEFAULT NULL, ADD COLUMN `obitrate_max` INT UNSIGNED DEFAULT NULL, ADD COLUMN `omode` CHAR(1) CHARACTER SET ascii DEFAULT NULL,
                  ADD COLUMN `abitrate` INT UNSIGNED DEFAULT NULL, ADD COLUMN `abitrate_max` INT UNSIGNED DEFAULT NULL, ADD COLUMN `amode` CHAR(1) CHARACTER SET ascii DEFAULT NULL,
                  ADD COLUMN `acodec` VARCHAR(24) DEFAULT NULL, ADD COLUMN `achannels` VARCHAR(8) CHARACTER SET ascii DEFAULT NULL";
    }
    if (schemaColumnExists($db, 'name_facts', 'tags')) {
        $out[] = "DELETE FROM `name_facts`";
        $out[] = "ALTER TABLE `name_facts` DROP COLUMN `tags`, DROP COLUMN `year`, ADD COLUMN `nf_kind` TINYINT UNSIGNED NOT NULL DEFAULT 0,
                  ADD COLUMN `nf_res` TINYINT UNSIGNED NOT NULL DEFAULT 0, ADD COLUMN `nf_year` SMALLINT UNSIGNED NOT NULL DEFAULT 0,
                  ADD COLUMN `nf_bits` BIGINT UNSIGNED NOT NULL DEFAULT 0, ADD KEY `idx_nf` (`nf_kind`, `nf_res`, `nf_year`, `nf_bits`)";
        $out[] = "UPDATE `settings` SET `value` = '' WHERE `key` = 'name_facts_cursor'";
    }
    if (!schemaColumnExists($db, 'banned_hashes', 'name')) {
        $out[] = "ALTER TABLE `banned_hashes` ADD COLUMN `name` VARCHAR(255) DEFAULT NULL";
    }
    if (!schemaColumnExists($db, 'api_clients', 'scope')) {
        $out[] = "ALTER TABLE `api_clients` ADD COLUMN `scope` VARCHAR(32) NOT NULL DEFAULT 'whitelist'";
    }
    if (!schemaColumnExists($db, 'net_samples', 'pps_listed')) {
        $out[] = "ALTER TABLE `net_samples` ADD COLUMN `pps_listed` INT UNSIGNED NOT NULL DEFAULT 0";
    }
    if (!schemaColumnExists($db, 'net_samples', 'ping_x10')) {
        $out[] = "ALTER TABLE `net_samples` ADD COLUMN `ping_x10` SMALLINT UNSIGNED DEFAULT NULL";
    }
    if (!schemaColumnExists($db, 'net_samples', 'load_x100')) {
        $out[] = "ALTER TABLE `net_samples` ADD COLUMN `load_x100` SMALLINT UNSIGNED DEFAULT NULL";
    }
    if (!schemaColumnExists($db, 'net_samples', 'tcp_retrans_x10')) {
        $out[] = "ALTER TABLE `net_samples` ADD COLUMN `tcp_retrans_x10` SMALLINT UNSIGNED DEFAULT NULL";
    }
    $aparts = [];
    foreach ([
        'rl_min_start'     => "ADD COLUMN `rl_min_start` DATETIME DEFAULT NULL",
        'rl_min_count'     => "ADD COLUMN `rl_min_count` INT UNSIGNED NOT NULL DEFAULT 0",
        'rl_day'           => "ADD COLUMN `rl_day` DATE DEFAULT NULL",
        'rl_day_bytes'     => "ADD COLUMN `rl_day_bytes` BIGINT UNSIGNED NOT NULL DEFAULT 0",
        'rl_blocked_count' => "ADD COLUMN `rl_blocked_count` BIGINT UNSIGNED NOT NULL DEFAULT 0",
    ] as $col => $sql) {
        if (!schemaColumnExists($db, 'api_clients', $col)) $aparts[] = $sql;
    }
    if ($aparts) $out[] = "ALTER TABLE `api_clients` " . implode(', ', $aparts);
    if (!schemaColumnExists($db, 'api_clients', 'image_domains')) {
        $out[] = "ALTER TABLE `api_clients` ADD COLUMN `image_domains` VARCHAR(1000) NOT NULL DEFAULT ''";
    }
    $dparts = [];
    if (!schemaColumnExists($db, 'api_clients', 'describe_mode')) $dparts[] = "ADD COLUMN `describe_mode` VARCHAR(8) NOT NULL DEFAULT 'off'";
    if (!schemaColumnExists($db, 'api_clients', 'describe_accounts')) $dparts[] = "ADD COLUMN `describe_accounts` INT UNSIGNED DEFAULT NULL";
    if (!schemaColumnExists($db, 'api_clients', 'image_consent')) $dparts[] = "ADD COLUMN `image_consent` TINYINT(1) DEFAULT NULL";
    if (!schemaColumnExists($db, 'api_clients', 'image_consent_at')) $dparts[] = "ADD COLUMN `image_consent_at` DATETIME DEFAULT NULL";
    if (!schemaColumnExists($db, 'api_clients', 'tags_import')) $dparts[] = "ADD COLUMN `tags_import` TINYINT(1) NOT NULL DEFAULT 0";
    if (!schemaColumnExists($db, 'api_clients', 'old_key_id')) $dparts[] = "ADD COLUMN `old_key_id` CHAR(16) DEFAULT NULL";
    if (schemaTableExists($db, 'name_facts') && schemaColumnExists($db, 'name_facts', 'nf_year')) {
        $titled = schemaColumnExists($db, 'name_facts', 'nf_title');
        if (!$titled) $out[] = "ALTER TABLE `name_facts` ADD COLUMN `nf_title` BIGINT UNSIGNED NOT NULL DEFAULT 0";
        foreach (['idx_nf_year' => '(`nf_year`, `info_hash`)', 'idx_nf_title' => '(`nf_title`, `nf_year`)'] as $index => $on) {
            if (schemaIndexExists($db, 'name_facts', $index)) continue;
            if (schemaHeavyAllowed()) {
                $alter = "ALTER TABLE `name_facts` ADD KEY `$index` $on";
                $out[] = [$alter . ", ALGORITHM=INPLACE, LOCK=NONE", $alter];
            } else {
                schemaDeferHeavy("name_facts: $index");
            }
        }
    }
    if (schemaTableExists($db, 'hash_tags') && !schemaColumnExists($db, 'hash_tags', 'pending')) {
        $out[] = "ALTER TABLE `hash_tags` ADD COLUMN `pending` TINYINT NOT NULL DEFAULT 0, ADD KEY `idx_ht_pending` (`pending`, `created_at`)";
    }
    if (schemaTableExists($db, 'tags') && !schemaColumnExists($db, 'tags', 'category_id')) {
        $out[] = "ALTER TABLE `tags` ADD COLUMN `category_id` INT UNSIGNED DEFAULT NULL, ADD KEY `idx_tags_cat` (`category_id`)";
    }
    if (schemaTableExists($db, 'tag_categories') && !schemaColumnExists($db, 'tag_categories', 'group_id')) {
        $out[] = "ALTER TABLE `tag_categories` ADD COLUMN `group_id` INT UNSIGNED DEFAULT NULL, ADD KEY `idx_tc_group` (`group_id`)";
    }
    if (schemaTableExists($db, 'hash_tag_log') && !str_contains((string)schemaColumnType($db, 'hash_tag_log', 'action'), "'merge'")) {
        $out[] = "ALTER TABLE `hash_tag_log` MODIFY `action` ENUM('add','remove','approve','reject','block','merge') NOT NULL";
    }
    if ($dparts) $out[] = "ALTER TABLE `api_clients` " . implode(', ', $dparts);
    $parts = [];
    if (!schemaColumnExists($db, 'index_hashes', 'meta_source')) {
        $parts[] = "ADD COLUMN `meta_source` VARCHAR(24) DEFAULT NULL";
    }
    if (!schemaColumnExists($db, 'index_hashes', 'meta_origin_at')) {
        $parts[] = "ADD COLUMN `meta_origin_at` DATETIME DEFAULT NULL";
    }
    if (!schemaIndexExists($db, 'index_hashes', 'idx_index_meta_fetched')) {
        $parts[] = "ADD KEY `idx_index_meta_fetched` (`meta_fetched_at`)";
    }
    if ($parts) {
        if (schemaHeavyAllowed()) {
            $alter = "ALTER TABLE `index_hashes` " . implode(', ', $parts);
            $out[] = [$alter . ", ALGORITHM=INSTANT", $alter . ", ALGORITHM=INPLACE", $alter];
        } else {
            schemaDeferHeavy('index_hashes: ' . implode(', ', $parts));
        }
    }
    if (!schemaColumnExists($db, 'page_content', 'lang')) {
        $out[] = "ALTER TABLE `page_content` ADD COLUMN `lang` VARCHAR(3) NOT NULL DEFAULT 'en',
                  DROP PRIMARY KEY, ADD PRIMARY KEY (`page`, `lang`)";
    }

    if (schemaTableExists($db, 'user_lists') && !schemaColumnExists($db, 'user_lists', 'desc_updated_at')) {
        $out[] = "ALTER TABLE `user_lists` ADD COLUMN `desc_updated_at` DATETIME DEFAULT NULL";
    }

    if (!schemaColumnExists($db, 'page_content', 'draft_body')) {
        $out[] = "ALTER TABLE `page_content` ADD COLUMN `draft_body` MEDIUMTEXT DEFAULT NULL,
                  ADD COLUMN `draft_format` ENUM('bbcode','markdown','flarum') DEFAULT NULL, ADD COLUMN `draft_at` DATETIME DEFAULT NULL";
    }

    $uparts = [];
    if (!schemaColumnExists($db, 'users', 'pending_email')) $uparts[] = "ADD COLUMN `pending_email` VARCHAR(190) DEFAULT NULL";
    if (!schemaColumnExists($db, 'users', 'email_changed_at')) $uparts[] = "ADD COLUMN `email_changed_at` DATETIME DEFAULT NULL";
    if (!schemaColumnExists($db, 'users', 'bulk_optout')) $uparts[] = "ADD COLUMN `bulk_optout` TINYINT(1) NOT NULL DEFAULT 0";
    if (!schemaColumnExists($db, 'users', 'language')) $uparts[] = "ADD COLUMN `language` VARCHAR(3) DEFAULT NULL";
    if (!schemaColumnExists($db, 'users', 'fav_public')) $uparts[] = "ADD COLUMN `fav_public` TINYINT(1) NOT NULL DEFAULT 0";
    if (!schemaColumnExists($db, 'users', 'fav_listed')) $uparts[] = "ADD COLUMN `fav_listed` TINYINT(1) NOT NULL DEFAULT 0";
    if (!schemaColumnExists($db, 'users', 'lists_public')) $uparts[] = "ADD COLUMN `lists_public` TINYINT(1) NOT NULL DEFAULT 0";
    if (!schemaColumnExists($db, 'users', 'votes_public')) $uparts[] = "ADD COLUMN `votes_public` TINYINT(1) NOT NULL DEFAULT 0";
    if (!schemaColumnExists($db, 'users', 'votes_listed')) $uparts[] = "ADD COLUMN `votes_listed` TINYINT(1) NOT NULL DEFAULT 0";
    if (!schemaColumnExists($db, 'users', 'content_credit_public')) $uparts[] = "ADD COLUMN `content_credit_public` TINYINT(1) NOT NULL DEFAULT 1";
    if (!schemaColumnExists($db, 'users', 'descriptions_public')) $uparts[] = "ADD COLUMN `descriptions_public` TINYINT(1) NOT NULL DEFAULT 0";
    if (!schemaColumnExists($db, 'users', 'pm_who')) $uparts[] = "ADD COLUMN `pm_who` ENUM('all','friends','nobody') DEFAULT NULL";
    if (!schemaColumnExists($db, 'users', 'profile_listed')) $uparts[] = "ADD COLUMN `profile_listed` TINYINT(1) NOT NULL DEFAULT 0";
    if (!schemaColumnExists($db, 'users', 'sessions_valid_from')) $uparts[] = "ADD COLUMN `sessions_valid_from` BIGINT UNSIGNED NOT NULL DEFAULT 0";
    if (!schemaColumnExists($db, 'users', 'pm_muted_until')) $uparts[] = "ADD COLUMN `pm_muted_until` DATETIME DEFAULT NULL";
    if (!schemaColumnExists($db, 'users', 'banned_until')) $uparts[] = "ADD COLUMN `banned_until` DATETIME DEFAULT NULL";
    if (!schemaColumnExists($db, 'users', 'sound_prefs')) $uparts[] = "ADD COLUMN `sound_prefs` VARCHAR(600) DEFAULT NULL";
    if (!schemaColumnExists($db, 'users', 'shout_seen_id')) $uparts[] = "ADD COLUMN `shout_seen_id` BIGINT UNSIGNED NOT NULL DEFAULT 0";
    if (!schemaColumnExists($db, 'users', 'timezone')) $uparts[] = "ADD COLUMN `timezone` VARCHAR(64) DEFAULT NULL";
    foreach ([
        'avatar_sha'  => "ADD COLUMN `avatar_sha` CHAR(40) DEFAULT NULL",
        'avatar_x'    => "ADD COLUMN `avatar_x` DECIMAL(5,2) NOT NULL DEFAULT 50.00",
        'avatar_y'    => "ADD COLUMN `avatar_y` DECIMAL(5,2) NOT NULL DEFAULT 50.00",
        'avatar_zoom' => "ADD COLUMN `avatar_zoom` DECIMAL(4,2) NOT NULL DEFAULT 1.00",
        'cover_sha'   => "ADD COLUMN `cover_sha` CHAR(40) DEFAULT NULL",
        'cover_x'     => "ADD COLUMN `cover_x` DECIMAL(5,2) NOT NULL DEFAULT 50.00",
        'cover_y'     => "ADD COLUMN `cover_y` DECIMAL(5,2) NOT NULL DEFAULT 50.00",
        'cover_zoom'  => "ADD COLUMN `cover_zoom` DECIMAL(4,2) NOT NULL DEFAULT 1.00",
    ] as $mcol => $msql) {
        if (!schemaColumnExists($db, 'users', $mcol)) $uparts[] = $msql;
    }
    if (!schemaColumnExists($db, 'users', 'bio')) $uparts[] = "ADD COLUMN `bio` TEXT DEFAULT NULL";
    if (!schemaColumnExists($db, 'users', 'bio_updated_at')) $uparts[] = "ADD COLUMN `bio_updated_at` DATETIME DEFAULT NULL";
    if (!schemaColumnExists($db, 'users', 'comment_notify')) $uparts[] = "ADD COLUMN `comment_notify` TINYINT UNSIGNED NOT NULL DEFAULT 31";
    if ($uparts) $out[] = "ALTER TABLE `users` " . implode(', ', $uparts);
    if (schemaColumnExists($db, 'users', 'comment_notify') && schemaColumnDefault($db, 'users', 'comment_notify') === '15') {
        $out[] = "UPDATE `users` SET `comment_notify` = `comment_notify` | 16";
        $out[] = "ALTER TABLE `users` ALTER COLUMN `comment_notify` SET DEFAULT 31";
    }

    if (!schemaColumnExists($db, 'user_notifications', 'link')) {
        $out[] = "ALTER TABLE `user_notifications` ADD COLUMN `link` VARCHAR(255) DEFAULT NULL";
    }

    $un = [];
    if (!schemaColumnExists($db, 'user_notifications', 'sender_id')) $un[] = "ADD COLUMN `sender_id` INT UNSIGNED DEFAULT NULL";
    if (!schemaIndexExists($db, 'user_notifications', 'idx_un_sender')) $un[] = "ADD KEY `idx_un_sender` (`sender_id`)";
    if (!schemaIndexExists($db, 'user_notifications', 'idx_un_link')) $un[] = "ADD KEY `idx_un_link` (`link`(100))";
    if ($un) $out[] = "ALTER TABLE `user_notifications` " . implode(', ', $un);

    $wparts = [];
    if (!schemaColumnExists($db, 'whitelist', 'submitter_id')) $wparts[] = "ADD COLUMN `submitter_id` INT UNSIGNED DEFAULT NULL";
    if (!schemaColumnExists($db, 'whitelist', 'submitter_public')) $wparts[] = "ADD COLUMN `submitter_public` TINYINT(1) NOT NULL DEFAULT 0";
    if (!schemaColumnExists($db, 'whitelist', 'review_status')) {
        $wparts[] = "ADD COLUMN `review_status` ENUM('none','pending','approved','rejected') NOT NULL DEFAULT 'none'";
    }
    if (!schemaColumnExists($db, 'whitelist', 'review_note')) $wparts[] = "ADD COLUMN `review_note` VARCHAR(255) DEFAULT NULL";
    if (!schemaColumnExists($db, 'whitelist', 'reviewed_at')) $wparts[] = "ADD COLUMN `reviewed_at` DATETIME DEFAULT NULL";
    if ($wparts) $out[] = "ALTER TABLE `whitelist` " . implode(', ', $wparts);
    if (!schemaIndexExists($db, 'whitelist', 'idx_wl_submitter')) {
        $out[] = "ALTER TABLE `whitelist` ADD KEY `idx_wl_submitter` (`submitter_id`, `created_at`)";
    }
    if (!schemaIndexExists($db, 'whitelist', 'idx_wl_review')) {
        $out[] = "ALTER TABLE `whitelist` ADD KEY `idx_wl_review` (`review_status`, `created_at`)";
    }

    $aparts = [];
    if (!schemaColumnExists($db, 'api_clients', 'auto_approve')) {
        $aparts[] = "ADD COLUMN `auto_approve` TINYINT(1) NOT NULL DEFAULT 1";
    }
    if (!schemaColumnExists($db, 'api_clients', 'required_fields')) {
        $aparts[] = "ADD COLUMN `required_fields` VARCHAR(255) NOT NULL DEFAULT ''";
    }
    if ($aparts) $out[] = "ALTER TABLE `api_clients` " . implode(', ', $aparts);

    $mtParts = [];
    foreach (['u_low_cleared_id', 'u_high_cleared_id'] as $mtCol) {
        if (!schemaColumnExists($db, 'message_threads', $mtCol)) {
            $mtParts[] = "ADD COLUMN `$mtCol` BIGINT UNSIGNED NOT NULL DEFAULT 0";
        }
    }
    if ($mtParts) $out[] = "ALTER TABLE `message_threads` " . implode(', ', $mtParts);
    foreach (schemaPmTrashMigration($db) as $mtSql) $out[] = $mtSql;

    if (!schemaColumnExists($db, 'whitelist', 'content_user_id')) {
        $out[] = "ALTER TABLE `whitelist` ADD COLUMN `content_user_id` INT UNSIGNED DEFAULT NULL";
    }
    if (!schemaColumnExists($db, 'wl_content_edits', 'hash_content_id')) {
        $out[] = "ALTER TABLE `wl_content_edits` MODIFY COLUMN `whitelist_id` INT UNSIGNED DEFAULT NULL,
                  ADD COLUMN `hash_content_id` INT UNSIGNED DEFAULT NULL";
    }

    if (!schemaColumnExists($db, 'message_reports', 'reply')) {
        $out[] = "ALTER TABLE `message_reports` ADD COLUMN `reply` TEXT DEFAULT NULL";
    }

    if (!schemaColumnExists($db, 'message_reports', 'snapshot')) {
        $out[] = "ALTER TABLE `message_reports` ADD COLUMN `outcome` VARCHAR(16) NOT NULL DEFAULT '', ADD COLUMN `snapshot` MEDIUMTEXT DEFAULT NULL,
                  ADD COLUMN `snapshot_format` VARCHAR(16) NOT NULL DEFAULT 'bbcode'";
    }

    $hparts = [];
    if (!schemaColumnExists($db, 'hash_comments', 'parent_id')) $hparts[] = "ADD COLUMN `parent_id` BIGINT UNSIGNED DEFAULT NULL AFTER `info_hash`";
    if (!schemaColumnExists($db, 'hash_comments', 'root_id')) $hparts[] = "ADD COLUMN `root_id` BIGINT UNSIGNED DEFAULT NULL AFTER `parent_id`";
    if (!schemaColumnExists($db, 'hash_comments', 'depth')) $hparts[] = "ADD COLUMN `depth` TINYINT UNSIGNED NOT NULL DEFAULT 0 AFTER `root_id`";
    if (!schemaIndexExists($db, 'hash_comments', 'idx_hc_thread')) $hparts[] = "ADD KEY `idx_hc_thread` (`info_hash`, `root_id`, `id`, `status`)";
    if ($hparts && schemaTableExists($db, 'hash_comments')) $out[] = "ALTER TABLE `hash_comments` " . implode(', ', $hparts);

    if (!schemaColumnExists($db, 'shout_emotes', 'approved_at')) {
        $out[] = "ALTER TABLE `shout_emotes` ADD COLUMN `approved_at` DATETIME DEFAULT NULL";
    }

    $sparts = [];
    if (schemaTableExists($db, 'shouts')) {
        if (!schemaColumnExists($db, 'shouts', 'is_system')) $sparts[] = "ADD COLUMN `is_system` TINYINT(1) NOT NULL DEFAULT 0";
        if (!schemaColumnExists($db, 'shouts', 'pinned_at')) $sparts[] = "ADD COLUMN `pinned_at` DATETIME DEFAULT NULL";
        if (!schemaColumnExists($db, 'shouts', 'pinned_by')) $sparts[] = "ADD COLUMN `pinned_by` INT UNSIGNED DEFAULT NULL";
        if (!schemaColumnNullable($db, 'shouts', 'user_id')) $sparts[] = "MODIFY COLUMN `user_id` INT UNSIGNED DEFAULT NULL";
        if (!schemaIndexExists($db, 'shouts', 'idx_shouts_pinned')) $sparts[] = "ADD KEY `idx_shouts_pinned` (`pinned_at`)";
    }
    if ($sparts) $out[] = "ALTER TABLE `shouts` " . implode(', ', $sparts);

    $eparts = [];
    if (schemaTableExists($db, 'shouts')) {
        if (!schemaColumnExists($db, 'shouts', 'edited_at')) $eparts[] = "ADD COLUMN `edited_at` DATETIME DEFAULT NULL";
        if (!schemaColumnExists($db, 'shouts', 'edited_by')) $eparts[] = "ADD COLUMN `edited_by` INT UNSIGNED DEFAULT NULL";
    }
    if ($eparts) $out[] = "ALTER TABLE `shouts` " . implode(', ', $eparts);
    if (schemaTableExists($db, 'shout_mentions') && !schemaColumnExists($db, 'shout_mentions', 'late')) {
        $out[] = "ALTER TABLE `shout_mentions` ADD COLUMN `late` TINYINT(1) NOT NULL DEFAULT 0";
    }

    if (schemaTableExists($db, 'user_identities') && !schemaColumnExists($db, 'user_identities', 'left_at')) {
        $out[] = "ALTER TABLE `user_identities` ADD COLUMN `left_at` DATETIME DEFAULT NULL AFTER `logout_at`";
    }
    if (!schemaColumnExists($db, 'users', 'delete_after')) $out[] = "ALTER TABLE `users` ADD COLUMN `delete_after` DATETIME DEFAULT NULL AFTER `email_changed_at`";
    if (!schemaColumnExists($db, 'users', 'pass_set')) $out[] = "ALTER TABLE `users` ADD COLUMN `pass_set` TINYINT(1) NOT NULL DEFAULT 1 AFTER `pass_hash`";
    if (schemaTableExists($db, 'user_twofa') && !schemaColumnExists($db, 'user_twofa', 'warned_at')) {
        $out[] = "ALTER TABLE `user_twofa` ADD COLUMN `warned_at` DATETIME DEFAULT NULL";
    }
    if (schemaTableExists($db, 'audit_log') && !str_contains((string)schemaColumnType($db, 'audit_log', 'actor_type'), "'guest'")) {
        $out[] = "ALTER TABLE `audit_log` MODIFY COLUMN `actor_type` ENUM('owner','admin','moderator','user','api','system','guest') NOT NULL DEFAULT 'system'";
    }
    $tparts = [];
    if (!schemaColumnExists($db, 'user_tokens', 'ip')) $tparts[] = "ADD COLUMN `ip` VARCHAR(45) DEFAULT NULL";
    if (!schemaColumnExists($db, 'user_tokens', 'ua')) $tparts[] = "ADD COLUMN `ua` VARCHAR(255) DEFAULT NULL";
    if (!schemaColumnExists($db, 'user_tokens', 'first_at')) $tparts[] = "ADD COLUMN `first_at` DATETIME DEFAULT NULL AFTER `used_at`";
    foreach (['device' => 'CHAR(16)', 'seen_at' => 'DATETIME', 'data' => 'VARCHAR(1000)'] as $col => $type) {
        if (!schemaColumnExists($db, 'user_tokens', $col)) $tparts[] = "ADD COLUMN `$col` $type DEFAULT NULL";
    }
    if ($tparts) $out[] = "ALTER TABLE `user_tokens` " . implode(', ', $tparts);

    foreach (schemaListDescMigration($db) as $sql) $out[] = $sql;
    foreach (schemaListVisibilityMigration($db) as $sql) $out[] = $sql;

    foreach (['reports', 'archives'] as $rt) {
        if (!schemaTableExists($db, $rt)) continue;
        if (!schemaColumnExists($db, $rt, 'api_client_id')) {
            $out[] = "ALTER TABLE `$rt` ADD COLUMN `api_client_id` INT UNSIGNED DEFAULT NULL";
        }
        if (!schemaIndexExists($db, $rt, 'idx_' . $rt . '_api_client')) {
            $out[] = "ALTER TABLE `$rt` ADD INDEX `idx_" . $rt . "_api_client` (`api_client_id`)";
        }
        if (!schemaColumnExists($db, $rt, 'checked_at')) {
            $out[] = "ALTER TABLE `$rt` ADD COLUMN `opened_at` DATETIME DEFAULT NULL, ADD COLUMN `checked_at` DATETIME DEFAULT NULL, ADD COLUMN `statement` VARCHAR(1000) DEFAULT NULL";
        }
        if (!schemaColumnExists($db, $rt, 'hide_public')) {
            $out[] = "ALTER TABLE `$rt` ADD COLUMN `hide_public` TINYINT(1) NOT NULL DEFAULT 0, ADD COLUMN `no_mail` TINYINT(1) NOT NULL DEFAULT 0";
        }
        if (!schemaColumnExists($db, $rt, 'group_id')) {
            $out[] = "ALTER TABLE `$rt` ADD COLUMN `group_id` INT DEFAULT NULL, ADD INDEX `idx_" . $rt . "_group` (`group_id`)";
        }
    }
    if (!schemaColumnExists($db, 'api_clients', 'abuse_auto_block')) {
        $out[] = "ALTER TABLE `api_clients` ADD COLUMN `abuse_auto_block` TINYINT(1) NOT NULL DEFAULT 0";
    }

    foreach (['user_identities' => ['external_id', 191], 'user_group_orders' => ['order_id', 64]] as $table => [$column, $size]) {
        if (schemaColumnExists($db, $table, $column) && schemaColumnCollation($db, $table, $column) !== 'utf8mb4_bin') {
            $out[] = "ALTER TABLE `$table` MODIFY `$column` VARCHAR($size) COLLATE utf8mb4_bin NOT NULL";
        }
    }

    $wparts = [];
    if (!schemaColumnExists($db, 'whitelist', 'source_url')) {
        $wparts[] = "ADD COLUMN `source_url` VARCHAR(500) DEFAULT NULL";
    }
    if (!schemaColumnExists($db, 'whitelist', 'description')) {
        $wparts[] = "ADD COLUMN `description` MEDIUMTEXT DEFAULT NULL";
    }
    if (!schemaColumnExists($db, 'whitelist', 'description_format')) {
        $wparts[] = "ADD COLUMN `description_format` ENUM('markdown','bbcode','flarum') NOT NULL DEFAULT 'bbcode'";
    }
    if (!schemaColumnExists($db, 'whitelist', 'content_status')) {
        $wparts[] = "ADD COLUMN `content_status` ENUM('none','pending','approved','rejected') NOT NULL DEFAULT 'none'";
    }
    if (!schemaColumnExists($db, 'whitelist', 'content_reviewed_at')) {
        $wparts[] = "ADD COLUMN `content_reviewed_at` DATETIME DEFAULT NULL";
    }
    if (!schemaColumnExists($db, 'whitelist', 'content_rejected_note')) {
        $wparts[] = "ADD COLUMN `content_rejected_note` VARCHAR(255) DEFAULT NULL";
    }
    if (!schemaColumnExists($db, 'whitelist', 'probe_status')) {
        $wparts[] = "ADD COLUMN `probe_status` ENUM('none','probing','passed','failed') NOT NULL DEFAULT 'none'";
    }
    if (!schemaColumnExists($db, 'whitelist', 'probe_started_at')) {
        $wparts[] = "ADD COLUMN `probe_started_at` DATETIME DEFAULT NULL";
    }
    if (!schemaColumnExists($db, 'whitelist', 'probe_error')) {
        $wparts[] = "ADD COLUMN `probe_error` VARCHAR(255) DEFAULT NULL";
    }
    if (!schemaIndexExists($db, 'whitelist', 'idx_whitelist_probe')) {
        $wparts[] = "ADD KEY `idx_whitelist_probe` (`probe_status`, `probe_started_at`)";
    }
    if (!schemaColumnExists($db, 'whitelist', 'dead_since')) {
        $wparts[] = "ADD COLUMN `dead_since` DATETIME DEFAULT NULL";
    }
    if (!schemaColumnExists($db, 'whitelist', 'empty_since')) {
        $wparts[] = "ADD COLUMN `empty_since` DATETIME DEFAULT NULL";
        $wparts[] = "ADD KEY `idx_whitelist_empty` (`empty_since`)";
    }
    if (!schemaIndexExists($db, 'whitelist', 'idx_whitelist_dead')) {
        $wparts[] = "ADD KEY `idx_whitelist_dead` (`dead_since`)";
    }
    if (!schemaIndexExists($db, 'whitelist', 'idx_whitelist_content')) {
        $wparts[] = "ADD KEY `idx_whitelist_content` (`content_status`, `created_at`)";
    }
    if ($wparts) $out[] = "ALTER TABLE `whitelist` " . implode(', ', $wparts);

    foreach (['whitelist', 'hash_content'] as $ct) {
        if (!schemaColumnExists($db, $ct, 'content_credits')) $out[] = "ALTER TABLE `$ct` ADD COLUMN `content_credits` TEXT DEFAULT NULL";
    }
    $eparts = [];
    if (!schemaColumnExists($db, 'wl_content_edits', 'kind')) $eparts[] = "ADD COLUMN `kind` ENUM('rewrite','edit') NOT NULL DEFAULT 'rewrite'";
    if (!schemaColumnExists($db, 'wl_content_edits', 'base_sha')) $eparts[] = "ADD COLUMN `base_sha` CHAR(64) CHARACTER SET ascii DEFAULT NULL";
    if (!schemaIndexExists($db, 'wl_content_edits', 'idx_edits_user')) $eparts[] = "ADD KEY `idx_edits_user` (`user_id`, `created_at`)";
    if ($eparts) $out[] = "ALTER TABLE `wl_content_edits` " . implode(', ', $eparts);
    $kparts = [];
    if (!schemaIndexExists($db, 'wl_content_edits', 'idx_edits_wl_status')) $kparts[] = "ADD KEY `idx_edits_wl_status` (`whitelist_id`, `status`)";
    if (!schemaIndexExists($db, 'wl_content_edits', 'idx_edits_hc_status')) $kparts[] = "ADD KEY `idx_edits_hc_status` (`hash_content_id`, `status`)";
    if ($kparts) $out[] = "ALTER TABLE `wl_content_edits` " . implode(', ', $kparts);
    foreach (['whitelist', 'hash_content'] as $ct) {
        $out[] = "UPDATE `$ct` t LEFT JOIN `users` u ON u.id = t.content_user_id
                     SET t.content_credits = CONCAT('[{\"u\":', IF(u.id IS NULL, 0, t.content_user_id), ',\"k\":\"f\",\"t\":',
                                                    UNIX_TIMESTAMP(COALESCE(t.content_reviewed_at, t.created_at)), '}]')
                   WHERE t.content_credits IS NULL AND t.content_user_id > 0 AND t.content_status <> 'none'";
        $out[] = "UPDATE `$ct` t LEFT JOIN `users` u ON u.id = t.content_user_id SET t.content_user_id = NULL
                   WHERE t.content_user_id IS NOT NULL AND u.id IS NULL";
    }

    foreach (['index_hashes', 'whitelist'] as $rt) {
        $rparts = [];
        if (!schemaColumnExists($db, $rt, 'votes_up'))   $rparts[] = "ADD COLUMN `votes_up` INT UNSIGNED NOT NULL DEFAULT 0";
        if (!schemaColumnExists($db, $rt, 'votes_down')) $rparts[] = "ADD COLUMN `votes_down` INT UNSIGNED NOT NULL DEFAULT 0";
        if (!schemaColumnExists($db, $rt, 'score_x100')) $rparts[] = "ADD COLUMN `score_x100` SMALLINT UNSIGNED NOT NULL DEFAULT 0";
        if (!schemaColumnExists($db, $rt, 'votes_count')) $rparts[] = "ADD COLUMN `votes_count` INT UNSIGNED NOT NULL DEFAULT 0";
        if (!$rparts) continue;
        if ($rt === 'whitelist') {
            $out[] = "ALTER TABLE `whitelist` " . implode(', ', $rparts);
        } elseif (schemaHeavyAllowed()) {
            $alter = "ALTER TABLE `index_hashes` " . implode(', ', $rparts);
            $out[] = [$alter . ", ALGORITHM=INSTANT", $alter . ", ALGORITHM=INPLACE", $alter];
        } else {
            schemaDeferHeavy('index_hashes: ' . implode(', ', $rparts));
        }
    }

    foreach (['stats_samples', 'stats_samples_5m', 'stats_samples_1h'] as $stTable) {
        if (!schemaColumnExists($db, $stTable, 'index_fetched')) {
            $out[] = "ALTER TABLE `$stTable` ADD COLUMN `index_fetched` INT UNSIGNED DEFAULT NULL";
        } elseif (!schemaColumnNullable($db, $stTable, 'index_fetched')) {
            $out[] = "ALTER TABLE `$stTable` MODIFY COLUMN `index_fetched` INT UNSIGNED DEFAULT NULL";
            $out[] = "UPDATE `$stTable` SET `index_fetched` = NULL WHERE `index_fetched` = 0";
        }
    }

    if (!schemaColumnExists($db, 'mail_queue', 'format')) {
        $out[] = "ALTER TABLE `mail_queue` ADD COLUMN `format` ENUM('plain','bbcode','markdown','flarum') NOT NULL DEFAULT 'plain'";
    }

    $mq = [];
    if (schemaColumnType($db, 'mail_queue', 'format') !== "enum('plain','bbcode','markdown','html','flarum')") {
        $mq[] = "MODIFY COLUMN `format` ENUM('plain','bbcode','markdown','html','flarum') NOT NULL DEFAULT 'plain'";
    }
    if (!schemaColumnExists($db, 'mail_queue', 'frame')) $mq[] = "ADD COLUMN `frame` ENUM('site','none') NOT NULL DEFAULT 'site'";
    if ($mq) $out[] = "ALTER TABLE `mail_queue` " . implode(', ', $mq);

    $rn = [];
    if (!schemaColumnExists($db, 'user_notifications', 'rich')) $rn[] = "ADD COLUMN `rich` MEDIUMTEXT DEFAULT NULL";
    if (!schemaColumnExists($db, 'user_notifications', 'rich_format')) $rn[] = "ADD COLUMN `rich_format` ENUM('bbcode','markdown','html','flarum') DEFAULT NULL";
    if ($rn) $out[] = "ALTER TABLE `user_notifications` " . implode(', ', $rn);

    $fmtDef = "ENUM('plain','bbcode','markdown','flarum') NOT NULL DEFAULT 'plain'";
    foreach ([
        'content_reports' => [['note', 'reply'], 'reply_format'],
        'message_reports' => [['note', 'reply'], 'reply_format'],
        'user_warnings'   => [['reason'], 'reason_format'],
    ] as $tbl => [$widen, $fmtCol]) {
        if (!schemaTableExists($db, $tbl)) continue;
        $parts = [];
        foreach ($widen as $col) {
            $ty = schemaColumnType($db, $tbl, $col);
            if ($ty !== null && $ty !== 'text') $parts[] = "MODIFY COLUMN `$col` TEXT DEFAULT NULL";
        }
        if (!schemaColumnExists($db, $tbl, $fmtCol)) $parts[] = "ADD COLUMN `$fmtCol` $fmtDef";
        if ($parts) $out[] = "ALTER TABLE `$tbl` " . implode(', ', $parts);
    }

    foreach (['appeals' => 'admin_response_format', 'appeal_archives' => 'admin_response_format', 'sent_emails' => 'message_format'] as $tbl => $col) {
        if (schemaTableExists($db, $tbl) && !schemaColumnExists($db, $tbl, $col)) {
            $out[] = "ALTER TABLE `$tbl` ADD COLUMN `$col` $fmtDef";
        }
    }
    if (schemaTableExists($db, 'user_warnings')) {
        $uw = [];
        foreach ([
            'loud'               => "ADD COLUMN `loud` TINYINT NOT NULL DEFAULT 1",
            'revoked_at'         => "ADD COLUMN `revoked_at` DATETIME DEFAULT NULL",
            'revoked_by_id'      => "ADD COLUMN `revoked_by_id` INT UNSIGNED DEFAULT NULL",
            'revoked_by_name'    => "ADD COLUMN `revoked_by_name` VARCHAR(64) NOT NULL DEFAULT ''",
            'revoke_note'        => "ADD COLUMN `revoke_note` TEXT DEFAULT NULL",
            'revoke_note_format' => "ADD COLUMN `revoke_note_format` ENUM('plain','bbcode','markdown','flarum') NOT NULL DEFAULT 'plain'",
        ] as $col => $def) {
            if (!schemaColumnExists($db, 'user_warnings', $col)) $uw[] = $def;
        }
        if (!schemaIndexExists($db, 'user_warnings', 'idx_warn_revoked_by')) $uw[] = "ADD KEY `idx_warn_revoked_by` (`revoked_by_id`)";
        if ($uw) $out[] = "ALTER TABLE `user_warnings` " . implode(', ', $uw);
    }
    if (!schemaIndexExists($db, 'users', 'idx_users_muted')) $out[] = "ALTER TABLE `users` ADD KEY `idx_users_muted` (`pm_muted_until`)";

    $iparts = [];
    if (!schemaIndexExists($db, 'index_hashes', 'idx_index_seed_seen')) {
        $iparts[] = "ADD KEY `idx_index_seed_seen` (`last_seeders`, `last_seen`)";
    }
    if (!schemaIndexExists($db, 'index_hashes', 'idx_index_meta_seed')) {
        $iparts[] = "ADD KEY `idx_index_meta_seed` (`meta_status`, `last_seeders`, `last_seen`)";
    }
    if (!schemaIndexExists($db, 'index_hashes', 'idx_index_meta_seen')) {
        $iparts[] = "ADD KEY `idx_index_meta_seen` (`meta_status`, `seen_count`)";
    }
    if (!schemaIndexExists($db, 'index_hashes', 'idx_index_meta_completed')) {
        $iparts[] = "ADD KEY `idx_index_meta_completed` (`meta_status`, `last_completed`)";
    }
    if (!schemaIndexExists($db, 'index_hashes', 'idx_index_meta_done_fetched')) {
        $iparts[] = "ADD KEY `idx_index_meta_done_fetched` (`meta_status`, `meta_fetched_at`)";
    }
    foreach (['addr4' => "ADD COLUMN `addr4` BIGINT UNSIGNED NOT NULL DEFAULT 0",
              'nets6' => "ADD COLUMN `nets6` INT UNSIGNED NOT NULL DEFAULT 0"] as $col => $sql) {
        if (!schemaColumnExists($db, 'ip_lists', $col)) {
            $out[] = "ALTER TABLE `ip_lists` " . $sql;
        }
    }

    if (!schemaIndexExists($db, 'index_hashes', 'idx_index_seen')) {
        $iparts[] = "ADD KEY `idx_index_seen` (`seen_count`)";
    }
    if (!schemaIndexExists($db, 'index_hashes', 'idx_index_meta_grace')) {
        $iparts[] = "ADD KEY `idx_index_meta_grace` (`meta_status`, `grace_until`)";
    }
    if (schemaIndexExists($db, 'index_hashes', 'idx_index_seeders')) $iparts[] = "DROP INDEX `idx_index_seeders`";
    if ($iparts) {
        if (schemaHeavyAllowed()) {
            $alter = "ALTER TABLE `index_hashes` " . implode(', ', $iparts);
            $out[] = [$alter . ", ALGORITHM=INPLACE, LOCK=NONE", $alter . ", ALGORITHM=INPLACE", $alter];
        } else {
            schemaDeferHeavy('index_hashes: ' . implode(', ', $iparts));
        }
    }
    foreach (['whitelist', 'hash_content', 'wl_content_edits'] as $tbl) {
        $ty = schemaTableExists($db, $tbl) ? schemaColumnType($db, $tbl, 'description_format') : null;
        if ($ty !== null && $ty !== "enum('markdown','bbcode','flarum')") {
            $out[] = "ALTER TABLE `$tbl` MODIFY COLUMN `description_format` ENUM('markdown','bbcode','flarum') NOT NULL DEFAULT 'bbcode'";
        }
    }
    foreach ([
        ['user_messages', 'body_format', "ENUM('bbcode','markdown','flarum') NOT NULL DEFAULT 'bbcode'"],
        ['user_lists', 'description_format', "ENUM('bbcode','markdown','flarum') NOT NULL DEFAULT 'bbcode'"],
        ['shouts', 'body_format', "ENUM('plain','bbcode','markdown','flarum') NOT NULL DEFAULT 'bbcode'"],
        ['content_reports', 'reply_format', "ENUM('plain','bbcode','markdown','flarum') NOT NULL DEFAULT 'plain'"],
        ['content_reports', 'kind', "ENUM('comment','description','shout','image','torrent') NOT NULL"],
        ['message_reports', 'reply_format', "ENUM('plain','bbcode','markdown','flarum') NOT NULL DEFAULT 'plain'"],
        ['user_warnings', 'reason_format', "ENUM('plain','bbcode','markdown','flarum') NOT NULL DEFAULT 'plain'"],
        ['user_warnings', 'revoke_note_format', "ENUM('plain','bbcode','markdown','flarum') NOT NULL DEFAULT 'plain'"],
        ['appeals', 'admin_response_format', "ENUM('plain','bbcode','markdown','flarum') NOT NULL DEFAULT 'plain'"],
        ['appeal_archives', 'admin_response_format', "ENUM('plain','bbcode','markdown','flarum') NOT NULL DEFAULT 'plain'"],
        ['sent_emails', 'message_format', "ENUM('plain','bbcode','markdown','flarum') NOT NULL DEFAULT 'plain'"],
        ['mail_queue', 'format', "ENUM('plain','bbcode','markdown','html','flarum') NOT NULL DEFAULT 'plain'"],
        ['user_notifications', 'rich_format', "ENUM('bbcode','markdown','html','flarum') DEFAULT NULL"],
        ['page_content', 'format', "ENUM('bbcode','markdown','flarum') NOT NULL DEFAULT 'markdown'"],
    ] as [$tbl, $col, $def]) {
        $ty = schemaTableExists($db, $tbl) ? schemaColumnType($db, $tbl, $col) : null;
        if ($ty !== null && $ty !== strtolower(substr($def, 0, strpos($def, ')') + 1))) {
            $out[] = "ALTER TABLE `$tbl` MODIFY COLUMN `$col` $def";
        }
    }
    $iparts = [];
    if (schemaTableExists($db, 'images')) {
        if (!schemaColumnExists($db, 'images', 'removal_at')) $iparts[] = "ADD COLUMN `removal_at` DATETIME DEFAULT NULL";
        if (!schemaColumnExists($db, 'images', 'dead_since')) $iparts[] = "ADD COLUMN `dead_since` DATETIME DEFAULT NULL";
        if ($iparts) $out[] = "ALTER TABLE `images` " . implode(', ', $iparts);
    }
    $rparts = [];
    if (schemaTableExists($db, 'image_remote')) {
        foreach ([
            'etag'          => "ADD COLUMN `etag` VARCHAR(255) NOT NULL DEFAULT ''",
            'last_modified' => "ADD COLUMN `last_modified` VARCHAR(64) NOT NULL DEFAULT ''",
            'bytes_sha'     => "ADD COLUMN `bytes_sha` CHAR(64) NOT NULL DEFAULT ''",
            'checked_at'    => "ADD COLUMN `checked_at` DATETIME DEFAULT NULL",
            'check_after'   => "ADD COLUMN `check_after` DATETIME DEFAULT NULL",
            'checks'        => "ADD COLUMN `checks` SMALLINT UNSIGNED NOT NULL DEFAULT 0",
        ] as $col => $sql) {
            if (!schemaColumnExists($db, 'image_remote', $col)) $rparts[] = $sql;
        }
        if (schemaColumnType($db, 'image_remote', 'status') !== "enum('pending','done','failed','ignored')") {
            $rparts[] = "MODIFY COLUMN `status` ENUM('pending','done','failed','ignored') NOT NULL DEFAULT 'pending'";
        }
        if (!schemaIndexExists($db, 'image_remote', 'idx_imgrem_check')) $rparts[] = "ADD KEY `idx_imgrem_check` (`status`, `check_after`)";
        if ($rparts) $out[] = "ALTER TABLE `image_remote` " . implode(', ', $rparts);
    }
    if (schemaTableExists($db, 'image_uploads') && !schemaColumnExists($db, 'image_uploads', 'bytes')) {
        $out[] = "ALTER TABLE `image_uploads` ADD COLUMN `bytes` INT UNSIGNED NOT NULL DEFAULT 0";
    }
    foreach (['image_refs', 'image_remote_refs'] as $tbl) {
        if (schemaTableExists($db, $tbl) && schemaColumnType($db, $tbl, 'src') !== "enum('wl','idx','edit','cm','page','pm','shout','bio','list','warn','crep','mrep')") {
            $out[] = "ALTER TABLE `$tbl` MODIFY COLUMN `src` ENUM('wl','idx','edit','cm','page','pm','shout','bio','list','warn','crep','mrep') NOT NULL";
        }
    }
    if (!schemaColumnExists($db, 'users', 'images_public')) {
        $out[] = "ALTER TABLE `users` ADD COLUMN `images_public` TINYINT(1) NOT NULL DEFAULT 0";
    }
    if (schemaTableExists($db, 'forum_descs') && !schemaColumnExists($db, 'forum_descs', 'imported_at')) {
        $out[] = "ALTER TABLE `forum_descs` ADD COLUMN `imported_at` DATETIME DEFAULT NULL";
    }
    if (schemaTableExists($db, 'hash_votes') && !schemaColumnExists($db, 'hash_votes', 'scale')) {
        $out[] = "ALTER TABLE `hash_votes` ADD COLUMN `scale` ENUM('thumbs','stars') NOT NULL DEFAULT 'thumbs' AFTER `vote`";
    }
    if (schemaTableExists($db, 'forum_descs') && !schemaColumnExists($db, 'forum_descs', 'forum_images')) {
        $out[] = "ALTER TABLE `forum_descs` ADD COLUMN `forum_images` SMALLINT UNSIGNED NOT NULL DEFAULT 0 AFTER `forum_chars`, "
               . "ADD COLUMN `forum_links` SMALLINT UNSIGNED NOT NULL DEFAULT 0 AFTER `forum_images`";
    }
    if (schemaTableExists($db, 'wl_requests') && !schemaColumnExists($db, 'wl_requests', 'kind')) {
        $out[] = "ALTER TABLE `wl_requests` ADD COLUMN `kind` ENUM('add','remove') NOT NULL DEFAULT 'add' AFTER `name`,
                  ADD COLUMN `client_id` INT UNSIGNED DEFAULT NULL AFTER `user_id`, ADD KEY `idx_wlr_client` (`client_id`, `created_at`),
                  DROP INDEX `uq_wlr_open`, ADD UNIQUE KEY `uq_wlr_open` (`info_hash`, `kind`, `open_slot`)";
    }
    if (schemaTableExists($db, 'forum_descs') && !schemaColumnExists($db, 'forum_descs', 'audience')) {
        $out[] = "ALTER TABLE `forum_descs` ADD COLUMN `audience` ENUM('guests','members') NOT NULL DEFAULT 'guests' AFTER `forum_links`";
    }
    return $out;
}

function schemaListDescMigration(PDO $db, string $table = 'user_lists'): array {
    if (!preg_match('/^[a-z0-9_]{1,64}$/', $table)) return [];
    if (!schemaTableExists($db, $table) || schemaColumnExists($db, $table, 'description_format')) return [];
    $out = ["ALTER TABLE `$table` MODIFY COLUMN `description` TEXT DEFAULT NULL"];
    $rows = $db->query("SELECT `id`, `description` FROM `$table` WHERE `description` IS NOT NULL AND `description` <> ''")->fetchAll(PDO::FETCH_ASSOC);
    foreach ($rows as $r) {
        $was = (string)$r['description'];
        $now = schemaListDescPlainToBbcode($was);
        if ($now !== $was) {
            $out[] = "UPDATE `$table` SET `description` = " . $db->quote($now) . ", `updated_at` = `updated_at` WHERE `id` = " . (int)$r['id'];
        }
    }
    $out[] = "ALTER TABLE `$table` ADD COLUMN `description_format` ENUM('bbcode','markdown','flarum') NOT NULL DEFAULT 'bbcode'";
    return $out;
}

function schemaListDescPlainToBbcode(string $plain): string {
    $wj = "\u{2060}";
    $s = (string)preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', '', $plain);
    $s = (string)preg_replace('/\[(?=\/?[A-Za-z*])/', '[' . $wj, $s);
    $s = (string)preg_replace('/:(?=[a-z0-9_+\/-]+:)/', ':' . $wj, $s);
    return (string)preg_replace('/(https?)(?=:\/\/)/i', '$1' . $wj, $s);
}

function schemaListVisibilityMigration(PDO $db, string $table = 'user_lists'): array {
    if (!preg_match('/^[a-z0-9_]{1,64}$/', $table)) return [];
    if (!schemaTableExists($db, $table) || !schemaColumnExists($db, $table, 'is_public')) return [];
    $out = [];
    if (!schemaColumnExists($db, $table, 'visibility')) {
        $out[] = "ALTER TABLE `$table` ADD COLUMN `visibility` ENUM('private','friends','public') DEFAULT NULL AFTER `is_public`";
    }
    $out[] = "UPDATE `$table` SET `visibility` = IF(`is_public` = 1, 'public', 'private'), `updated_at` = `updated_at` WHERE `visibility` IS NULL";
    $last = ["MODIFY COLUMN `visibility` ENUM('private','friends','public') NOT NULL DEFAULT 'private'"];
    if (schemaIndexExists($db, $table, 'idx_list_public')) $last[] = "DROP KEY `idx_list_public`";
    $last[] = "DROP COLUMN `is_public`";
    if (!schemaIndexExists($db, $table, 'idx_list_visibility')) $last[] = "ADD KEY `idx_list_visibility` (`visibility`, `updated_at`)";
    $out[] = "ALTER TABLE `$table` " . implode(', ', $last);
    return $out;
}

function schemaPmTrashMigration(PDO $db, string $table = 'message_threads'): array {
    if (!preg_match('/^[a-z0-9_]{1,64}$/', $table) || !schemaTableExists($db, $table)) return [];
    $parts = [];
    foreach (['u_low', 'u_high'] as $side) {
        if (!schemaColumnExists($db, $table, $side . '_trash_upto')) $parts[] = "ADD COLUMN `{$side}_trash_upto` BIGINT UNSIGNED NOT NULL DEFAULT 0";
    }
    foreach (['u_low', 'u_high'] as $side) {
        if (!schemaColumnExists($db, $table, $side . '_trashed_at')) $parts[] = "ADD COLUMN `{$side}_trashed_at` DATETIME DEFAULT NULL";
    }
    foreach (['low', 'high'] as $side) {
        if (!schemaIndexExists($db, $table, 'idx_thread_trash_' . $side)) $parts[] = "ADD KEY `idx_thread_trash_{$side}` (`u_{$side}_trashed_at`)";
    }
    return $parts ? ["ALTER TABLE `$table` " . implode(', ', $parts)] : [];
}
