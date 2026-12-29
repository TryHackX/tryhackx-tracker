<?php

const FACTS_SORT_SCAN = 20000;
const FACTS_SORT_SECONDS = 3.0;

function factsRepValues(array $cfg, int $votes, int $scoreX100): ?array
{
    if ($votes < 1) return null;
    $stars = repMode($cfg) === 'stars';
    $p = $stars ? ($scoreX100 / 100 - 0.5) / 4.5 : $scoreX100 / 10000;
    $p = max(0.0, min(1.0, $p));
    $steam = $p - ($p - 0.5) * pow($votes + 1, -log10(2));
    return ['rating' => round($p * 100, 1), 'votes' => $votes, 'steam' => round($steam * 100, 1)];
}

function factsRatedSet(PDO $db, array $cfg): array
{
    static $memo = null;
    if ($memo !== null) return $memo;
    $memo = [];
    try {
        $hashes = $db->query("SELECT DISTINCT info_hash FROM hash_votes LIMIT 20000")->fetchAll(PDO::FETCH_COLUMN);
    } catch (\Throwable $e) {
        return $memo;
    }
    foreach (array_chunk(array_values(array_unique(array_map('strtolower', $hashes))), 1000) as $chunk) {
        $in = implode(',', array_fill(0, count($chunk), '?'));
        foreach (["SELECT info_hash, votes_count, score_x100 FROM index_hashes WHERE info_hash IN ($in) AND votes_count > 0",
                  "SELECT info_hash, votes_count, score_x100 FROM whitelist WHERE info_hash IN ($in) AND votes_count > 0 AND banned = 0"] as $sql) {
            $st = $db->prepare($sql);
            $st->execute($chunk);
            foreach ($st->fetchAll(PDO::FETCH_NUM) as [$h, $n, $s]) {
                $v = factsRepValues($cfg, (int)$n, (int)$s);
                if ($v !== null) $memo[strtolower((string)$h)] = $v;
            }
        }
    }
    return $memo;
}

function factsDescDates(PDO $db, ?array $hashes, bool $signedIn): array
{
    $out = [];
    $clause = '';
    $args = [];
    if ($hashes !== null) {
        $hashes = array_values(array_unique(array_map('strtolower', $hashes)));
        if (!$hashes) return [];
        $clause = ' AND info_hash IN (' . implode(',', array_fill(0, count($hashes), '?')) . ')';
        $args = $hashes;
    }
    foreach (["SELECT info_hash, COALESCE(content_reviewed_at, created_at) FROM whitelist WHERE banned = 0 AND content_status = 'approved' AND description IS NOT NULL$clause LIMIT 50000",
              "SELECT info_hash, COALESCE(content_reviewed_at, created_at) FROM hash_content WHERE content_status = 'approved' AND description IS NOT NULL$clause LIMIT 50000"] as $sql) {
        try {
            $st = $db->prepare($sql);
            $st->execute($args);
            foreach ($st->fetchAll(PDO::FETCH_NUM) as [$h, $at]) {
                $h = strtolower((string)$h);
                if (!isset($out[$h]) || strcmp((string)$at, $out[$h]) > 0) $out[$h] = (string)$at;
            }
        } catch (\Throwable $e) {
            error_log('[facts] description dates: ' . $e->getMessage());
        }
    }
    return array_intersect_key($out, factsPublished($db, array_keys($out), $signedIn));
}

function factsDescValues(PDO $db, string $col, ?array $hashes, bool $signedIn): array
{
    if (!in_array($col, ['imdb', 'filmweb', 'year_from'], true) || !schemaReady($db)) return [];
    $clause = '';
    $args = [];
    if ($hashes !== null) {
        $hashes = array_values(array_unique(array_map('strtolower', $hashes)));
        if (!$hashes) return [];
        $clause = ' AND info_hash IN (' . implode(',', array_fill(0, count($hashes), '?')) . ')';
        $args = $hashes;
    }
    $sql = "SELECT info_hash, $col FROM desc_facts WHERE $col IS NOT NULL AND $col > 0$clause LIMIT 50000";
    $st = $db->prepare($sql);
    $st->execute($args);
    $out = [];
    foreach ($st->fetchAll(PDO::FETCH_NUM) as [$h, $v]) $out[strtolower((string)$h)] = (float)$v;
    return array_intersect_key($out, factsPublished($db, array_keys($out), $signedIn));
}

