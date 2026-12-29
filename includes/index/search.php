<?php

const INDEX_FILE_MATCH_CAP = 5000;

const INDEX_SEARCH_SORTS = ['relevance' => 'score', 'seeders' => 'seeders', 'leechers' => 'leechers', 'year' => 'nf_year',
                            'size' => 'total_size', 'last' => 'last_seen', 'name' => 'name', 'files' => 'files_count'];

const INDEX_CATALOG_COLUMN = ['seeders' => 'eff_seeders', 'leechers' => 'eff_leechers'];

const INDEX_CONTENT_SQL = [
    'any'              => '1 = 1',
    'not_rejected'     => "content_status <> 'rejected'",
    'approved_or_none' => "content_status IN ('approved','none')",
    'none'             => "content_status = 'none'",
    'rejected'         => "content_status = 'rejected'",
    'approved'         => "content_status = 'approved'",
    'pending'          => "content_status = 'pending'",
];

const INDEX_CONTENT_REVIEWED = ['rejected', 'approved', 'pending'];

const INDEX_ROW_COLUMNS = [
    'index_hashes' => "info_hash, name, total_size, files_count, last_seeders AS seeders, last_leechers AS leechers,
                       last_seen, votes_up, votes_down, votes_count, score_x100, 'none' AS content_status, 'index' AS src",
    'whitelist'    => "info_hash, name, total_size, files_count, COALESCE(scrape_seeders, 0) AS seeders, COALESCE(scrape_leechers, 0) AS leechers,
                       COALESCE(scraped_at, updated_at, created_at) AS last_seen, votes_up, votes_down, votes_count, score_x100,
                       content_status, 'whitelist' AS src",
];

function indexSearchOutside(PDO $db, array $cfg, array $q): array {
    $out = ['hashes' => [], 'ids' => [], 'files' => null];
    $search = trim((string)($q['search'] ?? ''));
    if ($search === '' || (($q['hash_search'] ?? true) && indexIsHashPrefix($search))) return $out;
    $withWl = !empty($q['include_whitelist']);
    $until = isset($q['until']) ? (float)$q['until'] : null;
    if (!empty($q['search_files'])) {
        $words = indexFileWords($cfg, $search);
        usort($words, static fn(string $a, string $b): int => mb_strlen($b) <=> mb_strlen($a));
        $lock = "CONCAT('tracker_files:', MD5(DATABASE()))";
        if (!$words) $out['files'] = 'skipped';
        elseif (!$db->query("SELECT GET_LOCK($lock, 3)")->fetchColumn()) $out['files'] = 'busy';
        else {
            $out['files'] = 'ok';
            foreach (['hashes' => 'info_hash FROM index_files'] + ($withWl ? ['ids' => 'whitelist_id FROM whitelist_files'] : []) as $into => $what) {
                try {
                    $got = indexAsk($db, "SELECT DISTINCT $what WHERE MATCH(path) AGAINST(? IN BOOLEAN MODE) AND NOT " . FILES_PAD_SQL . " LIMIT " . (INDEX_FILE_MATCH_CAP + 1),
                                    ['+' . implode('* +', $words) . '*'], $until, INDEX_ASK_FILES_SECONDS)->fetchAll(PDO::FETCH_COLUMN);
                    if (count($got) > INDEX_FILE_MATCH_CAP) { array_pop($got); if ($out['files'] === 'ok') $out['files'] = 'capped'; }
                    $out[$into] = $got;
                } catch (\Throwable $e) {
                    $out['files'] = 'failed';
                    error_log('[index search] file names, ' . implode(' ', $words) . ': ' . $e->getMessage());
                }
            }
            $db->query("SELECT RELEASE_LOCK($lock)");
        }
    }
    if (!empty($q['search_desc'])) {
        $like = ['%' . likeEscape($search) . '%'];
        try {
            if ($withWl) {
                $guest = !empty($q['desc_guest']) ? " AND NOT EXISTS (SELECT 1 FROM forum_descs f WHERE f.info_hash = whitelist.info_hash AND f.audience = 'members' AND f.import_sha IS NOT NULL)" : '';
                $ids = indexAsk($db, "SELECT id FROM whitelist WHERE " . WL_SERVED_SQL . " AND content_status = 'approved' AND description LIKE ?$guest LIMIT " . INDEX_FILE_MATCH_CAP, $like, $until)->fetchAll(PDO::FETCH_COLUMN);
                $out['ids'] = array_values(array_unique(array_merge($out['ids'], $ids)));
            }
            $hashes = indexAsk($db, "SELECT info_hash FROM hash_content WHERE content_status = 'approved' AND description LIKE ? LIMIT " . INDEX_FILE_MATCH_CAP, $like, $until)->fetchAll(PDO::FETCH_COLUMN);
            $out['hashes'] = array_values(array_unique(array_merge($out['hashes'], $hashes)));
        } catch (\Throwable $e) {
            error_log('[index search] descriptions: ' . $e->getMessage());
        }
    }
    return $out;
}

