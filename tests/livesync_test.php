<?php
require_once __DIR__ . '/_lib.php';
$root = dirname(__DIR__);
langInit([], 'en');

check('the feature needs both the command and the switch', !livesyncEnabled([]) && !livesyncEnabled(['livesync_enabled' => '1'])
      && !livesyncEnabled(['livesync_cmd' => 'x']) && livesyncEnabled(['livesync_enabled' => '1', 'livesync_cmd' => 'sudo -n /x.sh']));
check('… and off, the status says so without reading anything', !empty(livesyncStatus([])['off']) && livesyncWarnings([]) === []);
check('a shell metacharacter in the helper command is refused', !rootHelperCommandOk('sudo -n /x.sh; id'));
$wrong = array_filter(['10.9.0.1' => true, '172.16.4.2' => true, '172.31.0.1' => true, '192.168.1.5' => true, '100.71.3.9' => true, '203.0.113.10' => false, '8.8.8.8' => false,
                       '172.32.0.1' => false, '100.128.0.1' => false, '127.0.0.1' => false, 'fd00::1' => false, '10.9.0' => false, 'x' => false],
                      fn($tunnel, $ip) => livesyncPrivateV4((string)$ip) !== $tunnel, ARRAY_FILTER_USE_BOTH);
check('only the ranges tunnels use pass as a tunnel address', $wrong === [], json_encode($wrong));
$wrong = array_filter(['239.192.23.5' => true, '224.0.23.5' => true, '224.0.0.5' => false, '10.0.0.1' => false, '240.0.0.1' => false, '' => false],
                      fn($group, $ip) => livesyncMulticast((string)$ip) !== $group, ARRAY_FILTER_USE_BOTH);
check('… and only multicast, without the part of routers, as the group', $wrong === [], json_encode($wrong));

$good = ['livesync_enabled' => '1', 'livesync_cmd' => 'sudo -n /x.sh', 'livesync_port' => '9696', 'livesync_bind_ip' => '10.9.0.1', 'livesync_peer_ip' => '10.9.0.2'];
$said = fn(array $change) => implode(' | ', livesyncValidate($change + $good));
check('a sane set of addresses passes, with the group for private use when none is saved', $said([]) === '' && livesyncArgs($good) === ['10.9.0.1', '9696', '10.9.0.2', '239.192.23.5']);
foreach (['two empty addresses' => [['livesync_bind_ip' => '', 'livesync_peer_ip' => ''], 'this machine'], 'a public address here' => [['livesync_bind_ip' => '203.0.113.10'], 'no password'],
          'a public address there' => [['livesync_peer_ip' => '8.8.8.8'], '8.8.8.8 is a public'], 'the same address twice' => [['livesync_peer_ip' => '10.9.0.1'], 'the same'],
          "the tracker's own port" => [['livesync_port' => '6969'], '6969'], 'an ordinary address as the group' => [['livesync_group' => '10.0.0.1'], 'multicast']] as $what => [$change, $words]) {
    check("$what is refused, with the reason", str_contains($said($change), $words), $said($change));
}

$bash = testBash();
if ($bash === null || !trackerExecAvailable()) { skip('the helper', 'no bash, or exec() is disabled'); finish(); }

$at = str_replace('\\', '/', sys_get_temp_dir()) . '/livesync_' . bin2hex(random_bytes(4));
mkdir("$at/bin", 0777, true); mkdir("$at/home");
register_shutdown_function(static function () use ($at): void {
    foreach (["$at/bin", "$at/home", $at] as $d) { foreach ((array)glob("$d/{,.}*", GLOB_BRACE) as $f) if (is_file($f) || is_link($f)) @unlink($f); @rmdir($d); }
});
$stand = ['id' => 'if [ "$1" = "-u" ] && [ $# = 1 ]; then echo 0; else echo 65534; fi',
    'systemctl' => 'case "$*" in
  "show opentracker -p ExecStart --value") echo "{ path=$AT/home/opentracker ; argv[]=$AT/home/opentracker -f $AT/home/opentracker.conf ; }" ;;
  "show opentracker -p User --value") echo tracker ;;
  is-active*) [ -f "$AT/dead" ] && echo failed || echo active ;;
  reset-failed*) echo reset >> "$AT/calls" ;;
  restart*) echo restart >> "$AT/calls"; cp "$AT/home/opentracker.conf.black" "$AT/running"; rm -f "$AT/dead"
      [ -f "$AT/deaf" ] && grep -q "listen $(cat "$AT/deaf")" "$AT/running" && : > "$AT/dead" ;;
  cat*) : ;;
