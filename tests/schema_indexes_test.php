<?php
require_once __DIR__ . '/_lib.php';
$db = getDb();
if (!testDatabaseName((string)$db->query('SELECT DATABASE()')->fetchColumn())) stopSuite(2, 'not a test database');
$cfg = getSettings($db);
ensureSchema($db, $cfg);
langInit([], 'en');

$spare = function () use ($db): array {
    $all = [];
    foreach ($db->query("SELECT TABLE_NAME t, INDEX_NAME i, MIN(NON_UNIQUE) plain, GROUP_CONCAT(COLUMN_NAME ORDER BY SEQ_IN_INDEX) c FROM information_schema.STATISTICS
                          WHERE TABLE_SCHEMA = DATABASE() AND INDEX_TYPE = 'BTREE' GROUP BY t, i")->fetchAll(PDO::FETCH_ASSOC) as $r) $all[$r['t']][$r['i']] = [$r['c'] . ',', (int)$r['plain'] === 1];
    $out = [];
    foreach ($all as $t => $indexes) foreach ($indexes as $i => [$c, $plain]) foreach ($indexes as $other => [$more]) {
        if ($plain && $i !== $other && str_starts_with($more, $c) && !($more === $c && isset($out["$t.$other"]))) $out["$t.$i"] = true;
    }
    return array_keys($out);
};
check('no index is the beginning of another one of its table', $spare() === [], implode(', ', $spare()));

foreach (['index_polls' => ['idx_ipoll_ts', 'ts'], 'wl_content_edits' => ['idx_edits_hc', 'hash_content_id'], 'hash_votes' => ['idx_votes_hash', 'info_hash'], 'user_identities' => ['idx_ident_user', 'user_id'],
          'index_hashes' => ['idx_index_seeders', 'last_seeders'], 'shouts' => ['idx_shouts_edited_by', 'edited_by, edited_at']] as $table => [$index, $on]) $db->exec("ALTER TABLE `$table` ADD KEY `$index` ($on)");
$db->exec('ALTER TABLE hash_votes DROP INDEX idx_votes_voter, ADD KEY idx_votes_voter (voter_type, voter_key, created_at)');
$db->exec("ALTER TABLE desc_facts MODIFY info_hash CHAR(40) CHARACTER SET ascii NOT NULL");
$db->exec("ALTER TABLE shouts ADD COLUMN ip_bucket VARCHAR(45) DEFAULT NULL");
$db->exec("INSERT INTO shouts (body, ip_bucket) VALUES ('hello', '192.0.2.7')");
$db->exec("INSERT INTO desc_facts (info_hash, tags) VALUES ('" . str_repeat('ab', 20) . "', ',q:1080p,')");
$old = $spare();
$asked = fn(): string => implode("\n", array_map(fn($s) => is_array($s) ? $s[0] : $s, array_filter(trackerSchemaGuardedStatements($db), fn($s) => preg_match('/^ALTER TABLE/', is_array($s) ? $s[0] : $s) === 1)));
schemaHeavyAllowed(false);
schemaDeferHeavy(null, true);
check('a page does not touch the big table, and says that it waits', !str_contains($asked(), 'idx_index_seeders') && str_contains(implode(' ', schemaDeferHeavy()), 'DROP INDEX `idx_index_seeders`'), $asked());
schemaHeavyAllowed(true);
check('the janitor drops the index with the site working', str_contains($asked(), 'DROP INDEX `idx_index_seeders`, ALGORITHM=INPLACE, LOCK=NONE'), $asked());
schemaApplyGuarded($db);
check('after the upgrade the five spare ones are gone, and nothing is asked for again', count($old) === 5 && $spare() === [] && $asked() === '', implode(', ', $old) . ' | ' . implode(', ', $spare()) . ' | ' . $asked());
check('… the votes have the order their list is read in', schemaIndexExists($db, 'hash_votes', 'idx_votes_voter', 'updated_at') && !schemaIndexExists($db, 'hash_votes', 'idx_votes_voter', 'created_at'));
check('… nobody\'s address is left beside what they wrote, and the words are', !schemaColumnExists($db, 'shouts', 'ip_bucket') && $db->query("SELECT body FROM shouts WHERE body = 'hello'")->fetchColumn() === 'hello');
check('… and the features read from a description keep theirs', $db->query("SELECT tags FROM desc_facts WHERE info_hash = '" . str_repeat('ab', 20) . "'")->fetchColumn() === ',q:1080p,'
      && schemaColumnCollation($db, 'desc_facts', 'info_hash') === schemaColumnCollation($db, 'index_hashes', 'info_hash'));

$release = fn(int $v) => setSetting($db, 'schema_version', (string)$v);
$db->exec("ALTER TABLE user_blocks ADD COLUMN note VARCHAR(200) NOT NULL DEFAULT ''");
$db->exec('ALTER TABLE antispam_state ADD COLUMN next_at INT UNSIGNED NOT NULL DEFAULT 0');
$release(122);
check('a column that has just been left stays for one release, so that the release before can come back', $asked() === '', $asked());
$release(123);
schemaApplyGuarded($db);
check('… and the next upgrade takes it away', !schemaColumnExists($db, 'user_blocks', 'note') && !schemaColumnExists($db, 'antispam_state', 'next_at') && $asked() === '', $asked());
$release(TRACKER_SCHEMA_VERSION);

$db->exec('DELETE FROM index_hashes');
$put = $db->prepare("INSERT INTO index_hashes (info_hash, name, first_seen, last_seen, last_seeders, meta_status, meta_fetched_at) VALUES (?, ?, NOW(), NOW() - INTERVAL ? MINUTE, ?, ?, NOW())");
$db->beginTransaction();
for ($i = 0; $i < 6000; $i++) $put->execute([sha1("s$i"), "Torrent $i", $i % 700, $i % 12, $i % 3 ? 'done' : 'none']);
$db->commit();
testCatalogue($db);
$db->query('ANALYZE TABLE index_hashes, index_catalog')->fetchAll();
final class Asked extends PDOStatement {
    public static array $sql = [];
    protected function __construct() {}
    public function execute(?array $params = null): bool {
        $ok = parent::execute($params);
        ob_start(); $this->debugDumpParams(); $said = (string)ob_get_clean();
        self::$sql[] = preg_match('/^(?:Sent )?SQL: \[\d+\] (.*?)\nParams:/sm', substr($said, (int)strpos($said, 'Sent SQL') ?: 0), $m) ? $m[1] : '';
        return $ok;
    }
}
$db->setAttribute(PDO::ATTR_EMULATE_PREPARES, true);
$db->setAttribute(PDO::ATTR_STATEMENT_CLASS, [Asked::class, []]);
$plan = function (callable $list, string $table = 'index_hashes') use ($db): string {
    Asked::$sql = [];
    $list();
    $sql = array_values(array_filter(Asked::$sql, fn($q) => str_contains($q, 'ORDER BY') && str_contains(str_replace('`', '', $q), "FROM $table")));
    $q = preg_replace('/^\s*SET STATEMENT .*? FOR /is', '', (string)end($sql));
    foreach ($db->query("EXPLAIN $q")->fetchAll(PDO::FETCH_ASSOC) as $r) if ($r['table'] === $table) return $r['key'] . (str_contains((string)$r['Extra'], 'filesort') ? ' + filesort' : '');
    return '?';
};
$list = fn(array $q) => fn() => indexListSelect($db, $cfg, $q);
$got = [$plan($list(['sort' => 'seeders:desc'])), $plan($list(['sort' => 'seeders:asc'])), $plan($list(['sort' => 'seeders:desc', 'meta' => 'none'])), $plan($list(['sort' => 'seeders:desc,last:desc'])),
        $plan(fn() => indexSearchCatalogue($db, $cfg, ['search' => '', 'sort' => 'seeders:desc']), 'index_catalog')];
check('a list by seeders walks an index, on the panel and in the search', $got === ['idx_index_seed_seen', 'idx_index_seed_seen', 'idx_index_meta_seed', 'idx_index_seed_seen', 'idx_cat_seed'], json_encode($got));
$pages = [];
for ($p = 1; $p <= 4; $p++) $pages = array_merge($pages, array_column(indexListSelect($db, $cfg, ['sort' => 'seeders:desc', 'per_page' => 50, 'page' => $p])['rows'], 'info_hash'));
$want = $db->query("SELECT info_hash FROM index_hashes ORDER BY last_seeders DESC, last_seen DESC, info_hash DESC LIMIT 200")->fetchAll(PDO::FETCH_COLUMN);
check('… its pages follow one another without a gap or a repeat, those seen last first', $pages === $want);

$wl = $db->prepare("INSERT INTO whitelist (info_hash, name, source, ip, ip_bucket, scrape_seeders, scraped_at) VALUES (?, ?, 'admin', '', '', ?, NOW() - INTERVAL ? MINUTE)");
for ($i = 0; $i < 40; $i++) $wl->execute([sha1("w$i"), "Listed $i", 11 - intdiv($i, 20), $i * 7]);
$both = [];
for ($p = 1; $p <= 12; $p++) $both = array_merge($both, array_column(indexSearchCatalogue($db, $cfg, ['search' => '', 'sort' => 'seeders:desc', 'include_whitelist' => true, 'per_page' => 25, 'page' => $p])['rows'], 'info_hash'));
$want = $db->query("SELECT info_hash FROM (SELECT info_hash, last_seeders s FROM index_hashes WHERE meta_status = 'done' UNION ALL SELECT info_hash, scrape_seeders FROM whitelist WHERE name LIKE 'Listed %') x
                     ORDER BY s DESC, info_hash DESC LIMIT 300")->fetchAll(PDO::FETCH_COLUMN);
check('… also where the whitelist is mixed in', $both === $want, count($both) . ' ' . count(array_unique($both)) . ' ' . count(array_diff_assoc($both, $want)));
$db->exec("DELETE FROM whitelist WHERE name LIKE 'Listed %'");
$db->exec('DELETE FROM index_hashes');
testCatalogue($db);
finish();
