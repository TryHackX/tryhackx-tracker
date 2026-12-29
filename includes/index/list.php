<?php

const INDEX_LIST_COLUMNS = "info_hash, name, first_seen, last_seen, seen_count, last_seeders, last_leechers, last_completed, peak_seeders,
                grace_until, protected_until, promoted_at, meta_status, meta_error, total_size, files_count";

const INDEX_LIST_SORTS = [
    'hash' => 'info_hash', 'name' => 'name', 'size' => 'total_size', 'files' => 'files_count', 'seeders' => 'last_seeders', 'leechers' => 'last_leechers',
    'peak' => 'peak_seeders', 'seen' => 'seen_count', 'first' => 'first_seen', 'last' => 'last_seen', 'meta' => 'meta_status',
];

const INDEX_LIST_CATALOG_SORTS = ['last' => 'last_seen', 'size' => 'total_size', 'files' => 'files_count', 'name' => 'name', 'seeders' => 'eff_seeders', 'leechers' => 'eff_leechers'];

const INDEX_LIFE_SQL = [
    'protected' => 'protected_until IS NOT NULL AND protected_until >= NOW()',
    'grace'     => "meta_status <> 'done' AND grace_until >= NOW()",
    'promoted'  => 'promoted_at IS NOT NULL',
];

const INDEX_LIST_CATALOG_CAP = 10000;
const INDEX_MAX_PAGE = 1000000;
const INDEX_PAGE_ROWS = 2000;

function indexListOrder(string $sort): string {
    $parts = [];
    foreach (explode(',', $sort) as $part) {
        [$name, $dir] = explode(':', trim($part)) + [1 => 'asc'];
        if (isset(INDEX_LIST_SORTS[$name])) $parts[] = INDEX_LIST_SORTS[$name] . (strtolower($dir) === 'desc' ? ' DESC' : ' ASC');
    }
    if (!$parts) $parts[] = 'last_seen DESC';
    $dir = str_ends_with(end($parts), 'DESC') ? ' DESC' : ' ASC';
    if (end($parts) === 'last_seeders' . $dir) $parts[] = 'last_seen' . $dir;
    return implode(', ', $parts) . ', info_hash' . $dir;
}

function indexListRows(PDO $db, array $hashes): array {
    if (!$hashes) return [];
    [$in, $args] = indexIn('info_hash', $hashes);
    $st = $db->prepare('SELECT ' . INDEX_LIST_COLUMNS . " FROM index_hashes WHERE $in");
    $st->execute($args);
    $rows = array_column($st->fetchAll(PDO::FETCH_ASSOC), null, 'info_hash');
    return array_values(array_intersect_key(array_replace(array_flip($hashes), $rows), $rows));
}

function indexListCatalogHits(PDO $db, array $clauses, int $limit, ?float $until = null): array {
    foreach ($clauses as $k => $clause) {
        try {
            $from = str_contains($clause[0], 'MATCH(') ? 'index_catalog' : 'index_catalog FORCE INDEX (idx_cat_name)';
            return [indexAsk($db, "SELECT info_hash FROM $from WHERE $clause[0] LIMIT $limit", $clause[1], $until)->fetchAll(PDO::FETCH_COLUMN), $clause];
        } catch (\Throwable $e) {
            if (!indexNoFulltext($e) || !isset($clauses[$k + 1])) throw $e;
        }
    }
    return [[], $clause];
}

function indexListFromCatalog(PDO $db, array $clause, string $col, bool $desc, int $perPage, int $offset): array {
    $dir = $desc ? 'DESC' : 'ASC';
    return indexListRows($db, indexAsk($db, "SELECT info_hash FROM index_catalog WHERE {$clause[0]} ORDER BY $col $dir, info_hash $dir LIMIT $perPage OFFSET $offset", $clause[1])->fetchAll(PDO::FETCH_COLUMN));
}