esac; exit 0',
    'ip' => 'case "$*" in
  *"-4 addr show"*) printf "2: wg0    inet 10.9.0.1/24 scope global wg0\n3: eth0    inet 203.0.113.10/24 scope global eth0\n4: eth1    inet 192.168.1.4/24 scope global eth1\n" ;;
  *"type wireguard"*) [ -f "$AT/no-wg" ] || printf "2: wg0: <POINTOPOINT,NOARP,UP,LOWER_UP> mtu 1420\n" ;;
  *"link show eth1"*) printf "4: eth1: <BROADCAST,MULTICAST,UP,LOWER_UP> mtu 1500\n" ;;
esac',
    'ss' => 'printf "State  Recv-Q Send-Q    Local Address:Port  Peer Address:Port\n"
[ -f "$AT/dead" ] || awk \'$1 == "livesync.cluster.listen" { print "UNCONN 0 0 " $2 " 0.0.0.0:*" }\' "$AT/running" 2>/dev/null
echo "UNCONN 0 0 0.0.0.0:7777 0.0.0.0:*"',
    'wg' => 'printf "AbCd=\t10.9.0.2/32%s\n" "$(cat "$AT/allowed" 2>/dev/null)"',
    'setpriv' => 'echo "$*" >> "$AT/asked"; while [ "${1#--}" != "$1" ]; do shift; done; exec "$@"'];
foreach ($stand as $name => $body) { file_put_contents("$at/bin/$name", "#!/bin/bash\n$body\n"); chmod("$at/bin/$name", 0755); }
$program = fn(string $features) => file_put_contents("$at/home/opentracker", "#!/bin/bash\necho 'opentracker 2.2.1'\necho 'features: $features'\n") && chmod("$at/home/opentracker", 0755);
$program('WANT_ACCESSLIST_BLACK WANT_SYNC_LIVE WANT_FULLSCRAPE');
$own = fn(string $m) => "# mine\nlisten.udp 0.0.0.0:6969\naccess.{$m}list /x\n";
foreach (['white', 'black'] as $m) file_put_contents("$at/home/opentracker.conf.$m", $own($m));
copy("$at/home/opentracker.conf.black", "$at/running");
foreach (['AT' => $at, 'TRACKER_HOME' => "$at/home", 'LOCK_FILE' => "$at/lock", 'START_WAIT' => '2',
          'PATH' => "$at/bin" . PATH_SEPARATOR . (str_contains($bash, '\\') ? dirname(trim($bash, '"')) . PATH_SEPARATOR : '') . getenv('PATH')] as $k => $v) putenv("$k=$v");
chdir($root);
$helper = static function (string $args) use ($bash): array {
    $o = [];
    exec($bash . " tools/opentracker/tracker-livesync.sh $args 2>&1", $o, $rc);
    return (json_decode(implode('', $o), true) ?? ['raw' => implode(' ', $o)]) + ['rc' => $rc];
};
$file = fn(string $m) => (string)file_get_contents("$at/home/opentracker.conf.$m");
$calls = static function () use ($at): string { $c = (string)@file_get_contents("$at/calls"); @unlink("$at/calls"); return str_replace("\n", ' ', trim($c)); };
$tunnel = '10.9.0.1 9696 10.9.0.2 239.192.23.5';

$r = $helper('status');
check('before anything: off, with the tunnels it sees', $r['ok'] && $r['version'] === 2 && !$r['armed'] && $r['wg_ifaces'] === ['wg0'] && $r['service_active'], json_encode($r));

$codes = [];
foreach (['203.0.113.10 9696 10.9.0.2 239.192.23.5' => 'bind_public', '10.9.0.1 9696 8.8.8.8 239.192.23.5' => 'peer_public', '10.9.0.1 9696 10.9.0.1 239.192.23.5' => 'same',
          '192.168.44.44 9696 10.9.0.2 239.192.23.5' => 'no_interface', '192.168.1.4 9696 10.9.0.2 239.192.23.5' => 'no_tunnel', '10.9.0.1 80 10.9.0.2 239.192.23.5' => 'port',
          '10.9.0.1 9696 10.9.0.2 224.0.0.1' => 'group', '10.9.0.01 9696 10.9.0.2 239.192.23.5' => 'bind', "10.9.0.1 9696 '10.9.0.2;id' 239.192.23.5" => 'peer'] as $args => $code) {
    foreach (['plan', 'apply'] as $what) { $r = $helper("$what $args"); if (($r['code'] ?? null) !== $code || !empty($r['ok']) || $r['rc'] === 0) $codes["$what $args"] = $r; }
}
check('what would open an unprotected port is refused, in the plan and when it is switched on', $codes === [], json_encode($codes));
check('… and nothing has been touched', $file('white') === $own('white') && $file('black') === $own('black') && $calls() === '');

