<?php
require_once __DIR__ . '/_lib.php';
$root = dirname(__DIR__);

$db = getDb(); $cfg = getSettings($db); ensureSchema($db, $cfg); $cfg = getSettings($db, true);
$GLOBALS['cfg'] = $cfg;

const CT = '7e57ca7a';
function ch(int $i): string { return CT . sprintf('%032x', $i); }

$stateFile = indexStateFile();
$stateWas = is_file($stateFile) ? (string)file_get_contents($stateFile) : null;
$dropCatCaches = static function () use ($root): void {
    foreach (glob($root . '/config/index_browse*_cache.json') ?: [] as $f) @unlink($f);
};
$cleanup = static function () use ($db, $stateFile, $stateWas, $dropCatCaches): void {
    $like = CT . '%';
    foreach (['index_files', 'index_catalog', 'index_hashes', 'banned_hashes'] as $t) $db->prepare("DELETE FROM `$t` WHERE info_hash LIKE ?")->execute([$like]);
    $db->prepare("DELETE f FROM whitelist_files f JOIN whitelist w ON w.id = f.whitelist_id WHERE w.info_hash LIKE ?")->execute([$like]);
    $db->prepare("DELETE FROM whitelist WHERE info_hash LIKE ?")->execute([$like]);
    $db->exec("DELETE FROM index_polls WHERE ts = 1747000000");
    if ($stateWas === null) @unlink($stateFile); else file_put_contents($stateFile, $stateWas);
    $dropCatCaches();
    indexTotalCacheDrop(); indexStatusCacheDrop();
};
$cleanup();

