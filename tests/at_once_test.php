<?php
require_once __DIR__ . '/_lib.php';
$db = getDb();
setSettings($db, ['users_enabled' => '1', 'index_enabled' => '1', 'index_search_enabled' => '1', 'fav_enabled' => '1', 'lists_enabled' => '1', 'pm_enabled' => '1', 'antispam_enabled' => '0',
                  'recaptcha_enabled' => '0', 'default_language' => 'en', 'fav_max_per_user' => '10', 'lists_max_per_user' => '2', 'lists_max_items' => '10', 'saved_search_max' => '2', 'pm_max_per_day' => '2']);
$cfg = getSettings($db, true);
$db->prepare('UPDATE user_groups SET permissions = ?')->execute([json_encode(array_fill_keys(preg_grep('/^panel\./', array_keys(userPermissionList()), PREG_GREP_INVERT), true))]);
$ann = testAccount('ao_ann');
$bob = testAccount('ao_bob', ['pm_who' => 'all']);
$count = static fn(string $sql, mixed ...$with): int => (static function () use ($db, $sql, $with): int { $st = $db->prepare($sql); $st->execute($with); return (int)$st->fetchColumn(); })();
$hash = static fn(int $n): string => sha1("at once $n");
$put = $db->prepare("INSERT INTO index_hashes (info_hash, name, meta_status) VALUES (?, ?, 'done')");
for ($n = 0; $n < 12; $n++) $put->execute([$hash($n), "Torrent $n"]);

$db->prepare("INSERT INTO user_lists (user_id, name, slug) VALUES (?, 'First', 'first')")->execute([$ann]);
$list = (int)$db->lastInsertId();
for ($n = 0; $n < 9; $n++) {
    $db->prepare('INSERT INTO user_favourites (user_id, info_hash) VALUES (?, ?)')->execute([$ann, $hash($n)]);
    $db->prepare('INSERT INTO user_list_items (list_id, info_hash) VALUES (?, ?)')->execute([$list, $hash($n)]);
}
$db->prepare("INSERT INTO saved_searches (user_id, query, mark) VALUES (?, 'search=matrix', ?)")->execute([$ann, sha1('search=matrix')]);
$first = testRoute('user_messages', ['as' => $ann, 'body' => ['op' => 'send', 'to' => 'ao_bob', 'body' => 'The first of today']]);
check('there is something to race for', !empty($first['json']['success']), json_encode($first));

foreach ([
    ['favourites', 'user_favourites WHERE user_id = ?', $ann, 10, 'user_favourites', ['op' => 'add', 'hash' => $hash(10)], ['op' => 'add', 'hash' => $hash(11)]],
    ['torrents in a list', 'user_list_items WHERE list_id = ?', $list, 10, 'user_list_items', ['op' => 'add', 'list' => $list, 'text' => $hash(10)], ['op' => 'add', 'list' => $list, 'text' => $hash(11)]],
    ['lists', 'user_lists WHERE user_id = ?', $ann, 2, 'user_lists', ['op' => 'create', 'name' => 'Second'], ['op' => 'create', 'name' => 'Third']],
    ['saved searches', 'saved_searches WHERE user_id = ?', $ann, 2, 'saved_searches', ['op' => 'add', 'query' => 'search=solaris'], ['op' => 'add', 'query' => 'search=stalker']],
    ['messages in a day', 'user_messages WHERE sender_id = ?', $ann, 2, 'user_messages', ['op' => 'send', 'to' => 'ao_bob', 'body' => 'Second'], ['op' => 'send', 'to' => 'ao_bob', 'body' => 'Third']],
] as [$what, $rows, $of, $max, $endpoint, $one, $two]) {
    $db->beginTransaction();
    $db->prepare("SELECT * FROM $rows FOR UPDATE")->execute([$of]);
    $runs = [testRouteStart($endpoint, ['as' => $ann, 'body' => $one]), testRouteStart($endpoint, ['as' => $ann, 'body' => $two])];
    $stuck = "SELECT COUNT(*) FROM information_schema.PROCESSLIST WHERE DB = DATABASE() AND ID <> CONNECTION_ID() AND TIME_MS > 200 AND INFO REGEXP '^INSERT|FOR UPDATE$'";
    for ($i = 0; $i < 400 && ($waiting = $count($stuck)) < 2; $i++) usleep(50000);
    $db->commit();
    $codes = array_column(array_map('testRouteEnd', $runs), 'code');
    sort($codes);
    $have = $count("SELECT COUNT(*) FROM $rows", $of);
    check("$what: of two at once for the last place one gets it, and the other one an answer", $waiting === 2 && $have === $max && $codes[0] === 200 && $codes[1] < 500, json_encode([$waiting, $have, $codes]));
}

$path = (string)$cfg['blacklist_path'];
file_put_contents($path, $hash(0) . "\n");
$before = $count('SELECT COUNT(*) FROM banned_hashes');
withBlacklistLock($path, static function () use ($path, $hash, $count, $before, &$runs): void {
    $had = (string)file_get_contents($path);
    $runs = [testRouteStart('admin/banned_add', ['panel' => true, 'body' => ['input' => $hash(1)]]), testRouteStart('admin/banned_add', ['panel' => true, 'body' => ['input' => $hash(2)]])];
    for ($i = 0; $i < 800 && $count('SELECT COUNT(*) FROM banned_hashes') < $before + 2; $i++) usleep(25000);
    for ($i = 0; $i < 20 && file_get_contents($path) === $had; $i++) usleep(50000);
    file_put_contents($path, $had . $hash(3) . "\n");
});
array_map('testRouteEnd', $runs);
$in = array_map('trim', (array)file($path));
check('blocks written while somebody else writes the file wait their turn, and none is lost', !array_diff(array_map($hash, [0, 1, 2, 3]), $in), json_encode($in));

