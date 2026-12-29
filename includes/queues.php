<?php
foreach (['users', 'index', 'content', 'people', 'comments', 'reports', 'tags', 'wlrequests', 'shout'] as $f) require_once __DIR__ . '/' . $f . '.php';

function queueList(array $cfg): array
{
    $list = [
        'abuse'    => ['admin', 'panel.reports.view', true, "SELECT COUNT(DISTINCT COALESCE(group_id, id)) FROM reports WHERE checked = 0 AND blocked = 0"],
        'appeals'  => ['admin', 'panel.reports.view', true, "SELECT COUNT(*) FROM appeals WHERE status = 'pending'"],
        'messages' => ['admin', 'panel.messages.view', pmEnabled($cfg), "SELECT COUNT(*) FROM message_reports r WHERE r.status = 'open'"],
    ];
    foreach (array_keys(CONTENT_REPORT_KINDS) as $kind) $list['reported_' . $kind] = ['admin', contentReportPerm($kind, 'view'), contentReportKindOn($cfg, $kind), null];
    $tags = tagsEnabled($cfg);
    return $list + [
        'guests'         => ['admin', 'panel.reports.comments.view', commentsEnabled($cfg), "SELECT COUNT(*) FROM hash_comments WHERE status = 'pending'"],
        'descriptions'   => ['admin-moderation', 'panel.whitelist.content', contentEnabled($cfg), "SELECT (SELECT COUNT(*) FROM whitelist WHERE content_status = 'pending') + (SELECT COUNT(*) FROM hash_content WHERE content_status = 'pending')"],
        'edits'          => ['admin-moderation', 'panel.whitelist.content', contentEnabled($cfg), "SELECT COUNT(*) FROM wl_content_edits WHERE status = 'pending'"],
        'partners'       => ['admin-whitelist', 'panel.whitelist.content', true, "SELECT COUNT(*) FROM whitelist WHERE review_status = 'pending'"],
        'requests'       => ['admin-whitelist', 'panel.whitelist.view', wlReqOn($cfg) || wlRemovalPerDay($cfg) > 0, "SELECT COUNT(*) FROM wl_requests WHERE status = 'open'"],
        'tags_new'       => ['admin-tags', 'panel.tags.view', $tags, "SELECT COUNT(*) FROM tags WHERE status = 'pending'"],
        'tags_added'     => ['admin-tags', 'panel.tags.view', $tags, "SELECT COUNT(*) FROM hash_tags WHERE pending = 1"],
        'tag_categories' => ['admin-tags', 'panel.tags.view', $tags, "SELECT COUNT(*) FROM tag_cat_suggestions WHERE status = 'open'"],
        'tags_forum'     => ['admin-tags', 'panel.tags.view', $tags, "SELECT COUNT(*) FROM tag_forum_map m JOIN api_clients c ON c.id = m.client_id AND c.tags_import = 1 WHERE m.state = 'proposed'"],
        'emotes'         => ['settings', null, shoutEmotesEnabled($cfg), "SELECT COUNT(*) FROM shout_emotes WHERE approved_at IS NULL AND uploaded_by IS NOT NULL"],
    ];
}

function queueCounts(PDO $db, array $cfg, bool $session = false): array
{
    $out = $kinds = [];
    foreach (queueList($cfg) as $name => [, $right, $on, $sql]) {
        if (!$on || ($session && !panelCan($db, $cfg, $right ?? 'panel.owner.__never__'))) continue;
        $out[$name] = 0;
        if ($sql === null) {
            $kinds[] = substr($name, strlen('reported_'));
            continue;
        }
        [$clause, $args] = $session && $name === 'messages' ? reportShieldSql($db, $cfg, 'message') : ['', []];
        try {
            $st = $db->prepare($sql . ($clause !== '' ? ' AND ' . $clause : ''));
            $st->execute($args);
            $out[$name] = (int)$st->fetchColumn();
        } catch (\Throwable $e) {
            error_log('[queues] ' . $name . ' could not be counted: ' . $e->getMessage());
        }
    }
    foreach (contentReportOpenCounts($db, $kinds, $session ? $cfg : null) as $kind => $n) $out['reported_' . $kind] = (int)$n;
    return $out;
}

function queueMenu(PDO $db, array $cfg): array
{
    $list = queueList($cfg);
    $out = [];
    foreach (queueCounts($db, $cfg, true) as $name => $n) {
        $part = $name === 'guests' ? 'comment' : (str_starts_with($name, 'reported_') ? substr($name, 9) : $name);
        $out[$list[$name][0]][$part] = ($out[$list[$name][0]][$part] ?? 0) + $n;
    }
    return $out;
}
