<?php
require_once __DIR__ . '/_lib.php';
$root = dirname(__DIR__);
$db = getDb();
$cfg = getSettings($db);
ensureSchema($db, $cfg);
$cfg = ['facts_source' => 'desc_name', 'index_block_words' => 'forbiddenword'] + getSettings($db, true);
$GLOBALS['cfg'] = $cfg;
langInit([], 'en');
$tables = ['index_hashes', 'index_catalog', 'index_files', 'name_facts', 'index_blocked', 'whitelist', 'whitelist_files', 'desc_facts', 'hash_content'];
$empty = static function () use ($db, $tables, $root): void {
    foreach ($tables as $t) $db->exec("DELETE FROM `$t`");
    foreach (glob("$root/config/index_*cache.json") ?: [] as $f) @unlink($f);
};
$empty();
$put = static function (string $hash, string $name, int $seeders = 1, string $file = '') use ($db): string {
    $db->prepare("INSERT INTO index_hashes (info_hash, name, last_seen, last_seeders, meta_status, total_size, files_count) VALUES (?, ?, NOW(), ?, 'done', 100, 1)")->execute([$hash, $name, $seeders]);
    if ($file !== '') $db->prepare('INSERT INTO index_files (info_hash, path, size) VALUES (?, ?, 5)')->execute([$hash, $file]);
    return $hash;
};
$h = static fn(int $i): string => sprintf('%040x', $i + 0xabc000);
$fill = static function () use ($db): void { @unlink(indexStateFile()); do { $w = indexCatalogWalk($db, 5.0); } while (!$w['passed']); };
$names = static fn(array $r): array => array_column($r['rows'], 'name');
$ask = static fn(array $q): array => indexSearchCatalogue($db, $cfg, $q + ['sort' => 'relevance:desc']);

$wanted = ['ac dc' => 'AC DC Back in Black 1980 FLAC', 'ac/dc' => 'AC DC Back in Black 1980 FLAC', 'u.s.' => 'U.S. Marshals 1998', 'f1 gp' => 'F1 GP Monza', 'uk tv' => 'UK TV Show',
           'c++' => 'C++ Primer', 'the who' => 'The Who Tommy', '7 z' => 'Archive 7-Z tools'];
$i = 0;
foreach (array_unique($wanted) as $name) $put($h(++$i), $name);
foreach (['Acting Decline movie', 'Theory of Whole Numbers', 'Vitamin C guide', 'Formula One 2020', 'Marshals', 'UKTV'] as $name) $put($h(++$i), $name, 50);
$fill();
foreach ($wanted as $search => $name) $got[$search] = [$names($ask(['search' => $search])), $names(indexListSelect($db, $cfg, ['search' => $search]))];
$wrong = array_filter($wanted, fn($name, $search) => $got[$search] !== [[$name], [$name]], ARRAY_FILTER_USE_BOTH);
check('a name of short words is found by them, and nothing else is: in the search and in the panel', $wrong === [], json_encode(array_intersect_key($got, $wrong)));
check('typed the other way round it is found too', $names($ask(['search' => 'dc ac'])) === [$wanted['ac dc']]);
$many = indexSearchCatalogue($db, ['search_count_common_words' => '0'] + $cfg, ['search' => 'the who']);
check('… whatever the setting of common words says', $names($many) === ['The Who Tommy']);

final class StoppedPdo extends PDO {
    public array $asked = [];
    public function __construct(private int $code) {}
    public function prepare(string $query, array $options = []): PDOStatement|false {
        $this->asked[] = $query;
        $e = new PDOException('stopped');
        $e->errorInfo = ['HY000', $this->code, 'stopped'];
        throw $e;
    }
}
$stopped = static function (int $code) use ($cfg): array {
    $db = new StoppedPdo($code);
    try { indexSearchCatalogue($db, $cfg, ['search' => 'marshals']); $what = 'nothing'; } catch (\Throwable $e) { $what = get_class($e); }
    return [$what, count($db->asked)];
};
check('out of time inside the fulltext index (188) is out of time, and no slower search follows', $stopped(188) === ['IndexSearchTimeout', 1], json_encode($stopped(188)));
check('more matches than the database may collect (128) is "too many", and no slower search follows', $stopped(128) === ['IndexSearchTooBroad', 1], json_encode($stopped(128)));
check('anything else is an error, not a reason to read every name', $stopped(1064) === ['PDOException', 1], json_encode($stopped(1064)));
$db->exec('ALTER TABLE index_catalog DROP INDEX ft_cat_name');
check('only without a fulltext index are the names read instead', $names($ask(['search' => 'marshals'])) === ['Marshals', 'U.S. Marshals 1998'] && $names(indexListSelect($db, $cfg, ['search' => 'formula one'])) === ['Formula One 2020']);
$db->exec('ALTER TABLE index_catalog ADD FULLTEXT KEY ft_cat_name (name)');

