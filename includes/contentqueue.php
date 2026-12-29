<?php
require_once __DIR__ . '/content.php';
require_once __DIR__ . '/reputation.php';

function contentQueueFilter(array $in, bool $stars = false): array {
    $status = (string)($in['status'] ?? 'pending');
    if (!in_array($status, ['pending', 'approved', 'rejected', 'all', 'forum'], true)) $status = 'pending';
    $whereW = $status === 'all' ? "w.content_status <> 'none'" : "w.content_status = ?";
    $whereC = $status === 'all' ? "c.content_status <> 'none'" : "c.content_status = ?";
    $argsW = $status === 'all' ? [] : [$status];
    $argsC = $status === 'all' ? [] : [$status];
    if ($status === 'forum') {
        $whereW = "f.state IN ('drift', 'too_long', 'invalid', 'removed', 'declined')";
        $whereC = "1 = 0";
        $argsW = [];
        $argsC = [];
    }
    $forumText = "f.info_hash IS NOT NULL AND f.import_sha = SHA2(CONCAT(w.description_format, CHAR(10), w.description), 256)";
    $source = (string)($in['source'] ?? '');
    if ($source === 'forum') {
        $whereW .= " AND " . $forumText;
        $whereC .= " AND 1 = 0";
    } elseif ($source === 'site') {
        $whereW .= " AND NOT (" . $forumText . ")";
    } else {
        $source = '';
    }
    $format = (string)($in['format'] ?? '');
    if (in_array($format, ['bbcode', 'markdown', 'flarum'], true)) {
        $whereW .= " AND w.description_format = ?";
        $whereC .= " AND c.description_format = ?";
        $argsW[] = $format;
        $argsC[] = $format;
    } else {
        $format = '';
    }
    $author = trim(mb_substr((string)($in['author'] ?? ''), 0, 64));
    if ($author !== '') {
        $whereW .= " AND (u.username LIKE ? OR f.author_name LIKE ?)";
        $whereC .= " AND u.username LIKE ?";
        $like = '%' . likeEscape($author) . '%';
        array_push($argsW, $like, $like);
        $argsC[] = $like;
    }
    $search = trim(mb_substr((string)($in['search'] ?? ''), 0, 200));
    if ($search !== '') {
        $like = '%' . likeEscape($search) . '%';
        $whereW .= " AND (w.info_hash LIKE ? OR w.name LIKE ? OR w.source_url LIKE ? OR w.description LIKE ?)";
        $whereC .= " AND (c.info_hash LIKE ? OR i.name LIKE ? OR c.source_url LIKE ? OR c.description LIKE ?)";
        array_push($argsW, $like, $like, $like, $like);
        array_push($argsC, $like, $like, $like, $like);
    }
    $sort = (string)($in['sort'] ?? 'oldest');
    $orders = [
        'oldest' => 'q.created_at ASC, q.id ASC',
        'newest' => 'q.created_at DESC, q.id DESC',
        'long'   => 'q.chars DESC, q.id ASC',
        'short'  => 'q.chars ASC, q.id ASC',
        'score'  => match ($stars) {
            true    => 'CASE WHEN q.votes_count = 0 THEN 250 ELSE q.score_x100 END ASC, q.votes_count DESC, q.created_at ASC',
            default => 'CASE WHEN q.votes_count = 0 THEN 5000 ELSE q.score_x100 END ASC, q.votes_count DESC, q.created_at ASC',
        },
        'best'   => '(q.votes_count = 0) ASC, q.score_x100 DESC, q.votes_count DESC, q.created_at DESC',
        'pics'   => 'q.pics DESC, q.created_at DESC, q.id DESC',
    ];
    if (!isset($orders[$sort])) $sort = 'oldest';
    $fromW = "FROM whitelist w LEFT JOIN forum_descs f ON f.info_hash = w.info_hash LEFT JOIN users u ON u.id = w.content_user_id WHERE " . $whereW;
    $fromC = "FROM hash_content c LEFT JOIN index_hashes i ON i.info_hash = c.info_hash LEFT JOIN users u ON u.id = c.content_user_id WHERE " . $whereC;
    return ['status' => $status, 'source' => $source, 'format' => $format, 'sort' => $sort, 'order' => $orders[$sort],
            'fromW' => $fromW, 'fromC' => $fromC, 'args' => array_merge($argsW, $argsC)];
}

