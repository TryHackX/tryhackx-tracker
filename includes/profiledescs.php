<?php
require_once __DIR__ . '/lists.php';

const PROFILE_DESCS_PER_PAGE     = 25;
const PROFILE_DESCS_PER_PAGE_MAX = 100;
const PROFILE_DESCS_PAGE_MAX     = 100000;
const PROFILE_DESCS_SEARCH_MAX   = 120;
const PROFILE_DESCS_SCAN_MAX     = 2000;
const PROFILE_DESCS_EXCERPT      = 160;
const PROFILE_DESCS_SORTS        = ['date', 'name', 'role'];

function profileDescsEnabled(array $cfg): bool
{
    return usersEnabled($cfg)
        && (($cfg['profile_descriptions_enabled'] ?? '1') === '1')
        && contentEnabled($cfg);
}

function profileDescsShownTo(PDO $db, array $cfg, array $owner, ?array $viewer): bool
{
    if (!profileDescsEnabled($cfg) || $viewer === null) return false;
    if ((int)$owner['id'] === (int)$viewer['id']) return (int)$owner['id'] > 0;
    return profileReadable($db, $cfg, $owner, $viewer) && userIdHasPermission($db, $cfg, (int)$viewer['id'], 'content.view') && profileShares($db, $cfg, $owner, 'descs');
}

function profileDescsContext(PDO $db, array $cfg, ?array $viewer): array
{
    $on = profileDescsEnabled($cfg) && $viewer !== null;
    $uid = $viewer !== null ? (int)($viewer['id'] ?? 0) : 0;
    $grant = $on && $uid > 0 && userIdHasGrantedPermission($db, $cfg, $uid, 'content.public');
    return [
        'credit_ok'       => $viewer !== null && usersEnabled($cfg) && contentEnabled($cfg),
        'enabled'         => $on,
        'public_ok'       => $on,
        'may_publish'     => $on && $grant,
        'publish_blocked' => $on && $uid > 0 && !$grant,
        'name_hidden'     => $viewer !== null && !contentCreditPublic($viewer),
    ];
}

function profileDescsParams(array $q): array
{
    $int = static function ($v, int $lo, int $hi, int $def): int {
        if (is_int($v)) $n = $v;
        elseif (is_string($v) && preg_match('/^\s*-?\d{1,9}\s*$/', $v)) $n = (int)trim($v);
        else return $def;
        return max($lo, min($hi, $n));
    };
    $pick = static fn($v, array $allowed, string $def): string => (is_string($v) && in_array($v, $allowed, true)) ? $v : $def;
    $search = strInput($q, 'search');
    if (!mb_check_encoding($search, 'UTF-8')) $search = '';
    $search = trim((string)preg_replace('/[\x{0000}-\x{001F}\x{007F}]/u', ' ', $search));
    return [
        'page'     => $int($q['page'] ?? null, 1, PROFILE_DESCS_PAGE_MAX, 1),
        'per_page' => $int($q['per_page'] ?? null, 1, PROFILE_DESCS_PER_PAGE_MAX, PROFILE_DESCS_PER_PAGE),
        'search'   => mb_substr($search, 0, PROFILE_DESCS_SEARCH_MAX),
        'sort'     => $pick($q['sort'] ?? null, PROFILE_DESCS_SORTS, 'date'),
        'dir'      => $pick($q['dir'] ?? null, ['asc', 'desc'], 'desc'),
    ];
}