$t = microtime(true);
try { indexAsk($db, 'SELECT SLEEP(5)', [], $t + 0.5); $what = 'nothing'; } catch (\Throwable $e) { $what = get_class($e); }
check('one statement may take what is left of the search and no more', $what === 'IndexSearchTimeout' && microtime(true) - $t < 3, $what . ' ' . round(microtime(true) - $t, 1));
try { $ask(['search' => 'marshals', 'until' => microtime(true) - 1]); $what = 'nothing'; } catch (\Throwable $e) { $what = get_class($e); }
check('… and when nothing is left nothing is asked', $what === 'IndexSearchTimeout', $what);
check('the limit of the connection is as it was', (float)$db->query('SELECT @@SESSION.max_statement_time')->fetchColumn() === 0.0);

$empty();
$put($h(1), 'Holiday pictures', 5, 'album/zebra lion.jpg');
$put($h(2), 'Zebra documentary', 9, 'video.mkv');
$put($h(3), 'Another album', 1, 'album/zebra alone.jpg');
$fill();
$files = static fn(string $search, array $more = []): array => indexSearchCatalogue($db, $cfg, $more + ['search' => $search, 'search_files' => true, 'sort' => 'seeders:desc']);
$r = $files('zebra');
check('a file name finds its torrent, and the search says that it looked', $names($r) === ['Zebra documentary', 'Holiday pictures', 'Another album'] && $r['files'] === 'ok', json_encode($r));
check('more words narrow it: a path has to have them all', $names($files('zebra lion')) === ['Zebra documentary', 'Holiday pictures'], json_encode($names($files('zebra lion'))));
$r = $files('mkv 1080p');
check('words that nearly every file has are not looked for, and the search says so', $r['rows'] === [] && $r['files'] === 'skipped', json_encode($r));
check('… nor are short ones', $files('c++')['files'] === 'skipped' && $files('a b')['files'] === 'skipped');
check('a search without the file names says nothing about them', $ask(['search' => 'zebra'])['files'] === null);
$other = static fn(int $wait): array => (static function () use ($root, $wait): array {
    $p = proc_open([PHP_BINARY, '-r', 'require $argv[1] . "/config/database.php"; echo (int)getDb()->query("SELECT GET_LOCK(CONCAT(\'tracker_files:\', MD5(DATABASE())), ' . $wait . ')")->fetchColumn(), "\n"; fgets(STDIN);', $root], [['pipe', 'r'], ['pipe', 'w'], STDERR], $pipes);
    return [$p, $pipes, trim((string)fgets($pipes[1]))];
})();
$leave = static function (array $o): void { foreach ($o[1] as $pipe) fclose($pipe); proc_close($o[0]); };
$reader = $other(0);
$t = microtime(true);
$r = $files('zebra');
check('while somebody else searches the files, the names answer alone', $r['files'] === 'busy' && $names($r) === ['Zebra documentary'] && microtime(true) - $t < 6, json_encode([$r['files'], $names($r)]));
$leave($reader);
check('when the other one is done the files are searched again', $files('zebra')['files'] === 'ok');
$reader = $other(0);
check('… and this search has let go of its place', $reader[2] === '1', $reader[2]);
$leave($reader);
$log = tempnam(sys_get_temp_dir(), 'log');
ini_set('error_log', $log);
$db->exec('ALTER TABLE index_files DROP INDEX ft_if_path');
$r = $files('zebra');
$db->exec('ALTER TABLE index_files ADD FULLTEXT KEY ft_if_path (path)');
check('when the files cannot be searched the names still answer, the search says so and the log says why', $r['files'] === 'failed' && $names($r) === ['Zebra documentary']
      && str_contains((string)file_get_contents($log), 'file names, zebra'), json_encode($r) . file_get_contents($log));
