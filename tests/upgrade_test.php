<?php
require_once __DIR__ . '/_lib.php';
$root = dirname(__DIR__);
define('TRACKER_SCHEMA_FORCE_HEAVY', 1);
define('TRACKER_SCHEMA_RETRY_MARKER', $root . '/config/upgrade_test.marker');
ini_set('error_log', PHP_OS_FAMILY === 'Windows' ? 'NUL' : '/dev/null');

final class BreakingDb extends PDO {
    public int $at = 0;
    public string $marker = '';
    private int $seen = -1;
    public function arm(string $marker, int $at): void { [$this->marker, $this->at, $this->seen] = [$marker, $at, -1]; }
    public function step(string $sql, array $args = []): void {
        if (($args[0] ?? null) === $this->marker) { $this->seen = 0; return; }
        if ($this->seen < 0 || !preg_match('/^\s*(INSERT|UPDATE|DELETE|REPLACE)/i', $sql)) return;
        if (++$this->seen === $this->at) throw new PDOException('Lock wait timeout exceeded; try restarting transaction');
    }
    public function broke(): bool { return $this->seen >= $this->at; }
    public function exec(string $statement): int|false { $this->step($statement); return parent::exec($statement); }
}
final class BreakingStatement extends PDOStatement {
    protected function __construct(private BreakingDb $db) {}
    public function execute(?array $params = null): bool { $this->db->step($this->queryString, $params ?? []); return parent::execute($params); }
}

