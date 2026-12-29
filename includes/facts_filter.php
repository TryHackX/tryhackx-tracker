<?php

const FACTS_FILTER_CAP = 5000;
const FACTS_VERSIONS_SCAN = 2000;
const FACTS_NAME_LIST_CAP = 10000;

function factsNamePredicate(array $f): ?array
{
    if (!empty($f['pics']) || is_array($f['imdb'] ?? null) || is_array($f['filmweb'] ?? null) || is_array($f['vbitrate'] ?? null)
        || is_array($f['duration'] ?? null) || is_array($f['seasons'] ?? null) || is_array($f['episodes'] ?? null)) return null;
    $where = [];
    $args = [];
    foreach ($f['tags'] ?? [] as $set) {
        $res = [];
        $kinds = [];
        $mask = 0;
        foreach ($set as $id) {
            if (isset(FACTS_NAME_RES[$id])) $res[] = FACTS_NAME_RES[$id];
            elseif (isset(FACTS_KINDS[$id])) $kinds[] = FACTS_KINDS[$id];
            elseif (($bit = array_search($id, FACTS_NAME_BITS, true)) !== false) $mask |= 1 << $bit;
        }
        $or = [];
        if ($res) { $or[] = 'nf.nf_res IN (' . implode(',', array_fill(0, count($res), '?')) . ')'; array_push($args, ...$res); }
        if ($kinds) { $or[] = 'nf.nf_kind IN (' . implode(',', array_fill(0, count($kinds), '?')) . ')'; array_push($args, ...$kinds); }
        if ($mask) { $or[] = '(nf.nf_bits & ?) <> 0'; $args[] = $mask; }
        if (!$or) return null;
        $where[] = count($or) > 1 ? '(' . implode(' OR ', $or) . ')' : $or[0];
    }
    if (isset(FACTS_KINDS['t:' . ($f['type'] ?? '')])) { $where[] = 'nf.nf_kind = ?'; $args[] = FACTS_KINDS['t:' . $f['type']]; }
    $y = $f['year'] ?? null;
    if (is_array($y) && ($y[0] !== null || $y[1] !== null)) {
        $where[] = 'nf.nf_year > 0';
        if ($y[0] !== null) { $where[] = 'nf.nf_year >= ?'; $args[] = $y[0]; }
        if ($y[1] !== null) { $where[] = 'nf.nf_year <= ?'; $args[] = $y[1]; }
    }
    if (!$where) return null;
    return [implode(' AND ', $where), $args];
}

function factsNameTemplate(array $f): ?array
{
    $p = factsNamePredicate($f);
    if ($p === null) return null;
    return ['tpl' => '(SELECT 1 FROM name_facts nf WHERE nf.info_hash = {T}.info_hash AND ' . $p[0] . ' LIMIT 1) IS NOT NULL', 'args' => $p[1]];
}

function factsNameFilter(PDO $db, array $f, int $cap = FACTS_NAME_LIST_CAP): ?array
{
    $p = factsNamePredicate($f);
    if ($p === null) return null;
    if (!schemaReady($db)) return ['hashes' => []];
    $sql = "SELECT nf.info_hash FROM name_facts nf WHERE " . $p[0] . " LIMIT " . ($cap + 1);
    $st = $db->prepare($sql);
    $st->execute($p[1]);
    $hashes = $st->fetchAll(PDO::FETCH_COLUMN);
    if (count($hashes) <= $cap) return ['hashes' => $hashes];
    return ['tpl' => '(SELECT 1 FROM name_facts nf WHERE nf.info_hash = {T}.info_hash AND ' . $p[0] . ' LIMIT 1) IS NOT NULL', 'args' => $p[1]];
}

function factsVersionsBy(PDO $db, array $cfg, string $hash, string $name): ?array
{
    if (($cfg['info_versions'] ?? '1') !== '1' || factsMode($cfg) !== 'desc_name' || !schemaReady($db)) return null;
    $st = $db->prepare('SELECT nf_title, nf_year FROM name_facts WHERE info_hash = ? AND nf_title > 0');
    $st->execute([$hash]);
    if (!($one = $st->fetch(PDO::FETCH_NUM))) return null;
    [$title, $year] = $one;
    if (factsNameTitle($name, $year ?: null)[1] !== '') return ['nf_title = ?', [$title], false];
    return $year ? ['nf_title = ? AND nf_year = ?', [$title, $year], false] : ['nf_title = ?', [$title], true];
}

