<?php
require_once __DIR__ . '/_lib.php';
$root = dirname(__DIR__);
$db = getDb();
if (!testDatabaseName((string)$db->query('SELECT DATABASE()')->fetchColumn())) stopSuite(2, 'not a test database');
$cfg = getSettings($db);
ensureSchema($db, $cfg);
langInit([], 'en');

$bash = testBash();
if ($bash === null || !trackerExecAvailable()) { skip('the firewall helper', 'no bash, or exec() is disabled'); finish(); }

$tmp = str_replace('\\', '/', sys_get_temp_dir()) . '/net_rules_' . bin2hex(random_bytes(4));
foreach (['', '/bin', '/state', '/nftd', '/spool'] as $d) mkdir($tmp . $d, 0777, true);
register_shutdown_function(static function () use ($tmp): void {
    foreach (['/bin', '/state', '/nftd', '/spool', ''] as $d) {
        foreach (glob($tmp . $d . '/*') ?: [] as $f) if (is_file($f)) @unlink($f);
        @rmdir($tmp . $d);
    }
    @unlink(ipListSetsFile());
});
copy(__DIR__ . '/_nft.sh', $tmp . '/bin/nft');
file_put_contents($tmp . '/bin/id', "#!/bin/bash\n[ \"\$1\" = \"-u\" ] && { echo 0; exit 0; }\nexec /usr/bin/id \"\$@\"\n");
foreach (['nft', 'id'] as $f) chmod($tmp . '/bin/' . $f, 0755);
file_put_contents($tmp . '/nftables.conf', "include \"$tmp/nftd/*.nft\"\n");
$path = $tmp . '/bin' . PATH_SEPARATOR . (str_contains($bash, '\\') ? dirname(trim($bash, '"')) . PATH_SEPARATOR : '') . getenv('PATH');
foreach (['STUB_STATE' => "$tmp/state", 'NFT_BIN' => "$tmp/bin/nft", 'NFT_DIR' => "$tmp/nftd", 'NFT_CONF' => "$tmp/nftables.conf",
          'NETLIMIT_SPOOL' => "$tmp/spool", 'PATH' => $path] as $k => $v) putenv("$k=$v");
chdir($root);

$set = static function (array $values) use ($db): array { setSettings($db, $values); return getSettings($db, true); };
$rules = static fn(): string => (string)@file_get_contents($tmp . '/nftd/ottrack-in.nft');
$group = static function (string $name) use ($rules): string {
    return preg_match('/set ' . $name . ' \{.*?(?=\n    (?:set|chain|counter) )/s', $rules(), $m) ? $m[0] : '';
};
$apply = static fn(array $cfg): array => netlimitApply($cfg, netlimitPps($cfg), netlimitBurst($cfg), netlimitPort($cfg));

$cfg = $set(['net_limit_cmd' => 'bash tools/opentracker/tracker-netlimit.sh', 'net_limit_enabled' => '1', 'net_limit_pps' => '40000', 'net_limit_burst' => '200',
             'net_limit_trusted' => '203.0.113.5, 2001:db8:5::/48', 'net_limit_blocked' => '198.51.100.7', 'net_lists_enabled' => '1',
             'net_monitor_enabled' => '0', 'net_auto_enabled' => '0']);
$r = $apply($cfg);
check('the limit is loaded', $r['ok'] === true && str_contains($rules(), 'limit rate over 40000/second burst 200 packets'), json_encode($r));
check('trusted addresses are in the rules', str_contains($group('trusted4'), '203.0.113.5') && str_contains($group('trusted6'), '2001:db8:5::/48'), $rules());
check('blocked addresses too, and they are dropped', str_contains($group('denied4'), '198.51.100.7')
      && preg_match('/@trusted4 [^\n]*accept\n.*@denied4 [^\n]*drop\n.*limit rate over 40000/s', $rules()) === 1, $rules());