$r = $helper("plan $tunnel");
check('the plan names both files and the three lines', $r['ok'] && count($r['files']) === 2 && $r['lines'] === "livesync.cluster.listen 10.9.0.1:9696\nlivesync.cluster.group 239.192.23.5\nlivesync.cluster.node_ip 10.9.0.2", json_encode($r));

$by = fn(array $r) => array_column($r['checks'] ?? [], 'ok', 'id');
$r = $helper("check $tunnel");
check('a tunnel that does not let the group through is the only thing the test finds', array_keys($by($r), false, true) === ['group'] && $r['ok_all'] === false, json_encode($r));
file_put_contents("$at/allowed", ' 239.192.23.5/32');
$r = $helper("check $tunnel");
check('… and with the group in AllowedIPs everything is fine', $r['ok_all'] === true, json_encode($r));
check('the program is asked for its features as an ordinary account, never as root', preg_match('/^--reuid=tracker --regid=\d+ --clear-groups timeout \d+ \S+ -v$/m', (string)file_get_contents("$at/asked")) === 1,
      (string)file_get_contents("$at/asked"));

$program('WANT_ACCESSLIST_BLACK WANT_FULLSCRAPE');
$r = $helper("apply $tunnel");
check('a program built without the synchronisation is refused before anything is changed', $r['code'] === 'build' && $file('black') === $own('black') && $calls() === '' && $by($helper("check $tunnel"))['build'] === false, json_encode($r));
$program('WANT_ACCESSLIST_BLACK WANT_SYNC_LIVE WANT_FULLSCRAPE');

file_put_contents("$at/home/opentracker.conf.white", "livesync.cluster.listen 10.9.0.1:9696\n", FILE_APPEND);
$r = $helper("apply $tunnel");
check('lines written by hand are left to whoever wrote them', $r['code'] === 'by_hand' && str_ends_with($r['detail'], '.white') && $calls() === '' && $helper('status')['by_hand'] !== '', json_encode($r));
file_put_contents("$at/home/opentracker.conf.white", $own('white'));

$block = fn(string $lines) => "# >>> tracker-livesync (written by the tracker panel; its button removes this block)\n$lines\n# <<< tracker-livesync\n";
$three = "livesync.cluster.listen 10.9.0.1:9696\nlivesync.cluster.group 239.192.23.5\nlivesync.cluster.node_ip 10.9.0.2";
$r = $helper("apply $tunnel");
check('switched on: one block at the end of both files, one restart, and the port is really open', $r['ok'] && $r['changed'] && $r['listening'] === '10.9.0.1:9696'
      && $file('white') === $own('white') . $block($three) && $file('black') === $own('black') . $block($three) && $calls() === 'reset restart', json_encode($r));
$r = $helper("apply $tunnel");
check('… the same again changes nothing and restarts nothing', $r['ok'] && $r['changed'] === false && $calls() === '', json_encode($r));
$r = $helper('status');
check('… and the status tells all of it', $r['armed'] && [$r['bind_ip'], $r['port'], $r['peer'], $r['group'], $r['iface'], $r['iface_is_tunnel'], $r['listening']]
      === ['10.9.0.1', '9696', '10.9.0.2', '239.192.23.5', 'wg0', true, '10.9.0.1:9696'], json_encode($r));

file_put_contents("$at/deaf", '10.9.0.1:9777');
$r = $helper('apply 10.9.0.1 9777 10.9.0.2 239.192.23.5');
check('a port that does not open is undone: the former block is back and the tracker runs', $r['code'] === 'not_opened' && $file('black') === $own('black') . $block($three) && $file('white') === $own('white') . $block($three)
      && $helper('status')['listening'] === '10.9.0.1:9696' && !glob("$at/home/*livesync-*"), json_encode($r));
check('… and systemd is asked to forget the failure before each start, or it would refuse the good one', $calls() === 'reset restart reset restart');

$r = $helper('revert');
check('switched off: both files are exactly what they were before', $r['ok'] && $r['changed'] && $file('white') === $own('white') && $file('black') === $own('black') && $calls() === 'reset restart', json_encode($r));
$r = $helper('revert');
check('… and once more does nothing', $r['ok'] && $r['changed'] === false && $calls() === '', json_encode($r));
check('an unknown word and a wrong number of them are refused', $helper('stop')['rc'] === 2 && $helper('apply 10.9.0.1 9696 10.9.0.2')['rc'] === 2);