function indexSearchSort(string $sort): array {
    $by = [];
    foreach (explode(',', $sort) as $part) {
        [$name, $dir] = explode(':', trim($part)) + [1 => 'desc'];
        $key = INDEX_SEARCH_SORTS[$name] ?? null;
        if ($key !== null) $by[$key] = $key . ($key !== 'score' && strtolower($dir) === 'asc' ? ' ASC' : ' DESC');
    }
    $year = '';
    if (isset($by['nf_year'])) {
        $by += ['seeders' => 'seeders DESC'];
        $of = '(SELECT nf.nf_year FROM name_facts nf WHERE nf.info_hash = {T}.info_hash)';
        $year = ', ' . (str_ends_with($by['nf_year'], ' ASC') ? "COALESCE(NULLIF($of, 0), 65535)" : "COALESCE($of, 0)") . ' AS nf_year';
    }
    $alone = !$by || array_keys($by) === ['score'];
    if ($alone) $by = ['score' => 'score DESC', 'seeders' => 'seeders DESC'];
    $columns = array_map(static fn(string $key): string => INDEX_CATALOG_COLUMN[$key] ?? $key, array_values(array_diff(array_keys($by), ['score', 'nf_year'])));
    return ['sort' => $by, 'alone' => $alone, 'year' => $year, 'columns' => $columns];
}

function indexSearchInput(PDO $db, array $cfg, array $q): array {
    $num = static fn($v): ?int => is_int($v) || (is_string($v) && ctype_digit($v)) ? (int)$v : null;
    $day = static fn($v): ?string => is_string($v) && preg_match('/^\d{4}-\d{2}-\d{2} \d{2}:\d{2}:\d{2}$/', $v) ? $v : null;
    $list = static fn($v): ?array => is_array($v) ? array_values(array_map('strval', $v)) : null;
    $search = trim((string)($q['search'] ?? ''));
    $page = max(1, min(INDEX_MAX_PAGE, (int)($q['page'] ?? 1)));
    $perPage = max(1, min(INDEX_PAGE_ROWS, (int)($q['per_page'] ?? 25)));
    $content = (string)($q['content'] ?? 'any');
    $s = [
        'page' => $page, 'per_page' => $perPage, 'offset' => ($page - 1) * $perPage,
        'until' => isset($q['until']) ? (float)$q['until'] : null, 'quick' => $q['fast_path'] ?? true,
        'whitelist' => !empty($q['include_whitelist']), 'whitelist_only' => !empty($q['include_whitelist']) && !empty($q['wl_only']),
        'content' => isset(INDEX_CONTENT_SQL[$content]) ? $content : 'any',
        'described' => !empty($q['desc_only']) ? indexDescribedClause($db, false) : null,
        'search' => $search, 'hash' => $search !== '' && ($q['hash_search'] ?? true) && indexIsHashPrefix($search),
        'words' => ['w' => [], 'c' => [], 'x' => []], 'term' => '', 'short' => null, 'short_hits' => [],
        'filters' => [
            'size_min' => $num($q['size_min'] ?? null), 'size_max' => $num($q['size_max'] ?? null),
            'files_min' => $num($q['files_min'] ?? null), 'files_max' => $num($q['files_max'] ?? null), 'seeders_min' => $num($q['seeders_min'] ?? null),
            'seen_min' => $day($q['seen_min'] ?? null), 'seen_max' => $day($q['seen_max'] ?? null),
            'only' => $list($q['only_hashes'] ?? null), 'within' => $list($q['within'] ?? null), 'facts' => ($q['facts_conds'] ?? null) ?: null,
        ],
    ] + indexSearchSort(trim((string)($q['sort'] ?? 'relevance:desc')));
    $s['browse'] = $search === '' && $s['described'] === null && !array_filter($s['filters'], static fn($v): bool => $v !== null);
    if ($search !== '' && !$s['hash']) {
        $s['words'] = indexRankWords($search, ($cfg['search_count_common_words'] ?? '1') === '1');
        if (indexHeldWords($search)) {
            $s['term'] = indexFulltextTerm($search);
        } else {
            $s['short'] = indexNameClause($search);
            [$s['short_hits']] = indexListCatalogHits($db, [$s['short']], INDEX_LIST_CATALOG_CAP + 1, $s['until']);
            if (count($s['short_hits']) > INDEX_LIST_CATALOG_CAP) throw new IndexSearchTooBroad('over ' . INDEX_LIST_CATALOG_CAP . ' names');
        }
    }
    return $s + ($q['outside'] ?? indexSearchOutside($db, $cfg, $q));
}