function factsSortByNames(PDO $db, array $cfg): bool
{
    return factsMode($cfg) === 'desc_name' && schemaReady($db);
}

function factsSortValues(PDO $db, array $cfg, string $key, array $rows, bool $canContent, bool $signedIn): array
{
    $hashes = array_map(fn($r) => strtolower((string)$r['info_hash']), $rows);
    if (in_array($key, ['rating', 'votes', 'steam'], true)) {
        $out = [];
        foreach ($rows as $r) {
            $v = factsRepValues($cfg, (int)($r['votes_count'] ?? 0), (int)($r['score_x100'] ?? 0));
            if ($v !== null) $out[strtolower((string)$r['info_hash'])] = $v[$key];
        }
        return $out;
    }
    if ($key === 'desc') return $canContent ? factsDescDates($db, $hashes, $signedIn) : [];
    if ($key === 'imdb' || $key === 'filmweb') return $canContent ? factsDescValues($db, $key, $hashes, $signedIn) : [];
    if (!factsSortByNames($db, $cfg)) return $canContent ? factsDescValues($db, 'year_from', $hashes, $signedIn) : [];
    $out = [];
    if ($hashes) {
        foreach (array_chunk($hashes, 1000) as $chunk) {
            $in = implode(',', array_fill(0, count($chunk), '?'));
            $st = $db->prepare("SELECT info_hash, nf_year FROM name_facts WHERE info_hash IN ($in) AND nf_year > 0");
            $st->execute($chunk);
            foreach ($st->fetchAll(PDO::FETCH_NUM) as [$h, $y]) $out[strtolower((string)$h)] = (float)$y;
        }
    }
    return $out;
}

function factsSortStream(PDO $db, array $cfg, string $key, bool $asc, $after, int $limit, bool $canContent, bool $signedIn, array $conds = [], ?float $until = null): array
{
    if ($after === 'end') return [[], 'end'];
    if ($key === 'year' && factsSortByNames($db, $cfg)) {
        $limit = max(1, $limit);
        $orderClause = $asc ? 'nf_year ASC, info_hash ASC' : 'nf_year DESC, info_hash DESC';
        $where = ['nf_year > 0'];
        $args = [];
        if ($after !== null) {
            $where[] = $asc ? '(nf_year > ? OR (nf_year = ? AND info_hash > ?))' : '(nf_year < ? OR (nf_year = ? AND info_hash < ?))';
            $args = [$after[0], $after[0], $after[1]];
        }
        foreach ($conds as $cond) {
            [$where[], $more] = factsCondSql($cond, 'name_facts');
            array_push($args, ...$more);
        }
        $rows = indexAsk($db, 'SELECT info_hash, nf_year FROM name_facts FORCE INDEX (idx_nf_year) WHERE ' . implode(' AND ', $where) . " ORDER BY $orderClause LIMIT $limit", $args, $until)->fetchAll(PDO::FETCH_NUM);
        if (!$rows) return [[], 'end'];
        $last = end($rows);
        return [array_map(fn($r) => strtolower((string)$r[0]), $rows), count($rows) < $limit ? 'end' : [(int)$last[1], (string)$last[0]]];
    }
    if (in_array($key, ['rating', 'votes', 'steam'], true)) {
        $vals = array_map(fn($v) => $v[$key], factsRatedSet($db, $cfg));
    } elseif ($key === 'desc') {
        $vals = $canContent ? factsDescDates($db, null, $signedIn) : [];
    } else {
        $vals = $canContent ? factsDescValues($db, $key === 'year' ? 'year_from' : $key, null, $signedIn) : [];
    }
    $keys = array_keys($vals);
    usort($keys, fn($a, $b) => $asc ? [$vals[$a], $a] <=> [$vals[$b], $b] : [$vals[$b], $b] <=> [$vals[$a], $a]);
    return [array_map('strval', $keys), 'end'];
}

