<?php
require_once __DIR__ . '/_lib.php';
$db = getDb();
if (!testDatabaseName((string)$db->query('SELECT DATABASE()')->fetchColumn())) stopSuite(2, 'not a test database');
$cfg = getSettings($db);
ensureSchema($db, $cfg);
langInit([], 'en');
$cfg = ['net_lists_enabled' => '1', 'net_limit_trusted' => '203.0.113.5', 'net_limit_blocked' => ''];
$quiet = function () use ($db): void {
    static $s = 10;
    $db->exec('UPDATE ip_lists SET updated_at = NOW() - INTERVAL ' . $s++ . ' SECOND');
};

$big = (int)ipListCreate($db, ['name' => 'big', 'kind' => 'block', 'mode' => 'hard', 'source' => 'manual', 'enabled' => 1])['id'];
$lines = ['# a comment', 'nonsense here', '2001:db8:1::/48'];
for ($i = 0; $i < 2500; $i++) $lines[] = '11.' . intdiv($i, 250) . '.' . ($i % 250) . '.' . ($i % 200 * 2 + 1 > 254 ? 7 : $i % 200 * 2 + 1);
$lines[] = $lines[10];
$r = ipListSetEntries($db, $big, implode("\n", $lines));
$rows = $db->query("SELECT cidr, family FROM ip_list_entries WHERE list_id = $big")->fetchAll(PDO::FETCH_KEY_PAIR);
check('2501 addresses go in, each once and of its own family', $r['added'] === count($rows) && count($rows) === 2501 && $rows['2001:db8:1::/48'] == 6 && count(array_filter($rows, fn($f) => $f == 4)) === 2500, json_encode($r) . count($rows));
$r = ipListSetEntries($db, $big, "12.0.0.0/24\n12.0.1.9");
check('… and new ones take their place', $r['added'] === 2 && (int)$db->query("SELECT COUNT(*) FROM ip_list_entries WHERE list_id = $big")->fetchColumn() === 2);

$file = ipListSetsFile();
$has = fn(): string => str_replace("\n", ', ', trim((string)@file_get_contents($file)));
$again = function (array $cfg) use ($db, $file): bool {
    touch($file, 1000000000);
    clearstatcache();
    ipListWriteSetsFile($db, $cfg);
    clearstatcache();
    return filemtime($file) !== 1000000000;
};
$quiet();
$first = ipListWriteSetsFile($db, $cfg);
check('the file has the entries of the lists that are on', $has() === 'block 12.0.0.0/24, block 12.0.1.9' && $first['lines'] === 2 && $first['stamp'] === md5_file($file), $has());
check('a minute later, with nothing changed, it is left alone', !$again($cfg) && ipListWriteSetsFile($db, $cfg)['stamp'] === $first['stamp']);
$other = (int)ipListCreate($db, ['name' => 'other', 'kind' => 'allow', 'mode' => 'hard', 'source' => 'manual', 'enabled' => 1])['id'];
ipListSetEntries($db, $other, "13.0.0.1\n203.0.113.5");
$one = [$again($cfg), $has()];
ipListSetEntries($db, $other, "13.0.0.2\n203.0.113.5");
$two = [$again($cfg), $has()];
check('two changes in the same second are both in it', $one === [true, 'allow 13.0.0.1, block 12.0.0.0/24, block 12.0.1.9'] && $two === [true, 'allow 13.0.0.2, block 12.0.0.0/24, block 12.0.1.9'], json_encode([$one, $two]));
$quiet();
ipListWriteSetsFile($db, $cfg);
$changes = [
    'a trusted address typed in the panel' => [fn() => null, ['net_limit_trusted' => '13.0.0.2'] + $cfg, 'allow 203.0.113.5, block 12.0.0.0/24, block 12.0.1.9'],
    'another way of blocking' => [fn() => ipListUpdate($db, $big, ['mode' => 'soft']), $cfg, 'allow 13.0.0.2, soft 12.0.0.0/24, soft 12.0.1.9'],
    'a list switched off' => [fn() => ipListToggle($db, $big, false), $cfg, 'allow 13.0.0.2'],
    'a list deleted' => [fn() => ipListDelete($db, $other), $cfg, ''],
    'a list switched on again' => [fn() => ipListToggle($db, $big, true), $cfg, 'soft 12.0.0.0/24, soft 12.0.1.9'],
    'the main switch' => [fn() => null, ['net_lists_enabled' => '0'] + $cfg, ''],
];
foreach ($changes as $what => [$do, $with, $want]) {
    $do();
    $quiet();
    $wrote = $again($with);
    check("$what writes it again", $wrote && $has() === $want, json_encode([$wrote, $has()]));
}
ipListWriteSetsFile($db, $cfg);
unlink($file);
check('a file somebody took away comes back', ipListWriteSetsFile($db, $cfg)['written'] && $has() === 'soft 12.0.0.0/24, soft 12.0.1.9');
ipListSetEntries($db, $big, "12.0.0.0/24\n12.0.1.8");
$quiet();
$aside = $file . '.aside';
rename($file, $aside);
mkdir($file);
$full = ipListWriteSetsFile($db, $cfg);
rmdir($file);
rename($aside, $file);
check('a file that could not be written is written when it can be, though it is as long as the old one', !$full['written'] && ipListWriteSetsFile($db, $cfg)['written'] && $has() === 'soft 12.0.0.0/24, soft 12.0.1.8', json_encode($full) . $has());
$db->exec('RENAME TABLE ip_list_entries TO ip_list_entries_away');
$db->exec("UPDATE ip_lists SET nets6 = nets6 + 1");
try { ipListWriteSetsFile($db, $cfg); $said = ''; } catch (\Throwable $e) { $said = $e->getMessage(); }
$db->exec('RENAME TABLE ip_list_entries_away TO ip_list_entries');
check('lists that cannot be read are not empty lists: the firewall keeps what it has', str_contains($said, 'ip_list_entries') && $has() === 'soft 12.0.0.0/24, soft 12.0.1.8', $said . ' | ' . $has());

$quiet();
$typed = ['net_limit_trusted' => '12.0.1.8, 14.0.0.1', 'net_limit_blocked' => ''] + $cfg;
$a = ipListSurprises($db, $typed);
$b = ipListSurprises($db, $typed);
check('a trusted address that a list blocks is told, and looked for once', array_column($a['conflicts'], 'manual') === ['12.0.1.8'] && $a['exceptions'] === [] && !$a['cached'] && $b['cached'] && $b['conflicts'] == $a['conflicts'], json_encode($a));
ipListSetEntries($db, $big, "14.0.0.0/8");
check('… and again after the list has changed', array_column(ipListSurprises($db, $typed)['conflicts'], 'manual') === ['14.0.0.1']);
check('with nothing typed the lists are not read at all', (function () use ($db, $cfg): bool {
    $db->exec('RENAME TABLE ip_list_entries TO ip_list_entries_away');
    try { return ipListSurprises($db, ['net_limit_trusted' => ''] + $cfg) === ['conflicts' => [], 'exceptions' => []]; }
    finally { $db->exec('RENAME TABLE ip_list_entries_away TO ip_list_entries'); }
})());
ipListDelete($db, $big);
foreach ([$file, answerFile('net_sets'), answerFile('net_conflicts')] as $f) @unlink($f);
finish();