function indexSearchRank(array $s, bool $scored, bool $quick = false): array {
    $hit = $scored && indexRankHitActive($s['words']);
    return ['hit' => $hit && !$quick, 'ord' => $scored && isset($s['sort']['score']) && count($s['words']['w']) >= 2, 'top' => $hit ? indexRankTop($s['words']) : 0];
}

function indexSearchOrder(array $s, array $rank, ?string $own = null): string {
    $parts = [];
    if ($rank['hit']) $parts[] = $own . 'words_hit DESC';
    if ($rank['ord']) $parts[] = $own . 'in_order DESC';
    foreach ($s['sort'] as $key => $part) {
        if ($key !== 'score') $parts[] = $own === null ? $part : $own . (INDEX_CATALOG_COLUMN[$key] ?? $key) . (str_ends_with($part, ' ASC') ? ' ASC' : ' DESC');
        elseif ($s['alone'] && $rank['hit']) $parts[] = "CASE WHEN {$own}words_hit = {$rank['top']} THEN 0 ELSE {$own}score END DESC";
    }
    return implode(', ', $parts) . ", {$own}info_hash " . (str_ends_with(end($parts), 'DESC') ? 'DESC' : 'ASC');
}

function indexSearchFilters(array $s, bool $wl): array {
    $table = $wl ? 'whitelist' : 'index_catalog';
    $f = $s['filters'];
    if ($wl) $where = [WL_SERVED_SQL, IDX_CATALOG_MEMBER, INDEX_CONTENT_SQL[$s['content']]];
    else $where = [$s['whitelist_only'] || in_array($s['content'], INDEX_CONTENT_REVIEWED, true) ? '1 = 0' : '1 = 1'];
    $params = [];
    $add = static function (string $sql, array $args) use (&$where, &$params): void { $where[] = $sql; array_push($params, ...$args); };
    if ($s['described'] !== null) $add(...($wl ? ["content_status = 'approved' AND description IS NOT NULL", []] : $s['described']));
    $seeders = $wl ? 'COALESCE(scrape_seeders, 0)' : 'eff_seeders';
    $seen = $wl ? 'COALESCE(scraped_at, updated_at, created_at)' : 'last_seen';
    foreach (['size_min' => 'total_size >= ?', 'size_max' => 'total_size <= ?', 'files_min' => 'files_count >= ?', 'files_max' => 'files_count <= ?',
              'seeders_min' => "$seeders >= ?", 'seen_min' => "$seen >= ?", 'seen_max' => "$seen <= ?"] as $key => $sql) {
        if ($f[$key] !== null) $add($sql, [$f[$key]]);
    }
    foreach (['within', 'only'] as $key) if ($f[$key] !== null) $add(...indexIn('info_hash', $f[$key]));
    foreach ($f['facts'] ?? [] as $cond) $add(...factsCondSql($cond, $table));
    return [$where, $params];
}

