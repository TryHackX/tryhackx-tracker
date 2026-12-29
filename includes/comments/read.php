<?php

const COMMENT_REPLIES_FIRST = 10;
const COMMENT_REPLIES_MORE  = 25;
const COMMENT_REPLIES_SEEK  = 200;

const COMMENT_ROW_SELECT = "SELECT c.id, c.info_hash, c.parent_id, c.root_id, c.depth, c.user_id, c.guest_tag, c.body, c.body_format, c.status, c.ip_bucket,
                                   c.created_at, c.edited_at, c.edited_by, c.approved_at, c.approved_by, c.deleted_at, c.deleted_by, c.delete_reason,
                                   u.username, u.avatar_sha, u.status AS user_status, u.banned_until AS user_banned,
                                   TIMESTAMPDIFF(SECOND, c.created_at, NOW()) AS age_s,
                                   TIMESTAMPDIFF(SECOND, u.created_at, COALESCE(c.edited_at, c.created_at)) AS author_age_s
                              FROM hash_comments c LEFT JOIN users u ON u.id = c.user_id";

function commentRow(PDO $db, int $id): ?array
{
    if ($id <= 0) return null;
    $st = $db->prepare(COMMENT_ROW_SELECT . " WHERE c.id = ? LIMIT 1");
    $st->execute([$id]);
    $r = $st->fetch(PDO::FETCH_ASSOC);
    return $r ?: null;
}

function commentCount(PDO $db, string $hash): int
{
    try {
        $st = $db->prepare("SELECT COUNT(*) FROM hash_comments WHERE info_hash = ? AND status = 'visible'");
        $st->execute([$hash]);
        return (int)$st->fetchColumn();
    } catch (\Throwable $e) {
        return 0;
    }
}

function commentPendingCount(PDO $db, ?string $hash = null): int
{
    try {
        if ($hash === null) return (int)$db->query("SELECT COUNT(*) FROM hash_comments WHERE status = 'pending'")->fetchColumn();
        $st = $db->prepare("SELECT COUNT(*) FROM hash_comments WHERE info_hash = ? AND status = 'pending'");
        $st->execute([$hash]);
        return (int)$st->fetchColumn();
    } catch (\Throwable $e) {
        return 0;
    }
}

function commentHeldList(PDO $db, array $cfg, int $limit = 20): array
{
    $total = commentPendingCount($db);
    $rows = $total ? $db->query("SELECT id, info_hash, guest_tag, body, body_format, created_at FROM hash_comments WHERE status = 'pending' ORDER BY id LIMIT " . $limit)->fetchAll(PDO::FETCH_ASSOC) : [];
    $ctx = commentRenderContext($db, $cfg, null, array_column($rows, 'body'));
    return ['held_total' => $total, 'held' => array_map(static fn($r) => [
        'id' => (int)$r['id'], 'tag' => (string)$r['guest_tag'], 'at' => $r['created_at'], 'name' => commentTorrentName($db, $r['info_hash']),
        'url' => commentLink($r['info_hash'], (int)$r['id']), 'html' => commentRenderHtml($r['body'], $r['body_format'], $cfg, $ctx)], $rows)];
}

function commentPage(PDO $db, string $hash, ?int $before, int $limit, bool $withPending, int $after = 0): array
{
    $limit = max(1, min(COMMENT_PAGE_MAX, $limit));
    $where = $withPending
        ? "c.info_hash = ? AND c.root_id IS NULL AND (c.status IN ('visible','pending') OR (c.status = 'deleted' AND EXISTS (SELECT 1 FROM hash_comments d
               WHERE d.info_hash = c.info_hash AND d.root_id = c.id AND d.status IN ('visible','pending'))))"
        : "c.info_hash = ? AND c.root_id IS NULL AND (c.status = 'visible' OR (c.status = 'deleted' AND EXISTS (SELECT 1 FROM hash_comments d
               WHERE d.info_hash = c.info_hash AND d.root_id = c.id AND d.status = 'visible')))";
    $args = [$hash];
    if ($after > 0) { $where .= " AND c.id > ?"; $args[] = $after; }
    elseif ($before !== null && $before > 0) { $where .= " AND c.id < ?"; $args[] = $before; }
    $per = $limit + 1;
    $st = $db->prepare(COMMENT_ROW_SELECT . " WHERE $where ORDER BY c.id " . ($after > 0 ? 'ASC' : 'DESC') . " LIMIT $per");
    $st->execute($args);
    $rows = $st->fetchAll(PDO::FETCH_ASSOC);
    $more = count($rows) > $limit;
    if ($more) array_pop($rows);
    return ['rows' => $after > 0 ? $rows : array_reverse($rows), 'more' => $more];
}

