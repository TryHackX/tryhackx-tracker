<?php

function tagsAdminList(PDO $db, array $q): array
{
    if (!schemaReady($db)) return ['rows' => [], 'total' => 0, 'pending' => 0];
    $where = [];
    $params = [];
    $status = (string)($q['status'] ?? '');
    if (in_array($status, ['approved', 'pending', 'rejected'], true)) { $where[] = 't.status = ?'; $params[] = $status; }
    if ($status === 'hidden') $where[] = 't.hidden = 1';
    if ($status === 'unused') $where[] = 't.uses = 0';
    $search = trim((string)($q['q'] ?? ''));
    if ($search !== '') { $where[] = '(t.name LIKE ? OR t.slug LIKE ?)'; $like = '%' . likeEscape($search) . '%'; $params[] = $like; $params[] = $like; }
    $cat = (string)($q['cat'] ?? '');
    if ($cat === 'none') $where[] = 't.category_id IS NULL';
    elseif (ctype_digit($cat)) { $where[] = 't.category_id = ?'; $params[] = (int)$cat; }
    $whereClause = $where ? 'WHERE ' . implode(' AND ', $where) : '';
    $sortCols = ['name' => 't.name', 'status' => 't.status', 'uses' => 't.uses', 'created' => 't.created_at', 'new' => 't.created_at', 'cat' => 'cs'];
    $orderParts = [];
    foreach (explode(',', (string)($q['sort'] ?? 'uses:desc')) as $part) {
        [$col, $dir] = array_pad(explode(':', trim($part)), 2, $part === 'new' ? 'desc' : ($part === 'uses' ? 'desc' : 'asc'));
        if (!isset($sortCols[$col]) || isset($orderParts[$sortCols[$col]])) continue;
        $orderParts[$sortCols[$col]] = $sortCols[$col] . (strtolower($dir) === 'desc' ? ' DESC' : ' ASC');
    }
    $orderClause = implode(', ', $orderParts ?: ['t.uses DESC']) . ', t.name, t.id';
    $perPage = max(10, min(200, (int)($q['per_page'] ?? 50)));
    $page = max(1, (int)($q['page'] ?? 1));
    $st = $db->prepare("SELECT COUNT(*) FROM tags t $whereClause");
    $st->execute($params);
    $total = (int)$st->fetchColumn();
    $limit = (int)$perPage;
    [$page, $pages, $offset] = listPage($total, $page, $perPage);
    $st = $db->prepare("SELECT t.id, t.slug, t.name, t.color, t.description, t.status, t.hidden, t.origin, t.uses, t.created_at, t.category_id, COALESCE(c.sort, 999999) AS cs, u.username AS created_by_name
                          FROM tags t LEFT JOIN users u ON u.id = t.created_by LEFT JOIN tag_categories c ON c.id = t.category_id $whereClause ORDER BY $orderClause LIMIT $limit OFFSET $offset");
    $st->execute($params);
    $rows = $st->fetchAll(PDO::FETCH_ASSOC);
    foreach ($rows as &$r) {
        $r['id'] = (int)$r['id']; $r['hidden'] = (int)$r['hidden']; $r['uses'] = (int)$r['uses']; $r['tag'] = 'x:' . $r['slug'];
        $r['category_id'] = $r['category_id'] !== null ? (int)$r['category_id'] : null;
        $r['l'] = tagsNameSaid((string)$r['slug'], (string)$r['name']);
        unset($r['cs']);
    }
    unset($r);
    $pending = (int)$db->query("SELECT COUNT(*) FROM tags WHERE status = 'pending'")->fetchColumn();
    return ['rows' => $rows, 'total' => $total, 'pending' => $pending, 'page' => $page, 'pages' => $pages];
}

function tagsAdminAction(PDO $db, array $cfg, string $op, array $in, bool $manage, ?int $actor = null): array
{
    if (!schemaReady($db)) return ['ok' => false, 'error' => 'unavailable'];
    $ids = array_values(array_filter(array_map('intval', (array)($in['ids'] ?? [$in['id'] ?? 0])), fn($v) => $v > 0));
    if (!$ids) return ['ok' => false, 'error' => 'invalid'];
    if (!$manage) {
        if ($op !== 'approve' && $op !== 'reject') return ['ok' => false, 'error' => 'forbidden'];
        $st = $db->prepare("SELECT id FROM tags WHERE status = 'pending' AND id IN (" . implode(',', array_fill(0, count($ids), '?')) . ")");
        $st->execute($ids);
        $ids = array_map('intval', $st->fetchAll(PDO::FETCH_COLUMN));
        if (!$ids) return ['ok' => false, 'error' => 'forbidden'];
    }
    $ph = implode(',', array_fill(0, count($ids), '?'));
    if ($op === 'approve' || $op === 'reject') {
        $st = $db->prepare("UPDATE tags SET status = ? WHERE id IN ($ph)");
        $st->execute(array_merge([$op === 'approve' ? 'approved' : 'rejected'], $ids));
        if ($op === 'reject') {
            $st = $db->prepare("SELECT CONCAT('x:', slug) FROM tags WHERE id IN ($ph)");
            $st->execute($ids);
            $tagIds = $st->fetchAll(PDO::FETCH_COLUMN);
            $qs = implode(',', array_fill(0, count($tagIds), '?'));
            if ($tagIds) $db->prepare("DELETE FROM hash_tags WHERE tag IN ($qs)")->execute($tagIds);
        }
        return ['ok' => true, 'n' => count($ids)];
    }
    if ($op === 'hide' || $op === 'unhide') {
        $db->prepare("UPDATE tags SET hidden = ? WHERE id IN ($ph)")->execute(array_merge([$op === 'hide' ? 1 : 0], $ids));
        return ['ok' => true, 'n' => count($ids)];
    }
    if ($op === 'save') {
        $name = tagsName((string)($in['name'] ?? ''), 40);
        if ($name === null) return ['ok' => false, 'error' => 'name'];
        $desc = trim(mb_substr((string)($in['description'] ?? ''), 0, 200));
        $db->prepare("UPDATE tags SET name = ?, color = ?, description = ? WHERE id = ?")
           ->execute([$name, tagsColor($in['color'] ?? null), $desc !== '' ? $desc : null, $ids[0]]);
        if (array_key_exists('category', $in)) tagsCatAction($db, 'cat_assign', ['ids' => [$ids[0]], 'category' => (int)$in['category']], null);
        return ['ok' => true, 'n' => 1];
    }
    if ($op === 'delete' || $op === 'merge') {
        $target = null;
        if ($op === 'merge') {
            $st = $db->prepare("SELECT slug FROM tags WHERE id = ? AND status = 'approved' AND hidden = 0");
            $st->execute([(int)($in['into'] ?? 0)]);
            $target = $st->fetchColumn();
            if (!$target || in_array((int)($in['into'] ?? 0), $ids, true)) return ['ok' => false, 'error' => 'target'];
            $target = 'x:' . $target;
        }
        $st = $db->prepare("SELECT slug FROM tags WHERE id IN ($ph)");
        $st->execute($ids);
        $slugs = $st->fetchAll(PDO::FETCH_COLUMN);
        if (!$slugs) return ['ok' => false, 'error' => 'unknown'];
        $db->beginTransaction();
        try {
            tagsRemoveAll($db, $slugs, $target, $actor);
            $db->prepare("DELETE FROM tags WHERE id IN ($ph)")->execute($ids);
            $db->commit();
        } catch (\Throwable $e) {
            $db->rollBack();
            throw $e;
        }
        tagsUsesTick($db);
        return ['ok' => true, 'n' => count($slugs)];
    }
    return ['ok' => false, 'error' => 'invalid'];
}

function tagsRemoveAll(PDO $db, array $slugs, ?string $target, ?int $actor): void
{
    $tagIds = array_map(fn($s) => 'x:' . $s, $slugs);
    $in = implode(',', array_fill(0, count($slugs), '?'));
    $run = static fn(string $sql, array $first = [], ?array $list = null) => $db->prepare($sql)->execute(array_merge($first, $list ?? $tagIds));
    if ($target !== null) {
        $run("INSERT INTO hash_tag_log (info_hash, tag, action, user_id, created_at) SELECT info_hash, tag, 'merge', ?, NOW() FROM hash_tags WHERE tag IN ($in)", [$actor]);
        $run("INSERT INTO hash_tags (info_hash, tag, origin, added_by, created_at, pending) SELECT o.info_hash, ?, o.origin, o.added_by, o.created_at, o.pending FROM hash_tags o WHERE o.tag IN ($in)
              ON DUPLICATE KEY UPDATE origin = hash_tags.origin | VALUES(origin), pending = LEAST(hash_tags.pending, VALUES(pending))", [$target]);
        $run("INSERT IGNORE INTO hash_tag_blocks (info_hash, tag, blocked_by, created_at) SELECT info_hash, ?, blocked_by, created_at FROM hash_tag_blocks WHERE tag IN ($in)", [$target]);
        $run("INSERT IGNORE INTO tag_favourites (user_id, tag, created_at) SELECT user_id, ?, created_at FROM tag_favourites WHERE tag IN ($in)", [$target]);
        $run("UPDATE tag_forum_map SET target = ? WHERE target IN ($in)", [$target]);
    } else {
        $run("UPDATE tag_forum_map SET state = 'ignored', decided_at = NOW() WHERE target IN ($in)");
    }
    $run("DELETE FROM hash_tags WHERE tag IN ($in)");
    $run("DELETE FROM hash_tag_blocks WHERE tag IN ($in)");
    $run("DELETE FROM tag_favourites WHERE tag IN ($in)");
    $run("DELETE FROM tag_cat_suggestions WHERE tag_slug IN ($in) AND status = 'open'", [], $slugs);
}

function tagsChangeChip(string $id, ?string $name, ?string $color, array $genres): array
{
    if (tagsIsExplicit($id)) {
        $chip = ['id' => $id, 'g' => 'x', 'l' => $name !== null && $name !== '' ? tagsNameSaid(substr($id, 2), $name) : substr($id, 2)];
        if ($color) $chip['c'] = $color;
        return $chip;
    }
    return ['id' => $id, 'g' => substr($id, 0, 1), 'l' => str_starts_with($id, 'g:') ? tagsGenreLabel($id, $genres) : factsTagLabel($id)];
}

function tagsChangesAdmin(PDO $db, array $cfg): array
{
    $out = ['review' => ($cfg['tags_add_review'] ?? 'open') === 'approve' ? 'approve' : 'open', 'n_pending' => 0, 'pending' => [], 'recent' => []];
    if (!schemaReady($db)) return $out;
    $genres = tagsGenreLabels($db);
    $out['n_pending'] = (int)$db->query("SELECT COUNT(*) FROM hash_tags WHERE pending = 1")->fetchColumn();
    $st = $db->query("SELECT ht.info_hash, ht.tag, ht.created_at, u.username, t.name AS tname, " . TAGS_COLOR_SQL . " AS color,
                             COALESCE((SELECT w.name FROM whitelist w WHERE w.info_hash = ht.info_hash LIMIT 1),
                                      (SELECT h.name FROM index_hashes h WHERE h.info_hash = ht.info_hash LIMIT 1)) AS torrent
                        FROM hash_tags ht LEFT JOIN users u ON u.id = ht.added_by
                        LEFT JOIN tags t ON ht.tag LIKE 'x:%' AND t.slug = SUBSTRING(ht.tag, 3)
                       WHERE ht.pending = 1 ORDER BY ht.created_at LIMIT 300");
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $out['pending'][] = ['hash' => strtolower((string)$r['info_hash']), 'tag' => (string)$r['tag'], 'who' => $r['username'], 'at' => $r['created_at'],
                             'torrent' => $r['torrent'], 'chip' => tagsChangeChip((string)$r['tag'], $r['tname'], $r['color'], $genres)];
    }
    $st = $db->query("SELECT l.id, l.info_hash, l.tag, l.action, l.created_at, u.username, t.name AS tname, " . TAGS_COLOR_SQL . " AS color,
                             (SELECT x.pending FROM hash_tags x WHERE x.info_hash = l.info_hash AND x.tag = l.tag) AS still,
                             COALESCE((SELECT w.name FROM whitelist w WHERE w.info_hash = l.info_hash LIMIT 1),
                                      (SELECT h.name FROM index_hashes h WHERE h.info_hash = l.info_hash LIMIT 1)) AS torrent
                        FROM hash_tag_log l LEFT JOIN users u ON u.id = l.user_id
                        LEFT JOIN tags t ON l.tag LIKE 'x:%' AND t.slug = SUBSTRING(l.tag, 3)
                       WHERE l.action <> 'merge' ORDER BY l.id DESC LIMIT 150");
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $out['recent'][] = ['id' => (int)$r['id'], 'hash' => strtolower((string)$r['info_hash']), 'tag' => (string)$r['tag'], 'action' => (string)$r['action'],
                            'who' => $r['username'], 'at' => $r['created_at'], 'torrent' => $r['torrent'], 'still' => $r['still'] === null ? null : (int)$r['still'],
                            'chip' => tagsChangeChip((string)$r['tag'], $r['tname'], $r['color'], $genres)];
    }
    return $out;
}

function tagsChangesAction(PDO $db, string $op, array $items, ?int $actor, bool $all = false): array
{
    if (!schemaReady($db)) return ['ok' => false, 'error' => 'unavailable'];
    if ($all && $op === 'change_approve') {
        $items = $db->query("SELECT info_hash AS hash, tag FROM hash_tags WHERE pending = 1 ORDER BY created_at LIMIT 500")->fetchAll(PDO::FETCH_ASSOC);
    }
    $approve = $db->prepare("UPDATE hash_tags SET pending = 0 WHERE info_hash = ? AND tag = ? AND pending = 1");
    $reject = $db->prepare("DELETE FROM hash_tags WHERE info_hash = ? AND tag = ? AND pending = 1");
    $n = 0;
    foreach (array_slice($items, 0, 500) as $it) {
        if (!is_array($it)) continue;
        $h = strtolower(is_string($it['hash'] ?? null) ? $it['hash'] : '');
        $tag = is_string($it['tag'] ?? null) ? $it['tag'] : '';
        if (!preg_match('/^[0-9a-f]{40}$/', $h) || !factsTagValid($tag)) continue;
        if ($op === 'change_approve' || $op === 'change_reject') {
            $q = $op === 'change_approve' ? $approve : $reject;
            $q->execute([$h, $tag]);
            if ($q->rowCount() < 1) continue;
            tagsLog($db, $h, $tag, $op === 'change_approve' ? 'approve' : 'reject', $actor);
            $n++;
        } elseif ($op === 'change_remove') {
            $r = tagsDetach($db, $h, $tag, $actor, true);
            if (empty($r['ok'])) continue;
            tagsLog($db, $h, $tag, $r['removed'] === 'blocked' ? 'block' : 'remove', $actor);
            $n++;
        }
    }
    if ($n) tagsUsesTick($db);
    return ['ok' => true, 'n' => $n];
}