$db->prepare("INSERT INTO banned_hashes (info_hash, reason) VALUES (?, 'x')")->execute([$hash(4)]);
withBlacklistLock($path, static function () use ($path, $hash, &$run): void {
    $had = (string)file_get_contents($path);
    $run = proc_open([PHP_BINARY, '-r', 'require "includes/bootstrap.php"; siteLoad(); echo scheduleSyncBansToBlacklist(getDb(), getSettings(getDb()))["added"];'], [1 => ['pipe', 'w']], $pipes, dirname(__DIR__));
    for ($i = 0; $i < 60 && file_get_contents($path) === $had; $i++) usleep(50000);
    file_put_contents($path, $had . $hash(5) . "\n");
    $run = [$run, $pipes[1]];
});
$added = stream_get_contents($run[1]);
proc_close($run[0]);
$in = array_map('trim', (array)file($path));
check('… nor when the blocks of the database are put into it before a change of the mode', $added === '1' && !array_diff(array_map($hash, [0, 1, 2, 3, 4, 5]), $in), json_encode([$added, $in]));

$file = loginAttemptsFile();
recordLoginFailure('198.51.100.21', $cfg);
$lock = fopen($file . '.lock', 'c');
flock($lock, LOCK_EX);
$run = testRouteStart('admin/login', ['ip' => '198.51.100.21', 'body' => ['username' => (string)getenv('SMOKE_ADMIN_USER'), 'password' => (string)getenv('SMOKE_ADMIN_PASS')]]);
$had = (string)file_get_contents($file);
for ($i = 0; $i < 60 && file_get_contents($file) === $had; $i++) usleep(50000);
file_put_contents($file, json_encode(json_decode($had, true) + [ipBucket('198.51.100.22') => [time()]]));
flock($lock, LOCK_UN);
fclose($lock);
$in = testRouteEnd($run);
$left = array_keys((array)json_decode((string)file_get_contents($file), true));
check('a sign-in that worked forgets its own failures and not the one written meanwhile', $in['code'] === 200 && $left === [ipBucket('198.51.100.22')], json_encode([$in['code'], $in['text'], $left]));

$asked = ['get' => ['hash' => $hash(5)], 'cfg' => ['rate_limit_block_check' => '1', 'transparency_enabled' => '1'], 'ip' => '198.51.100.7'];
$file = rateLimitFile('block_check');
$free = testRoute('check_block', ['ip' => '198.51.100.8'] + $asked);
check('a limit keeps its count in a file', $free['code'] === 200 && str_contains((string)@file_get_contents($file), '198.51.100.8'), json_encode($free));
$lock = fopen($file . '.lock', 'c');
flock($lock, LOCK_EX);
$run = testRouteStart('check_block', $asked);
$had = (string)file_get_contents($file);
for ($i = 0; $i < 30 && file_get_contents($file) === $had; $i++) usleep(50000);
file_put_contents($file, str_replace('198.51.100.8', '198.51.100.7', $had));
flock($lock, LOCK_UN);
fclose($lock);
$late = testRouteEnd($run);
check('… and whoever asks meanwhile is counted with the others', $late['code'] === 429, json_encode($late));

$answer = testRoute('admin/user_update', ['panel' => true, 'body' => ['id' => $bob, 'status' => 'banned', 'email' => 'ao_ann@example.org', 'password' => 'Zolty-Rower-3!']]);
$row = $db->query("SELECT status, email, pass_hash FROM users WHERE id = $bob")->fetch(PDO::FETCH_ASSOC);
check('a change of an account whose address is taken changes nothing in it', $answer['code'] === 400 && $row['status'] === 'active' && $row['email'] === 'ao_bob@example.org', json_encode([$answer, $row['status'], $row['email']]));

$rules = moderationRules($db);
$saved = null;
try {
    moderationRulesSave($db, [['id' => 0, 'warnings' => 2, 'window_days' => 30, 'action' => 'mute', 'duration_days' => 3, 'enabled' => 1],
                              ['id' => 0, 'warnings' => 3, 'window_days' => 30, 'action' => str_repeat('x', 300), 'duration_days' => 3, 'enabled' => 1]], true);
} catch (Throwable $e) { $saved = $e->getMessage(); }
check('rules of which the database refuses one stay as they were', $saved !== null && moderationRules($db) === $rules, json_encode([$saved, moderationRules($db)]));

$db->prepare("INSERT INTO reports (name, representative, company, email, objectTitle, link, infoHash, magnet_link, ip) VALUES ('Ann', 'self', '', 'ao_x@example.org', 'A title', '', ?, '', '127.0.0.1')")->execute([$hash(6)]);
$report = (int)$db->lastInsertId();
$db->prepare("INSERT INTO appeals (report_id, infoHash, name, email, message, appeal_type, status, ip) VALUES (?, ?, 'Ann', '', 'please', 'unblock', 'pending', '127.0.0.1')")->execute([$report, $hash(6)]);
$db->exec("CREATE TRIGGER ao_keep BEFORE DELETE ON reports FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'kept'");
$answer = testRoute('admin/delete_permanently', ['panel' => true, 'body' => ['id' => $report, 'password' => (string)getenv('SMOKE_ADMIN_PASS')]]);
$db->exec('DROP TRIGGER ao_keep');
check('a report that cannot be deleted keeps its appeals', $answer['code'] === 500 && $count('SELECT COUNT(*) FROM appeals WHERE report_id = ?', $report) === 1, json_encode($answer));

finish();
