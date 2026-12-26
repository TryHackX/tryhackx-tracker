<?php
const WHO_SECTIONS      = ['fav', 'votes', 'lists'];
const WHO_PER_PAGE      = 20;
const WHO_PER_PAGE_MAX  = 50;
const WHO_PAGE_MAX      = 10000;
const WHO_SEARCH_MAX    = 60;

function whoVotesEnabled(array $cfg): bool
{
    return profileVotesEnabled($cfg)
        && (($cfg['who_votes_enabled'] ?? '1') === '1');
}

function whoListsEnabled(array $cfg): bool
{
    return listsPublicEnabled($cfg)
        && (($cfg['who_lists_enabled'] ?? '1') === '1');
}

function whoSections(PDO $db, array $cfg, ?array $viewer): array
{
    $out = array_fill_keys(WHO_SECTIONS, false);
    $vid = $viewer !== null ? (int)($viewer['id'] ?? 0) : 0;
    if ($vid <= 0 || !profilesEnabled($cfg)) return $out;
    if (!userIdHasPermission($db, $cfg, $vid, 'index.browse') || !userIdHasPermission($db, $cfg, $vid, 'favourites.view_others')) return $out;
    $out['fav']   = favWhoEnabled($cfg);
    $out['votes'] = whoVotesEnabled($cfg);
    $out['lists'] = whoListsEnabled($cfg);
    return $out;
}

function whoParams(array $q, int $perPageDefault = WHO_PER_PAGE, int $perPageMax = WHO_PER_PAGE_MAX): array
{
    $int = static function ($v, int $lo, int $hi, int $def): int {
        if (is_int($v)) $n = $v;
        elseif (is_string($v) && preg_match('/^\s*-?\d{1,9}\s*$/', $v)) $n = (int)trim($v);
        else return $def;
        return max($lo, min($hi, $n));
    };
    $s = strInput($q, 'search');
    if (!mb_check_encoding($s, 'UTF-8')) $s = '';
    $s = trim((string)preg_replace('/[\x{0000}-\x{001F}\x{007F}]/u', ' ', $s));
    return [
        'page'     => $int($q['page'] ?? null, 1, WHO_PAGE_MAX, 1),
        'per_page' => $int($q['per_page'] ?? null, 1, max(1, $perPageMax), max(1, min($perPageMax, $perPageDefault))),
        'search'   => mb_substr($s, 0, WHO_SEARCH_MAX, 'UTF-8'),
    ];
}

function whoGrantedSql(array $groupIds, string $userCol): string
{
    return userMembershipSql($groupIds, $userCol);
}

function whoPermittedSql(PDO $db, string $perm, string $userCol): ?string
{
    $ids = userGroupIdsWithPermission($db, $perm);
    try {
        foreach ($db->query("SELECT id FROM user_groups WHERE slug = 'admin'")->fetchAll(PDO::FETCH_COLUMN) as $a) $ids[] = (int)$a;
    } catch (\Throwable $e) {}
    $ids = array_values(array_unique(array_map('intval', $ids)));
    return $ids ? whoGrantedSql($ids, $userCol) : null;
}

function whoFriendOfSql(int $viewerId): array
{
    $sql = "(EXISTS (SELECT 1 FROM user_friends f1 WHERE f1.user_id = u.id AND f1.friend_id = ? AND f1.status = 'accepted')"
         . " OR EXISTS (SELECT 1 FROM user_friends f2 WHERE f2.user_id = ? AND f2.friend_id = u.id AND f2.status = 'accepted'))"
         . " AND NOT EXISTS (SELECT 1 FROM user_blocks b1 WHERE b1.user_id = u.id AND b1.blocked_id = ?)"
         . " AND NOT EXISTS (SELECT 1 FROM user_blocks b2 WHERE b2.user_id = ? AND b2.blocked_id = u.id)";
    return [$sql, [$viewerId, $viewerId, $viewerId, $viewerId]];
}

function whoPersonSql(array $cfg, int $viewerId): array
{
    $sql = userActiveSql('u')
         . " AND NOT EXISTS (SELECT 1 FROM user_blocks b WHERE b.user_id = u.id AND b.blocked_id = ? AND b.hide_profile = 1)";
    $gate = userEmailGateSql($cfg, 'u');
    if ($gate !== '') $sql .= " AND $gate";
    return [$sql, [$viewerId]];
}

function whoRunPage(PDO $db, string $sql, array $args, string $cols, string $orderBy, array $p): array
{
    $perPage = max(1, (int)($p['per_page'] ?? WHO_PER_PAGE));
    $page = max(1, (int)($p['page'] ?? 1));
    $st = $db->prepare("SELECT COUNT(*) $sql");
    $st->execute($args);
    $total = (int)$st->fetchColumn();
    $pages = max(1, (int)ceil($total / $perPage));
    $rows = [];
    if ($total > 0 && $page <= $pages) {
        $limit = $perPage;
        $offset = ($page - 1) * $perPage;
        $st = $db->prepare("SELECT $cols $sql ORDER BY $orderBy LIMIT $limit OFFSET $offset");
        $st->execute($args);
        $rows = $st->fetchAll(PDO::FETCH_ASSOC);
    }
    return ['rows' => $rows, 'total' => $total, 'page' => $page, 'pages' => $pages, 'per_page' => $perPage];
}

function whoNobody(array $p): array
{
    return ['rows' => [], 'total' => 0, 'page' => max(1, (int)($p['page'] ?? 1)), 'pages' => 1,
            'per_page' => max(1, (int)($p['per_page'] ?? WHO_PER_PAGE))];
}

function whoAvatar(array $row, array $cfg): string
{
    return userAvatarField($row, 20, getBaseUrl(), $cfg);
}

