<?php
require_once __DIR__ . '/_lib.php';
[$db, $cfg] = testStart();
$cfg['search_count_common_words'] = '1';

$h = fn(int $i): string => 'ce1100' . str_repeat('0', 33) . $i;
$mine = fn(array $rows): array => array_values(array_map(fn($r) => (int)substr($r['info_hash'], -1),
    array_filter($rows, fn($r) => str_starts_with($r['info_hash'], 'ce1100'))));
$fixture = [
    1 => ['Dr Qorvex S01 1080p', 5, 30],
    2 => ['Dr.Qorvex.S02.720p', 9, 20],
    3 => ['Qorvexian Drama S01', 50, 10],
    4 => ['Qorvex Show', 70, 5],
    5 => ['Dr Who Qorvex Edition', 7, 1],
];
$ins = $db->prepare("INSERT INTO index_hashes (info_hash, name, first_seen, last_seen, last_seeders, meta_status) VALUES (?, ?, NOW() - INTERVAL ? MINUTE, NOW() - INTERVAL ? MINUTE, ?, 'done')");
$cat = $db->prepare("INSERT INTO index_catalog (info_hash, name, eff_seeders, last_seen) VALUES (?, ?, ?, NOW() - INTERVAL ? MINUTE)");
foreach ($fixture as $i => [$name, $seeders, $age]) {
    $ins->execute([$h($i), $name, $age, $age, $seeders]);
    $cat->execute([$h($i), $name, $seeders, $age]);
}

$r = indexListSelect($db, $cfg, ['search' => 'dr qorvex', 'sort' => 'seeders:desc', 'per_page' => 50]);
check('a name search of several words finds the names with every word — "dr" as a whole word, so not "Drama" — by the seeders',
      $mine($r['rows']) === [2, 5, 1], json_encode($mine($r['rows'])));
$r = indexListSelect($db, $cfg, ['search' => 'qorvex', 'sort' => 'seeders:desc', 'per_page' => 50]);
check('… one word is the prefix search it always was', $mine($r['rows']) === [4, 3, 2, 5, 1], json_encode($mine($r['rows'])));

$aw = indexRankAllWords(indexRankWords('dr qorvex', true));
$clause = ['(' . $aw[0] . ')', $aw[1]];
$hits = indexListCatalogHits($db, [$clause, ['name LIKE ?', ['%dr qorvex%']]], 50);
$got = $hits ? array_values(array_filter($hits[0], fn($x) => str_starts_with($x, 'ce1100'))) : null;
sort($got);
check('the catalogue gives the matches of the same rule, with the clause that answered', $got === [$h(1), $h(2), $h(5)] && $hits[1] === $clause,
      json_encode($hits));

[$total, $rows] = indexListByHashes($db, [], [], [$h(1), $h(2), $h(3), $h(5)], 'first_seen DESC, info_hash DESC', 2, 0);
check('… which are then sorted by any column of the index, a page at a time, the total counted', $total === 4 && $mine($rows) === [5, 3],
      json_encode([$total, $mine($rows)]));
[$total, $rows] = indexListByHashes($db, ['last_seeders >= ?'], ['6'], [$h(1), $h(2), $h(3), $h(5)], 'last_seeders DESC, info_hash DESC', 10, 0);
check('… with the filters of the page', $total === 3 && $mine($rows) === [3, 2, 5], json_encode([$total, $mine($rows)]));
check('… and nothing matched is an empty page', indexListByHashes($db, [], [], [], 'first_seen DESC', 10, 0) === [0, []]);

$rows = indexListFromCatalog($db, $clause, 'eff_seeders', true, 10, 0);
check('over the cap, the catalogue sorts by the seeders the public search counts', $mine($rows) === [2, 5, 1], json_encode($mine($rows)));

$slow = new class extends PDO {
    public int $calls = 0;
    public function __construct() {}
    public function prepare(string $query, array $options = []): PDOStatement|false {
        $this->calls++;
        $e = new PDOException('Query execution was interrupted (max_statement_time exceeded)');
        $e->errorInfo = ['70100', 1969, 'Query execution was interrupted (max_statement_time exceeded)'];
        throw $e;
    }
};
try { indexListCatalogHits($slow, [$clause, ['name LIKE ?', ['%x%']]], 5); $out = 'nothing'; }
catch (IndexSearchTimeout $e) { $out = 'timeout'; }
catch (\Throwable $e) { $out = get_class($e); }
check('a catalogue search the database stopped for time is a timeout, and the slower LIKE is not tried after it', $out === 'timeout' && $slow->calls === 1,
      $out . ' ' . $slow->calls);

setSettings($db, ['index_enabled' => '1']);
foreach (['index_hashes (info_hash, name, last_seen, last_seeders, meta_status)' => "'done'", 'index_catalog (info_hash, name, last_seen, eff_seeders)' => null] as $into => $more) {
    $db->exec("INSERT INTO $into SELECT SHA1(CONCAT('broad', seq)), CONCAT('Broadword ', seq), NOW() - INTERVAL seq SECOND, seq" . ($more ? ", $more" : '') . ' FROM seq_1_to_' . (INDEX_LIST_CATALOG_CAP + 5));
}
$ask = static fn(string $sort): array => testRoute('admin/fetch_index', ['panel' => true, 'get' => ['search' => 'broadword', 'sort' => $sort]]);
$newest = $ask('last:desc');
check('a word found in more torrents than are sorted by hand is still listed by the columns of the catalogue', $newest['code'] === 200 && array_slice(array_column($newest['json']['rows'] ?? [], 'name'), 0, 3) === ['Broadword 1', 'Broadword 2', 'Broadword 3'], json_encode(array_column($newest['json']['rows'] ?? [], 'name')));
$other = $ask('first:desc');
check('… and by another one it is refused at once, with the number', $other['code'] === 422 && ($other['json']['code'] ?? '') === 'too_broad' && str_contains((string)$other['json']['error'], langNumber(INDEX_LIST_CATALOG_CAP)), $other['text']);

finish();