$live = getDb();
$name = $live->query('SELECT DATABASE()')->fetchColumn() . '_upgrade';
$host = 'mysql:host=127.0.0.1;port=' . $live->query('SELECT @@port')->fetchColumn() . ';charset=utf8mb4';
$user = (string)getenv('TRACKER_DB_USER') ?: 'root';
$live->exec("CREATE DATABASE `$name` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
register_shutdown_function(static function () use ($live, $name): void { $live->exec("DROP DATABASE IF EXISTS `$name`"); schemaRetryClear(); });
$db = new BreakingDb("$host;dbname=$name", $user, (string)getenv('TRACKER_DB_PASS'), [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]);
$db->setAttribute(PDO::ATTR_STATEMENT_CLASS, [BreakingStatement::class, [$db]]);
$db->exec('CREATE TABLE settings (`key` VARCHAR(64) NOT NULL PRIMARY KEY, `value` TEXT, updated_at DATETIME DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP) ENGINE=InnoDB');

$one = static fn(string $sql) => $db->query($sql)->fetchColumn();
$version = static fn(): int => (int)$one("SELECT `value` FROM settings WHERE `key` = 'schema_version'");
$upgrade = static function (int $from) use ($db): void {
    $db->exec("INSERT INTO settings (`key`, `value`) VALUES ('schema_version', '$from') ON DUPLICATE KEY UPDATE `value` = '$from'");
    $cfg = getSettings($db, true);
    ensureSchema($db, $cfg);
};
$rights = static function () use ($db): array {
    $out = [];
    foreach ($db->query('SELECT slug, permissions FROM user_groups ORDER BY slug')->fetchAll() as $g) {
        $p = array_keys(array_filter(json_decode((string)$g['permissions'], true) ?: []));
        sort($p);
        $out[$g['slug']] = $p;
    }
    $out['members'] = $db->query('SELECT u.username, g.slug FROM user_group_members m JOIN users u ON u.id = m.user_id JOIN user_groups g ON g.id = m.group_id ORDER BY 1, 2')->fetchAll(PDO::FETCH_NUM);
    return $out;
};

$upgrade(0);
check('an empty database comes up to the current schema', $version() === TRACKER_SCHEMA_VERSION, (string)$version());
check('… with the tags and their categories, whoever asked for the upgrade',
      (int)$one('SELECT COUNT(*) FROM tags') === count(TAGS_BASE) && (int)$one('SELECT COUNT(*) FROM tag_categories') === count(array_unique(array_merge(array_values(TAGS_CAT_SYSTEM), array_keys(TAGS_CAT_START)))),
      $one('SELECT COUNT(*) FROM tags') . ' / ' . $one('SELECT COUNT(*) FROM tag_categories'));

$db->exec("INSERT INTO users (username, email, pass_hash, email_verified) VALUES ('kept', 'kept@example.org', 'x', 1), ('plain', NULL, 'x', 0)");
$db->exec("INSERT INTO user_group_members (user_id, group_id) SELECT u.id, g.id FROM users u JOIN user_groups g ON g.slug = 'member'");
$db->exec("DELETE FROM user_groups WHERE slug = 'verified'");
$db->exec("DELETE FROM settings WHERE `key` IN ('schema_once_v116_verified_group', 'schema_once_v117_index_browse')");
$db->exec("UPDATE user_groups SET permissions = '" . json_encode(array_fill_keys(['index.view', 'index.files', 'favourites.use', 'comment.post', 'pm.send'], true)) . "' WHERE slug = 'member'");
$kept = [];
foreach (['settings', 'user_groups', 'user_group_members'] as $t) $kept[$t] = $db->query("SELECT * FROM `$t`")->fetchAll();
$back = static function () use ($db, $kept): void {
    foreach (array_reverse(array_keys($kept)) as $t) $db->exec("DELETE FROM `$t`");
    foreach ($kept as $t => $rows) {
        $put = $db->prepare("INSERT INTO `$t` (`" . implode('`, `', array_keys($rows[0])) . '`) VALUES (' . implode(', ', array_fill(0, count($rows[0]), '?')) . ')');
        foreach ($rows as $r) $put->execute(array_values($r));
    }
};
$before = $rights();
$upgrade(115);
$good = $rights();
check('without trouble the step gives the confirmed account its group and takes the rest from plain members',
      in_array(['kept', 'verified'], $good['members'], true) && !in_array(['plain', 'verified'], $good['members'], true) && !in_array('pm.send', $good['member'], true) && in_array('pm.send', $good['verified'], true),
      json_encode($good));
foreach ([1, 2, 3, 4, 5] as $n) {
    $back();
    schemaRetryClear();
    $db->arm('schema_once_v116_verified_group', $n);
    $upgrade(115);
    $broke = $db->broke();
    $stood = [$rights() === $before, $version(), schemaRetryState()['error']];
    $db->arm('', 0);
    $upgrade($version());
    check("an error at write $n of the step leaves everything as it was, says why, and the next run ends as if nothing had happened",
          $broke && $stood[0] && $stood[1] === 115 && str_contains((string)$stood[2], 'Lock wait timeout') && $rights() === $good && $version() === TRACKER_SCHEMA_VERSION,
          json_encode([$broke, $stood, $version()]));
}
check('a finished upgrade forgets the error', schemaProblem(getSettings($db, true)) === null && schemaRetryState()['error'] === null);

$db->exec('DROP TABLE name_facts');
$db->exec("CREATE TABLE name_facts (info_hash CHAR(40) NOT NULL PRIMARY KEY, tags VARCHAR(255) NOT NULL DEFAULT '', year SMALLINT UNSIGNED DEFAULT NULL) ENGINE=InnoDB");
$upgrade(105);
$keys = array_unique(array_column($db->query('SHOW INDEX FROM name_facts')->fetchAll(), 'Key_name'));
check('an upgrade from 1.84.0 ends with the index by year', in_array('idx_nf_year', $keys, true) && $version() === TRACKER_SCHEMA_VERSION, json_encode(array_values($keys)));

$db->exec('SET SESSION max_statement_time = 7');
$upgrade(TRACKER_SCHEMA_VERSION - 1);
check('the limit of the connection is what it was', (float)$one('SELECT @@SESSION.max_statement_time') === 7.0);

$db->exec("INSERT INTO settings (`key`, `value`) VALUES ('index_fetched_backfilled_at', '1'), ('captcha_pts_login_fail', '2')");
$db->exec("DELETE FROM settings WHERE `key` = 'schema_once_v121_unread_settings'");
$upgrade(TRACKER_SCHEMA_VERSION - 1);
check('settings nothing reads any more go with it', (int)$one("SELECT COUNT(*) FROM settings WHERE `key` IN ('index_fetched_backfilled_at', 'captcha_pts_login_fail')") === 0);

schemaRetryClear();
$t = 1800000000;
$waits = [];
for ($i = 0; $i < 4; $i++) { schemaRetryPause($t, 'no room', true); $waits[] = schemaRetryState()['heavy_until'] - $t; }
check('a rebuild that failed waits 5 minutes, then half an hour, then 6 hours each time', $waits === [300, 1800, 21600, 21600], json_encode($waits));
check('… while a page tries again after a minute', schemaRetryPaused($t + 59) && !schemaRetryPaused($t + 60) && schemaRetryPaused($t + 21599, true));

finish();