function commentThreadPage(PDO $db, string $hash, int $rootId, int $after, int $limit, bool $withPending, int $upto = 0): array
{
    $limit = max(1, min(COMMENT_REPLIES_SEEK, $limit));
    $want = $upto > $after ? COMMENT_REPLIES_SEEK : $limit;
    $lim = $want + 1;
    $where = $withPending ? "c.info_hash = ? AND c.root_id = ? AND c.id > ? AND c.status IN ('visible','pending')"
                          : "c.info_hash = ? AND c.root_id = ? AND c.id > ? AND c.status = 'visible'";
    $st = $db->prepare(COMMENT_ROW_SELECT . " WHERE $where ORDER BY c.id LIMIT $lim");
    $st->execute([$hash, $rootId, max(0, $after)]);
    $rows = $st->fetchAll(PDO::FETCH_ASSOC);
    $keep = $limit;
    if ($upto > $after) {
        foreach ($rows as $i => $r) if ((int)$r['id'] <= $upto) $keep = max($keep, $i + 1);
        $keep = min($keep, COMMENT_REPLIES_SEEK);
    }
    $cut = count($rows) > $keep;
    $rows = array_slice($rows, 0, $keep);
    $last = $rows ? (int)end($rows)['id'] : max(0, $after);
    $more = 0;
    if ($cut) {
        $where = $withPending ? "c.info_hash = ? AND c.root_id = ? AND c.id > ? AND c.status IN ('visible','pending')"
                              : "c.info_hash = ? AND c.root_id = ? AND c.id > ? AND c.status = 'visible'";
        $st = $db->prepare("SELECT COUNT(*) FROM hash_comments c WHERE $where");
        $st->execute([$hash, $rootId, $last]);
        $more = (int)$st->fetchColumn();
    }
    return ['rows' => $rows, 'last' => $last, 'more' => $more];
}

function commentThreads(PDO $db, string $hash, array $rootIds, bool $withPending, int $find = 0, int $findRoot = 0): array
{
    $rootIds = array_values(array_unique(array_filter(array_map('intval', $rootIds), fn($i) => $i > 0)));
    $out = [];
    foreach ($rootIds as $r) $out[$r] = ['rows' => [], 'last' => 0, 'more' => 0];
    if (!$rootIds) return $out;
    $in = implode(',', array_fill(0, count($rootIds), '?'));
    $where = $withPending ? "c.info_hash = ? AND c.root_id IN ($in) AND c.status IN ('visible','pending')"
                          : "c.info_hash = ? AND c.root_id IN ($in) AND c.status = 'visible'";
    $st = $db->prepare("SELECT c.root_id, COUNT(*) AS n FROM hash_comments c WHERE $where GROUP BY c.root_id");
    $st->execute(array_merge([$hash], $rootIds));
    $counts = [];
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $c) $counts[(int)$c['root_id']] = (int)$c['n'];
    $small = [];
    foreach ($rootIds as $r) {
        $n = $counts[$r] ?? 0;
        if ($n === 0) continue;
        if ($n <= COMMENT_REPLIES_FIRST && $r !== $findRoot) { $small[] = $r; continue; }
        $out[$r] = commentThreadPage($db, $hash, $r, 0, COMMENT_REPLIES_FIRST, $withPending, $r === $findRoot ? $find : 0);
    }
    if ($small) {
        $in = implode(',', array_fill(0, count($small), '?'));
        $where = $withPending ? "c.info_hash = ? AND c.root_id IN ($in) AND c.status IN ('visible','pending')"
                              : "c.info_hash = ? AND c.root_id IN ($in) AND c.status = 'visible'";
        $st = $db->prepare(COMMENT_ROW_SELECT . " WHERE $where ORDER BY c.id");
        $st->execute(array_merge([$hash], $small));
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $r = (int)$row['root_id'];
            $out[$r]['rows'][] = $row;
            $out[$r]['last'] = (int)$row['id'];
        }
    }
    return $out;
}

