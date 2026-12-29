<?php
const PROFILE_VOTES_PER_PAGE     = 25;
const PROFILE_VOTES_PER_PAGE_MAX = 100;
const PROFILE_VOTES_PAGE_MAX     = 100000;
const PROFILE_VOTES_MIN_VOTES_MAX = 1000000;
const PROFILE_VOTES_SEARCH_MAX   = 120;
const PROFILE_VOTES_SORTS        = ['date', 'own', 'score', 'votes', 'name', 'size', 'seeders'];

function profileVotesEnabled(array $cfg): bool
{
    return usersEnabled($cfg)
        && (($cfg['profile_votes_enabled'] ?? '1') === '1')
        && repEnabled($cfg);
}

function profileVotesShownTo(PDO $db, array $cfg, array $owner, ?array $viewer): bool
{
    if (!profileVotesEnabled($cfg) || $viewer === null) return false;
    if ((int)$owner['id'] === (int)$viewer['id']) return (int)$owner['id'] > 0;
    return profileReadable($db, $cfg, $owner, $viewer) && profileShares($db, $cfg, $owner, 'votes');
}

function profileVotesContext(PDO $db, array $cfg, ?array $viewer): array
{
    $on = profileVotesEnabled($cfg) && $viewer !== null;
    $uid = $viewer !== null ? (int)($viewer['id'] ?? 0) : 0;
    $publicOk = $on;
    $grant = $publicOk && $uid > 0 && userIdHasGrantedPermission($db, $cfg, $uid, 'rating.public');
    return [
        'enabled'         => $on,
        'mode'            => repMode($cfg),
        'public_ok'       => $publicOk,
        'may_publish'     => $publicOk && $grant,
        'publish_blocked' => $publicOk && $uid > 0 && !$grant,
    ];
}

function profileVotesParams(array $q): array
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
    $p = [
        'page'      => $int($q['page'] ?? null, 1, PROFILE_VOTES_PAGE_MAX, 1),
        'per_page'  => $int($q['per_page'] ?? null, 1, PROFILE_VOTES_PER_PAGE_MAX, PROFILE_VOTES_PER_PAGE),
        'search'    => mb_substr($search, 0, PROFILE_VOTES_SEARCH_MAX),
        'files'     => strInput($q, 'files', '1') !== '0',
        'sort'      => $pick($q['sort'] ?? null, PROFILE_VOTES_SORTS, 'date'),
        'dir'       => $pick($q['dir'] ?? null, ['asc', 'desc'], 'desc'),
        'own_min'   => $int($q['own_min'] ?? null, 1, 10, 1),
        'own_max'   => $int($q['own_max'] ?? null, 1, 10, 10),
        'avg_min'   => $int($q['avg_min'] ?? null, 0, 500, 0),
        'avg_max'   => $int($q['avg_max'] ?? null, 0, 500, 500),
        'vote'      => $pick($q['vote'] ?? null, ['all', 'up', 'down'], 'all'),
        'min_votes' => $int($q['min_votes'] ?? null, 0, PROFILE_VOTES_MIN_VOTES_MAX, 0),
    ];
    if ($p['own_min'] > $p['own_max']) [$p['own_min'], $p['own_max']] = [$p['own_max'], $p['own_min']];
    if ($p['avg_min'] > $p['avg_max']) [$p['avg_min'], $p['avg_max']] = [$p['avg_max'], $p['avg_min']];
    return $p;
}

function profileVotesModeSql(array $cfg): string
{
    return repMode($cfg) === 'stars' ? "v.scale = 'stars'" : "v.scale = 'thumbs'";
}

function profileVotesFileHits(PDO $db, array $cfg, int $ownerId, string $needle, bool $canWl): array
{
    if ($ownerId <= 0 || mb_strlen(trim($needle)) < 2) return [];
    $limit = favMaxPerUser($cfg);
    $sql = "SELECT v.info_hash FROM hash_votes v WHERE v.voter_type = 'user' AND v.voter_key = ? AND "
         . profileVotesModeSql($cfg) . " ORDER BY v.updated_at DESC, v.id DESC LIMIT " . (int)$limit;
    $st = $db->prepare($sql);
    $st->execute([(string)$ownerId]);
    $hashes = array_map('strtolower', $st->fetchAll(PDO::FETCH_COLUMN) ?: []);
    return array_keys(favHashesMatchingFiles($db, $hashes, $needle, $canWl));
}