function indexSearchArm(array $s, bool $wl, bool $ft, array $rank, bool $quick = false): array {
    $table = $wl ? 'whitelist' : 'index_catalog';
    $key = $wl ? 'id' : 'info_hash';
    [$where, $params] = indexSearchFilters($s, $wl);
    $columns = ($wl ? INDEX_ROW_COLUMNS['whitelist'] : implode(', ', ['info_hash', ...$s['columns']])) . str_replace('{T}', "`$table`", $s['year']);
    [$score, $selectArgs] = ['0', []];
    $ranked = '';
    $name = null;
    if ($s['hash']) {
        $where[] = 'info_hash LIKE ?';
        $params[] = strtolower($s['search']) . '%';
    } elseif ($s['search'] !== '') {
        if ($s['short'] !== null) $name = $wl ? $s['short'] : indexIn('info_hash', $s['short_hits']);
        elseif (!$ft) $name = ['name LIKE ?', ['%' . likeEscape($s['search']) . '%']];
        elseif ($quick) $name = indexRankAllWords($s['words']);
        else $name = [$score, $selectArgs] = ['MATCH(name) AGAINST(? IN BOOLEAN MODE)', [$s['term']]];
        $keys = indexRankSql($s['words'], $rank['hit'], $rank['ord']);
        foreach (['words_hit' => $keys['hit'], 'in_order' => $keys['ord']] as $as => [$sql, $args]) {
            if ($sql === '') continue;
            $ranked .= ", $sql AS $as";
            array_push($selectArgs, ...$args);
        }
    }
    $select = "SELECT $columns, $score AS score$ranked FROM `$table` WHERE ";
    $keysOnly = "SELECT $key FROM `$table` WHERE ";
    $not = $wl || !$s['whitelist'] ? [] : ['info_hash NOT IN (SELECT info_hash FROM whitelist WHERE ' . WL_SERVED_SQL . ')'];
    $found = $name === null || $quick ? [] : $s[$wl ? 'ids' : 'hashes'];
    if (!$found) {
        if ($name !== null) { $where[] = $name[0]; array_push($params, ...$name[1]); }
        $w = implode(' AND ', [...$where, ...$not]);
        return [$select . $w, [...$selectArgs, ...$params], $keysOnly . $w, $params];
    }
    $files = indexIn($key, $found);
    $a = implode(' AND ', [...$where, $name[0], ...$not]);
    $b = implode(' AND ', [...$where, $files[0], ...$not]);
    return ["SELECT * FROM (($select$a) UNION ($select$b)) arm", [...$selectArgs, ...$params, ...$name[1], ...$selectArgs, ...$params, ...$files[1]],
            "SELECT $key FROM (($keysOnly$a) UNION ($keysOnly$b)) arm", [...$params, ...$name[1], ...$params, ...$files[1]]];
}

function indexSearchPage(PDO $db, array $s, array $arms, array $rank): array {
    if (count($arms) === 1) {
        $sql = $arms[0][0] . ' ORDER BY ' . indexSearchOrder($s, $rank, '');
    } else {
        $cut = ' LIMIT ' . ($s['offset'] + $s['per_page']);
        $extra = array_keys(array_filter(['score' => true, 'nf_year' => $s['year'] !== '', 'words_hit' => $rank['hit'], 'in_order' => $rank['ord']]));
        [$a, $b] = [["a.info_hash, 'index' AS src"], ["b.info_hash, 'whitelist' AS src"]];
        foreach (['seeders', 'leechers', 'total_size', 'last_seen', 'name', 'files_count'] as $as) {
            $column = INDEX_CATALOG_COLUMN[$as] ?? $as;
            $a[] = (in_array($column, $s['columns'], true) ? "a.$column" : 'NULL') . " AS $as";
            $b[] = "b.$as";
        }
        foreach ($extra as $column) [$a[], $b[]] = ["a.$column", "b.$column"];
        $merged = indexSearchOrder($s, $rank);
        $sql = 'SELECT * FROM ((SELECT ' . implode(', ', $a) . ' FROM (' . $arms[0][0] . ') a ORDER BY ' . indexSearchOrder($s, $rank, 'a.') . $cut . ')'
             . ' UNION ALL (SELECT ' . implode(', ', $b) . ' FROM (' . $arms[1][0] . ") b ORDER BY $merged$cut)) cat ORDER BY $merged";
    }
    $rows = indexAsk($db, "$sql LIMIT {$s['per_page']} OFFSET {$s['offset']}", array_merge(...array_column($arms, 1)), $s['until'])->fetchAll(PDO::FETCH_ASSOC);
    $whole = [];
    foreach (['index' => ['index_hashes', IDX_CATALOG_MEMBER], 'whitelist' => ['whitelist', WL_SERVED_SQL]] as $src => [$table, $member]) {
        $keys = array_column(array_filter($rows, static fn(array $r): bool => ($r['src'] ?? 'index') === $src), 'info_hash');
        if (!$keys) continue;
        [$in, $args] = indexIn('info_hash', $keys);
        $st = indexAsk($db, 'SELECT ' . INDEX_ROW_COLUMNS[$table] . " FROM `$table` WHERE $in AND $member", $args, $s['until']);
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) $whole[$src . $r['info_hash']] = $r;
    }
    $page = array_map(static fn(array $r): ?array => $whole[($r['src'] ?? 'index') . $r['info_hash']] ?? null, $rows);
    return [array_values(array_filter($page)), count($rows)];
}

