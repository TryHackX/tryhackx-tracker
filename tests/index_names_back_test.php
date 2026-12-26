<?php
require_once __DIR__ . '/_lib.php';
$root = dirname(__DIR__);
$db = getDb();
setSettings($db, ['index_enabled' => '1', 'index_max_rows' => '1000000', 'index_source_url' => 'http://127.0.0.1:9/scrape']);
$cfg = getSettings($db, true);
$one = static fn(string $sql): string => (string)$db->query($sql)->fetchColumn();
$hash = static fn(int $n): string => sha1("torrent $n");
$many = IDX_CATALOG_CHUNK + 1200;
$state = static fn(): ?string => indexStateRead()['names_back_from'];
$janitor = static fn(string ...$more): string => (string)shell_exec(implode(' ', array_map('escapeshellarg', [PHP_BINARY, "$root/tools/janitor.php", ...$more])) . ' 2>&1');

foreach (array_chunk(range(1, $many), 1000) as $part) {
    $db->exec('INSERT INTO index_hashes (info_hash, name, meta_status, meta_fetched_at, total_size, files_count, last_seeders, last_seen) VALUES '
        . implode(',', array_map(static fn(int $n): string => "('{$hash($n)}', 'A name $n', 'done', NOW(), " . ($n * 1000) . ', 3, ' . ($n % 50) . ', NOW())', $part)));
}
$db->exec("INSERT INTO hash_tags (info_hash, tag, created_at) VALUES ('{$hash(1)}', 'x:by-hand', NOW()), ('{$hash(2)}', 'x:by-hand', NOW())");
indexCatalogTick($db);
check('the catalogue holds every name', $one('SELECT COUNT(*) FROM index_catalog') === (string)$many, $one('SELECT COUNT(*) FROM index_catalog'));
check('on an ordinary day nothing is done', indexNamesFromCatalog($db, $cfg) === false && $state() === null);

$light = static function () use ($db): void { $db->exec('TRUNCATE TABLE index_hashes'); $db->exec('TRUNCATE TABLE index_files'); };
$light();
check('a run that has no time puts back a part and says there is more', indexNamesFromCatalog($db, $cfg, 0.0) === true && $one('SELECT COUNT(*) FROM index_hashes') === (string)IDX_CATALOG_CHUNK && $state() !== null);
check('meanwhile the slow jobs leave the index alone', str_contains($janitor('--heavy'), 'the index waits') && $one('SELECT COUNT(*) FROM index_catalog') === (string)$many);
$out = $janitor();
check('the next minute finishes it', $one('SELECT COUNT(*) FROM index_hashes') === (string)$many && $state() === null, $out);
check('with name, size, the number of files and seeders', $one("SELECT CONCAT_WS('|', name, total_size, files_count, last_seeders, meta_status) FROM index_hashes WHERE info_hash = '{$hash(77)}'") === 'A name 77|77000|3|27|done');
check('… and safe from the clean-up for the days set in Settings', (int)$one("SELECT MIN(DATEDIFF(protected_until, NOW())) FROM index_hashes") >= indexProtectDays($cfg) - 1);

$light();
indexStateUpdate(static function (array &$s): bool { $s['catalog_cursor'] = ''; return true; });
setSettings($db, ['facts_ticked_at' => '0']);
for ($i = 0; $i < 3; $i++) $janitor();
$janitor('--heavy');
check('after some minutes of the usual jobs no name is gone', $one('SELECT COUNT(*) FROM index_catalog') === (string)$many && $one("SELECT COUNT(*) FROM index_hashes WHERE name LIKE 'A name %'") === (string)$many);
check('… nor a tag somebody gave by hand', $one("SELECT COUNT(*) FROM hash_tags WHERE tag = 'x:by-hand'") === '2');

$light();
$db->exec('TRUNCATE TABLE index_catalog');
check('an index that is empty altogether stays so', indexNamesFromCatalog($db, $cfg) === false && $state() === null);
finish();
