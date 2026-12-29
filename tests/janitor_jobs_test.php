<?php
require_once __DIR__ . '/_lib.php';
$root = dirname(__DIR__);
require_once $root . '/includes/health.php';
$db = getDb();
$start = static fn(string ...$args) => proc_open([PHP_BINARY, "$root/tools/janitor.php", ...$args], [1 => ['file', "$root/config/janitor_out.txt", 'w'], 2 => ['file', "$root/config/janitor_err.txt", 'w']], $pipes, $root);
$run = static function (string ...$args) use ($start, $root): array {
    $code = proc_close($start(...$args));
    return [$code, (string)file_get_contents("$root/config/janitor_out.txt"), (string)file_get_contents("$root/config/janitor_err.txt")];
};
$has = static fn(string $text, string ...$parts): bool => array_filter($parts, static fn($p) => !str_contains($text, $p)) === [];
setSettings($db, ['users_enabled' => '1', 'shout_enabled' => '1', 'tracker_mode' => 'blacklist']);

check('before its first run the panel is told that nothing runs in the background', count(jobsProblems()) === 1, json_encode(jobsProblems()));
[$code, $out, $err] = $run('-v');
check('a run in which all is well ends with 0 and no complaint', $code === 0 && jobsProblems() === [] && $has($out, '[users]', '[retention]', '[shout]', 'mode='), $code . ' ' . $err . $out);
check('… one that is long ago does not', count(jobsProblems(time() + 299)) === 0 && count(jobsProblems(time() + 400)) === 1);

$db->exec('RENAME TABLE images TO images_away');
$codes = [];
for ($i = 0; $i < 3; $i++) {
    [$codes[], $out, $err] = $run('-v');
    if ($i === 1) check('twice in a row may be a passing trouble', jobsProblems() === [], json_encode(jobsProblems()));
}
check('a job that fails does not stop the others, and the exit code tells of it', $codes === [1, 1, 1] && $has($out, '[users]', '[retention]', '[shout]', '[bulkmail]', 'mode='), json_encode($codes) . $out);
check('… three times in a row the panel and the health report name it', $has(implode(' ', jobsProblems()), 'thumbnails', 'images'), json_encode(jobsProblems()));
$health = healthReport($db, ['tracker_mode' => 'blacklist'] + getSettings($db, true));
check('… as a warning, not as a failure', $health['status'] === 'warn' && $has(implode(' ', $health['body']['problems']), 'thumbnails'), json_encode($health['body']['problems']));
$db->exec('RENAME TABLE images_away TO images');
[$code, $out, $err] = $run('-v');
check('… and it is forgotten when it works again', $code === 0 && jobsProblems() === [], $code . ' ' . $err);

$t = time();
@unlink(jobsStateFile());
for ($i = 0; $i < 3; $i++) {
    jobRun('tags', static function (): void { throw new RuntimeException('no such table'); });
    jobsStateSave('tick', $t + $i * 600);
    jobRun('users', static fn() => null);
    jobsStateSave('tick', $t + $i * 600 + 60);
}
check('a job run every ten minutes is counted from one of its runs to the next', (jobsStateRead()['tick']['failed']['tags']['times'] ?? 0) === 3, json_encode(jobsStateRead()));
@unlink(jobsStateFile());

$gid = (int)$db->query("SELECT id FROM user_groups WHERE slug = 'premium'")->fetchColumn();
$db->exec("INSERT INTO users (username, pass_hash) SELECT CONCAT('ending', seq), 'x' FROM seq_1_to_300");
$db->exec("INSERT INTO user_group_members (user_id, group_id, granted_at, expires_at) SELECT id, $gid, NOW() - INTERVAL 1 DAY, NOW() + INTERVAL 1 DAY FROM users WHERE username LIKE 'ending%'");
$procs = [$start(), $start('-v'), $start()];
$codes = array_map('proc_close', $procs);
$told = (int)$db->query("SELECT COUNT(*) FROM user_notifications n JOIN users u ON u.id = n.user_id WHERE u.username LIKE 'ending%'")->fetchColumn();
check('three runs at the same moment warn each member once', $told === 300 && $codes === [0, 0, 0], $told . ' ' . json_encode($codes));

$version = static fn(): int => (int)$db->query("SELECT `value` FROM settings WHERE `key` = 'schema_version'")->fetchColumn();
$keys = count(array_unique(array_column($db->query('SHOW INDEX FROM index_hashes')->fetchAll(), 'Key_name')));
$extra = [];
for ($i = $keys - 1; $i < 64; $i++) $extra[] = "x$i";
$db->exec('ALTER TABLE index_hashes DROP KEY idx_index_seen, ' . implode(', ', array_map(static fn($k) => "ADD KEY `$k` (peak_seeders)", $extra)));
$db->exec("UPDATE settings SET `value` = '" . (TRACKER_SCHEMA_VERSION - 1) . "' WHERE `key` = 'schema_version'");
$runs = [];
for ($i = 0; $i < 3; $i++) { [$code, $out] = $run(); $runs[] = [$code, schemaRetryState()['heavy_tries'], str_contains($out, '[schema] still')]; }
check('it is tried once and then waits, while the other jobs of each minute run', $runs === [[1, 1, true], [0, 1, false], [0, 1, false]] && jobsStateRead()['tick']['at'] >= time() - 30, json_encode($runs));
$told = implode(' ', upkeepProblems(getSettings($db, true)));
check('… the panel says why', $has($told, (string)TRACKER_SCHEMA_VERSION, 'Too many keys'), $told);
$db->exec('ALTER TABLE index_hashes ' . implode(', ', array_map(static fn($k) => "DROP KEY `$k`", $extra)));
$run('--heavy');
check('the timer still keeps to the pause', $version() === TRACKER_SCHEMA_VERSION - 1);
[$code, $out] = $run('--migrate');
check('a person does not have to wait: --migrate finishes the upgrade', $code === 0 && $version() === TRACKER_SCHEMA_VERSION && str_contains($out, '-> ' . TRACKER_SCHEMA_VERSION) && upkeepProblems(getSettings($db, true)) === [], $code . $out . json_encode(upkeepProblems(getSettings($db, true))));
$db->exec('ALTER TABLE index_hashes DROP KEY idx_index_seen');
$db->exec("UPDATE settings SET `value` = '" . (TRACKER_SCHEMA_VERSION - 1) . "' WHERE `key` = 'schema_version'");
$run();
check('left to itself the slow half of the same minute does it', $version() === TRACKER_SCHEMA_VERSION);

finish();