function indexListByHashes(PDO $db, array $where, array $params, array $hashes, string $order, int $perPage, int $offset): array {
    if (!$hashes) return [0, []];
    [$where[], $args] = indexIn('info_hash', $hashes);
    $from = 'FROM index_hashes WHERE ' . implode(' AND ', $where);
    array_push($params, ...$args);
    $total = (int)indexAsk($db, "SELECT COUNT(*) $from", $params)->fetchColumn();
    $sql = 'SELECT * FROM (SELECT ' . INDEX_LIST_COLUMNS . " $from LIMIT " . count($hashes) . ") lst ORDER BY $order LIMIT $perPage OFFSET $offset";
    return [$total, indexAsk($db, $sql, $params)->fetchAll(PDO::FETCH_ASSOC)];
}

function indexListFound(PDO $db, array $cfg, string $search, bool $files, array $where, array $params, string $sort, int $perPage, int $offset): array {
    $words = indexRankWords($search, ($cfg['search_count_common_words'] ?? '1') === '1');
    $clauses = indexHeldWords($search)
        ? [$words['c'] ? indexRankAllWords($words) : ['MATCH(name) AGAINST(? IN BOOLEAN MODE)', [indexFulltextTerm($search)]], ['name LIKE ?', ['%' . likeEscape($search) . '%']]]
        : [indexNameClause($search)];
    $outside = indexSearchOutside($db, $cfg, ['search' => $search, 'search_files' => $files]);
    [$found, $by] = indexListCatalogHits($db, $clauses, INDEX_LIST_CATALOG_CAP + 1);
    if (count($found) <= INDEX_LIST_CATALOG_CAP) {
        [$total, $rows] = indexListByHashes($db, $where, $params, array_values(array_unique(array_merge($found, $outside['hashes']))), indexListOrder($sort), $perPage, $offset);
        return ['rows' => $rows, 'total' => $total, 'total_capped' => false, 'files' => $outside['files']];
    }
    [$name, $dir] = explode(':', trim(explode(',', $sort)[0])) + [1 => 'asc'];
    if ($where || $outside['hashes'] || !isset(INDEX_LIST_CATALOG_SORTS[$name])) throw new IndexSearchTooBroad('over ' . INDEX_LIST_CATALOG_CAP . ' matches');
    $rows = indexListFromCatalog($db, $by, INDEX_LIST_CATALOG_SORTS[$name], strtolower($dir) === 'desc', $perPage, $offset);
    return ['rows' => $rows, 'total' => INDEX_LIST_CATALOG_CAP, 'total_capped' => true, 'files' => $outside['files']];
}