function profileVotesList(PDO $db, array $cfg, int $ownerId, array $p, array $reader, ?DateTimeZone $tz = null): array
{
    $stars   = repMode($cfg) === 'stars';
    $min     = repMinVotes($cfg);
    $showHash = !empty($reader['is_owner']) || !empty($reader['can_hash']);
    $perPage = max(1, min(PROFILE_VOTES_PER_PAGE_MAX, (int)($p['per_page'] ?? PROFILE_VOTES_PER_PAGE)));
    $tz = $tz ?? new DateTimeZone(siteTimezone($cfg));
    $q = profileVotesSql($cfg, $ownerId, $p, $reader);
    $joinClause = $q['join'];
    $where = $q['where'];
    $cols = $q['cols'];
    $orderBy = $q['order'];

    $st = $db->prepare("SELECT COUNT(*) FROM hash_votes v $joinClause WHERE $where");
    $st->execute($q['args']);
    $total = (int)$st->fetchColumn();
    $pages = max(1, (int)ceil($total / $perPage));
    $page = max(1, min((int)($p['page'] ?? 1), $pages));
    $limit = $perPage;
    $offset = ($page - 1) * $perPage;

    $rows = [];
    if ($total > 0) {
        $st = $db->prepare("SELECT $cols FROM hash_votes v $joinClause WHERE $where ORDER BY $orderBy LIMIT $limit OFFSET $offset");
        $st->execute($q['args']);
        $found = $st->fetchAll(PDO::FETCH_ASSOC);
        $new = indexHiddenRows($db, $cfg, array_filter($found, static fn(array $r): bool => $r['src'] === 'index' && $r['name'] !== null));
        foreach ($found as $r) {
            if (isset($new[strtolower((string)$r['info_hash'])])) {
                $r = ['name' => null, 'hidden' => 1] + $r;
                if (empty($reader['is_owner'])) $r['info_hash'] = null;
            }
            $count = (int)$r['votes_count'];
            $isShown = $count >= $min;
            $ts = (int)dbInstant($r['voted_at']);
            $int = static fn($v): ?int => $v === null ? null : (int)$v;
            $rows[] = [
                'info_hash'   => $showHash && $r['info_hash'] !== null ? strtolower((string)$r['info_hash']) : null,
                'name'        => $r['name'] !== null ? (string)$r['name'] : null,
                'total_size'  => $int($r['total_size']),
                'files_count' => $int($r['files_count']),
                'seeders'     => $int($r['seeders']),
                'leechers'    => $int($r['leechers']),
                'last_seen'   => $r['last_seen'] !== null ? (string)$r['last_seen'] : null,
                'src'         => $r['src'] !== null ? (string)$r['src'] : null,
                'banned'      => (int)$r['banned'] === 1,
                'hidden'      => (int)$r['hidden'] === 1,
                'gone'        => (int)$r['gone'] === 1,
                'own_vote'    => (int)$r['own_vote'],
                'voted_at'    => $ts > 0 ? userDisplayTime($ts, $tz, 'Y-m-d H:i') : null,
                'voted_full'  => $ts > 0 ? userDisplayTime($ts, $tz, 'Y-m-d H:i:s P') : null,
                'votes_count' => $count,
                'score_shown' => $isShown,
                'score_x100'  => $isShown ? (int)$r['score_x100'] : null,
                'votes_up'    => $isShown && !$stars ? (int)$r['votes_up'] : null,
                'votes_down'  => $isShown && !$stars ? (int)$r['votes_down'] : null,
            ];
        }
    }
    return ['rows' => $rows, 'total' => $total, 'page' => $page, 'pages' => $pages, 'per_page' => $perPage];
}