function profileDescsRows(PDO $db, array $cfg, int $ownerId, array $reader): array
{
    $isOwner = !empty($reader['is_owner']);
    $like = contentCreditsLikeFor($ownerId);
    $limit = PROFILE_DESCS_SCAN_MAX;
    $out = [];
    $credit = static function (array $r, string $home) use ($ownerId): ?array {
        $uid = $r['content_user_id'] !== null ? (int)$r['content_user_id'] : null;
        $c = contentCreditsFor(contentCreditsDecode($r['content_credits'], $uid), $ownerId);
        if ($c === null && $uid === $ownerId) $c = ['author' => true, 'share' => 0, 'at' => 0];
        if ($c === null) return null;
        $author = $c['author'] || $uid === $ownerId;
        return [
            'home' => $home, 'id' => (int)$r['id'], 'info_hash' => strtolower((string)$r['info_hash']),
            'name' => $r['name'] !== null && $r['name'] !== '' ? (string)$r['name'] : null,
            'role' => $author ? 'author' : 'coauthor', 'share' => $author ? null : max(1, (int)$c['share']),
            'status' => ['approved' => 'published', 'pending' => 'pending', 'rejected' => 'rejected'][(string)$r['content_status']] ?? 'pending',
            'banned' => (int)$r['banned'] > 0, 'gone' => (int)$r['gone'] === 1,
            'ts' => (int)$c['at'] > 0 ? (int)$c['at'] : (int)dbInstant($r['since']), 'table' => $home === 'wl' ? 'whitelist' : 'hash_content',
        ];
    };

    if ($isOwner || !empty($reader['can_wl'])) {
        $where = "w.content_status <> 'none' AND (w.content_user_id = ? OR w.content_credits LIKE ?)";
        if (!$isOwner) $where .= " AND w.content_status = 'approved' AND w.banned = 0";
        $st = $db->prepare("SELECT w.id, w.info_hash, w.name, w.content_status,
                                   w.content_user_id, w.content_credits, w.banned, 0 AS gone,
                                   COALESCE(w.content_reviewed_at, w.created_at) AS since
                              FROM whitelist w WHERE $where ORDER BY w.id DESC LIMIT $limit");
        $st->execute([$ownerId, $like]);
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) if ($row = $credit($r, 'wl')) $out[] = $row;
    }
    $where = "c.content_status <> 'none' AND (c.content_user_id = ? OR c.content_credits LIKE ?)";
    if (!$isOwner) $where .= " AND c.content_status = 'approved' AND NOT EXISTS (SELECT 1 FROM banned_hashes b WHERE b.info_hash = c.info_hash)";
    $st = $db->prepare("SELECT c.id, c.info_hash, i.name, c.content_status,
                               c.content_user_id, c.content_credits,
                               (SELECT COUNT(*) FROM banned_hashes b WHERE b.info_hash = c.info_hash) AS banned, i.info_hash IS NULL AS gone,
                               COALESCE(c.content_reviewed_at, c.created_at) AS since
                          FROM hash_content c LEFT JOIN index_hashes i ON i.info_hash = c.info_hash
                         WHERE $where ORDER BY c.id DESC LIMIT $limit");
    $st->execute([$ownerId, $like]);
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) if ($row = $credit($r, 'idx')) $out[] = $row;

    if ($isOwner) {
        $st = $db->prepare("SELECT e.id, e.info_hash, e.kind, e.status, e.note,
                                   e.whitelist_id, COALESCE(w.name, i.name) AS name, COALESCE(w.banned, 0) AS banned,
                                   w.id IS NULL AND i.info_hash IS NULL AS gone,
                                   e.created_at, e.reviewed_at
                              FROM wl_content_edits e
                              LEFT JOIN whitelist w ON w.id = e.whitelist_id
                              LEFT JOIN index_hashes i ON i.info_hash = e.info_hash
                             WHERE e.user_id = ? AND e.status IN ('pending', 'rejected') AND (e.note IS NULL OR e.note <> ?)
                             ORDER BY e.created_at DESC, e.id DESC LIMIT $limit");
        $st->execute([$ownerId, CONTENT_ARCHIVE_NOTE]);
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $pending = $r['status'] === 'pending';
            $out[] = [
                'home' => $r['whitelist_id'] !== null ? 'wl' : 'idx', 'id' => (int)$r['id'],
                'info_hash' => strtolower((string)$r['info_hash']),
                'name' => $r['name'] !== null && $r['name'] !== '' ? (string)$r['name'] : null,
                'role' => $r['kind'] === 'edit' ? 'edit' : 'rewrite', 'share' => null,
                'status' => $pending ? 'pending' : match ((string)$r['note']) {
                    CONTENT_WITHDRAWN_NOTE => 'withdrawn', FORUM_DESC_SUPERSEDED => 'superseded', BAN_NOTE_WAITING, BAN_NOTE_PUBLISHED => 'banned', default => 'declined',
                },
                'banned' => (int)$r['banned'] > 0, 'gone' => (int)$r['gone'] === 1,
                'ts' => (int)dbInstant($pending ? $r['created_at'] : ($r['reviewed_at'] ?? $r['created_at'])), 'table' => 'wl_content_edits',
            ];
        }
    }
    $hidden = indexHiddenRows($db, $cfg, array_filter($out, static fn(array $r): bool => $r['home'] === 'idx' && $r['name'] !== null));
    foreach ($out as $i => $r) {
        if ($r['home'] !== 'idx' || !isset($hidden[$r['info_hash']])) continue;
        if ($isOwner) $out[$i] = ['name' => null, 'hidden' => true] + $r;
        else unset($out[$i]);
    }
    return array_values($out);
}