function indexListSelect(PDO $db, array $cfg, array $q): array {
    $page = max(1, min(INDEX_MAX_PAGE, (int)($q['page'] ?? 1)));
    $perPage = max(1, min(200, (int)($q['per_page'] ?? ($cfg['items_per_page'] ?? 25))));
    $offset = ($page - 1) * $perPage;
    $sort = trim((string)($q['sort'] ?? 'last:desc'));
    [$search, $meta, $life] = [trim((string)($q['search'] ?? '')), (string)($q['meta'] ?? ''), (string)($q['life'] ?? '')];
    if (!in_array($meta, INDEX_META_STATES, true)) $meta = '';
    if (!isset(INDEX_LIFE_SQL[$life])) $life = '';
    $described = ($q['desc'] ?? '') === 'yes';
    $hash = indexIsHashPrefix($search);
    [$where, $params] = [[], []];
    if ($hash) [$where[], $params[]] = ['info_hash LIKE ?', strtolower($search) . '%'];
    if ($meta !== '') [$where[], $params[]] = ['meta_status = ?', $meta];
    if ($life !== '') $where[] = INDEX_LIFE_SQL[$life];
    if ($described) {
        [$where[], $args] = indexDescribedClause($db, true);
        array_push($params, ...$args);
    }

    $out = ['total_capped' => false, 'total_at' => null, 'files' => null];
    if ($search !== '' && !$hash) {
        $out = indexListFound($db, $cfg, $search, !empty($q['search_files']) && $q['search_files'] !== '0', $where, $params, $sort, $perPage, $offset) + $out;
    } else {
        $w = $where ? 'WHERE ' . implode(' AND ', $where) : '';
        $count = static fn(): int => (int)indexAsk($db, "SELECT COUNT(*) FROM index_hashes $w", $params)->fetchColumn();
        $shared = $hash || $described || ($meta !== '' && $life !== '') ? null
                : indexSharedCount($db, $meta !== '' ? 'meta_' . $meta : ($life === 'grace' ? 'in_grace' : ($life ?: 'total')));
        if ($shared !== null) [$out['total'], $out['total_at']] = $shared;
        elseif (!$where) $out['total'] = indexRowsEstimate($db) >= IDX_COUNTS_INLINE_ROWS ? indexRowsEstimate($db) : indexTotalCached($db);
        elseif ($hash || $described) $out['total'] = $count();
        else $out['total'] = (int)indexStatusCached($db, 'list_' . $meta . '_' . $life, static fn(): array => ['n' => $count()], 20)['n'];
        $out['rows'] = indexAsk($db, 'SELECT ' . INDEX_LIST_COLUMNS . " FROM index_hashes $w ORDER BY " . indexListOrder($sort) . " LIMIT $perPage OFFSET $offset", $params)->fetchAll();
    }
    $out['rows'] = indexListRowsShape($db, $out['rows'], !empty($q['desc_flags']));
    return $out + ['page' => $page, 'pages' => max(1, (int)ceil($out['total'] / $perPage)), 'per_page' => $perPage];
}

function indexListRowsShape(PDO $db, array $rows, bool $descFlags): array {
    $now = time();
    foreach ($rows as &$row) {
        foreach (['seen_count', 'last_seeders', 'last_leechers', 'last_completed', 'peak_seeders', 'total_size', 'files_count'] as $k) {
            $row[$k] = $row[$k] !== null ? (int)$row[$k] : null;
        }
        $row['protected'] = ($row['protected_until'] !== null && strtotime($row['protected_until']) >= $now);
        $row['promoted'] = $row['promoted_at'] !== null;
    }
    unset($row);
    if ($descFlags && $rows) {
        $fl = indexDescFlags($db, array_column($rows, 'info_hash'), true);
        foreach ($rows as &$row) $row['desc'] = $fl[$row['info_hash']] ?? 0;
        unset($row);
    }
    return $rows;
}

final class IndexFiltersUnsupported extends \RuntimeException {}

function indexListByEngine(PDO $db, array $cfg, array $q, array $flt): array {
    if (!in_array((string)($q['meta'] ?? ''), ['', 'done'], true) || isset(INDEX_LIFE_SQL[(string)($q['life'] ?? '')])) throw new IndexFiltersUnsupported('state');
    $sorts = [];
    foreach (explode(',', trim((string)($q['sort'] ?? 'last:desc'))) as $part) {
        [$name, $dir] = explode(':', trim($part)) + [1 => 'asc'];
        if ($name === '') continue;
        if ($name === 'sseeders') $name = 'seeders';
        if (!isset(INDEX_LIST_CATALOG_SORTS[$name])) throw new IndexFiltersUnsupported('sort');
        $sorts[] = $name . ':' . (strtolower($dir) === 'desc' ? 'desc' : 'asc');
    }
    $r = indexSearchCatalogue($db, $cfg, [
        'search' => (string)($q['search'] ?? ''), 'search_files' => !empty($q['search_files']) && $q['search_files'] !== '0',
        'page' => (int)($q['page'] ?? 1), 'per_page' => max(1, min(200, (int)($q['per_page'] ?? ($cfg['items_per_page'] ?? 25)))),
        'sort' => $sorts ? implode(',', $sorts) : 'last:desc', 'desc_only' => ($q['desc'] ?? '') === 'yes',
    ] + $flt);
    return ['rows' => indexListRowsShape($db, indexListRows($db, array_column($r['rows'], 'info_hash')), !empty($q['desc_flags']))] + $r;
}