function whoSql(PDO $db, array $cfg, string $section, string $hash, int $viewerId, string $search = ''): ?array
{
    $perm = ['fav' => 'favourites.public', 'votes' => 'rating.public', 'lists' => 'lists.public'][$section] ?? null;
    if ($perm === null) return null;
    if ($section === 'lists' && !listsPublicEnabled($cfg)) return null;
    $groupIds = userGroupIdsWithPermission($db, $perm);
    [$person, $personArgs] = whoPersonSql($cfg, $viewerId);
    $like = $search !== '' ? '%' . likeEscape($search) . '%' : null;
    if ($section === 'lists') {
        $arms = [];
        $armArgs = [];
        if ($groupIds) $arms[] = "(l.visibility = 'public' AND " . whoGrantedSql($groupIds, 'u.id') . ")";
        $mayFriends = $viewerId > 0 && listsFriendsEnabled($cfg) ? whoPermittedSql($db, 'friends.use', 'u.id') : null;
        if ($mayFriends !== null) {
            [$friendOf, $friendArgs] = whoFriendOfSql($viewerId);
            $arms[] = "(l.visibility = 'friends' AND $mayFriends AND $friendOf)";
            $armArgs = $friendArgs;
        }
        if (!$arms) return null;
        $where = "i.info_hash = ? AND u.lists_public = 1 AND (" . implode(' OR ', $arms) . ") AND $person";
        $args = array_merge([strtolower($hash)], $armArgs, $personArgs);
        if ($like !== null) { $where .= " AND (l.name LIKE ? OR u.username LIKE ?)"; array_push($args, $like, $like); }
        return ['sql' => "FROM user_list_items i STRAIGHT_JOIN user_lists l ON l.id = i.list_id STRAIGHT_JOIN users u ON u.id = l.user_id WHERE $where",
                'args' => $args,
                'cols' => 'l.id, l.user_id, l.name, l.slug, u.username, u.avatar_sha',
                'order' => 'l.updated_at DESC, l.id DESC'];
    }
    if (!$groupIds) return null;
    $granted = whoGrantedSql($groupIds, 'u.id');
    $args = array_merge([strtolower($hash)], $personArgs);
    if ($section === 'votes') {
        $where = "v.info_hash = ? AND v.voter_type = 'user' AND " . profileVotesModeSql($cfg)
               . " AND u.votes_public = 1 AND u.votes_listed = 1 AND $granted AND $person";
        if ($like !== null) { $where .= " AND u.username LIKE ?"; $args[] = $like; }
        return ['sql' => "FROM hash_votes v JOIN users u ON u.id = CAST(v.voter_key AS UNSIGNED) WHERE $where", 'args' => $args,
                'cols' => 'u.username, u.avatar_sha, v.vote', 'order' => 'v.vote DESC, u.username ASC'];
    }
    $where = "f.info_hash = ? AND u.fav_public = 1 AND u.fav_listed = 1 AND $granted AND $person";
    if ($like !== null) { $where .= " AND u.username LIKE ?"; $args[] = $like; }
    return ['sql' => "FROM user_favourites f JOIN users u ON u.id = f.user_id WHERE $where", 'args' => $args,
            'cols' => 'u.username, u.avatar_sha', 'order' => 'u.username ASC'];
}

function whoSectionPage(PDO $db, array $cfg, string $section, string $hash, int $viewerId, array $p): array
{
    $q = whoSql($db, $cfg, $section, $hash, $viewerId, (string)($p['search'] ?? ''));
    return $q === null ? whoNobody($p) : whoRunPage($db, $q['sql'], $q['args'], $q['cols'], $q['order'], $p);
}

function whoFavPage(PDO $db, array $cfg, string $hash, int $viewerId, array $p): array
{
    $r = whoSectionPage($db, $cfg, 'fav', $hash, $viewerId, $p);
    $r['rows'] = array_map(static fn(array $x): array => ['username' => (string)$x['username'], 'avatar' => whoAvatar($x, $cfg)], $r['rows']);
    return $r;
}

function whoVotesPage(PDO $db, array $cfg, string $hash, int $viewerId, array $p): array
{
    $r = whoSectionPage($db, $cfg, 'votes', $hash, $viewerId, $p);
    $r['rows'] = array_map(static fn(array $x): array => ['username' => (string)$x['username'], 'avatar' => whoAvatar($x, $cfg),
                                                          'vote' => (int)$x['vote']], $r['rows']);
    return $r + ['mode' => repMode($cfg) === 'stars' ? 'stars' : 'thumbs'];
}

function whoListsPage(PDO $db, array $cfg, string $hash, int $viewerId, array $p): array
{
    $r = whoSectionPage($db, $cfg, 'lists', $hash, $viewerId, $p);
    $canWl = userIdHasPermission($db, $cfg, $viewerId, 'whitelist.view') && ($cfg['index_search_include_whitelist'] ?? '1') === '1';
    $r['rows'] = array_map(static fn(array $x): array => [
        'name' => (string)$x['name'], 'slug' => (string)$x['slug'], 'username' => (string)$x['username'],
        'items' => (int)$x['user_id'] === $viewerId ? listItemCount($db, (int)$x['id']) : listSeenCount($db, $cfg, (int)$x['id'], $canWl),
        'avatar' => whoAvatar($x, $cfg),
    ], $r['rows']);
    return $r;
}

function whoPage(PDO $db, array $cfg, string $section, string $hash, int $viewerId, array $p): array
{
    if ($section === 'votes') return whoVotesPage($db, $cfg, $hash, $viewerId, $p);
    if ($section === 'lists') return whoListsPage($db, $cfg, $hash, $viewerId, $p);
    return whoFavPage($db, $cfg, $hash, $viewerId, $p);
}