function contentQueuePictures(string $col): string {
    return "(CHAR_LENGTH(COALESCE($col, '')) - CHAR_LENGTH(REPLACE(LOWER(COALESCE($col, '')), '[img', ''))) DIV 4
            + (CHAR_LENGTH(COALESCE($col, '')) - CHAR_LENGTH(REPLACE(COALESCE($col, ''), '![', ''))) DIV 2
            + (CHAR_LENGTH(COALESCE($col, '')) - CHAR_LENGTH(REPLACE(LOWER(COALESCE($col, '')), 'upl-image-preview', ''))) DIV 17";
}

function contentQueueKeys(PDO $db, array $f, int $limit, int $offset, bool $withSha = false): array {
    $shaW = $withSha ? ", SHA2(CONCAT(w.description_format, CHAR(10), COALESCE(w.description, '')), 256) AS sha, f.info_hash IS NOT NULL AS forum" : '';
    $shaC = $withSha ? ", SHA2(CONCAT(c.description_format, CHAR(10), COALESCE(c.description, '')), 256) AS sha, 0 AS forum" : '';
    $picsW = $f['sort'] === 'pics' ? contentQueuePictures('w.description') : '0';
    $picsC = $f['sort'] === 'pics' ? contentQueuePictures('c.description') : '0';
    $sql = "SELECT * FROM (
                SELECT 'wl' AS kind, w.id, w.created_at, CHAR_LENGTH(COALESCE(w.description, '')) AS chars, w.votes_count, w.score_x100, " . $picsW . " AS pics" . $shaW . " " . $f['fromW'] . "
                UNION ALL
                SELECT 'idx' AS kind, c.id, c.created_at, CHAR_LENGTH(COALESCE(c.description, '')) AS chars, COALESCE(i.votes_count, 0) AS votes_count, COALESCE(i.score_x100, 0) AS score_x100, " . $picsC . " AS pics" . $shaC . " " . $f['fromC'] . "
            ) q ORDER BY " . $f['order'] . " LIMIT " . $limit . " OFFSET " . $offset;
    $st = $db->prepare($sql);
    $st->execute($f['args']);
    return array_map(static fn($r) => ['kind' => (string)$r['kind'], 'id' => (int)$r['id']] + ($withSha ? ['sha' => (string)$r['sha'], 'forum' => (int)$r['forum'] === 1] : []), $st->fetchAll());
}

function contentQueueShaOk(?array $row, mixed $sha): bool {
    if (!is_string($sha) || $sha === '') return true;
    return $row !== null && hash_equals(hash('sha256', (string)$row['description_format'] . "\n" . (string)($row['description'] ?? '')), strtolower($sha));
}

function contentQueueFace(array $r, array $cfg): string {
    return ($r['author'] ?? null) !== null ? userAvatarField(['username' => (string)$r['author'], 'avatar_sha' => $r['author_avatar_sha'] ?? null], 20, getBaseUrl(), $cfg) : '';
}

