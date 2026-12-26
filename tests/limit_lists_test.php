<?php
require_once __DIR__ . '/_firewall.php';
$list = static function (string $name, string $text, string $kind = 'block', string $mode = 'hard') use ($db): int {
    $id = (int)ipListCreate($db, ['name' => $name, 'kind' => $kind, 'mode' => $mode, 'source' => 'manual'])['id'];
    ipListSetEntries($db, $id, $text, true);
    return $id;
};
$minute = static fn(): array => ipListJanitor($db, $fw->settings());

$cfg = $fw->settings(['net_limit_enabled' => '1', 'net_limit_pps' => '95000', 'net_limit_burst' => '2000', 'net_lists_enabled' => '1']);
netlimitApply($cfg, 95000, 2000, 6969);
$minute();
$one = $list('One', "5.188.0.0/16\n45.9.148.0/24");
ipListsChanged($db);
$fw->reloaded();
$done = $minute();
check('a list made in the panel is not loaded by the janitor', $done['waiting'] === true && !$fw->reloaded() && $fw->set('block4') === [], json_encode($done));
netlimitApply($fw->settings(), 90000, 2000, 6969);
check('… nor by the next change of the limit', $fw->rate() === 90000 && $fw->set('block4') === []);
$r = ipListLoad($db, $fw->settings(), 'lists');
check('"Push to firewall" loads it', $r['ok'] && $fw->set('block4') === ['45.9.148.0/24', '5.188.0.0/16'] && $fw->settings()['net_lists_dirty'] === '0', json_encode($r));
check('… with the limit that is in force, not the one only saved in Settings', $fw->rate() === 90000 && $fw->settings()['net_limit_pps'] === '95000');
$fw->reloaded();
$done = $minute();
check('… and the janitor does not load the same again', $done['loaded'] === null && !$fw->reloaded(), json_encode($done));

foreach ([['allow', 'hard', 'allow4'], ['block', 'soft', 'soft4'], ['block', 'hard', 'block4']] as [$kind, $mode, $set]) {
    ipListUpdate($db, $one, ['kind' => $kind, 'mode' => $mode]);
    $r = ipListLoad($db, $fw->settings(), 'lists');
    $where = array_values(array_filter(['allow4', 'block4', 'soft4'], static fn(string $s): bool => $fw->set($s) !== []));
    check("the same addresses as $kind $mode reach the firewall, and only there", $fw->reloaded() && ($r['json']['mode'] ?? '') === 'reload' && $where === [$set], json_encode($where));
}
ipListUpdate($db, $one, ['kind' => 'block', 'mode' => 'soft']);
ipListLoad($db, $fw->settings(), 'lists');
netlimitApply($fw->settings(), 10000, 2000, 6969);
check('a lower limit lowers the budget of the addresses under pressure with it, in one step',
      preg_match('/@soft4 limit rate over 2000\/second/', (string)$fw->loaded()) === 1 && preg_match('/@soft6 limit rate over 2000\/second/', (string)$fw->loaded()) === 1 && $fw->rate() === 10000, (string)$fw->loaded());
check('… without starting the counters again', substr_count((string)file_get_contents($fw->at . '/state/asked'), 'replace rule') === 3);
ipListUpdate($db, $one, ['kind' => 'block', 'mode' => 'hard']);
ipListLoad($db, $fw->settings(), 'lists');

check('a range inside a wider one is not written twice', ipListMerge(['5.188.10.0/24', '5.188.0.0/16', '5.188.0.0/16', '9.9.9.9', '2001:db8:5::/48', '2001:db8::/32', '9.9.9.8/31'])
      === ['5.188.0.0/16', '2001:db8::/32', '9.9.9.8/31'], json_encode(ipListMerge(['5.188.10.0/24', '5.188.0.0/16', '9.9.9.9', '2001:db8:5::/48', '2001:db8::/32', '9.9.9.8/31'])));
check('… neighbours stay', ipListMerge(['10.0.0.0/24', '10.0.1.0/24', '10.0.0.0/25', '0.0.0.0/8']) === ['10.0.0.0/24', '10.0.1.0/24', '0.0.0.0/8']);
$r = ipListSetEntries($db, $one, "5.188.0.0/16\n5.188.10.0/24\nrubbish\n");
check('… and the save says how many were inside others', $r['added'] === 1 && $r['merged'] === 1 && $r['skipped'] === 1, json_encode($r));
$sets = (string)$fw->loaded();
check('every set of the firewall merges what overlaps between lists', substr_count($sets, 'auto-merge;') === 10 && substr_count($sets, 'flags interval;') === 10);

$p = ipListParse(implode("\n", array_map(static fn(int $i): string => long2ip(0x0B000000 + $i), range(0, 60))), 50);
check('entries over the cap are counted, not lost in silence', count($p['entries']) === 50 && $p['truncated'] === 11);