function commentAncestors(PDO $db, string $hash, array $rows, array $known = []): array
{
    $have = [];
    foreach ($rows as $r) $have[(int)$r['id']] = true;
    foreach ($known as $k) $have[(int)$k] = true;
    $found = [];
    $need = [];
    foreach ($rows as $r) {
        $p = (int)($r['parent_id'] ?? 0);
        if ($p > 0 && !isset($have[$p])) $need[$p] = true;
    }
    for ($round = 0; $need && $round <= COMMENT_REPLY_DEPTH_MAX; $round++) {
        $ids = array_keys($need);
        $need = [];
        $in = implode(',', array_fill(0, count($ids), '?'));
        $st = $db->prepare(COMMENT_ROW_SELECT . " WHERE c.id IN ($in) AND c.info_hash = ? AND c.status = 'deleted'");
        $st->execute(array_merge($ids, [$hash]));
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $a) {
            $aid = (int)$a['id'];
            if (isset($have[$aid])) continue;
            $have[$aid] = true;
            $found[$aid] = $a;
            $p = (int)($a['parent_id'] ?? 0);
            if ($p > 0 && !isset($have[$p])) $need[$p] = true;
        }
        foreach ($ids as $i) $have[$i] = true;
    }
    ksort($found);
    return array_values($found);
}

function commentHasShownBelow(PDO $db, array $row, bool $withPending): bool
{
    $id = (int)$row['id'];
    $root = (int)($row['root_id'] ?? 0);
    $hash = (string)$row['info_hash'];
    if ($root <= 0) {
        $where = $withPending ? "d.info_hash = ? AND d.root_id = ? AND d.status IN ('visible','pending')" : "d.info_hash = ? AND d.root_id = ? AND d.status = 'visible'";
        $st = $db->prepare("SELECT 1 FROM hash_comments d WHERE $where LIMIT 1");
        $st->execute([$hash, $id]);
        return (bool)$st->fetchColumn();
    }
    $st = $db->prepare("SELECT d.id, d.parent_id, d.status FROM hash_comments d WHERE d.info_hash = ? AND d.root_id = ? AND d.id > ? ORDER BY d.id");
    $st->execute([$hash, $root, $id]);
    $parent = [];
    $shown = [];
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $d) {
        $parent[(int)$d['id']] = (int)($d['parent_id'] ?? 0);
        if ($d['status'] === 'visible' || ($withPending && $d['status'] === 'pending')) $shown[] = (int)$d['id'];
    }
    foreach ($shown as $s) {
        for ($p = $parent[$s] ?? 0, $guard = 0; $p > 0 && $guard <= COMMENT_REPLY_DEPTH_MAX + 1; $p = $parent[$p] ?? 0, $guard++) {
            if ($p === $id) return true;
            if ($p < $id) break;
        }
    }
    return false;
}

function commentTombstoneKind(array $row): string
{
    return trim((string)($row['delete_reason'] ?? '')) !== '' ? 'removed' : 'deleted';
}

function commentRenderContext(PDO $db, array $cfg, ?array $me, array $bodies): array
{
    return [
        'db'      => $db,
        'known'   => shoutKnownNames($db, $bodies),
        'base'    => getBaseUrl(),
        'me_name' => (string)($me['username'] ?? ''),
    ];
}