function factsVersionsFind(PDO $db, array $by, string $hash, int $most): array
{
    try {
        $st = $db->prepare("SELECT info_hash FROM name_facts FORCE INDEX (idx_nf_title) WHERE $by[0] AND info_hash <> ? LIMIT " . (int)$most);
        $st->execute([...$by[1], $hash]);
        return $st->fetchAll(PDO::FETCH_COLUMN);
    } catch (PDOException $e) {
        if ((int)($e->errorInfo[1] ?? 0) === 1176) return [];
        throw $e;
    }
}

function factsVersions(PDO $db, array $cfg, array $by, string $hash, bool $whitelist): array
{
    $max = max(1, min(50, (int)($cfg['info_versions_max'] ?? 10) ?: 10));
    $hashes = factsVersionsFind($db, $by, $hash, FACTS_VERSIONS_SCAN);
    if (!$hashes) return [];
    $in = implode(',', array_fill(0, count($hashes), '?'));
    $rows = [];
    $asked = ["SELECT info_hash, name, total_size AS size, last_seeders AS seeders, last_leechers AS leechers, 'index' AS src
                 FROM index_hashes WHERE info_hash IN ($in) AND " . IDX_CATALOG_MEMBER . " ORDER BY last_seeders DESC, last_seen DESC LIMIT " . (3 * $max)];
    if ($whitelist) $asked[] = "SELECT info_hash, name, total_size AS size, COALESCE(scrape_seeders, 0) AS seeders, COALESCE(scrape_leechers, 0) AS leechers, 'whitelist' AS src
                                  FROM whitelist WHERE info_hash IN ($in) AND " . WL_SERVED_SQL . " ORDER BY scrape_seeders DESC LIMIT " . (3 * $max);
    foreach ($asked as $sql) {
        $st = $db->prepare($sql);
        $st->execute($hashes);
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) $rows[$r['info_hash']] = $r;
    }
    $rows = array_values(array_diff_key($rows, indexHiddenRows($db, $cfg, array_filter($rows, static fn(array $r): bool => $r['src'] === 'index'))));
    usort($rows, static fn(array $a, array $b): int => [(int)$b['seeders'], (int)$b['size']] <=> [(int)$a['seeders'], (int)$a['size']]);
    return array_slice($rows, 0, $max);
}

function factsRequest(array $get): array
{
    return [
        'facts' => ['tags' => factsTagsParam($get['tags'] ?? ''), 'type' => strInput($get, 'type'), 'pics' => ($get['pics'] ?? '') === '1',
                    'year' => factsRange($get['year'] ?? null, 'year'), 'imdb' => factsRange($get['imdb'] ?? null, 'imdb'),
                    'filmweb' => factsRange($get['filmweb'] ?? null, 'filmweb'), 'vbitrate' => factsRange($get['vbitrate'] ?? null, 'rate'),
                    'duration' => factsRange($get['duration'] ?? null, 'count'), 'seasons' => factsRange($get['seasons'] ?? null, 'count'),
                    'episodes' => factsRange($get['episodes'] ?? null, 'count'), 'notags' => factsTagsParam($get['notags'] ?? ''),
                    'rating' => factsRange($get['rating'] ?? null, 'pct'), 'votes' => factsRange($get['votes'] ?? null, 'count'),
                    'steam' => factsRange($get['steam'] ?? null, 'pct')],
        'seen' => factsRange($get['seen'] ?? null, 'date'),
        'size' => factsRange($get['size'] ?? null, 'size'),
        'files' => factsRange($get['filecount'] ?? null, 'count'),
        'seeders' => factsRange($get['seeders'] ?? null, 'count'),
    ];
}

