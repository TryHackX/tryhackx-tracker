<?php
const ACCOUNT_DATA = [
    'groups'               => ['user_group_members t', 'delete', 't.user_id = :id'],
    'shout_mentions'       => ['shout_mentions t JOIN shouts s ON s.id = t.shout_id', 'delete', 's.user_id = :id'],
    'mentions'             => ['shout_mentions t', 'delete', 't.user_id = :id'],
    'shouts'               => ['shouts t', 'delete', 't.user_id = :id'],
    'shout_pins'           => ['shouts t', 't.pinned_by = NULL', 't.pinned_by = :id'],
    'shout_removals'       => ['shouts t', 't.deleted_by = NULL', 't.deleted_by = :id'],
    'emotes'               => ['shout_emotes t', 't.uploaded_by = 0', 't.uploaded_by = :id'],
    'notifications'        => ['user_notifications t', 'delete', 't.user_id = :id'],
    'notifications_sent'   => ['user_notifications t', 'delete', "t.sender_id = :id AND t.type IN ('friend_request', 'friend_accepted')"],
    'notifications_from'   => ['user_notifications t', 't.sender_id = NULL', 't.sender_id = :id'],
    'tag_log'              => ['hash_tag_log t', 't.user_id = NULL', 't.user_id = :id'],
    'tags_added'           => ['hash_tags t', 't.added_by = NULL', 't.added_by = :id'],
    'tags_blocked'         => ['hash_tag_blocks t', 't.blocked_by = NULL', 't.blocked_by = :id'],
    'tags_made'            => ['tags t', 't.created_by = NULL', 't.created_by = :id'],
    'tag_categories_made'  => ['tag_categories t', 't.created_by = NULL', 't.created_by = :id'],
    'tag_favourites'       => ['tag_favourites t', 'delete', 't.user_id = :id'],
    'tag_suggestions'      => ['tag_cat_suggestions t', 'delete', 't.user_id = :id'],
    'tag_decisions'        => ['tag_cat_suggestions t', 't.decided_by = NULL', 't.decided_by = :id'],
    'request_support'      => ['wl_requests t JOIN wl_request_votes v ON v.request_id = t.id', 't.supporters = GREATEST(CAST(t.supporters AS SIGNED) - 1, 0)', 'v.user_id = :id'],
    'request_votes'        => ['wl_request_votes t', 'delete', 't.user_id = :id'],
    'requests'             => ['wl_requests t', 't.user_id = 0, t.note = NULL', 't.user_id = :id'],
    'request_decisions'    => ['wl_requests t', 't.decided_by = NULL', 't.decided_by = :id'],
    'tokens'               => ['user_tokens t', 'delete', 't.user_id = :id'],
    'panel_sessions'       => ['panel_sessions t', 'delete', 't.user_id = :id'],
    'cleanup_items'        => ['cleanup_items t JOIN cleanups c ON c.id = t.cleanup_id', 'delete', 'c.user_id = :id'],
    'cleanups'             => ['cleanups t', 'delete', 't.user_id = :id'],
    'cleanups_by'          => ['cleanups t', 't.by_id = NULL', 't.by_id = :id'],
    'second_factor'        => ['user_twofa t', 'delete', 't.user_id = :id'],
    'bridge_links'         => ['user_identities t', 'delete', 't.user_id = :id'],
    'bridge_tickets'       => ['auth_handoffs t', 'delete', 't.user_id = :id'],
    'favourites'           => ['user_favourites t', 'delete', 't.user_id = :id'],
    'saved_search_hits'    => ['saved_search_hits t JOIN saved_searches s ON s.id = t.search_id', 'delete', 's.user_id = :id'],
    'saved_searches'       => ['saved_searches t', 'delete', 't.user_id = :id'],
    'list_items'           => ['user_list_items t JOIN user_lists l ON l.id = t.list_id', 'delete', 'l.user_id = :id'],
    'lists'                => ['user_lists t', 'delete', 't.user_id = :id'],
    'typing'               => ['message_typing t LEFT JOIN message_threads h ON h.id = t.thread_id', 'delete', 't.user_id = :id OR h.u_low = :id OR h.u_high = :id'],
    'message_reports'      => ['message_reports t JOIN message_threads h ON h.id = t.thread_id', 'delete', 'h.u_low = :id OR h.u_high = :id'],
    'messages'             => ['user_messages t JOIN message_threads h ON h.id = t.thread_id', 'delete', 'h.u_low = :id OR h.u_high = :id'],
    'conversations'        => ['message_threads t', 'delete', 't.u_low = :id OR t.u_high = :id'],
    'friends'              => ['user_friends t', 'delete', 't.user_id = :id OR t.friend_id = :id'],
    'blocks'               => ['user_blocks t', 'delete', 't.user_id = :id OR t.blocked_id = :id'],
    'votes'                => ['hash_votes t', 'delete', "t.voter_type = 'user' AND t.voter_key = ':id'"],
    'pictures'             => ['user_media t', 'delete', 't.user_id = :id'],
    'images'               => ['images t', "t.user_id = NULL, t.name = ''", 't.user_id = :id'],
    'image_removals'       => ['image_removals t', "t.user_id = NULL, t.name = ''", 't.user_id = :id'],
    'image_uploads'        => ['image_uploads t', 'delete', 't.user_id = :id'],
    'torrents'             => ['whitelist t', "t.submitter_id = NULL, t.submitter_public = 0, t.ip = '', t.ip_bucket = '', t.source_ref = IF(t.source = 'web', NULL, t.source_ref)", 't.submitter_id = :id'],
    'proposals'            => ['wl_content_edits t', "t.user_id = NULL, t.ip = ''", 't.user_id = :id'],
    'forum_descriptions'   => ['forum_descs t', 't.author_user_id = NULL, t.author_name = NULL, t.author_ext_id = NULL', 't.author_user_id = :id'],
    'reports_filed'        => ['content_reports t', 'delete', 't.reporter_id = :id'],
    'reports_about'        => ['content_reports t', 'delete', "t.author_id = :id AND t.kind IN ('comment', 'shout')"],
    'reports_unlinked'     => ['content_reports t', 't.author_id = NULL', 't.author_id = :id'],
    'warnings'             => ['user_warnings t', 'delete', 't.user_id = :id'],
    'warnings_given'       => ['user_warnings t', 't.by_id = NULL', 't.by_id = :id'],
    'warnings_revoked'     => ['user_warnings t', 't.revoked_by_id = NULL', 't.revoked_by_id = :id'],
    'antispam'             => ['antispam_state t', 'delete', "t.subject = 'u::id'"],
    'mail'                 => ['mail_queue t', "t.last_error = IF(t.status = 'queued', 'account deleted', t.last_error), t.status = IF(t.status = 'queued', 'skipped', t.status), t.user_id = NULL, t.email = ''", 't.user_id = :id'],
];