function commentShape(PDO $db, array $cfg, ?array $me, array $raw): array
{
    if (!$raw) return [];
    $uid = (int)($me['id'] ?? 0);
    $ctx = commentRenderContext($db, $cfg, $me, array_column(array_filter($raw, fn($r) => ($r['status'] ?? '') !== 'deleted'), 'body'));
    $base = (string)$ctx['base'];
    $profiles = profilesEnabled($cfg);
    $linksOn = commentLinksOn($cfg);
    $mod = $uid > 0 && commentCan($db, $cfg, $me, 'comment.moderate');
    $mayEditOwn = $uid > 0 && commentCan($db, $cfg, $me, 'comment.edit_own');
    $mayDelOwn = $uid > 0 && commentCan($db, $cfg, $me, 'comment.delete_own');
    $gate = commentMayPost($db, $cfg, $me);
    $writable = $uid > 0 && $gate['ok'];
    $replyOk = commentMayReply($db, $cfg, $me, $gate)['ok'];
    $depthMax = commentsReplyDepth($cfg);
    $editWin = commentEditMinutes($cfg) * 60;
    $delWin = commentDeleteOwnMinutes($cfg) * 60;
    $tzRow = $uid > 0 ? $me : null;
    if ($uid > 0 && !array_key_exists('timezone', (array)$me)) {
        try {
            $st = $db->prepare("SELECT timezone FROM users WHERE id = ?");
            $st->execute([$uid]);
            $tzRow = ['timezone' => $st->fetchColumn() ?: null];
        } catch (\Throwable $e) { $tzRow = null; }
    }
    $tz = userDisplayTimezone($tzRow, $cfg);
    $authors = [];
    foreach ($raw as $r) if ($r['user_id'] !== null && (int)$r['user_id'] > 0 && (int)$r['user_id'] !== $uid) $authors[(int)$r['user_id']] = true;
    $blocked = [];
    $hiddenFrom = [];
    $blocksMe = [];
    if ($uid > 0 && $authors) {
        $ids = array_keys($authors);
        $in = implode(',', array_fill(0, count($ids), '?'));
        $blocked = array_flip(blockedBy($db, $uid));
        $st = $db->prepare("SELECT user_id, hide_profile FROM user_blocks WHERE blocked_id = ? AND user_id IN ($in)");
        $st->execute(array_merge([$uid], $ids));
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $b) {
            $blocksMe[(int)$b['user_id']] = true;
            if ((int)$b['hide_profile'] === 1) $hiddenFrom[(int)$b['user_id']] = true;
        }
    }
    $reportFlags = contentReportFlags($db, $cfg, $me, 'comment', $raw);
    $imgView = commentImageView($db, $cfg);

    $out = [];
    foreach ($raw as $r) {
        $status = (string)$r['status'];
        $place = [
            'id'     => (int)$r['id'],
            'parent' => ($r['parent_id'] ?? null) === null ? null : (int)$r['parent_id'],
            'root'   => ($r['root_id'] ?? null) === null ? null : (int)$r['root_id'],
            'depth'  => (int)($r['depth'] ?? 0),
        ];
        if ($status === 'deleted') {
            $out[] = $place + [
                'tomb' => commentTombstoneKind($r), 'guest' => false, 'guest_tag' => '', 'user' => '', 'gone' => false,
                'avatar' => '', 'profile' => false, 'html' => '', 'ts' => null, 'time' => '', 'at' => '', 'status' => 'deleted',
                'edited' => false, 'edited_mod' => false, 'edited_at' => '', 'own' => false, 'blocked' => false,
                'can_edit' => false, 'edit_left' => 0, 'can_delete' => null, 'del_left' => 0, 'can_approve' => false,
                'can_reply' => false, 'can_report' => false, 'reported' => false,
            ];
            continue;
        }
        $aid = $r['user_id'] === null ? 0 : (int)$r['user_id'];
        $name = ($aid > 0 && $r['username'] !== null) ? (string)$r['username'] : '';
        $guest = $aid <= 0 && $r['user_id'] === null;
        $own = $uid > 0 && $aid === $uid;
        $age = (isset($r['age_s']) && is_numeric($r['age_s'])) ? max(0, (int)$r['age_s']) : null;
        $ctx['links'] = $linksOn && !$guest && !antispamWrittenNew($db, $cfg, $aid, $r['author_age_s'] ?? null);
        $ctx['images'] = $guest ? null : $imgView;
        $editLeft = 0;
        $editable = false;
        if ($mod && $status !== 'deleted') {
            $editable = true;
        } elseif ($own && $status === 'visible' && $mayEditOwn && $writable && $editWin > 0 && $age !== null && $age < $editWin) {
            $editable = true;
            $editLeft = $editWin - $age;
        }
        $delete = null;
        $delLeft = 0;
        if ($mod) {
            $delete = $own ? 'own' : 'any';
        } elseif ($own && $mayDelOwn) {
            if ($delWin === 0) $delete = 'own';
            elseif ($age !== null && $age < $delWin) { $delete = 'own'; $delLeft = $delWin - $age; }
        }
        $ts = dbInstant($r['created_at'] ?? null);
        $editedTs = dbInstant($r['edited_at'] ?? null);
        $editedBy = ($r['edited_by'] ?? null) === null ? 0 : (int)$r['edited_by'];
        $out[] = $place + [
            'tomb'       => '',
            'guest'      => $guest,
            'guest_tag'  => $guest ? (string)($r['guest_tag'] ?? '') : '',
            'user'       => $name,
            'gone'       => !$guest && $name === '',
            'avatar'     => $name !== ''
                ? userAvatarField(['username' => $name, 'avatar_sha' => $r['avatar_sha'] ?? null], 24, $base, $cfg) : '',
            'profile'    => $name !== '' && $profiles && userIsActive(['status' => $r['user_status'] ?? '', 'banned_until' => $r['user_banned'] ?? null]) && !isset($hiddenFrom[$aid]),
            'html'       => commentRenderHtml((string)$r['body'], (string)$r['body_format'], $cfg, $ctx),
            'ts'         => $ts,
            'time'       => $ts !== null ? userDisplayTime($ts, $tz, 'Y-m-d H:i') : '',
            'at'         => $ts !== null ? userDisplayTime($ts, $tz, 'Y-m-d H:i:s P') : '',
            'status'     => $status,
            'edited'     => $editedTs !== null,
            'edited_mod' => $editedTs !== null && $editedBy > 0 && $editedBy !== $aid,
            'edited_at'  => $editedTs !== null ? userDisplayTime($editedTs, $tz, 'Y-m-d H:i:s P') : '',
            'own'        => $own,
            'blocked'    => isset($blocked[$aid]),
            'can_edit'   => $editable,
            'edit_left'  => $editLeft,
            'can_delete' => $delete,
            'del_left'   => $delLeft,
            'can_approve' => $mod && $status === 'pending',
            'can_reply'  => $replyOk && $status === 'visible' && $place['depth'] < $depthMax && !isset($blocksMe[$aid]),
            'can_report' => !empty($reportFlags[(int)$r['id']]['can']),
            'reported'   => !empty($reportFlags[(int)$r['id']]['reported']),
        ];
    }
    return $out;
}