ini_restore('error_log');
@unlink($log);
$db->exec("INSERT INTO index_files (info_hash, path, size) SELECT LPAD(HEX(seq), 40, '0'), CONCAT('okapi ', seq), 1 FROM seq_1_to_" . (INDEX_FILE_MATCH_CAP + 5));
$r = $files('okapi');
check('more torrents than it may take: the search says that this is a part', $r['files'] === 'capped');

final class CountingPdo extends PDO {
    public int $files = 0;
    public int $all = 0;
    public PDO $real;
    public function __construct() {}
    public function prepare(string $query, array $options = []): PDOStatement|false { $this->all++; if (str_contains($query, 'FROM index_files')) $this->files++; return $this->real->prepare($query, $options); }
    public function query(string $query, ?int $fetchMode = null, mixed ...$more): PDOStatement|false { $this->all++; return $this->real->query($query); }
    public function exec(string $statement): int|false { return $this->real->exec($statement); }
}
$counting = new CountingPdo();
$counting->real = $db;
$db->exec("DELETE FROM index_files WHERE path LIKE 'okapi%'");
$r = factsSortedSearch($counting, $cfg, ['search' => 'zebra', 'search_files' => true, 'sort_all' => 0], 'imdb', false, true, true);
check('a sort that asks for the names several times asks for the files once', $counting->files === 1 && $r['files'] === 'ok' && count($r['rows']) === 3, json_encode([$counting->files, $r]));

$empty();
$db->exec("INSERT INTO index_hashes (info_hash, name, last_seen, last_seeders, meta_status) SELECT LPAD(HEX(seq), 40, '0'), CONCAT('Gibbon episode ', seq), NOW(), seq % 90, 'done' FROM seq_1_to_2600");
$put($h(1), 'Gibbon The Movie 1999 1080p', 1);
$put($h(2), 'Gibbon Returns 2015 1080p', 1);
$put($h(3), 'Gibbon Begins 2015 1080p', 7);
$fill();
factsNameStore($db, $db->query("SELECT info_hash, name FROM index_catalog WHERE name NOT LIKE '%episode%'")->fetchAll(PDO::FETCH_ASSOC));
$counting->all = 0;
$year = static fn(bool $asc, array $more = []): array => factsSortedSearch($counting, $cfg, $more + ['search' => 'gibbon', 'per_page' => 25], 'year', $asc, true, true);
$r = $year(false);
check('by the year, the newest first and the seeders inside a year, then the names without one: a full page from a few statements',
      array_slice($names($r), 0, 3) === ['Gibbon Begins 2015 1080p', 'Gibbon Returns 2015 1080p', 'Gibbon The Movie 1999 1080p'] && count($r['rows']) === 25 && $counting->all < 12 && empty($r['sort_limited']), json_encode([$counting->all, array_slice($names($r), 0, 4)]));
check('… the oldest first the same way', array_slice($names($year(true)), 0, 3) === ['Gibbon The Movie 1999 1080p', 'Gibbon Begins 2015 1080p', 'Gibbon Returns 2015 1080p']);
check('… and page after page every torrent comes once', count(array_unique(array_merge(...array_map(fn($p) => array_column($year(false, ['page' => $p, 'per_page' => 200])['rows'], 'info_hash'), range(1, 14))))) === 2603);
$r = factsSortedSearch($db, $cfg, ['search' => '', 'per_page' => 25] + factsEngineFilters($db, $cfg, factsRequest(['year' => '2015..2015']), true, true), 'year', false, true, true);
check('a filter without words sorts by the year as well', count($r['rows']) === 2 && $r['total'] === 2, json_encode($names($r)));
$r = factsSortedSearch($db, $cfg, ['search' => 'gibbon', 'per_page' => 25], 'filmweb', false, true, true);
check('an order that nothing is known in still gives a page', count($r['rows']) === 25);