function factsFilterCondsMain(PDO $db, array $cfg, array $f, bool $canContent, bool $signedIn): array
{
    $dims = [];
    foreach ($f['tags'] ?? [] as $set) $dims[] = [['tags' => [$set]], $set];
    if (isset(FACTS_KINDS['t:' . ($f['type'] ?? '')])) $dims[] = [['type' => $f['type']], ['t:' . $f['type']]];
    if (is_array($f['year'] ?? null)) $dims[] = [['year' => $f['year']], []];
    $descOnly = array_filter(['pics' => !empty($f['pics']) ? true : null, 'imdb' => $f['imdb'] ?? null, 'filmweb' => $f['filmweb'] ?? null,
                              'vbitrate' => $f['vbitrate'] ?? null, 'duration' => $f['duration'] ?? null, 'seasons' => $f['seasons'] ?? null,
                              'episodes' => $f['episodes'] ?? null], fn($v) => $v !== null);
    if ($descOnly) $dims[] = [$descOnly, []];
    if (!$dims) return [];
    $byName = factsMode($cfg) === 'desc_name';
    $lists = [];
    $extra = [];
    foreach ($dims as $k => [$d, $ids]) {
        $hashes = $canContent ? (factsFilterHashes($db, $d, $signedIn) ?? []) : [];
        $extra[$k] = null;
        if ($ids && ($ex = tagsFilterExplicit($db, $ids)) !== null) {
            if (isset($ex['hashes'])) $hashes = array_merge($hashes, $ex['hashes']);
            else $extra[$k] = [$ex['tpl'], $ex['args']];
        }
        $lists[$k] = array_values(array_unique(array_map('strtolower', $hashes)));
    }
    $joint = $byName ? factsNameFilter($db, $f) : null;
    $jointList = $joint['hashes'] ?? [];
    $jointTpl = isset($joint['tpl']) ? [$joint['tpl'], $joint['args']] : null;
    if (count($dims) === 1) {
        $tpl = $jointTpl;
        if ($extra[0] !== null) $tpl = $tpl === null ? $extra[0] : ['(' . $tpl[0] . ' OR ' . $extra[0][0] . ')', array_merge($tpl[1], $extra[0][1])];
        return [[array_values(array_unique(array_merge($jointList, $lists[0]))), $tpl[0] ?? null, $tpl[1] ?? []]];
    }
    $union = array_values(array_unique(array_merge(...array_values($lists))));
    $mixed = null;
    if ($union || array_filter($extra)) {
        $parts = [];
        $args = [];
        if ($union && !array_filter($extra)) {
            $parts[] = 'info_hash IN (' . implode(',', array_fill(0, count($union), '?')) . ')';
            $args = $union;
        }
        foreach ($dims as $k => [$d, $ids]) {
            $or = [];
            if ($lists[$k]) {
                $or[] = 'info_hash IN (' . implode(',', array_fill(0, count($lists[$k]), '?')) . ')';
                array_push($args, ...$lists[$k]);
            }
            if ($extra[$k] !== null) { $or[] = $extra[$k][0]; array_push($args, ...$extra[$k][1]); }
            if ($byName && ($nf = factsNameTemplate($d)) !== null) {
                $or[] = $nf['tpl'];
                array_push($args, ...$nf['args']);
            }
            $parts[] = $or ? '(' . implode(' OR ', $or) . ')' : '1 = 0';
        }
        $mixed = ['(' . implode(' AND ', $parts) . ')', $args];
    }
    if ($jointTpl !== null && $mixed !== null) $tpl = ['(' . $jointTpl[0] . ' OR ' . $mixed[0] . ')', array_merge($jointTpl[1], $mixed[1])];
    else $tpl = $jointTpl ?? $mixed;
    return [[$jointList, $tpl[0] ?? null, $tpl[1] ?? []]];
}

function factsEngineFilters(PDO $db, array $cfg, array $req, bool $canContent, bool $signedIn): array
{
    $conds = factsFilterConds($db, $cfg, $req['facts'] ?? [], $canContent, $signedIn);
    $size = $req['size'] ?? null;
    $files = $req['files'] ?? null;
    $seeders = $req['seeders'] ?? null;
    $seen = $req['seen'] ?? null;
    return array_filter([
        'seen_min' => $seen !== null && $seen[0] !== null ? $seen[0] . ' 00:00:00' : null,
        'seen_max' => $seen !== null && $seen[1] !== null ? $seen[1] . ' 23:59:59' : null,
        'size_min' => $size !== null && $size[0] !== null ? (int)$size[0] : null,
        'size_max' => $size !== null && $size[1] !== null ? (int)$size[1] : null,
        'files_min' => $files !== null && $files[0] !== null ? (int)$files[0] : null,
        'files_max' => $files !== null && $files[1] !== null ? (int)$files[1] : null,
        'seeders_min' => $seeders !== null && $seeders[0] !== null ? (int)$seeders[0] : null,
        'facts_conds' => $conds ?: null,
    ], fn($v) => $v !== null);
}