function commentLink(string $hash, int $id): string
{
    return '?action=search&hash=' . $hash . '#comment-' . $id;
}

function commentTorrentName(PDO $db, string $hash): string
{
    $n = trim(contentNameFor($db, $hash));
    if ($n !== '') return mb_substr($n, 0, 120, 'UTF-8');
    return substr($hash, 0, 12) . '…';
}

function commentComposerInfo(PDO $db, array $cfg, ?array $me): array
{
    $gate = commentMayPost($db, $cfg, $me);
    $uid = (int)($me['id'] ?? 0);
    $picker = null;
    if ($gate['ok']) {
        $d = emojiPickerData($db, $cfg, getBaseUrl(), 'comment');
        $picker = ['for' => 'comment', 'files' => $d['files'], 'fa' => $d['fa'], 'fa_v' => $d['fa_v'],
                   'emotes' => (bool)$d['emotes'], 'stickers' => (bool)$d['stickers'], 'emotes_page' => (bool)$d['emotes_page']];
    }
    return [
        'can_post'  => (bool)$gate['ok'],
        'why'       => (string)$gate['reason'],
        'until'     => moderationUntilText($gate['until'] ?? null, $me, $cfg),
        'guest'     => $uid <= 0,
        'name'      => (string)($me['username'] ?? ''),
        'links'     => $gate['ok'] && commentWriterMayLink($cfg, $me),
        'max'       => commentMax($cfg),
        'source_max' => commentSourceCap($cfg),
        'images'    => $gate['ok'] ? commentImageInfo($db, $cfg, $me) : null,
        'review'    => $uid <= 0 && commentGuestReview($cfg),
        'captcha'   => $uid <= 0 && commentCaptchaReady($cfg) && antispamGuestCaptcha($cfg),
        'links_text' => $gate['ok'] && $uid > 0 && commentWriterMayLink($cfg, $me) && antispamLinksTextNow($db, $cfg, $me),
        'new_days'  => antispamNewDays($cfg),
        'mentions'  => $gate['ok'] && $uid > 0,
        'picker'    => $picker,
    ];
}