file_put_contents("$at/helper.php", '<?php
file_put_contents(__DIR__ . "/ran", implode(" ", array_slice($argv, 1)) . "\n", FILE_APPEND);
$said = json_decode((string)@file_get_contents(__DIR__ . "/says"), true) ?: ["ok" => true, "version" => 2, "armed" => true, "bind_ip" => "10.9.0.1", "port" => "9696", "peer" => "10.9.0.2", "group" => "239.192.23.5", "listening" => "", "iface_is_tunnel" => true];
echo json_encode($said), "\n";
');
$cfg = ['livesync_cmd' => 'php ' . preg_replace('#^[A-Za-z]:#', '', $at . '/helper.php')] + $good;
$ran = static function () use ($at): string { clearstatcache(); $c = (string)@file_get_contents("$at/ran"); @unlink("$at/ran"); return trim($c); };
$says = fn(array $what) => file_put_contents("$at/says", json_encode($what));
$stateFile = netlimitStateFile();
$stateWas = is_file($stateFile) ? (string)file_get_contents($stateFile) : null;
if ($bash !== 'bash' || !rootHelperCommandOk($cfg['livesync_cmd'])) {
    skip("the panel's half on a stand-in helper", 'the stand-in cannot be named in the command here');
} else {
    try {
        livesyncStatus($cfg); livesyncWarnings($cfg);
        check('a page view never runs the root program', $ran() === '');
        $t = livesyncTick($cfg);
        check('the janitor does, once a run', $t['did'] === 'refreshed' && $t['armed'] && $ran() === 'status', json_encode($t));
        check('… and the page then warns of a port that is not open, from what was kept', count($w = livesyncWarnings($cfg)) === 1 && str_contains($w[0], 'UDP 9696') && $ran() === '', json_encode($w));
        check('other addresses in Settings than in the tracker are named', str_contains(implode(' ', livesyncWarnings(['livesync_peer_ip' => '10.9.0.7'] + $cfg)), 'differ'));
        $says(['ok' => false, 'code' => 'no_tunnel', 'detail' => 'eth1', 'error' => 'refusing: …']);
        check('a refusal comes in the language of the panel', livesyncRun($cfg, ['plan'])['error'] === 'That address belongs to eth1, which is not a tunnel.');
        $says(['ok' => false, 'code' => 'something_new', 'error' => 'as the helper put it']);
        check('… one this version does not know, in the words of the helper', livesyncRun($cfg, ['plan'])['error'] === 'as the helper put it');
        @unlink("$at/says");

        $ask = static fn(string $endpoint, array $post = []): array => testRoute($endpoint, ['panel' => true, 'cfg' => $cfg, 'ip' => '127.0.0.76'] + ($post ? ['body' => $post] : []));
        $ran();
        $r = $ask('admin/livesync_apply', ['op' => 'plan']);
        check('the plan needs no password and hands the four words over', $r['code'] === 200 && $ran() === "plan $tunnel", $r['text']);
        foreach (['apply', 'revert'] as $op) {
            $r = $ask('admin/livesync_apply', ['op' => $op, 'password' => '']);
            check("$op without the password is refused, and the helper is not asked", $r['code'] === 403 && $ran() === '', $r['text']);
        }
        $r = $ask('admin/livesync_apply', ['op' => 'apply', 'password' => (string)getenv('SMOKE_ADMIN_PASS')]);
        check('… and with it the exchange is switched on', $r['code'] === 200 && !empty($r['json']['success']) && str_starts_with($ran(), "apply $tunnel"), $r['text']);
        $r = $ask('admin/livesync_apply', ['op' => 'revert', 'password' => (string)getenv('SMOKE_ADMIN_PASS')]);
        check('… and off again', $r['code'] === 200 && str_starts_with($ran(), 'revert'), $r['text']);
        $says(['ok' => true, 'version' => 2, 'checks' => [['id' => 'root', 'ok' => true, 'detail' => ''], ['id' => 'group', 'ok' => false, 'detail' => '239.192.23.5/32']]]);
        $r = $ask('admin/livesync_test')['json'];
        $named = array_column($r['checks'] ?? [], null, 'name');
        check('the test says what is missing and what to do, and prints the commands of the tunnel', $r['ok'] === false && $ran() === "check $tunnel"
              && str_contains($named['The tunnel lets the group through']['detail'] ?? '', 'Add 239.192.23.5/32 to AllowedIPs')
              && str_contains(implode("\n", $r['suggestions'] ?? []), 'AllowedIPs = 10.9.0.2/32, 239.192.23.5/32') && !isset($named['api.livesync.check_root']), json_encode($r));
        $says(['ok' => true, 'version' => '1', 'checks' => []]);
        check('… and an older helper is told to be installed again', str_contains($ask('admin/livesync_test')['text'], 'older version'));
    } finally {
        if ($stateWas === null) @unlink($stateFile); else file_put_contents($stateFile, $stateWas);
    }
}

finish();