file_put_contents($fw->at . '/answer.php', '<?php file_put_contents(__DIR__ . "/asked.txt", "x", FILE_APPEND); http_response_code((int)($_GET["code"] ?? 200)); echo $_GET["text"] ?? (string)@file_get_contents(__DIR__ . "/answer.zone");');
$socket = stream_socket_server('tcp://127.0.0.1:0');
$port = (int)substr(strrchr((string)stream_socket_get_name($socket, false), ':'), 1);
fclose($socket);
$server = proc_open([PHP_BINARY, '-S', "127.0.0.1:$port", $fw->at . '/answer.php'], [1 => ['file', $fw->at . '/answer.txt', 'w'], 2 => ['file', $fw->at . '/answer.txt', 'a']], $pipes);
register_shutdown_function(static function () use ($server): void { proc_terminate($server); proc_close($server); });
for ($i = 0; $i < 100 && !@fsockopen('127.0.0.1', $port, $e, $m, 1); $i++) usleep(50000);
$asked = static fn(): int => strlen((string)@file_get_contents($fw->at . '/asked.txt'));
$gives = static function (string $text) use ($fw): void { file_put_contents($fw->at . '/answer.zone', $text); };
$gives(implode("\n", array_map(static fn(int $i): string => "91.$i.0.0/24", range(0, 199))));
$far = (int)ipListCreate($db, ['name' => 'Far', 'kind' => 'block', 'mode' => 'hard', 'source' => 'url', 'url' => "http://127.0.0.1:$port/list.zone"])['id'];
$held = static fn(): int => (int)$db->query("SELECT COUNT(*) FROM ip_list_entries WHERE list_id = $far")->fetchColumn();
ipListRefresh($db, $far, true);
check('a list is read from its address', $held() === 200);
$many = static fn(int $n): string => implode("\n", array_map(static fn(int $i): string => "91.$i.0.0/24", range(0, $n - 1)));
foreach (['a web page with addresses in it' => ["<!doctype html>\n<p>Try again</p>\n" . $many(190), 'reply_html', []],
          'one with 0.0.0.0/0'                => [$many(190) . "\n0.0.0.0/0\n", 'reply_too_wide', ['range' => '0.0.0.0/0']],
          'one with an IPv6 range over /16'   => [$many(190) . "\n2000::/3\n", 'reply_too_wide', ['range' => '2000::/3']],
          'one that covers most of the net'   => [implode("\n", array_map(static fn(int $i): string => "$i.0.0.0/8", range(1, 140))), 'reply_too_much', ['n' => 55]],
          'one shorter than half'             => [$many(51), 'reply_smaller', ['had' => 200, 'has' => 51]]] as $what => [$text, $why, $with]) {
    $gives($text);
    $r = ipListRefresh($db, $far, true);
    $said = (string)$db->query("SELECT last_error FROM ip_lists WHERE id = $far")->fetchColumn();
    check("$what is refused, the old list stays and the reason is on the card", ($r['error'] ?? '') === __("api.iplist.$why", $with) && $held() === 200 && $said === $r['error'], json_encode([$r, $held()]));
}
check('… a shorter one is taken on the owner\'s word', $r['needs'] === 'smaller' && ($r['had'] ?? 0) === 200 && ($r['has'] ?? 0) === 51
      && !isset(ipListRefresh($db, $far, true, true)['error']) && $held() === 51);

$db->exec("UPDATE ip_lists SET url = 'http://127.0.0.1:$port/?code=500', last_fetch_at = NOW() - INTERVAL 2 DAY WHERE id = $far");
$before = $asked();
ipListTick($db); ipListTick($db); ipListTick($db);
check('an address that does not answer is asked once, not every minute', $asked() - $before === 1, (string)($asked() - $before));
$db->exec("UPDATE ip_lists SET last_try_at = NOW() - INTERVAL 61 MINUTE WHERE id = $far");
ipListTick($db);
check('… and again after an hour', $asked() - $before === 2);
ipListRefresh($db, $far, true);
check('… and at once when the owner asks', $asked() - $before === 3);

ipListLoad($db, $fw->settings(), 'lists');
$gives("91.7.7.0/24\n");
$db->exec("UPDATE ip_lists SET url = 'http://127.0.0.1:$port/list.zone', last_error = NULL, last_fetch_at = NOW() - INTERVAL 2 DAY WHERE id = $far");
$done = $minute();
check('a downloaded list that changed is loaded within the minute', $done['refreshed'] === 1 && $done['loaded'] === true && in_array('91.7.7.0/24', $fw->set('block4'), true), json_encode($done));

ipListToggle($db, $one, false);
ipListsChanged($db);
$fw->settings(['net_lists_enabled' => '0']);
$minute();
check('the switch of all lists clears the firewall', $fw->set('block4') === [] && $fw->rate() > 0);
$fw->settings(['net_lists_enabled' => '1']);
$done = $minute();
check('… and switched on again, what was never sent is still not sent', $done['waiting'] === true && $fw->set('block4') === [], json_encode($done));

$fw->settings(['net_limit_enabled' => '0', 'net_lists_enabled' => '0']);
netlimitOff($fw->settings());
$minute();
check('with the limit off the file for the helper is empty as well', is_file(ipListSetsFile()) && filesize(ipListSetsFile()) === 0);
finish();