foreach ([true, false] as $wl) {
    foreach ([PHP_INT_MAX, 1000000, 106] as $page) {
        $r = indexSearchCatalogue($db, $cfg, ['search' => '', 'page' => $page, 'include_whitelist' => $wl, 'sort' => 'seeders:desc']);
        $past[] = $r['rows'] === [] && $r['total'] === 2603;
    }
    $last[] = count(indexSearchCatalogue($db, $cfg, ['search' => '', 'page' => 105, 'include_whitelist' => $wl, 'sort' => 'seeders:desc'])['rows']);
}
check('a page past the end is empty, however big its number', !in_array(false, $past, true), json_encode($past));
$r = indexListSelect($db, $cfg, ['page' => PHP_INT_MAX]);
check('… in the panel too', $r['rows'] === []);
check('the last page is what is left', $last === [3, 3], json_encode($last));
$empty();
for ($k = 1; $k <= 60; $k++) $put($h($k), "Marmot part $k", $k);
$fill();
$db->prepare('DELETE FROM index_hashes WHERE info_hash = ?')->execute([$h(60)]);
$r = [$ask(['search' => 'marmot', 'per_page' => 25]), $ask(['search' => 'marmot', 'per_page' => 25, 'include_whitelist' => true])];
check('a torrent that has just gone does not take the other pages with it', $r[0]['pages'] === 3 && $r[1]['pages'] === 3 && $r[0]['total'] >= 59 && count($r[0]['rows']) === 24, json_encode([$r[0]['total'], $r[1]['total'], count($r[0]['rows'])]));

$empty();
$put($h(1), 'A forbiddenword title');
$put($h(2), 'A title like any other');
$fill();
$title = static fn(): array => $names($ask(['search' => 'title']));
check('a hidden name is not found', $title() === ['A title like any other'], json_encode($title()));
$rowsOf = [['info_hash' => $h(1), 'name' => 'A forbiddenword title'], ['info_hash' => $h(2), 'name' => 'A title like any other']];
check('… and known by its words when the list has forgotten it', array_keys(indexHiddenRows($db, $cfg, $rowsOf)) === [$h(1)] && $db->exec('DELETE FROM index_blocked') === 1 && array_keys(indexHiddenRows($db, $cfg, $rowsOf)) === [$h(1)]);
$fill();
indexBlockedAction($db, $cfg, 'allow', [$h(1)]);
check('… until the panel allows it', indexHiddenRows($db, $cfg, $rowsOf) === [] && count($title()) === 2, json_encode($title()));
check('… or hiding is switched off', indexHiddenRows($db, ['index_block_on' => '0'] + $cfg, $rowsOf) === []);

$wl = $db->prepare("INSERT INTO whitelist (info_hash, name, source, created_at, meta_status, review_status, probe_status) VALUES (?, ?, 'api', NOW(), 'done', ?, ?)");
foreach ([[11, 'Partner title waiting', 'pending', 'none'], [12, 'Partner title refused', 'rejected', 'none'], [13, 'Partner title approved', 'approved', 'none'], [14, 'Member title failed', 'none', 'failed'], [15, 'Member title served', 'none', 'passed']] as [$k, $name, $review, $probe]) $wl->execute([$h($k), $name, $review, $probe]);
$put($h(12), 'Partner title refused');
$fill();
$served = $names($ask(['search' => 'partner member', 'include_whitelist' => true]));
sort($served);
check('of the whitelist only what the tracker serves is shown; a refused one the network knows stays as a torrent of the network',
      $served === ['Member title served', 'Partner title approved', 'Partner title refused'], json_encode($served));
$scrape = tempnam(sys_get_temp_dir(), 'scrape');
$one = static fn(int $k): string => '20:' . hex2bin($h($k)) . 'd8:completei9e10:downloadedi0e10:incompletei1ee';
file_put_contents($scrape, 'd5:filesd' . $one(12) . $one(13) . 'ee');
indexPoll($db, ['index_enabled' => '1'] + $cfg, static fn(): array => ['file' => $scrape, 'gzip' => false]);
@unlink($scrape);
$left = $db->query('SELECT info_hash FROM index_hashes')->fetchAll(PDO::FETCH_COLUMN);
check('… and reading the tracker does not take it away', in_array($h(12), $left, true) && !in_array($h(13), $left, true), json_encode($left));

$empty();
$wl->execute([$h(21), 'Tapir film 1080p x264', 'none', 'none']);
$wl->execute([$h(22), 'Tapir film 720p x264', 'none', 'none']);
factsNameStore($db, $db->query('SELECT info_hash, name FROM whitelist')->fetchAll(PDO::FETCH_ASSOC));
[$where, $values] = factsListFilters($db, $cfg, factsRequest(['notags' => 'q:1080p']), 'COALESCE(scrape_seeders, 0)', 'whitelist');
$st = $db->prepare('SELECT name FROM whitelist WHERE ' . implode(' AND ', $where));
$st->execute($values);
check('leaving a tag out leaves the others', $st->fetchAll(PDO::FETCH_COLUMN) === ['Tapir film 720p x264']);

$empty();
@unlink(indexStateFile());
finish();