function factsSortedSearch(PDO $db, array $cfg, array $q, string $key, bool $asc, bool $canContent, bool $signedIn): array
{
    if ($key === 'year' && trim((string)($q['search'] ?? '')) !== '' && factsSortByNames($db, $cfg)) {
        return indexSearchCatalogue($db, $cfg, ['sort' => 'year:' . ($asc ? 'asc' : 'desc')] + $q);
    }
    $page = max(1, min(INDEX_MAX_PAGE, (int)($q['page'] ?? 1)));
    $perPage = max(1, min(200, (int)($q['per_page'] ?? 25)));
    $offset = ($page - 1) * $perPage;
    $q['outside'] = indexSearchOutside($db, $cfg, $q);
    $base = ['sort' => 'last:desc', 'per_page' => 200, 'page' => 1] + $q;
    $first = indexSearchCatalogue($db, $cfg, $base);
    $total = (int)$first['total'];
    $capped = !empty($first['total_capped']);
    $out = ['rows' => [], 'total' => $total, 'total_capped' => $capped, 'page' => $page, 'pages' => max(1, (int)ceil($total / $perPage)), 'sort_limited' => false, 'files' => $first['files']];
    $all = array_key_exists('sort_all', $q) ? max(0, (int)$q['sort_all']) : INDEX_PAGE_ROWS;
    if (!$capped && $total <= $all) {
        $rows = $total > count($first['rows']) ? indexSearchCatalogue($db, $cfg, ['per_page' => $total] + $base)['rows'] : $first['rows'];
        $vals = factsSortValues($db, $cfg, $key, $rows, $canContent, $signedIn);
        $known = [];
        $unknown = [];
        foreach ($rows as $i => $r) {
            $h = strtolower((string)$r['info_hash']);
            if (isset($vals[$h])) $known[] = [$vals[$h], $i, $r];
            else $unknown[] = $r;
        }
        usort($known, fn($a, $b) => $asc ? [$a[0], $a[1]] <=> [$b[0], $b[1]] : [$b[0], $a[1]] <=> [$a[0], $b[1]]);
        $out['rows'] = array_slice(array_merge(array_column($known, 2), $unknown), $offset, $perPage);
        return $out;
    }
    $matched = [];
    $seenSet = [];
    $scanned = 0;
    $after = null;
    $exhausted = false;
    $stop = microtime(true) + FACTS_SORT_SECONDS;
    while (count($matched) < $offset + $perPage && $scanned < FACTS_SORT_SCAN && microtime(true) < $stop) {
        [$batch, $after] = factsSortStream($db, $cfg, $key, $asc, $after, 1000, $canContent, $signedIn, $q['facts_conds'] ?? [], $q['until'] ?? null);
        if (!$batch) { $exhausted = true; break; }
        foreach (array_chunk($batch, 200) as $chunk) {
            $scanned += count($chunk);
            foreach ($chunk as $h) $seenSet[$h] = true;
            $r = indexSearchCatalogue($db, $cfg, ['only_hashes' => $chunk, 'page' => 1] + $base);
            $byHash = [];
            foreach ($r['rows'] as $row) $byHash[strtolower((string)$row['info_hash'])] = $row;
            foreach ($chunk as $h) if (isset($byHash[$h])) $matched[] = $byHash[$h];
            if (count($matched) >= $offset + $perPage || $scanned >= FACTS_SORT_SCAN || microtime(true) >= $stop) break 2;
        }
        if ($after === 'end') { $exhausted = true; break; }
    }
    $rows = array_slice($matched, $offset, $perPage);
    if (count($rows) < $perPage && $exhausted) {
        $need = $perPage - count($rows);
        $skip = max(0, $offset - count($matched));
        $cond = $key === 'year' && factsSortByNames($db, $cfg)
            ? [[], '(SELECT 1 FROM name_facts nf WHERE nf.info_hash = {T}.info_hash AND nf.nf_year > 0 LIMIT 1) IS NOT NULL', [], true]
            : [array_keys($seenSet), null, [], true];
        $rest = $base;
        $rest['facts_conds'] = array_merge($base['facts_conds'] ?? [], [$cond]);
        $rest['per_page'] = $perPage;
        $firstPage = intdiv($skip, $perPage) + 1;
        $got = [];
        for ($p = $firstPage; $p <= $firstPage + 1 && count($got) < ($skip % $perPage) + $need; $p++) {
            $r = indexSearchCatalogue($db, $cfg, ['page' => $p] + $rest);
            if (!$r['rows']) break;
            array_push($got, ...$r['rows']);
        }
        array_push($rows, ...array_slice($got, $skip % $perPage, $need));
    } elseif (count($rows) < $perPage) {
        $out['sort_limited'] = true;
        if (!$rows) $rows = indexSearchCatalogue($db, $cfg, ['sort' => 'seeders:desc', 'per_page' => $perPage, 'page' => $page] + $q)['rows'];
    }
    $out['rows'] = $rows;
    return $out;
}