function profileVotesSql(array $cfg, int $ownerId, array $p, array $reader): array
{
    $stars   = repMode($cfg) === 'stars';
    $min     = repMinVotes($cfg);
    $canWl   = !empty($reader['can_wl']);
    $isOwner = !empty($reader['is_owner']);
    $showHash = $isOwner || !empty($reader['can_hash']);

    $pick = static fn(string $wl, string $idx): string => $canWl ? "CASE WHEN w.info_hash IS NOT NULL THEN $wl ELSE $idx END" : $idx;
    $registered = '(SELECT 1 FROM whitelist z WHERE z.info_hash = v.info_hash)';
    $hidden = '(x.info_hash IS NOT NULL' . ($canWl ? ' AND w.info_hash IS NULL' : '') . ')';
    $x = [
        'name'      => "CASE WHEN $hidden THEN NULL ELSE " . ($canWl ? 'COALESCE(' . $pick('w.name', 'h.name') . ', b.name)' : 'h.name') . ' END',
        'hidden'    => $hidden,
        'gone'      => "(h.info_hash IS NULL AND NOT EXISTS $registered)",
        'size'      => $pick('w.total_size', 'h.total_size'),
        'files'     => $pick('w.files_count', 'h.files_count'),
        'seeders'   => $pick('IF(w.scraped_at IS NULL, w.scrape_seeders, COALESCE(w.scrape_seeders, 0))', 'h.last_seeders'),
        'leechers'  => $pick('IF(w.scraped_at IS NULL, w.scrape_leechers, COALESCE(w.scrape_leechers, 0))', 'h.last_leechers'),
        'last_seen' => $pick('COALESCE(w.scraped_at, w.updated_at, w.created_at)', 'h.last_seen'),
        'count'     => 'COALESCE(' . $pick('w.votes_count', 'h.votes_count') . ', 0)',
        'score'     => 'COALESCE(' . $pick('w.score_x100', 'h.score_x100') . ', 0)',
        'up'        => 'COALESCE(' . $pick('w.votes_up', 'h.votes_up') . ', 0)',
        'down'      => 'COALESCE(' . $pick('w.votes_down', 'h.votes_down') . ', 0)',
        'src'       => $canWl ? "CASE WHEN w.info_hash IS NOT NULL THEN 'whitelist' WHEN h.info_hash IS NOT NULL THEN 'index' END"
                              : "CASE WHEN h.info_hash IS NOT NULL THEN 'index' END",
        'banned'    => '(b.info_hash IS NOT NULL' . ($canWl ? ' OR COALESCE(w.banned, 0) = 1' : '') . ')',
    ];
    $shown = '(' . $x['count'] . ' >= ' . (int)$min . ')';

    $joinClause = 'LEFT JOIN index_hashes h ON h.info_hash = v.info_hash LEFT JOIN banned_hashes b ON b.info_hash = v.info_hash'
                . ' LEFT JOIN index_blocked x ON x.info_hash = v.info_hash AND x.allowed = 0 AND ' . (($cfg['index_block_on'] ?? '1') === '1' ? '1 = 1' : '1 = 0')
                . ($canWl ? ' LEFT JOIN whitelist w ON w.info_hash = v.info_hash' . ($isOwner ? '' : ' AND (w.banned = 1 OR (' . WL_SERVED_SQL . '))') : '');
    $where = "v.voter_type = 'user' AND v.voter_key = ? AND " . profileVotesModeSql($cfg);
    $args = [(string)$ownerId];
    if (!$isOwner) $where .= ' AND NOT ' . $x['banned'] . " AND NOT $hidden AND (h.info_hash IS NOT NULL" . ($canWl ? ' OR w.info_hash IS NOT NULL' : '') . " OR NOT EXISTS $registered)";

    $search = (string)($p['search'] ?? '');
    if ($search !== '') {
        $or = [nameWordsSql('(' . $x['name'] . ')', nameWords($search), $args)];
        if ($showHash && preg_match('/^[0-9a-f]{2,40}$/i', $search)) {
            $or[] = 'v.info_hash LIKE ?';
            $args[] = strtolower($search) . '%';
        }
        $hits = array_values(array_filter((array)($reader['file_hits'] ?? []), static fn($h) => is_string($h) && preg_match('/^[0-9a-f]{40}$/', $h)));
        if ($hits) {
            $or[] = 'v.info_hash IN (' . implode(',', array_fill(0, count($hits), '?')) . ')';
            $args = array_merge($args, $hits);
        }
        $where .= ' AND (' . implode(' OR ', $or) . ')';
    }

    if ($stars) {
        $ownMin = max(1, min(10, (int)($p['own_min'] ?? 1)));
        $ownMax = max($ownMin, min(10, (int)($p['own_max'] ?? 10)));
        if ($ownMin > 1 || $ownMax < 10) {
            $where .= ' AND v.vote BETWEEN ? AND ?';
            array_push($args, $ownMin, $ownMax);
        }
        $avgMin = max(0, min(500, (int)($p['avg_min'] ?? 0)));
        $avgMax = max($avgMin, min(500, (int)($p['avg_max'] ?? 500)));
        if ($avgMin > 0 || $avgMax < 500) {
            $where .= " AND $shown AND " . $x['score'] . ' BETWEEN ? AND ?';
            array_push($args, $avgMin, $avgMax);
        }
    } else {
        $vote = (string)($p['vote'] ?? 'all');
        if ($vote === 'up') $where .= ' AND v.vote = 1';
        elseif ($vote === 'down') $where .= ' AND v.vote = -1';
        $minVotes = max(0, min(PROFILE_VOTES_MIN_VOTES_MAX, (int)($p['min_votes'] ?? 0)));
        if ($minVotes > 0) {
            $where .= ' AND ' . $x['count'] . ' >= ?';
            $args[] = $minVotes;
        }
    }

    $d = ($p['dir'] ?? 'desc') === 'asc' ? 'ASC' : 'DESC';
    $tie = 'v.updated_at DESC, v.id DESC';
    $sortKey = in_array($p['sort'] ?? '', PROFILE_VOTES_SORTS, true) ? (string)$p['sort'] : 'date';
    $orderBy = [
        'date'    => "v.updated_at $d, v.id $d",
        'own'     => "v.vote $d, $tie",
        'score'   => "$shown DESC, CASE WHEN $shown THEN " . $x['score'] . " END $d, " . $x['count'] . " DESC, $tie",
        'votes'   => $x['count'] . " $d, $tie",
        'name'    => '(' . $x['name'] . ') IS NULL, ' . $x['name'] . " $d, $tie",
        'size'    => '(' . $x['size'] . ') IS NULL, ' . $x['size'] . " $d, $tie",
        'seeders' => '(' . $x['seeders'] . ') IS NULL, ' . $x['seeders'] . " $d, $tie",
    ][$sortKey];

    $cols = 'v.info_hash, v.vote AS own_vote, v.updated_at AS voted_at, '
          . $x['name'] . ' AS name, ' . $x['size'] . ' AS total_size, ' . $x['files'] . ' AS files_count, '
          . $x['seeders'] . ' AS seeders, ' . $x['leechers'] . ' AS leechers, ' . $x['last_seen'] . ' AS last_seen, '
          . $x['count'] . ' AS votes_count, ' . $x['score'] . ' AS score_x100, ' . $x['up'] . ' AS votes_up, '
          . $x['down'] . ' AS votes_down, ' . $x['src'] . ' AS src, ' . $x['banned'] . ' AS banned, ' . $x['hidden'] . ' AS hidden, ' . $x['gone'] . ' AS gone';
    return ['join' => $joinClause, 'where' => $where, 'args' => $args, 'cols' => $cols, 'order' => $orderBy];
}

function profileVotesStarSteps(int $from): array
{
    $out = [];
    for ($v = max(0, $from); $v <= 10; $v++) {
        $whole = intdiv($v, 2);
        $out[$v] = $v % 2 ? ($whole === 0 ? "\u{00BD}" : $whole . "\u{00BD}") : (string)$whole;
    }
    return $out;
}