function accountDataSql(string $part, int $userId): string { return str_replace(':id', (string)$userId, $part); }

function accountDataCounts(PDO $db, int $userId): array {
    require_once __DIR__ . '/content.php';
    $counts = [];
    foreach (ACCOUNT_DATA as $label => [$from, , $where]) {
        try {
            $counts[$label] = (int)$db->query("SELECT COUNT(*) FROM $from WHERE " . accountDataSql($where, $userId))->fetchColumn();
        } catch (PDOException $e) {
            if (!dbMissing($e)) throw $e;
        }
    }
    $st = $db->prepare("SELECT COUNT(*) FROM hash_comments WHERE user_id = ?");
    $st->execute([$userId]);
    $counts['comments'] = (int)$st->fetchColumn();
    $counts['descriptions'] = count(contentOfAccount($db, 'whitelist', $userId)) + count(contentOfAccount($db, 'hash_content', $userId));
    return array_filter($counts);
}

function userDeleteCascade(PDO $db, int $userId, ?array $cfg = null): array {
    require_once __DIR__ . '/reputation.php';
    require_once __DIR__ . '/content.php';
    require_once __DIR__ . '/comments.php';
    $cfg ??= getSettings($db);
    $own = !$db->inTransaction();
    if ($own) $db->beginTransaction();
    try {
        $db->prepare("SELECT id FROM users WHERE id = ? FOR UPDATE")->execute([$userId]);
        $st = $db->prepare("SELECT DISTINCT info_hash FROM hash_votes WHERE voter_type = 'user' AND voter_key = ?");
        $st->execute([(string)$userId]);
        $voted = $st->fetchAll(PDO::FETCH_COLUMN);
        $gone = commentForgetAccount($db, $userId, $cfg) + ['descriptions' => contentForgetAccount($db, $userId)];
        foreach (ACCOUNT_DATA as $label => [$from, $do, $where]) {
            try {
                $gone[$label] = (int)$db->exec(($do === 'delete' ? "DELETE t FROM $from" : "UPDATE $from SET $do") . " WHERE " . accountDataSql($where, $userId));
            } catch (PDOException $e) {
                if (!dbMissing($e)) throw $e;
            }
        }
        $st = $db->prepare("DELETE FROM users WHERE id = ?");
        $st->execute([$userId]);
        $gone['user'] = $st->rowCount();
        if ($own) $db->commit();
    } catch (\Throwable $e) {
        if ($own && $db->inTransaction()) $db->rollBack();
        throw $e;
    }
    foreach ($voted as $hash) {
        try {
            repRecount($db, (string)$hash, $cfg);
        } catch (\Throwable $e) {
            error_log('[users] the votes of ' . $hash . ' were not counted again: ' . $e->getMessage());
        }
    }
    userPermissionsForget($userId);
    return array_filter($gone);
}