function commentListRequest(PDO $db, array $cfg, ?array $me, array $query): array
{
    if (!commentsEnabled($cfg)) return commentFail(404, 'disabled');
    $hash = strtolower(trim(strInput($query, 'hash')));
    if (!preg_match('/^[0-9a-f]{40}$/', $hash)) return commentFail(400, 'bad_hash');
    if (!commentHashVisible($db, $cfg, $me, $hash)) return commentFail(404, 'not_found');
    if (!commentCan($db, $cfg, $me, 'comment.view')) return commentFail((int)($me['id'] ?? 0) > 0 ? 403 : 401, 'no_view');
    $mod = (int)($me['id'] ?? 0) > 0 && commentCan($db, $cfg, $me, 'comment.moderate');
    $num = fn(string $k): int => isset($query[$k]) && is_numeric($query[$k]) ? max(0, (int)$query[$k]) : 0;

    if (isset($query['thread'])) {
        $root = commentRow($db, $num('thread'));
        if ($root === null || (string)$root['info_hash'] !== $hash || $root['root_id'] !== null) return commentFail(404, 'not_found');
        $t = commentThreadPage($db, $hash, (int)$root['id'], $num('after'), COMMENT_REPLIES_MORE, $mod);
        $raw = array_merge($t['rows'], commentAncestors($db, $hash, $t['rows'], [(int)$root['id']]));
        usort($raw, fn($a, $b) => (int)$a['id'] <=> (int)$b['id']);
        return ['status' => 200, 'body' => [
            'success' => true, 'hash' => $hash, 'thread' => (int)$root['id'],
            'rows' => commentShape($db, $cfg, $me, $raw), 'last' => $t['last'], 'more' => $t['more'],
            'count' => commentCount($db, $hash), 'reply_depth' => commentsReplyDepth($cfg),
        ]];
    }

    $before = isset($query['before']) && is_numeric($query['before']) ? max(0, (int)$query['before']) : null;
    $per = commentsPerPage($cfg);
    $after = $num('after');
    $page = commentPage($db, $hash, $before, $per, $mod, $after);
    [$earlier, $later] = $after > 0 ? [false, $page['more']] : [$page['more'], false];
    $find = $num('find');
    $findRoot = 0;
    $found = '';
    if ($find > 0) {
        $fr = commentRow($db, $find);
        $shown = $fr !== null && (string)$fr['info_hash'] === $hash
            && ($fr['status'] === 'visible' || ($mod && $fr['status'] === 'pending') || ($fr['status'] === 'deleted' && commentHasShownBelow($db, $fr, $mod)));
        $found = $shown ? 'here' : 'gone';
        if ($shown) {
            $findRoot = (int)($fr['root_id'] ?? 0);
            $top = $findRoot ?: (int)$fr['id'];
            if ($earlier && $top < (int)$page['rows'][0]['id']) {
                $page = commentPage($db, $hash, $top + 1, $per, $mod);
                [$earlier, $later, $found] = [$page['more'], true, 'earlier'];
            }
        }
    }
    $roots = array_map(fn($r) => (int)$r['id'], $page['rows']);
    $threads = commentThreads($db, $hash, $roots, $mod, $find, $findRoot);
    $raw = $page['rows'];
    $replyIds = [];
    foreach ($threads as $rootId => $t) {
        $tomb = commentAncestors($db, $hash, $t['rows'], $roots);
        $list = array_merge($t['rows'], $tomb);
        usort($list, fn($a, $b) => (int)$a['id'] <=> (int)$b['id']);
        $threads[$rootId]['rows'] = $list;
        foreach ($list as $x) { $raw[] = $x; $replyIds[$rootId][] = (int)$x['id']; }
    }
    $byId = [];
    foreach (commentShape($db, $cfg, $me, $raw) as $s) $byId[(int)$s['id']] = $s;
    $rows = [];
    foreach ($page['rows'] as $r) {
        $rid = (int)$r['id'];
        if (!isset($byId[$rid])) continue;
        $one = $byId[$rid];
        $one['thread'] = [
            'rows' => array_values(array_filter(array_map(fn($i) => $byId[$i] ?? null, $replyIds[$rid] ?? []))),
            'last' => (int)($threads[$rid]['last'] ?? 0),
            'more' => (int)($threads[$rid]['more'] ?? 0),
        ];
        $rows[] = $one;
    }
    return ['status' => 200, 'body' => [
        'success'  => true,
        'hash'     => $hash,
        'rows'     => $rows,
        'earlier'  => $earlier,
        'later'    => $later,
        'found'    => $found,
        'count'    => commentCount($db, $hash),
        'pending'  => $mod ? commentPendingCount($db, $hash) : 0,
        'reply_depth' => commentsReplyDepth($cfg),
        'me'       => commentComposerInfo($db, $cfg, $me),
    ]];
}

function commentPanelInfo(PDO $db, array $cfg, ?array $me, string $hash): ?array
{
    if (!commentsEnabled($cfg)) return null;
    $view = commentCan($db, $cfg, $me, 'comment.view');
    $n = commentCount($db, $hash);
    if (!$view && $n === 0) return null;
    return ['view' => $view, 'count' => $n, 'position' => commentsPosition($cfg), 'expanded' => commentsExpanded($cfg)];
}