$list = ipListCreate($db, ['name' => 'Test list', 'kind' => 'block', 'mode' => 'hard', 'source' => 'manual', 'enabled' => 1]);
$list = (int)($list['id'] ?? 0);
ipListSetEntries($db, $list, "45.9.148.0/24\n");
$handOver = static function (array $cfg) use ($db, $apply): array { ipListWriteSetsFile($db, $cfg); return $apply($cfg); };
$handOver($cfg);
check('an address of a list that is on is blocked', $list > 0 && str_contains($group('block4'), '45.9.148.0/24'), $group('block4'));
exec('bash tools/opentracker/tracker-netlimit.sh set 41000 200 6969 2>&1', $out);
check('a change of the limit alone keeps the lists', str_contains($rules(), 'limit rate over 41000/second') && str_contains($group('block4'), '45.9.148.0/24'), $group('block4'));
$db->prepare('UPDATE ip_lists SET enabled = 0 WHERE id = ?')->execute([$list]);
$handOver($cfg);
check('a list that is off blocks nobody', !str_contains($rules(), '45.9.148.0'), $group('block4'));
$db->prepare('UPDATE ip_lists SET enabled = 1 WHERE id = ?')->execute([$list]);
$handOver($cfg);
check('… and is back when it is on again', str_contains($group('block4'), '45.9.148.0/24'));
$handOver($set(['net_lists_enabled' => '0']));
check('the switch of all lists clears the firewall', !str_contains($rules(), '45.9.148.0'), $group('block4'));

$cfg = $set(['net_lists_enabled' => '1']);
$r = netlimitPanic($db, $cfg, 10);
$cfg = getSettings($db, true);
check('the hard throttle is loaded', $r['ok'] === true && str_contains($rules(), 'limit rate over ' . NET_PANIC_PPS . '/second') && $cfg['net_limit_pps'] === (string)NET_PANIC_PPS, json_encode($r));
netlimitTick($db, $cfg, time() + 9 * 60);
check('… and holds for its time', str_contains($rules(), 'limit rate over ' . NET_PANIC_PPS . '/second'));
$cfg = getSettings($db, true);
netlimitTick($db, $cfg, time() + 11 * 60);
$cfg = getSettings($db, true);
check('… then the limit from before is back, in the rules and in Settings',
      str_contains($rules(), 'limit rate over 40000/second') && $cfg['net_limit_pps'] === '40000' && $cfg['net_limit_enabled'] === '1', $cfg['net_limit_pps']);

unlink($tmp . '/nftd/ottrack-in.nft');
netlimitStateUpdate(static function (array &$s): bool { $s['persist_deferred'] = true; return true; });
$done = netlimitTick($db, $cfg, time());
check('a postponed save is finished by the next minute even with the chart and the automatic mode off',
      $done['persisted'] === true && str_contains($rules(), 'limit rate over 40000/second'), json_encode($done));

file_put_contents($tmp . '/answer.php', '<?php http_response_code((int)($_GET["code"] ?? 200)); echo $_GET["text"] ?? "";');
$socket = stream_socket_server('tcp://127.0.0.1:0');
$port = (int)substr(strrchr((string)stream_socket_get_name($socket, false), ':'), 1);
fclose($socket);
$server = proc_open([PHP_BINARY, '-S', "127.0.0.1:$port", $tmp . '/answer.php'], [1 => ['file', $tmp . '/answer.txt', 'w'], 2 => ['file', $tmp . '/answer.txt', 'a']], $pipes);
register_shutdown_function(static function () use ($server): void { proc_terminate($server); proc_close($server); });
for ($i = 0; $i < 100 && !@fsockopen('127.0.0.1', $port, $e, $m, 1); $i++) usleep(50000);
$from = static fn(int $code, string $text): string => "http://127.0.0.1:$port/?code=$code&text=" . rawurlencode($text);
$made = ipListCreate($db, ['name' => 'From an address', 'kind' => 'block', 'mode' => 'hard', 'source' => 'url', 'url' => $from(200, "91.240.118.0/24\n"), 'enabled' => 1]);
$far = (int)($made['id'] ?? 0);
$db->prepare("UPDATE ip_lists SET source = 'url', url = ? WHERE id = ?")->execute([$from(200, "91.240.118.0/24\n"), $far]);
$entries = static function () use ($db, $far): array {
    $st = $db->prepare('SELECT cidr FROM ip_list_entries WHERE list_id = ?'); $st->execute([$far]);
    return $st->fetchAll(PDO::FETCH_COLUMN);
};
$r = ipListRefresh($db, $far, true);
check('a list is read from its address', $entries() === ['91.240.118.0/24'], json_encode([$made, $r]));
$db->prepare('UPDATE ip_lists SET url = ? WHERE id = ?')->execute([$from(404, "Not found\n8.8.8.8\n"), $far]);
$r = ipListRefresh($db, $far, true);
check('an error page with an address in it does not replace the list', isset($r['error']) && $entries() === ['91.240.118.0/24'], json_encode([$r, $entries()]));
finish();