try {
$words = ['quokka', 'wombat', 'numbat', 'dingo', 'echidna'];
$ins = $db->prepare("INSERT INTO index_hashes (info_hash, name, first_seen, last_seen, seen_count, last_seeders, last_leechers, last_completed,
                         grace_until, protected_until, meta_status, meta_fetched_at, total_size, files_count)
                     VALUES (?, ?, NOW(), NOW() - INTERVAL ? MINUTE, 1, ?, ?, 0, NOW() + INTERVAL 3 DAY, ?, ?, ?, ?, ?)");
$named = [];
for ($i = 1; $i <= 40; $i++) {
    $name = $words[$i % 5] . ' ' . $words[($i * 3) % 5] . ' release ' . $i . ($i % 7 === 0 ? ' quokka' : '') . ($i % 3 === 0 ? ' v2' : '');
    $ins->execute([ch($i), $name, 500 - ($i * 7) % 40 * 10, ($i * 13) % 17, ($i * 7) % 11, $i % 9 === 0 ? null : date('Y-m-d H:i:s', time() + 864000),
                   $i % 9 === 0 ? 'pending' : 'done', date('Y-m-d H:i:s', time() - 7200), $i % 6 === 0 ? null : $i * 1048576 + ($i % 3),
                   $i % 5 === 0 ? null : 1 + $i % 4]);
    $named[] = ch($i);
}
for ($i = 41; $i <= 43; $i++) $ins->execute([ch($i), null, 60 - $i, 3, 1, null, 'done', date('Y-m-d H:i:s'), 5000, 1]);
for ($i = 44; $i <= 53; $i++) $ins->execute([ch($i), null, $i, 9, 2, null, 'pending', null, null, null]);
$db->prepare("INSERT INTO index_files (info_hash, path, size) VALUES (?, 'quokka/ep1.mkv', 10), (?, 'wombat/readme.txt', 5), (?, 'quokka/extras.mkv', 7)")
   ->execute([ch(1), ch(7), ch(14)]);
$db->prepare("INSERT INTO whitelist (info_hash, name, total_size, files_count, source, updated_at, banned, content_status, meta_status, scrape_seeders)
              VALUES (?, 'quokka on the whitelist', 777, 1, 'admin', NOW() - INTERVAL 600 MINUTE, 0, 'approved', 'done', 15),
                     (?, 'numbat whitelisted only', 888, 2, 'admin', NOW(), 0, 'none', 'done', 4)")->execute([ch(3), ch(60)]);
$members = array_merge($named, [ch(41), ch(42), ch(43)]);
$catHas = static function (PDO $db, string $h): bool {
    $st = $db->prepare("SELECT COUNT(*) FROM index_catalog WHERE info_hash = ?"); $st->execute([$h]); return (int)$st->fetchColumn() === 1;
};
$catRow = static function (PDO $db, string $h): ?array {
    $st = $db->prepare("SELECT * FROM index_catalog WHERE info_hash = ?"); $st->execute([$h]); return $st->fetch(PDO::FETCH_ASSOC) ?: null;
};
$mine = static function (PDO $db): array {
    return $db->query("SELECT info_hash FROM index_catalog WHERE info_hash LIKE '" . CT . "%' ORDER BY info_hash")->fetchAll(PDO::FETCH_COLUMN);
};

$keys = array_column($db->query("SELECT INDEX_NAME FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'index_catalog'")->fetchAll(PDO::FETCH_ASSOC), 'INDEX_NAME');
$want = ['PRIMARY', 'idx_cat_seed', 'idx_cat_leech', 'idx_cat_size', 'idx_cat_files', 'idx_cat_last', 'idx_cat_name', 'ft_cat_name'];
check('index_catalog exists with a key for every public order and its own fulltext', array_diff($want, $keys) === [], json_encode(array_values(array_unique($keys))));

indexCatalogSync($db, [ch(1), ch(2), ch(44), ch(41)]);
check('a sync writes the members among the hashes it is given (a name, or done without one) and nothing else',
      $catHas($db, ch(1)) && $catHas($db, ch(2)) && $catHas($db, ch(41)) && !$catHas($db, ch(44)));
$r1 = $catRow($db, ch(1));
$h1 = $db->query("SELECT name, last_seeders s, last_leechers l, total_size, files_count, last_seen FROM index_hashes WHERE info_hash = '" . ch(1) . "'")->fetch(PDO::FETCH_ASSOC);
check('… carrying exactly what index_hashes says: the name, the seeders and leechers the catalogue sorts by, size, files, last seen',
      $r1 !== null && $r1['name'] === $h1['name'] && (int)$r1['eff_seeders'] === (int)$h1['s'] && (int)$r1['eff_leechers'] === (int)$h1['l']
      && $r1['total_size'] === $h1['total_size'] && $r1['files_count'] === $h1['files_count'] && $r1['last_seen'] === $h1['last_seen'], json_encode([$r1, $h1]));
check('… and a done row without a name is in it with an empty one', ($catRow($db, ch(41))['name'] ?? null) === '');
$db->exec("UPDATE index_hashes SET name = NULL, meta_status = 'none' WHERE info_hash = '" . ch(2) . "'");
indexCatalogSync($db, [ch(2)]);
check('a row that stopped being a member leaves on its next sync', !$catHas($db, ch(2)));
$db->prepare("UPDATE index_hashes SET name = ?, meta_status = 'done' WHERE info_hash = ?")->execute([$words[2] . ' ' . $words[1] . ' release 2', ch(2)]);
indexCatalogSync($db, [ch(2)], false);
check('… and $mayLeave false (the poll, the scrapes) still writes the members', $catHas($db, ch(2)));

$db->exec("DELETE FROM index_catalog WHERE info_hash LIKE '" . CT . "%'");
$db->prepare("INSERT INTO index_catalog (info_hash, name, eff_seeders, eff_leechers, total_size, files_count, last_seen) VALUES (?, 'gone', 1, 1, 1, 1, NOW())")->execute([ch(99)]);
@unlink($stateFile);
$passes = 0;
do { $w = indexCatalogWalk($db, 5.0); $passes++; } while (!$w['passed'] && $passes < 1000);
$s = indexStateRead();
$allRows = (int)$db->query("SELECT COUNT(*) FROM index_hashes")->fetchColumn();
check('the walk goes round the whole table and records that it has', $w['passed'] && (int)$s['catalog_pass_at'] > 0 && $s['catalog_cursor'] === '' && $w['rows'] <= $allRows, json_encode([$w, $allRows]));
$got = $mine($db); sort($members);
check('… and fills the catalogue with exactly the members — the stray row out, nothing unnamed in', $got === $members,
      json_encode(array_values(array_diff($got, $members))) . ' / missing ' . json_encode(array_values(array_diff($members, $got))));
check('… everywhere, not only in these rows: the catalogue has as many rows as index_hashes has members',
      (int)$db->query("SELECT COUNT(*) FROM index_catalog")->fetchColumn() === (int)$db->query("SELECT COUNT(*) FROM index_hashes WHERE " . IDX_CATALOG_MEMBER)->fetchColumn());
$db->exec("UPDATE index_hashes SET last_seeders = 4242 WHERE info_hash = '" . ch(5) . "'");
$db->exec("UPDATE index_hashes SET name = NULL, meta_status = 'failed' WHERE info_hash = '" . ch(6) . "'");
do { $w = indexCatalogWalk($db, 5.0, 1000000); } while (!$w['passed']);
check('a later pass puts a changed value right and takes out a row that lost its name',
      (int)($catRow($db, ch(5))['eff_seeders'] ?? 0) === 4242 && !$catHas($db, ch(6)), json_encode($catRow($db, ch(5))));
$db->prepare("UPDATE index_hashes SET name = ?, meta_status = 'done' WHERE info_hash = ?")->execute([$words[1] . ' ' . $words[3] . ' release 6', ch(6)]);
indexCatalogSync($db, [ch(6)]);
$w = indexCatalogWalk($db);
check('after a pass, a tick walks IDX_CATALOG_KEEP_ROWS at most (the safety net, not the keeper)', $w['rows'] <= IDX_CATALOG_KEEP_ROWS, json_encode($w));

check('nothing is being built after a pass', !indexCatalogBuilding($db));
@unlink($stateFile);
check('until somebody has been through the whole index the page can say that some may be missing', indexCatalogBuilding($db));
testCatalogue($db);

foreach ([0, 1] as $wl) {
    $db->exec("CREATE TEMPORARY TABLE by_hand$wl AS SELECT info_hash, name, total_size, files_count, last_seeders AS seeders, last_leechers AS leechers, last_seen, 'none' AS content_status, 'index' AS src,
                      (SELECT GROUP_CONCAT(path SEPARATOR ' | ') FROM index_files f WHERE f.info_hash = h.info_hash) AS paths
                 FROM index_hashes h WHERE (meta_status = 'done' OR name <> '') AND info_hash NOT IN (SELECT info_hash FROM index_blocked WHERE allowed = 0)"
             . ($wl ? " AND info_hash NOT IN (SELECT info_hash FROM whitelist WHERE " . WL_SERVED_SQL . ") UNION ALL
               SELECT info_hash, name, total_size, files_count, COALESCE(scrape_seeders, 0), COALESCE(scrape_leechers, 0), COALESCE(scraped_at, updated_at, created_at), content_status, 'whitelist',
                      (SELECT GROUP_CONCAT(path SEPARATOR ' | ') FROM whitelist_files f WHERE f.whitelist_id = w.id)
                 FROM whitelist w WHERE " . WL_SERVED_SQL . " AND (meta_status = 'done' OR name <> '')" : ''));
}
$begins = static fn(string $word, string $in = 'name'): string => "COALESCE($in REGEXP '(?i)(?<![[:alnum:]_])$word', 0)";
$byHand = static function (array $q, string $where, string $words) use ($db): array {
    $by = $words === '' ? [] : ["$words DESC"];
    foreach (explode(',', $q['sort']) as $part) {
        [$col, $dir] = explode(':', $part);
        $by[] = ['relevance' => 'seeders', 'size' => 'total_size', 'last' => 'last_seen', 'files' => 'files_count'][$col] ?? $col;
        $by[array_key_last($by)] .= ' ' . strtoupper($dir);
    }
    $by[] = 'info_hash ' . strtoupper($dir);
    $from = 'FROM by_hand' . (int)$q['include_whitelist'] . " WHERE $where";
    $rows = $db->query("SELECT info_hash, name, total_size, files_count, seeders, leechers, last_seen, content_status, src $from ORDER BY " . implode(', ', $by) . " LIMIT {$q['per_page']} OFFSET " . ($q['page'] - 1) * $q['per_page']);
    return [$rows->fetchAll(PDO::FETCH_ASSOC), (int)$db->query("SELECT COUNT(*) $from")->fetchColumn()];
};
$sorts = ['relevance:desc', 'seeders:desc', 'seeders:asc', 'leechers:desc', 'size:desc', 'size:asc', 'last:desc', 'name:asc', 'name:desc',
          'files:desc', 'size:desc,seeders:asc', 'name:asc,leechers:desc'];
$queries = [
    'browsing'      => [['search' => ''], '1 = 1', ''],
    'one word'      => [['search' => 'quokka'], $begins('quokka'), ''],
    'in files too'  => [['search' => 'quokka', 'search_files' => 1], $begins('quokka') . ' + ' . $begins('quokka', 'paths') . ' > 0', ''],
    'two words'     => [['search' => 'wombat numbat'], $begins('wombat') . ' + ' . $begins('numbat') . ' > 0', '(' . $begins('wombat') . ' + ' . $begins('numbat') . ')'],
    'three letters' => [['search' => 'ech'], $begins('ech'), ''],
    'a short word'  => [['search' => 'v2'], "name REGEXP '(?i)(?<![[:alnum:]])v2(?![[:alnum:]])'", ''],
    '… and files'   => [['search' => 'v2', 'search_files' => 1], "name REGEXP '(?i)(?<![[:alnum:]])v2(?![[:alnum:]])'", ''],
    'a hash'        => [['search' => CT . '0000'], "info_hash LIKE '" . CT . "0000%'", ''],
    'reviewed'      => [['search' => '', 'content' => 'approved'], "content_status = 'approved'", ''],
    'not described' => [['search' => 'numbat', 'content' => 'none'], $begins('numbat') . " AND content_status = 'none'", ''],
];
$diff = [];
$cases = 0;
foreach ($queries as $label => [$base, $where, $words]) {
    foreach ($sorts as $sort) {
        foreach ([false, true] as $wl) {
            foreach ([1, 2, 3] as $page) {
                $dropCatCaches();
                $q = $base + ['sort' => $sort, 'include_whitelist' => $wl, 'page' => $page, 'per_page' => 7];
                $got = indexSearchCatalogue($db, $cfg, $q);
                [$want, $total] = $byHand($q, $where, $words);
                $cases++;
                $rows = array_map(static fn(array $r): array => array_map('strval', array_intersect_key($r, $want[0] ?? [])), $got['rows']);
                $want = array_map(static fn(array $r): array => array_map('strval', $r), $want);
                foreach ([&$rows, &$want] as &$side) foreach ($side as &$r) ksort($r);
                unset($side, $r);
                if ($sort === 'relevance:desc' && $label === 'two words') [$rows, $want] = [count($rows), count($want)];
                if ($rows !== $want || $got['total'] !== $total || $got['pages'] !== max(1, (int)ceil($total / 7)) || $got['total_capped'] !== false) {
                    $diff[] = "$label / $sort / wl=" . (int)$wl . " / p$page: " . $got['total'] . ' and not ' . $total . (is_array($rows) ? ' [' . implode(',', array_map(fn($r) => substr($r['info_hash'], -4), $rows))
                            . '] and not [' . implode(',', array_map(fn($r) => substr($r['info_hash'], -4), $want)) . ']' : '');
                }
            }
        }
    }
}
check("a search gives what the same search done by hand does — $cases cases: rows (every column), their order, totals, pages", $diff === [], implode(' | ', array_slice($diff, 0, 6)));
$all = static function (array $q) use ($db, $cfg, $dropCatCaches): array {
    $dropCatCaches();
    return array_column(indexSearchCatalogue($db, $cfg, $q + ['per_page' => 100, 'page' => 1])['rows'], 'info_hash');
};
$a = $all(['search' => 'wombat numbat', 'sort' => 'relevance:desc']);
$b = array_column($byHand(['sort' => 'relevance:desc', 'include_whitelist' => false, 'per_page' => 100, 'page' => 1], $queries['two words'][1], '')[0], 'info_hash');
sort($a); sort($b);
check('… two words by relevance: the same rows in the whole list', $a === $b && $a !== [], json_encode([count($a), count($b)]));
$bw = indexSearchCatalogue($db, $cfg, ['search' => 'quokka', 'include_whitelist' => true, 'per_page' => 100]);
$hs = array_column($bw['rows'], 'info_hash');
$at = array_search(ch(3), $hs, true);
check('a hash in both tables comes once, as the whitelist row (the catalogue arm leaves it out)',
      count(array_keys($hs, ch(3), true)) === 1 && $at !== false && $bw['rows'][$at]['src'] === 'whitelist', json_encode($hs));
check('a short word is found as a word of its own, not inside another ("ok" in quokka)',
      count($all(['search' => 'v2', 'sort' => 'seeders:desc'])) === 12 && $all(['search' => 'ok', 'sort' => 'seeders:desc']) === []);

$db->exec("INSERT INTO index_hashes (info_hash, name, last_seen, last_seeders, grace_until, meta_status, total_size, files_count)
           SELECT CONCAT('" . CT . "', LPAD(LOWER(HEX(1000 + seq)), 32, '0')), CONCAT('bilby capped ', seq), NOW(), seq % 50, NOW() + INTERVAL 3 DAY, 'done', seq, 1
             FROM seq_1_to_1100");
indexCatalogSync($db, $db->query("SELECT info_hash FROM index_hashes WHERE name LIKE 'bilby capped %'")->fetchAll(PDO::FETCH_COLUMN));
$p2 = indexSearchCatalogue($db, $cfg, ['search' => 'bilby', 'sort' => 'seeders:desc', 'page' => 2, 'per_page' => 25]);
check('a search past the cap counts to 1 000 and says so (total_capped, 40 pages)',
      $p2['total'] === 1000 && $p2['total_capped'] === true && $p2['pages'] === 40 && count($p2['rows']) === 25, json_encode(array_diff_key($p2, ['rows' => 1])));
$p40 = indexSearchCatalogue($db, $cfg, ['search' => 'bilby', 'sort' => 'seeders:desc', 'page' => 40, 'per_page' => 25]);
check('… deeper, the cap moves with the page (offset + 10 pages) and the exact 1 100 comes back',
      $p40['total'] === 1100 && $p40['total_capped'] === false && $p40['pages'] === 44, json_encode(array_diff_key($p40, ['rows' => 1])));
$few = indexSearchCatalogue($db, $cfg, ['search' => 'echidna', 'sort' => 'seeders:desc', 'page' => 2, 'per_page' => 5]);
$exact = (int)$db->query("SELECT COUNT(*) FROM index_hashes WHERE " . IDX_CATALOG_MEMBER . " AND " . $begins('echidna'))->fetchColumn();
check('under the cap the count is exact', $few['total'] === $exact && $few['total_capped'] === false && $exact > 5, "$exact " . json_encode(array_diff_key($few, ['rows' => 1])));
$p200 = indexSearchCatalogue($db, $cfg, ['search' => 'bilby', 'sort' => 'seeders:desc', 'page' => 2, 'per_page' => 200]);
check('per_page 200 is honoured (the clamp said 100): 200 rows, 6 pages of the 1 100',
      count($p200['rows']) === 200 && $p200['per_page'] === 200 && $p200['pages'] === 6 && $p200['total'] === 1100, json_encode(array_diff_key($p200, ['rows' => 1])));
$short = indexSearchCatalogue($db, $cfg, ['search' => 'echidna', 'sort' => 'seeders:desc', 'page' => 1, 'per_page' => 100]);
check('a first page that is not full IS the total (nothing counted)', $short['total'] === count($short['rows']) && $short['total_capped'] === false);

$db->exec("SET SESSION max_statement_time = 0.000001");
$thrown = null;
try { indexSearchCatalogue($db, $cfg, ['search' => 'bilby', 'sort' => 'size:desc', 'page' => 3, 'per_page' => 25]); }
catch (\Throwable $e) { $thrown = $e; }
$db->exec("SET SESSION max_statement_time = 0");
check('with max_statement_time forced tiny, the search throws IndexSearchTimeout (not a PDOException for a 500)',
      $thrown instanceof IndexSearchTimeout, $thrown ? get_class($thrown) . ': ' . $thrown->getMessage() : 'nothing thrown');

final class IdxFailPdo extends PDO {
    public array $asked = [];
    public ?int $code = null;
    public function prepare(string $query, array $options = []): PDOStatement|false {
        $this->asked[] = $query;
        $e = new PDOException($this->code === 1969 ? 'SQLSTATE[70100]: <<Unknown error>>: 1969 Query execution was interrupted (max_statement_time exceeded)'
                                                   : 'SQLSTATE[HY000]: General error: 1191 Can\'t find FULLTEXT index matching the column list');
        $e->errorInfo = $this->code === 1969 ? ['70100', 1969, 'Query execution was interrupted (max_statement_time exceeded)'] : ['HY000', 1191, 'no fulltext'];
        throw $e;
    }
}
$fp = (new ReflectionClass(IdxFailPdo::class))->newInstanceWithoutConstructor();
$fp->code = 1969;
$t = null;
try { indexSearchCatalogue($fp, $cfg, ['search' => 'quokka']); } catch (\Throwable $e) { $t = $e; }
check('a fulltext pass stopped for time is not followed by the LIKE pass (the slower of the two): one statement asked, IndexSearchTimeout',
      $t instanceof IndexSearchTimeout && count($fp->asked) === 1 && str_contains($fp->asked[0], 'MATCH('), json_encode($fp->asked));
$fp->asked = []; $fp->code = 1191;
$t = null;
try { indexSearchCatalogue($fp, $cfg, ['search' => 'quokka']); } catch (\Throwable $e) { $t = $e; }
check('… while a fulltext index that is not there still falls back to LIKE (and that failure is not a timeout)',
      count($fp->asked) === 2 && str_contains($fp->asked[1], 'name LIKE ?') && !str_contains($fp->asked[1], 'MATCH(')
      && $t instanceof PDOException && !($t instanceof IndexSearchTimeout), json_encode($fp->asked));
check('the endpoint\'s sentence exists in both languages, and they differ',
      langFor('en', 'api.search.timeout') !== 'api.search.timeout' && langFor('pl', 'api.search.timeout') !== 'api.search.timeout'
      && langFor('en', 'api.search.timeout') !== langFor('pl', 'api.search.timeout'), langFor('pl', 'api.search.timeout'));

$db->prepare("INSERT INTO whitelist (info_hash, name, source, created_at, banned, content_status, meta_status) VALUES (?, 'moved to the whitelist', 'admin', NOW(), 0, 'none', 'none')")->execute([ch(8)]);
$scrape = sys_get_temp_dir() . '/idx_catalog_test_scrape.bin';
$body = 'd5:filesd';
foreach ([[ch(10), 333, 4], [ch(8), 5, 1]] as [$h, $c, $inc]) $body .= '20:' . hex2bin($h) . 'd8:completei' . $c . 'e10:downloadedi0e10:incompletei' . $inc . 'ee';
file_put_contents($scrape, $body . 'ee');
indexCatalogSync($db, [ch(10)]);
$poll = indexPoll($db, array_merge($cfg, ['index_enabled' => '1', 'index_min_seeders' => '1', 'index_poll_budget' => '60']),
                  fn() => ['file' => $scrape, 'gzip' => false], 1747000000);
@unlink($scrape);
check('the poll\'s batch moves the catalogue\'s numbers with it, in the same transaction',
      $poll['ok'] && (int)($catRow($db, ch(10))['eff_seeders'] ?? -1) === 333 && (int)($catRow($db, ch(10))['eff_leechers'] ?? -1) === 4, json_encode([$poll['error'], $catRow($db, ch(10))]));
check('… and its whitelist removal takes the row out of the catalogue too', !$catHas($db, ch(8))
      && (int)$db->query("SELECT COUNT(*) FROM index_hashes WHERE info_hash = '" . ch(8) . "'")->fetchColumn() === 0);
indexDelete($db, [ch(11)]);
check('indexDelete() takes its rows out of the catalogue', !$catHas($db, ch(11)));
$db->exec("UPDATE index_hashes SET protected_until = NOW() - INTERVAL 1 DAY, meta_status = 'done' WHERE info_hash = '" . ch(12) . "'");
$db->beginTransaction();
$pr = indexPrune($db, array_merge($cfg, ['index_max_rows' => '5000000', 'index_keep_saved' => 'off']), null, true);
$prunedOut = !$catHas($db, ch(12)) && (int)$db->query("SELECT COUNT(*) FROM index_hashes WHERE info_hash = '" . ch(12) . "'")->fetchColumn() === 0;
$db->rollBack();
check('the prune takes what it deletes out of the catalogue (by the keys its DELETE returned)', $pr !== null && $prunedOut, json_encode($pr));
indexStateUpdate(function (array &$s) { $s['catalog_recent_from'] = ''; return true; });
check('the first look at what Python resolved only sets the mark', indexCatalogSyncRecent($db) === 0 && indexStateRead()['catalog_recent_from'] !== '');
$db->exec("UPDATE index_hashes SET name = 'echidna resolved by the worker', meta_status = 'done', meta_fetched_at = NOW() WHERE info_hash = '" . ch(50) . "'");
$wrote = indexCatalogSyncRecent($db);
check('… the next one writes what the worker or federation resolved since (meta_fetched_at), no walk needed',
      $wrote >= 1 && ($catRow($db, ch(50))['name'] ?? '') === 'echidna resolved by the worker', (string)$wrote);
$db->exec("UPDATE index_hashes SET meta_source = '" . fedSource(77) . "' WHERE info_hash IN ('" . ch(13) . "', '" . ch(14) . "')");
$purged = fedPurgeStep($db, $cfg, 77)['done'];
check('federation\'s purge takes the names it removes out of the catalogue', $purged === 2 && !$catHas($db, ch(13)) && !$catHas($db, ch(14)), (string)$purged);

$rwOf = static fn(string $s): array => indexRankWords($s);
$rw = $rwOf('Rick and Morty');
check('rank words: the query split on anything that is not a letter or a digit, lower-cased, in order',
      $rw['w'] === ['rick', 'and', 'morty'] && $rw['c'] === ['rick', 'and', 'morty'], json_encode($rw));
$rw = $rwOf('The Office');
check('… the countable ones leave out the stop words and the short ones ("the"), the order test keeps every word',
      $rw['w'] === ['the', 'office'] && $rw['c'] === ['office'], json_encode($rw));
check('… "of tv uk" has nothing countable, "the and of" only "and"', $rwOf('of tv uk')['c'] === [] && $rwOf('the and of')['c'] === ['and'] && count($rwOf('of tv uk')['w']) === 3);
check('… a word typed twice counts once; at most eight distinct words take part',
      $rwOf('rick rick morty')['w'] === ['rick', 'morty'] && count($rwOf('aa1 bb2 cc3 dd4 ee5 ff6 gg7 hh8 ii9 jj0')['w']) === 8
      && count($rwOf('aa1 bb2 cc3 dd4 ee5 ff6 gg7 hh8 ii9 jj0')['c']) === 8);
check('… punctuation at a word\'s edge is no matter (the star stays on the word), Polish letters are letters',
      $rwOf('Rick, and Morty!')['c'] === ['rick', 'and', 'morty'] && $rwOf('Zażółć gęślą: jaźń')['c'] === ['zażółć', 'gęślą', 'jaźń'], json_encode($rwOf('Zażółć gęślą: jaźń')));
check('… inside a word a dot, a slash, a dash or an apostrophe divides it, for the fulltext WHERE and for the counts alike',
      $rwOf('rick.and.morty')['c'] === ['rick', 'and', 'morty'] && indexFulltextTerm('Rick.and.Morty') === 'rick* and* morty*' && $rwOf("don't stop")['c'] === ['don', 'stop']
      && $rwOf('rick & morty')['c'] === ['rick', 'morty'] && $rwOf('spider-man 2002')['c'] === ['spider', 'man', '2002']);
check('… an underscore does not: it is one word to the index, so nothing is counted (the order test still has the words)',
      $rwOf('rick_and_morty')['c'] === [] && $rwOf('rick_and_morty')['w'] === ['rick', 'and', 'morty'] && indexFulltextTerm('rick_and_morty') === 'rick_and_morty*');
check('… invalid UTF-8 and the empty string do not break it', $rwOf("\xff\xfe") === ['w' => [], 'c' => [], 'x' => []] && $rwOf('  ') === ['w' => [], 'c' => [], 'x' => []]);
$rx = $rwOf('the breaking bread');
check('rank words (1.75.1): the stop words and the short ones are the third list — "the breaking bread": countable breaking, bread; other: the',
      $rx['c'] === ['breaking', 'bread'] && $rx['x'] === ['the'] && $rx['w'] === ['the', 'breaking', 'bread'], json_encode($rx));
check('… "uk tv show": one countable word, two others; with the setting off (indexRankWords($s, false)) none are others; a query the WHERE and the counts disagree about has none either',
      $rwOf('uk tv show')['c'] === ['show'] && $rwOf('uk tv show')['x'] === ['uk', 'tv'] && indexRankWords('uk tv show', false)['x'] === []
      && $rwOf('rick_and_morty')['x'] === [] && $rwOf('of tv uk')['c'] === [] && $rwOf('of tv uk')['x'] === ['of', 'tv', 'uk']);
check('… words_hit needs a countable word and two words in all: "the office" yes, "of tv uk" no, "rick" no; with the setting off "the office" no, "rick and morty" yes',
      indexRankHitActive($rwOf('the office')) && indexRankHitActive($rwOf('uk tv show')) && !indexRankHitActive($rwOf('of tv uk')) && !indexRankHitActive($rwOf('rick'))
      && !indexRankHitActive(indexRankWords('the office', false)) && indexRankHitActive(indexRankWords('rick and morty', false))
      && indexRankTop($rwOf('uk tv show')) === 3 && indexRankTop(indexRankWords('uk tv show', false)) === 1);
$rsx = indexRankSql($rwOf('the breaking bread'), true, false);
check('words_hit (1.75.1): a REGEXP with the word-start anchor for each word the index cannot hold (IFNULL: a NULL name counts 0), after the MATCHes',
      $rsx['hit'][0] === '(MATCH(name) AGAINST(? IN BOOLEAN MODE) > 0) + (MATCH(name) AGAINST(? IN BOOLEAN MODE) > 0) + IFNULL(name REGEXP ?, 0)'
      && $rsx['hit'][1] === ['breaking*', 'bread*', '(?i)(?<![\p{L}\p{N}])the(?![\p{L}\p{N}])'] && $rsx['ord'][0] === '', json_encode($rsx['hit']));
check('… the short and common words are WHOLE words, in words_hit and in in_order: "the" is not in "Theory", "of" not in "Office"',
      preg_match('/' . indexRankWordRe('the') . '/u', 'Theory of Breaking Bread') === 0 && preg_match('/' . indexRankWordRe('of') . '/u', 'Home Office') === 0
      && preg_match('/' . indexRankWordRe('of') . '/u', 'Lord.of.the.Rings') === 1 && preg_match('/' . indexRankWordRe('the') . '/u', 'the_breaking_bread') === 1
      && str_contains(indexRankSql($rwOf('the breaking bread'), false, true)['ord'][1][1], 'the(?![\p{L}\p{N}])'));
check('the all-words WHERE (1.75.1): the MATCH of the countable words AND a REGEXP for each of the others — exactly the rows words_hit gives the top value',
      indexRankAllWords($rwOf('the breaking bread')) === ['MATCH(name) AGAINST(? IN BOOLEAN MODE) AND name REGEXP ?', ['+breaking* +bread*', '(?i)(?<![\p{L}\p{N}])the(?![\p{L}\p{N}])']]
      && indexRankAllWords($rwOf('rick and morty')) === ['MATCH(name) AGAINST(? IN BOOLEAN MODE)', ['+rick* +and* +morty*']]);
$rs = indexRankSql(['w' => ['rick', 'and', 'morty'], 'c' => ['rick', 'and', 'morty']], true, true);
check('words_hit: one MATCH per countable word, the prefix the WHERE searches with',
      $rs['hit'][0] === '(MATCH(name) AGAINST(? IN BOOLEAN MODE) > 0) + (MATCH(name) AGAINST(? IN BOOLEAN MODE) > 0) + (MATCH(name) AGAINST(? IN BOOLEAN MODE) > 0)'
      && $rs['hit'][1] === ['rick*', 'and*', 'morty*'], json_encode($rs['hit']));
check('in_order: the LIKE gate, then the adjacent REGEXP (2), then the in-order one (1) — word starts by lookbehind, not \\b',
      $rs['ord'][0] === 'CASE WHEN name NOT LIKE ? THEN 0 WHEN name REGEXP ? THEN 2 WHEN name REGEXP ? THEN 1 ELSE 0 END'
      && $rs['ord'][1] === ['%rick%and%morty%',
          '(?i)(?<![\p{L}\p{N}])rick[\p{L}\p{N}]*[^\p{L}\p{N}]+and[\p{L}\p{N}]*[^\p{L}\p{N}]+morty',
          '(?i)(?<![\p{L}\p{N}])rick.*(?<![\p{L}\p{N}])and.*(?<![\p{L}\p{N}])morty'], json_encode($rs['ord']));
$rs1 = indexRankSql(['w' => ['the', 'office'], 'c' => ['office']], true, true);
check('… with one countable word there is no words_hit; with no second word, no in_order',
      $rs1['hit'] === ['', []] && $rs1['ord'][0] !== '' && indexRankSql(['w' => ['rick'], 'c' => ['rick']], true, true) === ['hit' => ['', []], 'ord' => ['', []]]);
check('the LIKE gate escapes the LIKE wildcards', likeEscape('50%_off\\') === '50\\%\\_off\\\\');

$rkRows = [
    'r1' => ['Rick and Morty S01', 5, 5000], 'r2' => ['Rick.and.Morty.S02', 9, 3000], 'r3' => ['rick_and_morty_s03', 50, 100],
    'r4' => ['Rick Sanchez and and and', 40, 200], 'r5' => ['Morty Rick and', 7, 9000], 'r6' => ['Rick', 60, 50],
    'o1' => ['The Office UK', 3, 700], 'o2' => ['Home Office Tour', 30, 600], 'p1' => ['Pokémon Movie', 2, 10],
    'l1' => ['ab_cd lik', 11, 1], 'l2' => ['abxcd lik', 12, 2], 'l3' => ['sale 5% off lik', 13, 3], 'l4' => ['sale 50 off lik', 14, 4],
    'd1' => ['decade facade release', 15, 5],
    'rp'  => ['Rick and Morty Rick and Morty Rick and Morty marathon', 1, 77],
    'bb1' => ['The Breaking Bread S01', 4, 400], 'bb2' => ['Breaking Bread Tour', 40, 300], 'bb3' => ['Breaking.Bad.TV.Pack', 80, 200],
    'bb4' => ['Theory of Breaking Bread', 90, 500],
    'u1'  => ['UK TV Show', 6, 600], 'u2' => ['The Late Show UK', 60, 100], 'u3' => ['Show Boat', 70, 50],
];
$labels = [];
$rkIds = [];
$i = 6000;
foreach ($rkRows as $label => [$nm, $seed, $size]) {
    $ins->execute([ch($i), $nm, 5, $seed, 0, null, 'done', date('Y-m-d H:i:s', time() - 7200), $size, 1]);
    $labels[ch($i)] = $label; $rkIds[$label] = ch($i); $i++;
}
$db->prepare("INSERT INTO whitelist (info_hash, name, total_size, files_count, source, created_at, banned, content_status, meta_status, scrape_seeders)
              VALUES (?, 'Rick and Morty S04 whitelist', 4000, 1, 'admin', NOW(), 0, 'none', 'done', 20)")->execute([ch(6100)]);
$labels[ch(6100)] = 'w1'; $rkIds['w1'] = ch(6100);
indexCatalogSync($db, array_values(array_filter($rkIds, fn($h) => $h !== ch(6100))));
$orderOf = static function (array $q, array $cfgOver = []) use ($db, $cfg, $dropCatCaches, $labels): array {
    $dropCatCaches();
    $res = indexSearchCatalogue($db, $cfgOver + $cfg, $q + ['per_page' => 200, 'page' => 1]);
    return array_values(array_filter(array_map(fn($r) => $labels[$r['info_hash']] ?? null, $res['rows'])));
};
$same = static function (string $name, array $got, array $want): void {
    check($name, $got === $want, 'want ' . implode(' ', $want) . ' | got ' . implode(' ', $got));
};

$same('Best match: more words first, then the words in order, then the SEEDERS inside the group that has them all (r2 9, r1 5, the repeating title rp 1 — not first)',
      $orderOf(['search' => 'rick and morty', 'sort' => 'relevance:desc']), ['r2', 'r1', 'rp', 'r5', 'r4', 'r3', 'r6']);
$same('Best match + Size, largest first: the column decides INSIDE the groups — r1 (5000) before r2 (3000), the groups as before',
      $orderOf(['search' => 'rick and morty', 'sort' => 'relevance:desc,size:desc']), ['r1', 'r2', 'rp', 'r5', 'r4', 'r3', 'r6']);
$same('Best match + Size, smallest first: rp (77), r2 (3000), r1 (5000); r3 (reads in order) still before r6 whatever their sizes',
      $orderOf(['search' => 'rick and morty', 'sort' => 'relevance:desc,size:asc']), ['rp', 'r2', 'r1', 'r5', 'r4', 'r3', 'r6']);
$same('Best match + S/L: the seeders decide inside a group — r6 (60 seeders) does not climb over r3, the order test comes first',
      $orderOf(['search' => 'rick and morty', 'sort' => 'relevance:desc,seeders:desc']), ['r2', 'r1', 'rp', 'r5', 'r4', 'r3', 'r6']);
$same('plain search, S/L: grouped by how many words matched (3, then 2, then 1), the seeders inside each group',
      $orderOf(['search' => 'rick and morty', 'sort' => 'seeders:desc']), ['r2', 'r5', 'r1', 'rp', 'r4', 'r6', 'r3']);
$same('plain search, Size: the same groups, the size inside them', $orderOf(['search' => 'rick and morty', 'sort' => 'size:desc']), ['r5', 'r1', 'r2', 'rp', 'r4', 'r3', 'r6']);
$same('with the whitelist beside it: words_hit is one number in both arms, so the whitelist row (3 words, in order, 4000) takes its place among the index rows',
      $orderOf(['search' => 'rick and morty', 'sort' => 'relevance:desc,size:desc', 'include_whitelist' => true]), ['r1', 'w1', 'r2', 'rp', 'r5', 'r4', 'r3', 'r6']);
$same('… and the plain search with it (the whitelist row has 20 seeders)', $orderOf(['search' => 'rick and morty', 'sort' => 'seeders:desc', 'include_whitelist' => true]), ['w1', 'r2', 'r5', 'r1', 'rp', 'r4', 'r6', 'r3']);
$same('… and Best match alone with it: the whitelist row (20) leads the group that has every word by its seeders, across both arms',
      $orderOf(['search' => 'rick and morty', 'sort' => 'relevance:desc', 'include_whitelist' => true]), ['w1', 'r2', 'r1', 'rp', 'r5', 'r4', 'r3', 'r6']);
$same('one word, Best match + Size: the column decides (the score used to stand in front of it and nothing ever got past it)',
      $orderOf(['search' => 'rick', 'sort' => 'relevance:desc,size:desc']), ['r5', 'r1', 'r2', 'r4', 'r3', 'rp', 'r6']);
$same('… ascending', $orderOf(['search' => 'rick', 'sort' => 'relevance:desc,size:asc']), ['r6', 'rp', 'r3', 'r4', 'r2', 'r1', 'r5']);
$same('… S/L: the seeders decide, descending', $orderOf(['search' => 'rick', 'sort' => 'relevance:desc,seeders:desc']), ['r6', 'r3', 'r4', 'r2', 'r5', 'r1', 'rp']);
$same('one word, Best match alone is the plain search: the seeders (the title that repeats "rick" three times is last, it used to be first)',
      $orderOf(['search' => 'rick', 'sort' => 'relevance:desc']), ['r6', 'r3', 'r4', 'r2', 'r5', 'r1', 'rp']);
$same('… and the plain search of one word is what it was', $orderOf(['search' => 'rick', 'sort' => 'seeders:desc']), ['r6', 'r3', 'r4', 'r2', 'r5', 'r1', 'rp']);
$same('"the office", Best match: "the" counts, so The Office UK (both words) comes before Home Office Tour (one)',
      $orderOf(['search' => 'the office', 'sort' => 'relevance:desc']), ['o1', 'o2', 'bb4']);
$same('… with a column: the groups first, then the seeders (Home Office Tour has 30, The Office UK 3)',
      $orderOf(['search' => 'the office', 'sort' => 'relevance:desc,seeders:desc']), ['o1', 'o2', 'bb4']);
$same('… plain: grouped by words now — The Office UK stands above Home Office Tour although the latter has ten times the seeders',
      $orderOf(['search' => 'the office', 'sort' => 'seeders:desc']), ['o1', 'o2', 'bb4']);
$off = ['search_count_common_words' => '0'];
$same('… with search_count_common_words off (1.75.0): "the" does not count — no words_hit (one countable word), the order test only; the plain search is by seeders alone',
      $orderOf(['search' => 'the office', 'sort' => 'seeders:desc'], $off), ['bb4', 'o2', 'o1']);
$same('… and Best match with it off: the order test first, as in 1.75.0', $orderOf(['search' => 'the office', 'sort' => 'relevance:desc'], $off), ['o1', 'bb4', 'o2']);
$bbBest = $orderOf(['search' => 'the breaking bread', 'sort' => 'relevance:desc']);
check('"the breaking bread", Best match: three words (the counted by REGEXP) first, then the two (bb2, bb4 — the relevance orders those), then one',
      ($bbBest[0] ?? '') === 'bb1' && ($bbBest[3] ?? '') === 'bb3' && in_array(array_slice($bbBest, 1, 2), [['bb2', 'bb4'], ['bb4', 'bb2']], true), implode(' ', $bbBest));
$same('… plain, S/L: the groups come first although bb4 has 90 seeders, bb3 80 and bb1 4 — "Theory" does not lift bb4 into the top group',
      $orderOf(['search' => 'the breaking bread', 'sort' => 'seeders:desc']), ['bb1', 'bb4', 'bb2', 'bb3']);
$same('… Best match + Size: groups first too (bb4 500 before bb2 300 inside the two-word group, neither has "the" in order)',
      $orderOf(['search' => 'the breaking bread', 'sort' => 'relevance:desc,size:desc']), ['bb1', 'bb4', 'bb2', 'bb3']);
$same('… with the setting off (1.75.0) "the" does not count: bb1, bb2 and bb4 are one group (two words) and the seeders order them',
      $orderOf(['search' => 'the breaking bread', 'sort' => 'seeders:desc'], $off), ['bb4', 'bb2', 'bb1', 'bb3']);
$same('… and Best match with it off: the order test puts bb1 first inside that group (and 1.75.0\'s prefix "the" puts Theory next)',
      $orderOf(['search' => 'the breaking bread', 'sort' => 'relevance:desc'], $off), ['bb1', 'bb4', 'bb2', 'bb3']);
$same('"uk tv show", Best match: u1 has all three (two of them by REGEXP), u2 two, u3 one',
      $orderOf(['search' => 'uk tv show', 'sort' => 'relevance:desc']), ['u1', 'u2', 'u3']);
$same('… plain, S/L: the groups, not the seeders (u3 70, u2 60, u1 6)', $orderOf(['search' => 'uk tv show', 'sort' => 'seeders:desc']), ['u1', 'u2', 'u3']);
$same('… plain, Size: groups first', $orderOf(['search' => 'uk tv show', 'sort' => 'size:asc']), ['u1', 'u2', 'u3']);
$same('… with the setting off there is one countable word and so no words_hit: the plain search is the seeders (u3, u2, u1)',
      $orderOf(['search' => 'uk tv show', 'sort' => 'seeders:desc'], $off), ['u3', 'u2', 'u1']);
$same('… and Best match with it off: the order test (u1), then the seeders', $orderOf(['search' => 'uk tv show', 'sort' => 'relevance:desc'], $off), ['u1', 'u3', 'u2']);
$ofTv = $orderOf(['search' => 'of tv uk', 'sort' => 'seeders:desc']);
check('"of tv uk": nothing the index can hold, so the names are read for the three words, and none has them all; "the uk" is in The Office UK and The Late Show UK, on and off',
      $ofTv === [] && $orderOf(['search' => 'the uk', 'sort' => 'seeders:desc']) === ['u2', 'o1'] && $orderOf(['search' => 'the uk', 'sort' => 'seeders:desc'], $off) === ['u2', 'o1'], json_encode($ofTv));
$same('"pokemon movie" finds Pokémon Movie (both words match, the order test cannot read the accent: in_order 0, never a lost row)',
      $orderOf(['search' => 'pokemon movie', 'sort' => 'relevance:desc']), ['p1']);
$same('… and "pokémon movie" with the accent too', $orderOf(['search' => 'pokémon movie', 'sort' => 'relevance:desc']), ['p1']);
$same('"rick_and_morty" is not counted by words (InnoDB reads it as one token) and finds the underscore name; order test only',
      $orderOf(['search' => 'rick_and_morty', 'sort' => 'relevance:desc']), ['r3']);
foreach ([true, false] as $hs) {
    $res = indexSearchCatalogue($db, $cfg, ['search' => 'decade', 'sort' => 'seeders:desc', 'hash_search' => $hs]);
    check('"decade" is a word, not a hash prefix (hash_search ' . ($hs ? 'on' : 'off') . ')', in_array($rkIds['d1'], array_column($res['rows'], 'info_hash'), true), (string)count($res['rows']));
}
check('the shared rule: a digit among the characters, or twelve of them, makes a hex term a hash prefix',
      !indexIsHashPrefix('abcdef') && !indexIsHashPrefix('decade') && !indexIsHashPrefix('FACADE') && indexIsHashPrefix('abc123') && indexIsHashPrefix('abcdef012345')
      && indexIsHashPrefix('abcdefabcdef') && !indexIsHashPrefix('abcde') && !indexIsHashPrefix('abcdeg') && indexIsHashPrefix(str_repeat('a', 12)) && !indexIsHashPrefix(str_repeat('a', 41)));
$likeHits = static function (string $term) use ($db, $cfg, $dropCatCaches, $labels): array {
    $dropCatCaches();
    $res = indexSearchCatalogue($db, $cfg, ['search' => $term, 'sort' => 'seeders:desc', 'per_page' => 200]);
    $got = array_values(array_filter(array_map(fn($r) => $labels[$r['info_hash']] ?? null, $res['rows'])));
    sort($got);
    return $got;
};
check('signs alone are looked for as they are typed, not as wildcards: "%%%" and "___" are in no name', $likeHits('%%%') === [] && $likeHits('___') === []);
check('… "5%" is the number five', $likeHits('5%') === ['l3'], json_encode($likeHits('5%')));

final class IdxRecordPdo extends PDO {
    public array $asked = [];
    public PDO $real;
    public function prepare(string $query, array $options = []): PDOStatement|false { $this->asked[] = $query; return $this->real->prepare($query, $options); }
    public function query(string $query, ?int $fetchMode = null, mixed ...$fetchModeArgs): PDOStatement|false { return $this->real->query($query); }
    public function exec(string $statement): int|false { return $this->real->exec($statement); }
}
$rec = (new ReflectionClass(IdxRecordPdo::class))->newInstanceWithoutConstructor();
$rec->real = $db;
$sqlOf = static function (array $q, array $cfgOver = []) use ($rec, $cfg, $dropCatCaches): array {
    $rec->asked = [];
    $dropCatCaches();
    indexSearchCatalogue($rec, $cfgOver + $cfg, $q);
    $asked = array_values(array_filter($rec->asked, static fn(string $s): bool => preg_match('/FROM `(index_hashes|whitelist)` WHERE info_hash IN \([?,]+\) AND /', $s) !== 1));
    return array_map(static fn(string $s): string => preg_replace(['/\s+/', '/LIMIT \d+ OFFSET \d+$/'], [' ', 'LIMIT ? OFFSET ?'], $s), $asked);
};
$best = $sqlOf(['search' => 'quokka', 'sort' => 'relevance:desc'])[0];
$col  = $sqlOf(['search' => 'quokka', 'sort' => 'relevance:desc,size:desc'])[0];
$plain = $sqlOf(['search' => 'quokka', 'sort' => 'size:asc'])[0];
$one = fn(string $s) => !str_contains($s, 'words_hit') && !str_contains($s, 'in_order') && !str_contains($s, 'CASE') && !str_contains($s, 'REGEXP') && substr_count($s, 'MATCH(') === 2;
$plainSeed = $sqlOf(['search' => 'quokka', 'sort' => 'seeders:desc'])[0];
[$e1, $e2, $e3] = ["ORDER BY eff_seeders DESC, info_hash DESC LIMIT ? OFFSET ?", 'ORDER BY total_size DESC, info_hash DESC LIMIT ? OFFSET ?', 'ORDER BY total_size ASC, info_hash ASC LIMIT ? OFFSET ?'];
check("one word: Best match alone is 'eff_seeders DESC, info_hash DESC' (1.75.1: the score of one term is repetition) — no ranking key, no extra MATCH, the plain search's statement word for word",
      $one($best) && str_ends_with($best, $e1) && $best === $plainSeed, $best);
check("one word: Best match + Size is 'total_size DESC, info_hash DESC' — no score in front of the column (1.75.0), no ranking key", $one($col) && str_ends_with($col, $e2), $col);
check("one word: the plain search is the column and the hash as before", $one($plain) && str_ends_with($plain, $e3), $plain);
$q3 = ['search' => 'rick and morty', 'fast_path' => false];
$a = $sqlOf($q3 + ['sort' => 'relevance:desc'])[0];
$b = $sqlOf($q3 + ['sort' => 'relevance:desc,size:desc'])[0];
$c = $sqlOf($q3 + ['sort' => 'seeders:desc'])[0];
check("three words, Best match: words_hit, in_order, the score only below the top group (CASE), seeders, hash",
      str_ends_with($a, "ORDER BY words_hit DESC, in_order DESC, CASE WHEN words_hit = 3 THEN 0 ELSE score END DESC, eff_seeders DESC, info_hash DESC LIMIT ? OFFSET ?"), $a);
check("Best match + Size: words_hit, in_order, size, hash", str_ends_with($b, 'ORDER BY words_hit DESC, in_order DESC, total_size DESC, info_hash DESC LIMIT ? OFFSET ?'), $b);
check("plain: words_hit, then the column and the hash — no in_order", str_ends_with($c, "ORDER BY words_hit DESC, eff_seeders DESC, info_hash DESC LIMIT ? OFFSET ?") && !str_contains($c, 'in_order'), $c);
$s2 = $sqlOf(['search' => 'rick and morty', 'fast_path' => false, 'include_whitelist' => true, 'sort' => 'relevance:desc,size:desc'])[0];
$halves = str_contains($s2, 'a.score, a.words_hit, a.in_order') && str_contains($s2, 'b.score, b.words_hit, b.in_order');
check("two arms: both halves carry words_hit and in_order after the score, the merge sorts by them first",
      $halves && str_ends_with($s2, ') cat ORDER BY words_hit DESC, in_order DESC, total_size DESC, info_hash DESC LIMIT ? OFFSET ?'), $s2);

$qb = ['search' => 'the breaking bread', 'fast_path' => false, 'sort' => 'relevance:desc'];
$sqlOn = $sqlOf($qb)[0];
$sqlOff = $sqlOf($qb, $off)[0];
check("\"the breaking bread\": words_hit counts \"the\" by a REGEXP (one more than in_order's two) and the top group is 3 words; with search_count_common_words off it is the two MATCHes and nothing else, the top group 2",
      substr_count($sqlOn, 'REGEXP') === 3 && substr_count($sqlOn, 'IFNULL(name REGEXP ?, 0)') === 1 && str_contains($sqlOn, 'CASE WHEN words_hit = 3 THEN 0 ELSE score END DESC')
      && substr_count($sqlOff, 'REGEXP') === 2 && !str_contains($sqlOff, 'IFNULL') && str_contains($sqlOff, 'CASE WHEN words_hit = 2 THEN 0 ELSE score END DESC'), $sqlOn . ' ||| ' . $sqlOff);
$qr = ['search' => 'rick and morty', 'sort' => 'relevance:desc'];
check("\"rick and morty\" has no word the index cannot hold: the same statements with the setting on and off", $sqlOf($qr) === $sqlOf($qr, $off) && $sqlOf($qr + ['fast_path' => false]) === $sqlOf($qr + ['fast_path' => false], $off));
$qu = ['search' => 'uk tv show', 'fast_path' => false, 'sort' => 'seeders:desc'];
$uOn = $sqlOf($qu)[0]; $uOff = $sqlOf($qu, $off)[0];
check("\"uk tv show\": two REGEXPs and one MATCH in words_hit, ordered words_hit first; with the setting off one countable word is no words_hit and the plain search's own statement",
      substr_count($uOn, 'IFNULL(name REGEXP ?, 0)') === 2 && str_contains($uOn, "ORDER BY words_hit DESC, eff_seeders DESC, info_hash DESC")
      && !str_contains($uOff, 'words_hit') && !str_contains($uOff, 'REGEXP') && str_contains($uOff, "ORDER BY eff_seeders DESC, info_hash DESC"), $uOn . ' ||| ' . $uOff);
$qf = ['search' => 'the breaking bread', 'sort' => 'relevance:desc', 'page' => 1, 'per_page' => 1];
$f = $sqlOf($qf); $fo = $sqlOf($qf, $off);
check("the all-words query for \"the breaking bread\": one MATCH ('+breaking* +bread*') AND the REGEXP for \"the\", the score the literal 0 (no OR pass at all), ordered in_order, seeders, hash; a full page of it is the answer (and the count)",
      count($f) === 2 && substr_count($f[0], 'MATCH(') === 1 && str_contains($f[0], 'AND name REGEXP ?') && str_contains($f[0], '0 AS score') && !str_contains($f[0], 'words_hit')
      && str_contains($f[0], "ORDER BY in_order DESC, eff_seeders DESC, info_hash DESC LIMIT ? OFFSET ?"), implode(' || ', $f));
check("… with the setting off its WHERE is the MATCH alone",
      count($fo) === 2 && !str_contains($fo[0], 'AND name REGEXP ?') && substr_count($fo[0], 'REGEXP') === 2 && substr_count($fo[0], 'MATCH(') === 1, $fo[0]);

$z = ['zymase', 'xylitol', 'quartzite'];
$zIns = $db->prepare("INSERT INTO index_hashes (info_hash, name, first_seen, last_seen, seen_count, last_seeders, last_leechers, last_completed, grace_until, meta_status, meta_fetched_at, total_size, files_count)
                      VALUES (?, ?, NOW(), NOW(), 1, ?, 0, 0, NOW() + INTERVAL 3 DAY, 'done', NOW() - INTERVAL 2 HOUR, ?, 1)");
$zHashes = []; $zi = 6200;
for ($k = 1; $k <= 60; $k++) { $zIns->execute([ch($zi), "zymase xylitol quartzite A$k", ($k * 7) % 31, $k * 100]); $zHashes[] = ch($zi); $zi++; }
for ($k = 1; $k <= 40; $k++) { $zIns->execute([ch($zi), $z[$k % 3] . ' ' . $z[($k + 1) % 3] . " B$k", ($k * 5) % 29, $k * 90]); $zHashes[] = ch($zi); $zi++; }
for ($k = 1; $k <= 30; $k++) { $zIns->execute([ch($zi), $z[$k % 3] . " C$k", ($k * 3) % 23, $k * 80]); $zHashes[] = ch($zi); $zi++; }
$zIns->execute([ch(6330), 'zymase xylitol quartzite zymase xylitol quartzite zymase xylitol quartzite', 0, 7]); $zHashes[] = ch(6330);
$zIns->execute([ch(6331), 'zymase zymase zymase solo', 1, 8]); $zHashes[] = ch(6331);
$zIns->execute([ch(6332), 'zymase solo', 99, 9]); $zHashes[] = ch(6332);
$zIns->execute([ch(6500), 'Unrelated title', 1, 1]); $zHashes[] = ch(6500);
indexCatalogSync($db, $zHashes);
$wlz = $db->prepare("INSERT INTO whitelist (info_hash, name, total_size, files_count, source, created_at, banned, content_status, meta_status, scrape_seeders)
                     VALUES (?, ?, ?, 1, 'admin', NOW(), 0, 'none', 'done', ?)");
for ($k = 1; $k <= 4; $k++) $wlz->execute([ch(6600 + $k), "zymase xylitol quartzite WL$k", $k * 150, ($k * 11) % 17]);
for ($k = 5; $k <= 7; $k++) $wlz->execute([ch(6600 + $k), "xylitol zymase WL$k", $k * 150, ($k * 11) % 17]);
$db->prepare("INSERT INTO index_files (info_hash, path, size) VALUES (?, 'zymase/xylitol quartzite.mkv', 5), (?, 'zymase xylitol quartzite.mkv', 6), (?, 'zymase/xylitol/quartzite.mkv', 7),
              (?, 'xylitol quartzite zymase.mkv', 8), (?, 'quartzite zymase xylitol.mkv', 9), (?, 'zymase xylitol quartzite.mkv', 10)")
   ->execute([ch(6201), ch(6202), ch(6203), ch(6301), ch(6302), ch(6500)]);
$hashesOf = static fn(array $r): array => array_column($r['rows'], 'info_hash');
$bad = []; $cases = 0; $fastRan = 0; $fullRan = 0;
foreach ([false, true] as $wl) {
    foreach (['relevance:desc', 'relevance:desc,size:desc', 'relevance:desc,seeders:asc', 'seeders:desc', 'size:asc,leechers:desc'] as $sort) {
        foreach ([1, 2, 3, 4] as $page) {
            $q = ['search' => 'zymase xylitol quartzite', 'sort' => $sort, 'include_whitelist' => $wl, 'page' => $page, 'per_page' => 25];
            $dropCatCaches(); $fast = indexSearchCatalogue($db, $cfg, $q);
            $dropCatCaches(); $full = indexSearchCatalogue($db, $cfg, $q + ['fast_path' => false]);
            $cases++;
            if ($hashesOf($fast) !== $hashesOf($full) || $fast['total'] !== $full['total'] || $fast['total_capped'] !== $full['total_capped']) {
                $bad[] = "wl$wl/$sort/p$page: " . count($hashesOf($fast)) . ' vs ' . count($hashesOf($full));
            }
        }
    }
}
check("the all-words fast path answers the page the full query gives — $cases cases (with and without the whitelist, five orders, pages 1-4: full pages from the fast tier and the ones that fall back)",
      $bad === [], implode(' | ', array_slice($bad, 0, 6)));
$bad2 = []; $cases2 = 0;
foreach (['the breaking bread', 'uk tv show', 'rick and morty', 'the office'] as $sq) {
    foreach ([[], $off] as $cfgOver) {
        foreach ([false, true] as $wl) {
            foreach (['relevance:desc', 'relevance:desc,size:desc', 'seeders:desc'] as $sort) {
                foreach ([1, 2] as $pp) {
                    foreach ([1, 2, 3] as $page) {
                        $q = ['search' => $sq, 'sort' => $sort, 'include_whitelist' => $wl, 'page' => $page, 'per_page' => $pp];
                        $dropCatCaches(); $fast = indexSearchCatalogue($db, $cfgOver + $cfg, $q);
                        $dropCatCaches(); $full = indexSearchCatalogue($db, $cfgOver + $cfg, $q + ['fast_path' => false]);
                        $cases2++;
                        if ($hashesOf($fast) !== $hashesOf($full) || $fast['total'] !== $full['total']) {
                            $bad2[] = "$sq/" . ($cfgOver ? 'off' : 'on') . '/' . "wl$wl/$sort/pp$pp/p$page: " . implode(',', array_map(fn($h) => substr($h, -4), $hashesOf($fast))) . ' vs ' . implode(',', array_map(fn($h) => substr($h, -4), $hashesOf($full)));
                        }
                    }
                }
            }
        }
    }
}
check("the all-words fast path is the full query's page for the short and common words too — $cases2 cases (four queries, the setting on and off, the whitelist, three orders, pages of 1 and 2)",
      $bad2 === [], implode(' | ', array_slice($bad2, 0, 5)));
$dropCatCaches();
$r = indexSearchCatalogue($db, $cfg, ['search' => 'zymase xylitol quartzite', 'sort' => 'relevance:desc', 'per_page' => 200, 'fast_path' => false]);
$top = array_slice($r['rows'], 0, 61);
$seeds = array_column($top, 'seeders');
$desc = $seeds; rsort($desc, SORT_NUMERIC);
$allThree = count(array_filter($top, fn($x) => str_starts_with($x['name'], 'zymase xylitol quartzite'))) === 61;
check("Best match: the group that has every word is ordered by the seeders — the title that repeats all three (0 seeders, the highest fulltext score) is not first, it is among the last",
      $allThree && $seeds === $desc && $top[0]['info_hash'] !== ch(6330) && (int)$top[0]['seeders'] === 30, implode(',', $seeds));
$hs = $hashesOf($r);
check("Best match: below the top group the score still orders — 'zymase zymase zymase solo' (1 seeder) before 'zymase solo' (99), one word each",
      array_search(ch(6331), $hs, true) !== false && array_search(ch(6331), $hs, true) < array_search(ch(6332), $hs, true), json_encode([array_search(ch(6331), $hs, true), array_search(ch(6332), $hs, true)]));
$dropCatCaches();
$p = indexSearchCatalogue($db, $cfg, ['search' => 'zymase xylitol quartzite', 'sort' => 'seeders:desc', 'per_page' => 200, 'fast_path' => false]);
$hp = $hashesOf($p);
check("the plain search: the same two names the other way — the seeders order a group (99 before 1)",
      array_search(ch(6332), $hp, true) !== false && array_search(ch(6332), $hp, true) < array_search(ch(6331), $hp, true));
$s = $sqlOf(['search' => 'zymase xylitol quartzite', 'sort' => 'relevance:desc', 'page' => 1, 'per_page' => 25]);
check("page 1 of a tier of 60 is answered by the all-words query alone (and the count)",
      count($s) === 2 && !str_contains($s[0], 'words_hit') && str_contains($s[0], 'in_order') && !str_contains($s[0], 'UNION'), implode(' || ', $s));
$s = $sqlOf(['search' => 'zymase xylitol quartzite', 'sort' => 'relevance:desc', 'page' => 3, 'per_page' => 25]);
check("page 3 reaches past the tier (60 rows): the all-words query comes back short and the full query follows",
      count($s) >= 2 && !str_contains($s[0], 'words_hit') && str_contains($s[1], 'words_hit'), implode(' || ', array_map(fn($x) => substr($x, 0, 80), $s)));
$s = $sqlOf(['search' => 'zymase xylitol quartzite', 'sort' => 'seeders:desc', 'page' => 1, 'per_page' => 25]);
check("the plain search has the shortcut too — its all-words query carries no ranking key at all",
      count($s) === 2 && !str_contains($s[0], 'words_hit') && !str_contains($s[0], 'in_order'), $s[0]);
$s = $sqlOf(['search' => 'rick_and_morty', 'sort' => 'relevance:desc', 'page' => 1, 'per_page' => 25]);
check("a query the counts cannot agree with (rick_and_morty) has no shortcut and no words_hit — today's WHERE",
      !str_contains($s[0], 'words_hit') && substr_count($s[0], 'MATCH(') === 2 && str_contains($s[0], 'in_order'), $s[0]);
foreach ([false, true] as $wl) {
    foreach (['relevance:desc', 'relevance:desc,size:desc', 'seeders:desc'] as $sort) {
        $dropCatCaches();
        $r = indexSearchCatalogue($db, $cfg, ['search' => 'zymase xylitol quartzite', 'sort' => $sort, 'search_files' => 1, 'include_whitelist' => $wl, 'per_page' => 200]);
        $hs = $hashesOf($r);
        $dup = array_keys(array_filter(array_count_values($hs), fn($c) => $c > 1));
        $pos = array_search(ch(6500), $hs, true);
        $both = array_intersect([ch(6201), ch(6202), ch(6301), ch(6302)], $hs);
        check(($wl ? 'with' : 'without') . ' the whitelist, ' . $sort . ': search in file names — no hash twice, a name-and-file hit once, the file-only torrent last',
              $dup === [] && count($both) === 4 && $pos === count($hs) - 1, 'dup ' . json_encode($dup) . ' pos ' . json_encode($pos) . ' of ' . count($hs));
    }
}
$dropCatCaches();
$wm = indexSearchCatalogue($db, $cfg, ['search' => 'zymase xylitol quartzite', 'sort' => 'size:asc', 'include_whitelist' => true, 'per_page' => 200]);
$wmSrc = array_column($wm['rows'], 'src', 'info_hash');
$firstWl = array_search(ch(6601), array_column($wm['rows'], 'info_hash'), true);
$lastAll = max(array_keys(array_filter(array_column($wm['rows'], 'name'), fn($nm) => str_starts_with($nm, 'zymase xylitol quartzite'))));
$firstTwo = min(array_keys(array_filter(array_column($wm['rows'], 'name'), fn($nm) => !str_starts_with($nm, 'zymase xylitol quartzite'))));
check('the whitelist merge: whitelist rows with all three words are inside the three-word group, before the first two-word row',
      ($wmSrc[ch(6601)] ?? '') === 'whitelist' && $firstWl !== false && $firstWl <= $lastAll && $lastAll < $firstTwo, "wl at $firstWl, last three-word row $lastAll, first fewer-word row $firstTwo");
} finally {
    $cleanup();
}
check('cleanup: nothing of this run is left', (int)$db->query("SELECT COUNT(*) FROM index_hashes WHERE info_hash LIKE '" . CT . "%'")->fetchColumn() === 0
      && (int)$db->query("SELECT COUNT(*) FROM index_catalog WHERE info_hash LIKE '" . CT . "%'")->fetchColumn() === 0);

$db->prepare("INSERT INTO index_hashes (info_hash, name, last_seen, last_seeders, meta_status) VALUES (?, 'Quolbex Fixture 1080p WEB-DL', NOW(), 3, 'done')")->execute([str_repeat('d1', 20)]);
testCatalogue($db);
$wh = str_repeat('d4', 20);
$db->prepare("INSERT INTO whitelist (info_hash, name, source, created_at, meta_status) VALUES (?, 'Quolbex Fixture listed', 'admin', NOW(), 'done')")->execute([$wh]);
$sc = ['index_search_include_whitelist' => '1'] + $cfg;
$all = indexSearchCatalogue($db, $sc, ['search' => 'Quolbex', 'include_whitelist' => true, 'per_page' => 25, 'page' => 1]);
$only = indexSearchCatalogue($db, $sc, ['search' => 'Quolbex', 'include_whitelist' => true, 'wl_only' => true, 'per_page' => 25, 'page' => 1]);
$names = fn($r) => array_column($r['rows'] ?? [], 'name');
check('search: only whitelisted torrents when asked', in_array('Quolbex Fixture 1080p WEB-DL', $names($all), true) && in_array('Quolbex Fixture listed', $names($all), true)
      && $names($only) === ['Quolbex Fixture listed'] && (int)$only['total'] === 1, json_encode([$names($all), $names($only)]));

finish();