function factsCondSql(array $cond, string $table): array
{
    [$list, $tpl, $args] = $cond;
    $not = !empty($cond[3]);
    if (!$list && $tpl === null) return [$not ? '1 = 1' : '1 = 0', []];
    $parts = $list ? ['info_hash IN (' . implode(',', array_fill(0, count($list), '?')) . ')'] : [];
    if ($tpl !== null) $parts[] = str_replace('{T}', '`' . $table . '`', $tpl);
    return [($not ? 'NOT ' : '') . '(' . implode(' OR ', $parts) . ')', array_merge(array_values($list), $tpl !== null ? $args : [])];
}

function factsListFilters(PDO $db, array $cfg, array $req, string $seeders, string $table): array
{
    $where = [];
    $params = [];
    foreach ([['total_size', $req['size'] ?? null, true], ['files_count', $req['files'] ?? null, true], [$seeders, $req['seeders'] ?? null, false]] as [$col, $r, $upper]) {
        if (!is_array($r)) continue;
        if ($r[0] !== null) { $where[] = $col . ' >= ?'; $params[] = $r[0]; }
        if ($upper && $r[1] !== null) { $where[] = $col . ' <= ?'; $params[] = $r[1]; }
    }
    foreach (factsFilterConds($db, $cfg, $req['facts'] ?? [], true, true) as $cond) {
        [$where[], $args] = factsCondSql($cond, $table);
        array_push($params, ...$args);
    }
    return [$where, $params];
}

function factsTagsParam($raw): array
{
    $out = [];
    foreach (explode(',', is_string($raw) ? $raw : '') as $set) {
        $ids = [];
        foreach (explode('|', $set) as $id) {
            $id = strtolower(trim($id));
            if ($id !== '' && factsTagValid($id) && !in_array($id, $ids, true)) $ids[] = $id;
        }
        if ($ids) $out[] = array_slice($ids, 0, 12);
        if (count($out) >= 8) break;
    }
    return $out;
}

function factsBytes(string $v): ?int
{
    if (!preg_match('/^(\d+(?:[.,]\d+)?)\s*([kmgt](?:i?b)?|b)?$/i', trim($v), $m)) return null;
    $n = (float)str_replace(',', '.', $m[1]);
    $unit = strtolower($m[2] ?? '');
    $pow = $unit === '' ? 3 : ($unit === 'b' ? 0 : strpos('kmgt', $unit[0]) + 1);
    $bytes = $n * (1024 ** $pow);
    return $bytes > 0 && $bytes < 9.0e18 ? (int)round($bytes) : null;
}

function factsRange($raw, string $kind): ?array
{
    if (!is_string($raw) || trim($raw) === '' || strlen($raw) > 60) return null;
    $parts = str_contains($raw, '..') ? explode('..', $raw, 2) : [$raw, $raw];
    $read = static function (string $v) use ($kind) {
        $v = trim($v);
        if ($v === '') return null;
        if ($kind === 'size') return factsBytes($v);
        if ($kind === 'date') return preg_match('/^\d{4}-\d{2}-\d{2}$/', $v) && strtotime($v) !== false ? $v : null;
        if (!preg_match('/^\d{1,9}(?:[.,]\d{1,2})?$/', $v)) return null;
        $n = (float)str_replace(',', '.', $v);
        if ($kind === 'rate') return (int)round($n * 1000);
        if ($kind === 'pct') return (int)min(100, $n);
        return in_array($kind, ['imdb', 'filmweb'], true) ? min(10.0, $n) : (int)$n;
    };
    $min = $read($parts[0]);
    $max = $read($parts[1]);
    if ($min === null && $max === null) return null;
    if ($min !== null && $max !== null && $min > $max) [$min, $max] = [$max, $min];
    return [$min, $max];
}