function indexInfoRows(PDO $db, array $cfg, string $hash, bool $whitelist): array {
    $st = $db->prepare(
        "SELECT info_hash, name, first_seen, last_seen, seen_count, last_seeders, last_leechers,
                last_completed, peak_seeders, meta_status, total_size, files_count, promoted_at
           FROM index_hashes WHERE info_hash = ? LIMIT 1");
    $st->execute([$hash]);
    $idx = $st->fetch() ?: null;
    if ($idx && indexHiddenRows($db, $cfg, [$idx])) $idx = null;
    if (!$whitelist) return [$idx, null];
    $st = $db->prepare(
        "SELECT id, info_hash, name, created_at, total_size, files_count, scrape_seeders, scrape_leechers,
                scrape_completed, scraped_at, source_url, description, description_format,
                content_status, banned, source, source_ref
           FROM whitelist WHERE info_hash = ? AND " . WL_SERVED_SQL . " LIMIT 1");
    $st->execute([$hash]);
    return [$idx, $st->fetch() ?: null];
}

function indexDescribedClause(PDO $db, bool $withWl): array {
    $lim = INDEX_FILE_MATCH_CAP + 1;
    $hashes = $db->query("SELECT info_hash FROM hash_content WHERE content_status = 'approved' AND description IS NOT NULL LIMIT $lim")->fetchAll(PDO::FETCH_COLUMN);
    if ($withWl) {
        $more = $db->query("SELECT info_hash FROM whitelist WHERE banned = 0 AND content_status = 'approved' AND description IS NOT NULL LIMIT $lim")->fetchAll(PDO::FETCH_COLUMN);
        $hashes = array_values(array_unique(array_merge($hashes, $more)));
    }
    if (count($hashes) > INDEX_FILE_MATCH_CAP) {
        $clause = "info_hash IN (SELECT info_hash FROM hash_content WHERE content_status = 'approved' AND description IS NOT NULL)";
        if ($withWl) $clause = "(" . $clause . " OR info_hash IN (SELECT info_hash FROM whitelist WHERE banned = 0 AND content_status = 'approved' AND description IS NOT NULL))";
        return [$clause, []];
    }
    if (!$hashes) return ['1 = 0', []];
    return ['info_hash IN (' . implode(',', array_fill(0, count($hashes), '?')) . ')', array_map('strval', $hashes)];
}

function indexDescFlags(PDO $db, array $hashes, bool $withWl): array {
    $hashes = array_values(array_unique(array_filter(array_map('strval', $hashes), static fn($h) => preg_match('/^[0-9a-f]{40}$/', $h) === 1)));
    if (!$hashes) return [];
    $in = implode(',', array_fill(0, count($hashes), '?'));
    $cols = "info_hash, 1 | ((description LIKE '%[img%' OR description LIKE '%![%' OR description LIKE '%upl-image%') << 1)
             | ((description LIKE '%youtu%' OR description LIKE '%.mp4%' OR description LIKE '%.webm%') << 2) AS f";
    $out = [];
    foreach ($withWl ? ['hash_content', 'whitelist'] : ['hash_content'] as $tbl) {
        $sql = match ($tbl) {
            'whitelist' => "SELECT $cols FROM whitelist WHERE info_hash IN ($in) AND banned = 0 AND content_status = 'approved' AND description IS NOT NULL",
            default     => "SELECT $cols FROM hash_content WHERE info_hash IN ($in) AND content_status = 'approved' AND description IS NOT NULL",
        };
        $st = $db->prepare($sql);
        $st->execute($hashes);
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) $out[(string)$r['info_hash']] = (int)$r['f'];
    }
    return $out;
}
