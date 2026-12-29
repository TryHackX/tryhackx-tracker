<?php
require_once __DIR__ . '/audit.php';
require_once __DIR__ . '/content.php';
require_once __DIR__ . '/comments.php';
require_once __DIR__ . '/shout.php';
require_once __DIR__ . '/facts.php';
require_once __DIR__ . '/tags.php';
require_once __DIR__ . '/images.php';
require_once __DIR__ . '/moderation.php';

const CLEANUP_KINDS = ['comment', 'description', 'shout', 'tag'];
const CLEANUP_STEP = 100;
const CLEANUP_MAX = 20000;
const CLEANUP_WAITING = 0, CLEANUP_GONE = 1, CLEANUP_SKIPPED = 2, CLEANUP_BACK = 3;

function cleanupUndoDays(array $cfg): int { return max(1, min(30, (int)($cfg['cleanup_undo_days'] ?? 7))); }

function recentEntries(PDO $db, array $cfg, array $kinds, ?int $userId, ?int $before, int $limit = 50): array {
    $rows = [];
    $edge = $before !== null ? dbDatetime($before) : null;
    foreach (array_intersect(CLEANUP_KINDS, $kinds) as $kind) {
        $rows = array_merge($rows, match ($kind) {
            'comment' => recentComments($db, $userId, $edge, $limit + 1),
            'description' => recentDescriptions($db, $userId, $edge, $limit + 1),
            'shout' => recentShouts($db, $userId, $edge, $limit + 1),
            'tag' => recentTags($db, $userId, $edge, $limit + 1),
        });
    }
    usort($rows, static fn(array $a, array $b): int => [$b['at'], $b['key']] <=> [$a['at'], $a['key']]);
    $last = $rows[$limit - 1]['at'] ?? null;
    $next = null;
    if (count($rows) > $limit) {
        $page = array_values(array_filter($rows, static fn(array $r): bool => $r['at'] >= $last));
        if (count($page) < count($rows)) $next = $last;
        $rows = $page;
    }
    $staff = array_flip(moderationStaffIds($db));
    $names = recentTorrentNames($db, array_column($rows, 'hash'));
    foreach ($rows as &$r) {
        $r['torrent'] = $r['hash'] !== null ? ($names[$r['hash']] ?? substr($r['hash'], 0, 12) . '…') : null;
        $r['staff'] = $r['user_id'] !== null && isset($staff[$r['user_id']]);
    }
    unset($r);
    return ['rows' => $rows, 'next' => $next];
}

function recentRow(string $kind, string $key, array $r, int $at, string $text, string $state = ''): array {
    return ['kind' => $kind, 'key' => $key, 'at' => $at, 'user_id' => $r['user_id'] !== null ? (int)$r['user_id'] : null, 'name' => $r['username'] ?? null,
            'guest' => $r['guest_tag'] ?? null, 'hash' => isset($r['info_hash']) ? strtolower((string)$r['info_hash']) : null,
            'text' => richtextExcerpt($text, 400), 'state' => $state];
}