function factsFilterHashes(PDO $db, array $f, bool $signedIn): ?array
{
    $where = [];
    $args = [];
    foreach ($f['tags'] ?? [] as $set) {
        $or = [];
        foreach ($set as $id) { $or[] = 'tags LIKE ?'; $args[] = '%,' . $id . ',%'; }
        $where[] = '(' . implode(' OR ', $or) . ')';
    }
    if (isset(FACTS_KINDS['t:' . ($f['type'] ?? '')])) { $where[] = 'tags LIKE ?'; $args[] = '%,t:' . $f['type'] . ',%'; }
    foreach (['year' => ['year_to', 'year_from'], 'imdb' => ['imdb', 'imdb'], 'filmweb' => ['filmweb', 'filmweb'], 'vbitrate' => ['vbitrate', 'vbitrate'],
              'duration' => ['duration_min', 'duration_min'], 'seasons' => ['seasons', 'seasons'], 'episodes' => ['episodes', 'episodes']] as $k => [$colMin, $colMax]) {
        $r = $f[$k] ?? null;
        if (!is_array($r)) continue;
        if ($r[0] !== null) { $where[] = $colMin . ' >= ?'; $args[] = $r[0]; }
        if ($r[1] !== null) { $where[] = $colMax . ' <= ?'; $args[] = $r[1]; }
    }
    if (!empty($f['pics'])) $where[] = 'pics = 1';
    if (!$where) return null;
    if (!schemaReady($db)) return [];
    $sql = "SELECT info_hash FROM desc_facts WHERE " . implode(' AND ', $where) . " LIMIT " . (FACTS_FILTER_CAP * 2);
    $st = $db->prepare($sql);
    $st->execute($args);
    $hashes = array_map('strtolower', $st->fetchAll(PDO::FETCH_COLUMN));
    return array_slice(array_keys(factsPublished($db, $hashes, $signedIn)), 0, FACTS_FILTER_CAP);
}

function factsFilterConds(PDO $db, array $cfg, array $f, bool $canContent, bool $signedIn): array
{
    $conds = factsFilterCondsMain($db, $cfg, $f, $canContent, $signedIn);
    foreach ($f['notags'] ?? [] as $set) {
        $c = factsExcludeCond($db, $cfg, $set, $canContent, $signedIn);
        if ($c !== null) $conds[] = $c;
    }
    $rated = factsRatingCond($db, $cfg, $f);
    if ($rated !== null) $conds[] = $rated;
    return $conds;
}

function factsExcludeCond(PDO $db, array $cfg, array $set, bool $canContent, bool $signedIn): ?array
{
    $ids = array_values(array_filter($set, fn($id) => factsTagValid((string)$id)));
    if (!$ids) return null;
    $hashes = $canContent ? (factsFilterHashes($db, ['tags' => [$ids]], $signedIn) ?? []) : [];
    $tpl = [];
    $args = [];
    if (($ex = tagsFilterExplicit($db, $ids)) !== null) {
        if (isset($ex['hashes'])) $hashes = array_merge($hashes, $ex['hashes']);
        else { $tpl[] = $ex['tpl']; array_push($args, ...$ex['args']); }
    }
    if (factsMode($cfg) === 'desc_name' && ($nf = factsNameTemplate(['tags' => [$ids]])) !== null) {
        $tpl[] = $nf['tpl'];
        array_push($args, ...$nf['args']);
    }
    $hashes = array_values(array_unique(array_map('strtolower', $hashes)));
    if (!$hashes && !$tpl) return null;
    return [$hashes, $tpl ? '(' . implode(' OR ', $tpl) . ')' : null, $args, true];
}

function factsRatingCond(PDO $db, array $cfg, array $f): ?array
{
    $want = array_filter(['rating' => $f['rating'] ?? null, 'votes' => $f['votes'] ?? null, 'steam' => $f['steam'] ?? null], 'is_array');
    if (!$want) return null;
    $hashes = [];
    foreach (factsRatedSet($db, $cfg) as $h => $v) {
        foreach ($want as $k => [$min, $max]) {
            if (($min !== null && $v[$k] < $min) || ($max !== null && $v[$k] > $max)) continue 2;
        }
        $hashes[] = $h;
    }
    return [$hashes, null, [], false];
}