function profileDescsList(PDO $db, array $cfg, int $ownerId, array $p, array $reader, ?DateTimeZone $tz = null): array
{
    $tz = $tz ?? new DateTimeZone(siteTimezone($cfg));
    $isOwner = !empty($reader['is_owner']);
    $showHash = $isOwner || !empty($reader['can_hash']);
    $perPage = max(1, min(PROFILE_DESCS_PER_PAGE_MAX, (int)($p['per_page'] ?? PROFILE_DESCS_PER_PAGE)));
    $rows = profileDescsRows($db, $cfg, $ownerId, $reader);

    $search = trim((string)($p['search'] ?? ''));
    if ($search !== '') {
        $rows = torrentRowsFind($db, $cfg, $rows, $search, false, false, static fn(): bool => $showHash);
    }

    $dir = ($p['dir'] ?? 'desc') === 'asc' ? 1 : -1;
    $sort = in_array($p['sort'] ?? '', PROFILE_DESCS_SORTS, true) ? (string)$p['sort'] : 'date';
    $weight = static fn(array $r): int => $r['role'] === 'author' ? 1000 : ($r['role'] === 'coauthor' ? (int)$r['share'] : 0);
    $tie = static fn(array $a, array $b): int => ($b['ts'] <=> $a['ts']) ?: strcmp($a['home'], $b['home']) ?: ($b['id'] <=> $a['id']);
    usort($rows, static function (array $a, array $b) use ($sort, $dir, $weight, $tie): int {
        if ($sort === 'name') {
            return torrentNameOrder($a['name'], $b['name'], $dir < 0) ?: $tie($a, $b);
        }
        if ($sort === 'role') return ($dir * ($weight($a) <=> $weight($b))) ?: $tie($a, $b);
        return ($dir * ($a['ts'] <=> $b['ts'])) ?: (strcmp($a['home'], $b['home']) ?: ($dir * ($a['id'] <=> $b['id'])));
    });

    $total = count($rows);
    $pages = max(1, (int)ceil($total / $perPage));
    $page = max(1, min((int)($p['page'] ?? 1), $pages));
    $out = $words = [];
    $slice = array_slice($rows, ($page - 1) * $perPage, $perPage);
    foreach (['whitelist', 'hash_content', 'wl_content_edits'] as $table) {
        $ids = array_column(array_filter($slice, static fn(array $r): bool => $r['table'] === $table), 'id');
        if (!$ids) continue;
        $st = $db->query("SELECT id, description, description_format, source_url FROM `$table` WHERE id IN (" . implode(',', array_map('intval', $ids)) . ")");
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $w) $words[$table . $w['id']] = $w;
    }
    foreach ($slice as $r) {
        $r += $words[$r['table'] . $r['id']] ?? ['description' => '', 'description_format' => 'bbcode', 'source_url' => null];
        $excerpt = listDescExcerpt($r['description'], $r['description_format'], $cfg, PROFILE_DESCS_EXCERPT);
        $out[] = [
            'info_hash'  => $showHash ? $r['info_hash'] : null,
            'name'       => $r['name'],
            'role'       => $r['role'],
            'share'      => $r['share'],
            'status'     => $r['status'],
            'banned'     => $r['banned'],
            'hidden'     => !empty($r['hidden']),
            'gone'       => $r['gone'],
            'src'        => $r['home'] === 'wl' ? 'whitelist' : 'index',
            'at'         => $r['ts'] > 0 ? userDisplayTime($r['ts'], $tz, 'Y-m-d H:i') : null,
            'at_full'    => $r['ts'] > 0 ? userDisplayTime($r['ts'], $tz, 'Y-m-d H:i:s P') : null,
            'excerpt'    => $excerpt,
            'source_url' => $excerpt === '' && is_string($r['source_url']) && $r['source_url'] !== '' ? $r['source_url'] : null,
        ];
    }
    return ['rows' => $out, 'total' => $total, 'page' => $page, 'pages' => $pages, 'per_page' => $perPage];
}