function recentComments(PDO $db, ?int $userId, ?string $before, int $limit): array {
    $st = $db->prepare("SELECT c.id, c.info_hash, c.user_id, c.guest_tag, c.status, LEFT(c.body, 2000) AS body, c.created_at, u.username
                          FROM hash_comments c LEFT JOIN users u ON u.id = c.user_id
                         WHERE c.status IN ('visible', 'pending') AND (? IS NULL OR c.user_id = ?) AND (? IS NULL OR c.created_at < ?)
                         ORDER BY c.created_at DESC, c.id DESC LIMIT $limit");
    $st->execute([$userId, $userId, $before, $before]);
    return array_map(static fn(array $r): array => recentRow('comment', 'c' . $r['id'], $r, (int)dbInstant($r['created_at']), (string)$r['body'],
        $r['status'] === 'pending' ? 'pending' : ''), $st->fetchAll(PDO::FETCH_ASSOC));
}

function recentShouts(PDO $db, ?int $userId, ?string $before, int $limit): array {
    $st = $db->prepare("SELECT s.id, s.user_id, s.body, s.created_at, u.username
                          FROM shouts s LEFT JOIN users u ON u.id = s.user_id
                         WHERE s.deleted_at IS NULL AND s.is_system = 0 AND (? IS NULL OR s.user_id = ?) AND (? IS NULL OR s.created_at < ?)
                         ORDER BY s.created_at DESC, s.id DESC LIMIT $limit");
    $st->execute([$userId, $userId, $before, $before]);
    return array_map(static fn(array $r): array => recentRow('shout', 's' . $r['id'], $r, (int)dbInstant($r['created_at']), (string)$r['body']),
        $st->fetchAll(PDO::FETCH_ASSOC));
}

function recentTags(PDO $db, ?int $userId, ?string $before, int $limit): array {
    $st = $db->prepare("SELECT MAX(l.id) AS id, l.info_hash, l.user_id, l.created_at, u.username, GROUP_CONCAT(CONCAT(l.tag, '\t', COALESCE(t.name, '')) ORDER BY l.id SEPARATOR '\n') AS tags
                          FROM hash_tag_log l JOIN hash_tags h ON h.info_hash = l.info_hash AND h.tag = l.tag AND h.added_by = l.user_id
                          LEFT JOIN users u ON u.id = l.user_id LEFT JOIN tags t ON l.tag LIKE 'x:%' AND t.slug = SUBSTRING(l.tag, 3)
                         WHERE l.action = 'add' AND l.user_id IS NOT NULL AND (? IS NULL OR l.user_id = ?) AND (? IS NULL OR l.created_at < ?)
                         GROUP BY l.info_hash, l.user_id, l.created_at, u.username ORDER BY l.created_at DESC, id DESC LIMIT $limit");
    $st->execute([$userId, $userId, $before, $before]);
    $names = static function (string $line): string {
        [$tag, $name] = explode("\t", $line) + [1 => ''];
        return !str_starts_with($tag, 'x:') ? factsTagLabel($tag) : ($name !== '' ? tagsNameSaid(substr($tag, 2), $name) : substr($tag, 2));
    };
    return array_map(static fn(array $r): array => recentRow('tag', 't' . $r['id'], $r, (int)dbInstant($r['created_at']), implode(', ', array_map($names, explode("\n", (string)$r['tags'])))),
        $st->fetchAll(PDO::FETCH_ASSOC));
}

function recentDescriptions(PDO $db, ?int $userId, ?string $before, int $limit): array {
    $out = [];
    $edge = $before !== null ? (int)dbInstant($before) : PHP_INT_MAX;
    foreach (cleanupDescriptions($db, $userId, 0) as $r) {
        if ($r['at'] >= $edge) continue;
        $out[] = recentRow('description', $r['home'] . $r['id'], $r, $r['at'], mb_substr((string)($r['description'] ?? $r['source_url']), 0, 2000),
            $r['content_status'] === 'approved' ? '' : (string)$r['content_status']);
    }
    $st = $db->prepare("SELECT e.id, e.info_hash, e.user_id, LEFT(e.description, 2000) AS description, e.source_url, e.created_at, u.username
                          FROM wl_content_edits e LEFT JOIN users u ON u.id = e.user_id
                         WHERE e.status = 'pending' AND e.user_id IS NOT NULL AND (? IS NULL OR e.user_id = ?) AND (? IS NULL OR e.created_at < ?)
                         ORDER BY e.created_at DESC, e.id DESC LIMIT $limit");
    $st->execute([$userId, $userId, $before, $before]);
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $out[] = recentRow('description', 'e' . $r['id'], $r, (int)dbInstant($r['created_at']), (string)($r['description'] ?? $r['source_url']), 'proposal');
    }
    usort($out, static fn(array $a, array $b): int => $b['at'] <=> $a['at']);
    return array_slice($out, 0, $limit);
}

function cleanupDescriptions(PDO $db, ?int $userId, int $since): array {
    $out = [];
    $limit = $userId !== null ? CLEANUP_MAX : 1000;
    foreach (['wl' => 'whitelist', 'idx' => 'hash_content'] as $home => $table) {
        $st = $db->prepare("SELECT r.id, r.info_hash, r.content_user_id AS user_id, r.source_url, r.description, r.description_format, r.content_status, r.content_credits,
                                   COALESCE(r.content_reviewed_at, r.created_at) AS touched, u.username
                              FROM `$table` r LEFT JOIN users u ON u.id = r.content_user_id
                             WHERE r.content_status IN ('approved', 'pending') AND r.content_user_id IS NOT NULL AND (? IS NULL OR r.content_user_id = ?)
                             ORDER BY touched DESC LIMIT $limit");
        $st->execute([$userId, $userId]);
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $first = contentCreditsDecode($r['content_credits'], null)[0] ?? null;
            $r['at'] = $first !== null && $first['u'] === (int)$r['user_id'] && $first['t'] > 0 ? $first['t'] : (int)dbInstant($r['touched']);
            if ($r['at'] >= $since) $out[] = $r + ['home' => $home];
        }
    }
    return $out;
}

function recentTorrentNames(PDO $db, array $hashes): array {
    $hashes = array_values(array_unique(array_filter($hashes)));
    $out = [];
    foreach (array_chunk($hashes, 200) as $chunk) {
        $in = implode(',', array_fill(0, count($chunk), '?'));
        foreach (['index_hashes', 'whitelist'] as $table) {
            $st = $db->prepare("SELECT info_hash, name FROM `$table` WHERE info_hash IN ($in) AND name IS NOT NULL AND name <> ''");
            $st->execute($chunk);
            foreach ($st->fetchAll(PDO::FETCH_KEY_PAIR) as $h => $name) $out[strtolower((string)$h)] = (string)$name;
        }
    }
    return $out;
}

function cleanupTarget(PDO $db, array $cfg, int $userId): ?array {
    $user = userFindById($db, $userId);
    return $user !== null && panelCan($db, $cfg, 'panel.moderation.clean') && panelMayTouchAccount($db, $cfg, $user) ? $user : null;
}

function cleanupPieces(PDO $db, int $userId, int $since, array $kinds): array {
    $from = dbDatetime($since);
    $list = static function (string $sql) use ($db, $userId, $from): array {
        $st = $db->prepare($sql);
        $st->execute([$userId, $from]);
        return $st->fetchAll(PDO::FETCH_COLUMN);
    };
    $out = [];
    if (in_array('comment', $kinds, true)) $out['comment'] = $list("SELECT id FROM hash_comments WHERE user_id = ? AND created_at >= ? AND status <> 'deleted' ORDER BY id DESC LIMIT " . CLEANUP_MAX);
    if (in_array('shout', $kinds, true)) $out['shout'] = $list("SELECT id FROM shouts WHERE user_id = ? AND created_at >= ? AND deleted_at IS NULL AND is_system = 0 ORDER BY id DESC LIMIT " . CLEANUP_MAX);
    if (in_array('tag', $kinds, true)) $out['tag'] = $list("SELECT CONCAT(info_hash, ' ', tag) FROM hash_tags WHERE added_by = ? AND created_at >= ? ORDER BY created_at DESC LIMIT " . CLEANUP_MAX);
    if (in_array('description', $kinds, true)) {
        $out['description'] = [...array_map(static fn(array $r): string => $r['home'] . ' ' . $r['id'], cleanupDescriptions($db, $userId, $since)),
            ...array_map(static fn($id): string => 'edit ' . $id, $list("SELECT id FROM wl_content_edits WHERE user_id = ? AND created_at >= ? AND status = 'pending' ORDER BY id DESC LIMIT " . CLEANUP_MAX))];
    }
    return $out;
}

function cleanupStart(PDO $db, array $user, int $days, array $kinds, string $reason): ?int {
    $pieces = cleanupPieces($db, (int)$user['id'], time() - $days * 86400, $kinds);
    if (!array_filter($pieces)) return null;
    $by = auditActor($db);
    $db->beginTransaction();
    try {
        $db->prepare("INSERT INTO cleanups (user_id, name, by_id, by_type, by_name, days, reason, state, created_at, touched_at) VALUES (?, ?, ?, ?, ?, ?, ?, 'running', NOW(), NOW())")
           ->execute([(int)$user['id'], (string)$user['username'], $by['id'], $by['type'], $by['name'], $days, $reason]);
        $id = (int)$db->lastInsertId();
        $n = 0;
        foreach ($pieces as $kind => $items) {
            foreach (array_chunk(array_slice($items, 0, CLEANUP_MAX - $n), 500) as $chunk) {
                $values = [];
                foreach ($chunk as $item) array_push($values, $id, $kind, $item);
                $db->prepare("INSERT INTO cleanup_items (cleanup_id, kind, item) VALUES " . implode(',', array_fill(0, count($chunk), '(?, ?, ?)')))->execute($values);
                $n += count($chunk);
            }
        }
        $db->commit();
    } catch (\Throwable $e) {
        $db->rollBack();
        throw $e;
    }
    return $id;
}

function cleanupRow(PDO $db, int $id): ?array {
    $st = $db->prepare("SELECT * FROM cleanups WHERE id = ?");
    $st->execute([$id]);
    return $st->fetch(PDO::FETCH_ASSOC) ?: null;
}

function cleanupCounts(PDO $db, int $id): array {
    $st = $db->prepare("SELECT kind, state, COUNT(*) FROM cleanup_items WHERE cleanup_id = ? GROUP BY kind, state");
    $st->execute([$id]);
    $out = array_fill_keys(CLEANUP_KINDS, []);
    foreach ($st->fetchAll(PDO::FETCH_NUM) as [$kind, $state, $n]) $out[$kind][(int)$state] = (int)$n;
    return $out;
}

function cleanupStep(PDO $db, array $cfg, array $c, int $limit = CLEANUP_STEP): int {
    $undo = $c['state'] === 'undoing';
    if (!$undo && $c['state'] !== 'running') return 0;
    $from = $undo ? CLEANUP_GONE : CLEANUP_WAITING;
    $st = $db->prepare("SELECT id, kind, item, data FROM cleanup_items WHERE cleanup_id = ? AND state = ? ORDER BY id LIMIT $limit");
    $st->execute([(int)$c['id'], $from]);
    $take = $db->prepare("UPDATE cleanup_items SET state = ? WHERE id = ? AND state = ?");
    $keep = $db->prepare("UPDATE cleanup_items SET data = ? WHERE id = ?");
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $p) {
        $db->beginTransaction();
        try {
            $take->execute([$undo ? CLEANUP_BACK : CLEANUP_GONE, (int)$p['id'], $from]);
            if ($take->rowCount() === 1) {
                $done = $undo ? cleanupPutBack($db, $cfg, $c, $p) : cleanupTakeOff($db, $cfg, $c, $p);
                if ($done === null) $take->execute([CLEANUP_SKIPPED, (int)$p['id'], $undo ? CLEANUP_BACK : CLEANUP_GONE]);
                elseif (!$undo) $keep->execute([(string)json_encode($done, JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE), (int)$p['id']]);
            }
            $db->commit();
        } catch (\Throwable $e) {
            if ($db->inTransaction()) $db->rollBack();
            error_log('[cleanup] ' . $p['kind'] . ' ' . $p['item'] . ': ' . $e->getMessage());
            $take->execute([CLEANUP_SKIPPED, (int)$p['id'], $from]);
        }
    }
    $db->prepare("UPDATE cleanups SET touched_at = NOW() WHERE id = ?")->execute([(int)$c['id']]);
    $st = $db->prepare("SELECT COUNT(*) FROM cleanup_items WHERE cleanup_id = ? AND state = ?");
    $st->execute([(int)$c['id'], $from]);
    $left = (int)$st->fetchColumn();
    if ($left === 0) cleanupFinish($db, $cfg, $c);
    return $left;
}

function cleanupFinish(PDO $db, array $cfg, array $c): void {
    $undo = $c['state'] === 'undoing';
    $sql = $undo ? "UPDATE cleanups SET state = 'undone' WHERE id = ? AND state = 'undoing'" : "UPDATE cleanups SET state = 'done', done_at = NOW() WHERE id = ? AND state = 'running'";
    $st = $db->prepare($sql);
    $st->execute([(int)$c['id']]);
    if ($st->rowCount() !== 1) return;
    $counts = array_map(static fn(array $k): int => $k[$undo ? CLEANUP_BACK : CLEANUP_GONE] ?? 0, cleanupCounts($db, (int)$c['id']));
    if ($counts['tag'] > 0) tagsUsesTick($db);
    auditLog($db, $undo ? 'cleanup.undo' : 'cleanup.run', ['target_type' => 'user', 'target_id' => (string)$c['name'],
        'actor' => PHP_SAPI === 'cli' ? ['type' => (string)$c['by_type'], 'id' => $c['by_id'] !== null ? (int)$c['by_id'] : null, 'name' => (string)$c['by_name']] : auditActor($db),
        'with' => ['name' => (string)$c['name'], 'n' => array_sum($counts), 'days' => (int)$c['days']],
        'detail' => ['cleanup' => (int)$c['id'], 'reason' => (string)$c['reason']] + $counts]);
}

function cleanupTakeOff(PDO $db, array $cfg, array $c, array $p): ?array {
    $by = ['id' => (int)($c['by_id'] ?? 0)];
    $quiet = ['authority' => 'panel', 'notify' => false, 'log' => false];
    if ($p['kind'] === 'comment') {
        $row = commentRow($db, (int)$p['item']);
        if ($row === null || (int)$row['user_id'] !== (int)$c['user_id'] || !commentDelete($db, $cfg, $by, $row, (string)$c['reason'], $quiet)['ok']) return null;
        return ['was' => (string)$row['status']];
    }
    if ($p['kind'] === 'shout') return shoutDelete($db, $cfg, $by, (int)$p['item'], $quiet)['ok'] ? [] : null;
    if ($p['kind'] === 'tag') {
        [$hash, $tag] = explode(' ', $p['item'], 2);
        $st = $db->prepare("SELECT origin, created_at, pending FROM hash_tags WHERE info_hash = ? AND tag = ? AND added_by = ?");
        $st->execute([$hash, $tag, (int)$c['user_id']]);
        $was = $st->fetch(PDO::FETCH_ASSOC);
        if (!$was || empty(tagsDetach($db, $hash, $tag, (int)$c['user_id'], false)['ok'])) return null;
        return ['created_at' => $was['created_at'], 'pending' => (int)$was['pending']];
    }
    [$home, $id] = explode(' ', $p['item'], 2);
    if ($home === 'edit') {
        $e = contentEditById($db, (int)$id);
        if ($e === null || (int)$e['user_id'] !== (int)$c['user_id'] || !contentEditDecide($db, (int)$id, 'rejected')) return null;
        $db->prepare("UPDATE wl_content_edits SET note = ? WHERE id = ?")->execute([mb_substr((string)$c['reason'], 0, 255), (int)$id]);
        imagesRefsTouch($db, $cfg, 'edit', (string)$id);
        return ['note' => $e['note']];
    }
    $rec = contentRowById($db, $home, (int)$id);
    if ($rec === null || (int)($rec['content_user_id'] ?? 0) !== (int)$c['user_id'] || !contentOccupied($rec)) return null;
    $was = array_intersect_key($rec, array_flip(['info_hash', 'source_url', 'description', 'description_format', 'content_status', 'content_user_id', 'content_credits']));
    contentDelete($db, $cfg, $rec + ['kind' => $home], $by, 'any', $quiet);
    return $was;
}

function cleanupPutBack(PDO $db, array $cfg, array $c, array $p): ?bool {
    $was = (array)json_decode((string)$p['data'], true);
    if ($p['kind'] === 'comment') {
        $st = $db->prepare("UPDATE hash_comments SET status = ?, deleted_at = NULL, deleted_by = NULL, delete_reason = NULL WHERE id = ? AND status = 'deleted' AND user_id = ?");
        $st->execute([$was['was'] === 'pending' ? 'pending' : 'visible', (int)$p['item'], (int)$c['user_id']]);
        if ($st->rowCount() !== 1) return null;
        imagesRefsTouch($db, $cfg, 'cm', (string)$p['item']);
        return true;
    }
    if ($p['kind'] === 'shout') {
        $st = $db->prepare("UPDATE shouts SET deleted_by = NULL, deleted_at = NULL WHERE id = ? AND deleted_at IS NOT NULL AND user_id = ?");
        $st->execute([(int)$p['item'], (int)$c['user_id']]);
        return $st->rowCount() === 1 ? true : null;
    }
    if ($p['kind'] === 'tag') {
        [$hash, $tag] = explode(' ', $p['item'], 2);
        if (empty(tagsAttach($db, $cfg, $hash, $tag, (int)$c['user_id'], TAG_ORIGIN_MEMBER, false, !empty($was['pending']))['ok'])) return null;
        $db->prepare("UPDATE hash_tags SET created_at = ? WHERE info_hash = ? AND tag = ? AND added_by = ?")->execute([$was['created_at'], $hash, $tag, (int)$c['user_id']]);
        return true;
    }
    [$home, $id] = explode(' ', $p['item'], 2);
    if ($home === 'edit') {
        $st = $db->prepare("UPDATE wl_content_edits SET status = 'pending', reviewed_at = NULL, note = ? WHERE id = ? AND status = 'rejected' AND user_id = ?");
        $st->execute([$was['note'] ?? null, (int)$id, (int)$c['user_id']]);
        if ($st->rowCount() !== 1) return null;
        imagesRefsTouch($db, $cfg, 'edit', (string)$id);
        return true;
    }
    $rec = contentRecordFor($db, (string)$was['info_hash']);
    if ($rec === null || contentOccupied($rec)) return null;
    $table = contentTableFor((string)$rec['kind']);
    $db->prepare("UPDATE `$table` SET source_url = ?, description = ?, description_format = ?, content_status = ?, content_user_id = ?, content_credits = ?, content_reviewed_at = NOW() WHERE id = ?")
       ->execute([$was['source_url'], $was['description'], (string)$was['description_format'], (string)$was['content_status'], (int)$c['user_id'], $was['content_credits'], (int)$rec['id']]);
    imagesRefsTouch($db, $cfg, (string)$rec['kind'], (string)$rec['id']);
    return true;
}

function cleanupUndo(PDO $db, array $cfg, int $id): bool {
    $by = auditActor($db);
    $st = $db->prepare("UPDATE cleanups SET state = 'undoing', by_id = ?, by_type = ?, by_name = ?, touched_at = NOW() WHERE id = ? AND state = 'done' AND done_at >= NOW() - INTERVAL ? DAY");
    $st->execute([$by['id'], $by['type'], $by['name'], $id, cleanupUndoDays($cfg)]);
    return $st->rowCount() === 1;
}

function cleanupList(PDO $db, array $cfg): array {
    $days = cleanupUndoDays($cfg);
    $st = $db->prepare("SELECT * FROM cleanups WHERE COALESCE(done_at, NOW()) >= NOW() - INTERVAL ? DAY ORDER BY id DESC LIMIT 20");
    $st->execute([$days]);
    return array_map(static function (array $c) use ($db, $days): array {
        $counts = cleanupCounts($db, (int)$c['id']);
        $sum = static fn(int $state): int => array_sum(array_map(static fn(array $k): int => $k[$state] ?? 0, $counts));
        return ['id' => (int)$c['id'], 'name' => $c['name'], 'by' => $c['by_name'], 'days' => (int)$c['days'], 'reason' => (string)$c['reason'], 'state' => $c['state'],
                'at' => dbInstant($c['created_at']), 'until' => $c['done_at'] !== null ? (int)dbInstant($c['done_at']) + $days * 86400 : null,
                'gone' => $sum(CLEANUP_GONE), 'waiting' => $sum(CLEANUP_WAITING), 'back' => $sum(CLEANUP_BACK), 'skipped' => $sum(CLEANUP_SKIPPED),
                'kinds' => array_map(static fn(array $k): int => ($k[CLEANUP_GONE] ?? 0) + ($k[CLEANUP_BACK] ?? 0), $counts)];
    }, $st->fetchAll(PDO::FETCH_ASSOC));
}

function cleanupTick(PDO $db, array $cfg, float $seconds = 20.0): int {
    $end = microtime(true) + $seconds;
    $n = 0;
    foreach ($db->query("SELECT * FROM cleanups WHERE state IN ('running', 'undoing') AND touched_at < NOW() - INTERVAL 2 MINUTE ORDER BY id")->fetchAll(PDO::FETCH_ASSOC) as $c) {
        do { $left = cleanupStep($db, $cfg, $c); $n++; } while ($left > 0 && microtime(true) < $end);
    }
    $st = $db->prepare("SELECT id FROM cleanups WHERE state IN ('done', 'undone') AND done_at < NOW() - INTERVAL ? DAY LIMIT 20");
    $st->execute([cleanupUndoDays($cfg)]);
    foreach ($st->fetchAll(PDO::FETCH_COLUMN) as $id) {
        $db->prepare("DELETE FROM cleanup_items WHERE cleanup_id = ?")->execute([$id]);
        $db->prepare("DELETE FROM cleanups WHERE id = ?")->execute([$id]);
    }
    return $n;
}