function indexSearchCount(PDO $db, array $s, array $arms): array {
    if ($s['browse']) {
        $key = 'browse' . ($s['whitelist'] ? '_wl' : '') . ($s['whitelist_only'] ? '_only' : '') . '_' . $s['content'];
        $total = (int)indexStatusCached($db, $key, static function () use ($db, $s, $arms): array {
            $n = 0;
            if (!$s['whitelist_only'] && !in_array($s['content'], INDEX_CONTENT_REVIEWED, true)) {
                $n = (int)$db->query('SELECT COUNT(*) FROM index_catalog')->fetchColumn();
                if ($s['whitelist']) $n -= (int)$db->query('SELECT COUNT(*) FROM whitelist w JOIN index_catalog c ON c.info_hash = w.info_hash WHERE ' . WL_SERVED_SQL)->fetchColumn();
            }
            if ($s['whitelist']) $n += (int)indexAsk($db, "SELECT COUNT(*) FROM ({$arms[1][2]}) n", $arms[1][3], $s['until'])->fetchColumn();
            return ['n' => max(0, $n)];
        }, 120)['n'];
        return [$total, false];
    }
    $most = max(1000, $s['offset'] + 10 * $s['per_page']);
    $counts = array_map(static fn(array $arm): int => (int)indexAsk($db, "SELECT COUNT(*) FROM ({$arm[2]} LIMIT " . ($most + 1) . ') n', $arm[3], $s['until'])->fetchColumn(), $arms);
    return [array_sum(array_map(static fn(int $n): int => min($n, $most), $counts)), max($counts) > $most];
}

function indexSearchRun(PDO $db, array $s, bool $ft): array {
    $scored = $s['short'] !== null || ($ft && $s['term'] !== '');
    $arms = static fn(array $rank, bool $quick = false): array =>
        [indexSearchArm($s, false, $ft, $rank, $quick), ...($s['whitelist'] ? [indexSearchArm($s, true, $ft, $rank, $quick)] : [])];
    $rank = indexSearchRank($s, $scored);
    $all = $arms($rank);
    if ($s['browse'] && $s['offset'] > 0) {
        [$total, $more] = indexSearchCount($db, $s, $all);
        if ($s['offset'] >= $total) return [[], $total, $more];
    }
    $rows = null;
    if ($rank['hit'] && $s['quick']) {
        $quick = indexSearchRank($s, $scored, true);
        [$rows, $found] = indexSearchPage($db, $s, $arms($quick, true), $quick);
        if ($found < $s['per_page']) $rows = null;
    }
    if ($rows === null) [$rows, $found] = indexSearchPage($db, $s, $all, $rank);
    [$total, $more] = $s['offset'] === 0 && $found < $s['per_page'] ? [count($rows), false] : indexSearchCount($db, $s, $all);
    return [$rows, $total, $more];
}

function indexSearchCatalogue(PDO $db, array $cfg, array $q): array {
    $s = indexSearchInput($db, $cfg, $q);
    try {
        [$rows, $total, $more] = indexSearchRun($db, $s, true);
    } catch (\Throwable $e) {
        if (!indexNoFulltext($e)) throw $e;
        [$rows, $total, $more] = indexSearchRun($db, $s, false);
    }
    $described = !empty($q['desc_flags']) ? indexDescFlags($db, array_column($rows, 'info_hash'), $s['whitelist']) : null;
    foreach ($rows as &$r) {
        foreach (['total_size', 'files_count', 'seeders', 'leechers'] as $k) $r[$k] = $r[$k] !== null ? (int)$r[$k] : null;
        if ($described !== null) $r['desc'] = $described[$r['info_hash']] ?? 0;
    }
    unset($r);
    return ['rows' => $rows, 'total' => $total, 'total_capped' => $more, 'page' => $s['page'], 'pages' => max(1, (int)ceil($total / $s['per_page'])),
            'per_page' => $s['per_page'], 'files' => $s['files']];
}