function contentQueueRows(PDO $db, array $cfg, array $keys): array {
    $byKind = ['wl' => [], 'idx' => []];
    foreach ($keys as $k) $byKind[$k['kind']][] = $k['id'];
    $found = [];
    if ($byKind['wl']) {
        $in = implode(',', array_fill(0, count($byKind['wl']), '?'));
        $st = $db->prepare("SELECT 'wl' AS kind, w.id, w.info_hash, w.name, w.source, w.source_url, w.description_format, w.content_status,
                                   w.content_rejected_note, w.content_reviewed_at, w.created_at, w.votes_up, w.votes_down, w.votes_count, w.score_x100,
                                   w.content_user_id AS author_id, u.username AS author, u.avatar_sha AS author_avatar_sha, w.content_credits,
                                   IF(w.description LIKE '%/i/%', w.description, NULL) AS with_pictures,
                                   u.content_credit_public AS author_credit_public, f.url AS forum_url, f.author_name AS forum_author,
                                   f.state AS forum_state, f.note AS forum_note, f.forum_at,
                                   (f.info_hash IS NOT NULL AND f.import_sha = SHA2(CONCAT(w.description_format, CHAR(10), w.description), 256)) AS from_forum,
                                   SHA2(CONCAT(w.description_format, CHAR(10), COALESCE(w.description, '')), 256) AS sha,
                                   CHAR_LENGTH(COALESCE(w.description, '')) AS chars, " . contentQueuePictures('w.description') . " AS pics,
                                   (CHAR_LENGTH(COALESCE(w.description, '')) - CHAR_LENGTH(REPLACE(LOWER(COALESCE(w.description, '')), 'youtu', ''))) DIV 5 AS vids
                              FROM whitelist w LEFT JOIN users u ON u.id = w.content_user_id LEFT JOIN forum_descs f ON f.info_hash = w.info_hash
                             WHERE w.id IN ($in)");
        $st->execute($byKind['wl']);
        foreach ($st->fetchAll() as $r) $found['wl:' . $r['id']] = $r;
    }
    if ($byKind['idx']) {
        $in = implode(',', array_fill(0, count($byKind['idx']), '?'));
        $st = $db->prepare("SELECT 'idx' AS kind, c.id, c.info_hash, i.name, 'index' AS source, c.source_url, c.description_format, c.content_status,
                                   c.content_rejected_note, c.content_reviewed_at, c.created_at, COALESCE(i.votes_up, 0) AS votes_up,
                                   COALESCE(i.votes_down, 0) AS votes_down, COALESCE(i.votes_count, 0) AS votes_count,
                                   COALESCE(i.score_x100, 0) AS score_x100, c.content_user_id AS author_id, u.username AS author, u.avatar_sha AS author_avatar_sha,
                                   c.content_credits, IF(c.description LIKE '%/i/%', c.description, NULL) AS with_pictures,
                                   u.content_credit_public AS author_credit_public, NULL AS forum_url, NULL AS forum_author, NULL AS forum_state,
                                   NULL AS forum_note, NULL AS forum_at, 0 AS from_forum,
                                   SHA2(CONCAT(c.description_format, CHAR(10), COALESCE(c.description, '')), 256) AS sha,
                                   CHAR_LENGTH(COALESCE(c.description, '')) AS chars, " . contentQueuePictures('c.description') . " AS pics,
                                   (CHAR_LENGTH(COALESCE(c.description, '')) - CHAR_LENGTH(REPLACE(LOWER(COALESCE(c.description, '')), 'youtu', ''))) DIV 5 AS vids
                              FROM hash_content c LEFT JOIN index_hashes i ON i.info_hash = c.info_hash LEFT JOIN users u ON u.id = c.content_user_id
                             WHERE c.id IN ($in)");
        $st->execute($byKind['idx']);
        foreach ($st->fetchAll() as $r) $found['idx:' . $r['id']] = $r;
    }
    $rows = [];
    foreach ($keys as $k) {
        $r = $found[$k['kind'] . ':' . $k['id']] ?? null;
        if ($r === null) continue;
        foreach (['id', 'votes_up', 'votes_down', 'votes_count', 'score_x100', 'chars', 'pics', 'vids'] as $n) $r[$n] = (int)$r[$n];
        $r['author_id'] = $r['author_id'] !== null ? (int)$r['author_id'] : null;
        $r['from_forum'] = (int)$r['from_forum'] === 1;
        $r['content_rejected_note'] = contentNoteText($r['content_rejected_note']);
        if ($r['forum_note'] === FORUM_DESC_NOTE_FORMAT) $r['forum_note'] = __('api.richtext.bad_format');
        $r['source_trusted'] = $r['source_url'] ? richtextIsTrusted((string)$r['source_url'], $cfg) : false;
        $r['author_avatar'] = contentQueueFace($r, $cfg);
        $r['author_hidden'] = $r['author'] !== null && (int)($r['author_credit_public'] ?? 1) !== 1;
        $r['strangers'] = array_values(array_unique(imagesStrangersIn($db, $cfg, ['content_user_id' => $r['author_id'], 'content_credits' => $r['content_credits'], 'description' => $r['with_pictures']])));
        unset($r['author_avatar_sha'], $r['author_credit_public'], $r['content_credits'], $r['with_pictures']);
        $rows[] = $r;
    }
    return $rows;
}
