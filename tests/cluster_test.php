<?php
require_once __DIR__ . '/_lib.php';
$root = dirname(__DIR__);

check('a normal name is accepted', otClusterValidName('edge-a') && otClusterValidName('b2'));
check('"primary" is reserved for the installer\'s own unit', !otClusterValidName('primary'));
check('uppercase, dots, slashes and @ are refused',
      !otClusterValidName('Edge') && !otClusterValidName('a.b') && !otClusterValidName('a/b')
      && !otClusterValidName('a@b') && !otClusterValidName('../x'));
check('an empty name and a leading dash are refused', !otClusterValidName('') && !otClusterValidName('-a'));
check('seventeen characters are refused', !otClusterValidName(str_repeat('a', 17)));
check('sixteen are fine', otClusterValidName(str_repeat('a', 16)));

check('a shell metacharacter in the helper command is refused', !rootHelperCommandOk('sudo -n /x.sh; id'));
check('without a command the feature is off', !otClusterEnabled(['ot_cluster_enabled' => '1', 'ot_cluster_cmd' => '']));

check('the feature is off with no command', !otClusterEnabled([]));
check('enabling without a command is still off', !otClusterEnabled(['ot_cluster_enabled' => '1']));
check('both are needed', otClusterEnabled(['ot_cluster_enabled' => '1', 'ot_cluster_cmd' => 'sudo -n /x.sh']));
check('the roster is empty and marked off when the feature is off',
      otClusterRoster([])['count'] === 0 && !empty(otClusterRoster([])['off']));

$base = ['announce_url' => 'udp://tracker.example.org:6969/announce',
         'announce_url_https' => 'http://tracker.example.org:6969/announce'];
check('with the cluster off the announce URLs are exactly the two configured ones',
      otClusterAnnounceUrls($base) === array_values($base));

check('with the cluster off, announceUrls() is exactly the two configured URLs',
      announceUrls($base) === array_values($base));
check('… and the magnet it builds names both of them, and nothing else',
      substr_count(buildMagnet(str_repeat('a', 40), 'x', $base), '&tr=') === 2);

$stateFile = netlimitStateFile();
$stateBackup = is_file($stateFile) ? file_get_contents($stateFile) : null;
$on = $base + ['ot_cluster_enabled' => '1', 'ot_cluster_cmd' => 'sudo -n /usr/local/sbin/tracker-cluster.sh'];
otClusterStateSet(['roster' => [
    'primary'   => ['udp_port' => 6969, 'tcp_port' => 6969],
    'instances' => [
        ['name' => 'edge-a', 'udp_port' => 6970, 'tcp_port' => 6980, 'state' => 'active', 'conf_mode' => 'black', 'running_build' => 'black'],
        ['name' => 'edge-b', 'udp_port' => 6971, 'tcp_port' => 6971, 'state' => 'inactive'],
    ],
    'count' => 2, 'at' => time(),
]]);

$urls = announceUrls($on);
check('an active extra instance adds its port to the announce list',
      in_array('udp://tracker.example.org:6970/announce', $urls, true), implode(' ', $urls));
check('… and the port it answers HTTP on, where that is another one', in_array('http://tracker.example.org:6980/announce', $urls, true)
      && !in_array('http://tracker.example.org:6970/announce', $urls, true), implode(' ', $urls));
check('… while an address behind the web server stays alone', !preg_grep('/6970|6980/', array_filter(announceUrls(['announce_url_https' => 'https://tracker.example.org:6969/announce'] + $on),
      fn($u) => str_starts_with($u, 'https'))));
check('… and an instance that is NOT listening is never advertised',
      !in_array('udp://tracker.example.org:6971/announce', $urls, true), implode(' ', $urls));
check('the primary URLs stay first, so nothing that reads position breaks',
      array_slice($urls, 0, 2) === array_values($base), implode(' ', $urls));
$magnet = buildMagnet(str_repeat('b', 40), 'x', $on);
check('the magnet the panel builds carries the extra port too — which is the only way a client '
      . 'ever reaches that instance', substr_count($magnet, '&tr=') === 4, $magnet);
check('… and it does not carry the port of the instance that is down',
      !str_contains($magnet, '6971'), $magnet);

foreach ([
    'includes/homeblocks.php'       => ['$extraUrls = ', 'foreach ($extraUrls'],
    'templates/pages/whitelist.php' => ['$wlExtra    = ', 'foreach ($wlExtra'],
    'templates/pages/search.php'    => ['$sExtra = ', 'data-announce-extra'],
    'api/whitelist_submit.php'      => ["'all' => announceUrls", "'all' => announceUrls"],
] as $file => $needles) {
    $src = file_get_contents($root . '/' . $file);
    check('the extra ports are computed in ' . $file, str_contains($src, $needles[0]));
    check('… and actually rendered there', str_contains($src, $needles[1]));
}
check('… and the client-side magnet builder reads them',
      str_contains(testScripts('app'), 'announceExtra'));

$said = fn(string $mode) => implode(' | ', array_column(otClusterWarnings(['tracker_mode' => $mode] + $on), 'text'));
check('an instance left in the other mode than the tracker is named', str_contains($said('whitelist'), '"edge-a" serves everything but the blacklist') && !str_contains($said('blacklist'), 'edge-a'), $said('whitelist'));

if ($stateBackup === null) { @unlink($stateFile); } else { file_put_contents($stateFile, $stateBackup); }
check('the test put the state file back exactly as it found it',
      ($stateBackup === null && !is_file($stateFile))
      || ($stateBackup !== null && file_get_contents($stateFile) === $stateBackup));

$roster = ['primary' => ['udp_port' => 6969, 'tcp_port' => 6969], 'instances' => []];
$p = otClusterProposePorts([], $roster);
check('the first proposal is the port next to the primary\'s', $p['udp'] === 6970 && $p['tcp'] === 6970, json_encode($p));
$roster['instances'] = [['udp_port' => 6970, 'tcp_port' => 6970]];
check('an existing instance\'s port is skipped', otClusterProposePorts([], $roster)['udp'] === 6971);
check('a configured base is honoured', otClusterProposePorts(['ot_cluster_port_base' => '7100'], $roster)['udp'] === 7100);
check('a privileged base is ignored rather than obeyed',
      otClusterProposePorts(['ot_cluster_port_base' => '80'], $roster)['udp'] === 6971);
check('with no primary port nothing is proposed, and it says why',
      otClusterProposePorts([], ['primary' => [], 'instances' => []])['udp'] === 0);
$full = ['primary' => ['udp_port' => 6969], 'instances' => []];
for ($i = 6970; $i < 6986; $i++) $full['instances'][] = ['udp_port' => $i, 'tcp_port' => $i];
check('a full band refuses rather than wandering off into other services\' ports',
      otClusterProposePorts([], $full)['udp'] === 0, json_encode(otClusterProposePorts([], $full)));

$src = file_get_contents($root . '/includes/cluster.php');
check('the reload fan-out refuses to run under anything but the CLI',
      str_contains($src, "if (PHP_SAPI !== 'cli' || !otClusterEnabled(\$cfg)) return \$out;"));
check('the roster is served from cache unless a caller explicitly asks for fresh',
      str_contains($src, 'function otClusterRoster(array $cfg, bool $fresh = false)')
      && str_contains($src, 'if (!$fresh) return $cached'));
check('the warnings collector never asks for a fresh roster — its callers are pollers',
      !preg_match('/otClusterWarnings.*?otClusterRoster\(\$cfg, true\)/s', $src));
$jan = file_get_contents($root . '/tools/janitor.php');
check('the janitor is the only thing that runs the fan-out', str_contains($jan, 'otClusterTick($cfg)'));
$wl = file_get_contents($root . '/includes/whitelist.php');
check('nothing was added to whitelistJanitor(), which runs on every API request',
      !str_contains($wl, 'otClusterTick') && !str_contains($wl, "otClusterRun"));

$bash = testBash();
if ($bash === null || !trackerExecAvailable()) {
    skip('the endpoint', 'no usable bash (or exec() disabled)');
} else {
    $at = strtr(sys_get_temp_dir(), '\\', '/') . '/cluster_' . bin2hex(random_bytes(4));
    mkdir($at);
    file_put_contents("$at/helper", "#!/bin/bash\necho \"\$*\" >> \"\${0%/*}/asked\"\necho '{\"ok\": true, \"version\": 3}'\n");
    $ask = static fn(array $body, array $cfg = [], string $endpoint = 'admin/ot_cluster_apply'): array => testRoute($endpoint, ['panel' => true, 'body' => $body + ['name' => 'edge', 'udp' => 6971, 'tcp' => 6971],
        'cfg' => $cfg + ['ot_cluster_enabled' => '1', 'ot_cluster_cmd' => "$bash " . testPosix("$at/helper"), 'net_auto_enabled' => '0']]);
    $told = static fn(): array => is_file("$at/asked") ? file("$at/asked", FILE_IGNORE_NEW_LINES) : [];
    $r = [$ask(['op' => 'plan']), $ask(['op' => 'reload'])];
    check('a plan and a reload of every instance need no password', array_column($r, 'code') === [200, 200] && $told() === ['plan edge 6971 6971', 'reload --all'], json_encode([$r, $told()]));
    $r = array_map(static fn(string $op): array => $ask(['op' => $op]), ['create', 'remove', 'restart']);
    check('creating, removing and restarting do', array_column($r, 'code') === [403, 403, 403] && count($told()) === 2, json_encode([$r, $told()]));
    $r = $ask(['op' => 'create', 'password' => (string)getenv('SMOKE_ADMIN_PASS')], ['net_auto_enabled' => '1']);
    check('no instance is created while the limit moves by itself, and the answer says why', $r['code'] === 409 && str_contains((string)($r['json']['error'] ?? ''), 'throttling the primary') && count($told()) === 2, json_encode($r));
    $r = $ask(['op' => 'create', 'password' => (string)getenv('SMOKE_ADMIN_PASS')]);
    check('… and otherwise it is', $r['code'] === 200 && str_starts_with($told()[2] ?? '', 'create edge 6971 6971'), json_encode([$r, $told()]));
}

check('a new site runs one tracker', !otClusterEnabled(settingsFresh()));
foreach (['admin/ot_cluster_status', 'admin/ot_cluster_apply', 'admin/ot_cluster_test'] as $ep) {
    check('routing: ' . $ep, apiKnows($ep));
}

$helper = $root . '/tools/opentracker/tracker-cluster.sh';
$bash = testBash();
if ($bash === null || !trackerExecAvailable() || !is_file($helper)) {
    skip('helper end to end', 'no usable bash (or exec() disabled)');
} else {
    $posix = testPosix(...);
    $tmp = sys_get_temp_dir() . '/cluster_test_' . getmypid();
    $home = $tmp . '/home';
    $bin = $tmp . '/bin';
    @mkdir($home . '/instances', 0777, true);
    @mkdir($bin, 0777, true);
    @mkdir($tmp . '/systemd', 0777, true);
    file_put_contents($home . '/opentracker', "#!/bin/sh\n");
    foreach (['white', 'black'] as $m) {
        file_put_contents($home . '/opentracker.' . $m, "#!/bin/sh\n");
        file_put_contents($home . '/opentracker.conf.' . $m,
            "listen.udp 0.0.0.0:6969\nlisten.tcp 0.0.0.0:6969\nlisten.udp.workers 4\naccess.whitelist /var/lib/tracker/whitelist\n");
    }
    file_put_contents($bin . '/id', "#!/bin/bash\n[ \"\$1\" = \"-u\" ] && { echo 0; exit 0; }\nexec /usr/bin/id \"\$@\"\n");
    file_put_contents($bin . '/systemctl', "#!/bin/bash\ncase \"\$1\" in is-active) echo active; exit 0 ;; show) echo 0 ;; esac\nexit 0\n");
    file_put_contents($bin . '/ss', <<<'SS'
#!/bin/bash
{
  for f in "$TRACKER_HOME"/opentracker.conf.* "$INSTANCES_DIR"/*/opentracker.conf.*; do
    [ -f "$f" ] || continue
    if grep -qE '^[[:space:]]*listen\.(udp|tcp)[[:space:]]' "$f" 2>/dev/null; then
      grep -hoE '^[[:space:]]*listen\.(udp|tcp)[[:space:]].*:[0-9]+' "$f" 2>/dev/null | grep -oE '[0-9]+$'
    else
      echo "${OT_DEFAULT_PORT:-6969}"
    fi
  done
} | sort -u | while read -r p; do [ -n "$p" ] && printf 'UNCONN 0 0 *:%s *:*\n' "$p"; done
exit 0
SS);
    @chmod($bin . '/id', 0755); @chmod($bin . '/systemctl', 0755); @chmod($bin . '/ss', 0755);

    $pathBefore = (string)getenv('PATH');
    putenv('PATH=' . $bin . PATH_SEPARATOR . $pathBefore);
    foreach ([
        'TRACKER_HOME'  => $posix($home),
        'INSTANCES_DIR' => $posix($home . '/instances'),
        'TEMPLATE_UNIT' => $posix($tmp . '/systemd/opentracker@.service'),
        'TRACKER_USER'  => 'nobody',
        'OT_DEFAULT_PORT' => '6969',
    ] as $k => $v) putenv($k . '=' . $v);

    $run = static function (string $args) use ($bash, $helper, $posix): array {
        $out = []; $rc = null;
        @exec($bash . ' ' . escapeshellarg($posix($helper)) . ' ' . $args . ' 2>&1', $out, $rc);
        $json = null;
        foreach (array_reverse($out) as $l) {
            $l = trim($l);
            if ($l !== '' && $l[0] === '{') { $json = json_decode($l, true); if (is_array($json)) break; $json = null; }
        }
        return ['rc' => (int)$rc, 'out' => implode("\n", $out), 'json' => $json];
    };

    $r = $run('status');
    check('helper: status answers with JSON', is_array($r['json']) && ($r['json']['ok'] ?? null) === true, $r['out']);
    check('helper: an empty roster is an empty list, not an error', ($r['json']['count'] ?? -1) === 0);
    check('helper: it reads the primary\'s ports out of its config',
          (int)($r['json']['primary']['udp_port'] ?? 0) === 6969, json_encode($r['json']['primary'] ?? null));

    check('helper: plan refuses a privileged port', ($run('plan edge-a 80 80')['json']['ok'] ?? true) === false);
    check('helper: plan refuses the primary\'s own port',
          ($run('plan edge-a 6969 6969')['json']['ok'] ?? true) === false);
    $why = $run('create edge-a 80 80');
    check('helper: create says why it refuses, once, and not that sudo is wrong', $why['rc'] === 2 && str_contains((string)($why['json']['error'] ?? ''), 'port 80 is privileged')
          && substr_count((string)$why['json']['error'], 'privileged') === 1 && !is_dir($home . '/instances/edge-a'), $why['out']);
    check('helper: plan refuses the reserved name', ($run('plan primary 7000 7000')['json']['ok'] ?? true) === false);
    foreach (['../x', '..', 'Edge', 'edge_a', '-edge', str_repeat('a', 17), 'edge/a'] as $bad) {
        check("helper: a name like $bad is refused", ($run('plan ' . escapeshellarg($bad) . ' 7000 7000')['json']['ok'] ?? true) === false);
        check('helper: … by every action', ($run('remove ' . escapeshellarg($bad))['json']['ok'] ?? true) === false);
    }
    @mkdir($tmp . '/victim');
    file_put_contents($tmp . '/victim/keep.txt', 'mine');
    file_put_contents($tmp . '/lines.sh', "#!/bin/bash\nexec \"\$BASH\" \"\$1\" \"\$2\" \$'edge\\n/../../../victim' 7000 7000\n");
    foreach (['plan', 'create', 'remove', 'restart'] as $action) {
        $out = [];
        @exec($bash . ' ' . escapeshellarg($posix($tmp . '/lines.sh')) . ' ' . escapeshellarg($posix($helper)) . ' ' . $action . ' 2>&1', $out);
        check("helper: a name with a second line in it is refused by $action, and nothing outside is touched",
              str_contains(implode("\n", $out), '"ok":false') && is_file($tmp . '/victim/keep.txt'), implode("\n", $out));
    }
    @unlink($tmp . '/lines.sh'); @unlink($tmp . '/victim/keep.txt'); @rmdir($tmp . '/victim');
    check('panel: a name that ends with a new line is no name', !otClusterValidName("edge\n") && otClusterValidName('edge-a') && otClusterValidName('b2'));
    $ok = $run('plan edge-a 6970 6970');
    check('helper: a free port passes', ($ok['json']['ok'] ?? false) === true, $ok['out']);
    check('helper: … and it says what its checks cannot see',
          str_contains((string)($ok['json']['warnings'] ?? ''), 'stopped at this moment'));

    $c = $run('create edge-a 6970 6970 "" 2');
    check('helper: create makes the instance', ($c['json']['ok'] ?? false) === true, $c['out']);
    check('helper: … copying the primary\'s config rather than inventing one',
          str_contains((string)@file_get_contents($home . '/instances/edge-a/opentracker.conf.white'), 'access.whitelist /var/lib/tracker/whitelist'));
    check('helper: … with only the ports changed',
          str_contains((string)@file_get_contents($home . '/instances/edge-a/opentracker.conf.white'), 'listen.udp 0.0.0.0:6970'));
    check('helper: … and the worker count it was given',
          str_contains((string)@file_get_contents($home . '/instances/edge-a/opentracker.conf.white'), 'listen.udp.workers 2'));
    check('helper: the systemd template was written', is_file($tmp . '/systemd/opentracker@.service'));
    $unit = (string)@file_get_contents($tmp . '/systemd/opentracker@.service');
    check('helper: … with what keeps a busy tracker alive: enough open files, a restart after every end, its folder',
          str_contains($unit, "LimitNOFILE=65536\n") && str_contains($unit, "Restart=always\nRestartSec=5\n") && str_contains($unit, 'WorkingDirectory=' . $posix($home) . "\n"), $unit);
    check('helper: … deriving the binary from the primary\'s unit, not from a guess',
          str_contains((string)@file_get_contents($tmp . '/systemd/opentracker@.service'), 'ExecStart='));
    check('helper: … and it says the installer\'s unit is not touched',
          str_contains((string)@file_get_contents($tmp . '/systemd/opentracker@.service'), 'not touched'));

    $r = $run('status');
    check('helper: the new instance is in the roster', ($r['json']['count'] ?? 0) === 1, $r['out']);
    check('helper: with its ports', (int)($r['json']['instances'][0]['udp_port'] ?? 0) === 6970);

    @mkdir($home . '/instances/edge-b', 0777, true);
    file_put_contents($home . '/instances/edge-b/opentracker.conf.white', "listen.udp 0.0.0.0:6971\n");
    $r = $run('status');
    check('helper: an instance systemd does not know about is still in the roster',
          ($r['json']['count'] ?? 0) === 2, json_encode(array_column((array)($r['json']['instances'] ?? []), 'name')));

    check('helper: a duplicate name is refused', ($run('plan edge-a 6980 6980')['json']['ok'] ?? true) === false);
    check('helper: a port already named in a config is refused',
          ($run('plan edge-c 6970 6970')['json']['ok'] ?? true) === false);

    $rm = $run('remove edge-a');
    check('helper: remove takes the directory with it',
          ($rm['json']['ok'] ?? false) === true && !is_dir($home . '/instances/edge-a'), $rm['out']);
    check('helper: the template survives while another instance still uses it',
          is_file($tmp . '/systemd/opentracker@.service') && ($rm['json']['template_removed'] ?? true) === false);
    file_put_contents($home . '/opentracker.conf.white', "listen.udp.workers 4\naccess.whitelist /home/tracker/accesslist/whitelist\n");
    file_put_contents($home . '/opentracker.conf.black', "listen.udp.workers 4\naccess.whitelist /home/tracker/accesslist/whitelist\n");
    $st = $run('status');
    check('helper: a primary that names no port falls back to opentracker\'s default',
          (int)($st['json']['primary']['udp_port'] ?? 0) === 6969, json_encode($st['json']['primary'] ?? null));
    check('helper: … and says the number was assumed, not read',
          ($st['json']['primary']['port_source'] ?? '') === 'default', json_encode($st['json']['primary'] ?? null));
    check('helper: … so that default port is refused for a new instance',
          ($run('plan edge-c 6969 6969')['json']['ok'] ?? true) === false,
          (string)($run('plan edge-c 6969 6969')['json']['problems'] ?? ''));
    $c2 = $run('create edge-c 6975 6975 "" 0');
    check('helper: … and a new instance gets listen lines APPENDED rather than nothing',
          ($c2['json']['ok'] ?? false) === true, $c2['out']);
    check('helper: … which actually name the port it was given',
          str_contains((string)@file_get_contents($home . '/instances/edge-c/opentracker.conf.white'), 'listen.udp 0.0.0.0:6975'),
          (string)@file_get_contents($home . '/instances/edge-c/opentracker.conf.white'));
    check('helper: … while everything else in the config is still the primary\'s',
          str_contains((string)@file_get_contents($home . '/instances/edge-c/opentracker.conf.white'), 'access.whitelist /home/tracker/accesslist/whitelist'));
    $run('remove edge-c');

    $rich = "listen.udp 0.0.0.0:6969\nlisten.udp [::]:6969\nlisten.tcp_udp 10.0.0.5:6969\nlisten.udp.workers 4\naccess.stats_path hidden\n"
          . "# >>> tracker-livesync (x)\nlivesync.cluster.listen 10.9.0.1:9696\n# <<< tracker-livesync\n";
    foreach (['white', 'black'] as $m) file_put_contents($home . '/opentracker.conf.' . $m, $rich);
    $c3 = $run('create edge-d 6990 6991 "" 0');
    $made = (string)@file_get_contents($home . '/instances/edge-d/opentracker.conf.black');
    check('helper: every address of the main tracker is kept, each with the new port, once', ($c3['json']['ok'] ?? false) === true
          && $made === "listen.udp 0.0.0.0:6990\nlisten.udp [::]:6990\nlisten.udp 10.0.0.5:6990\nlisten.tcp 10.0.0.5:6991\nlisten.udp.workers 4\naccess.stats_path hidden\n", $c3['out'] . "\n" . $made);
    file_put_contents($tmp . '/systemd/opentracker@.service', "[Service]\nRestart=on-failure\n");
    $run('remove edge-d');
    $run('create edge-e 6992 6992 "" 0');
    check('helper: an old template is written again with the next instance', str_contains((string)@file_get_contents($tmp . '/systemd/opentracker@.service'), 'LimitNOFILE='));
    putenv('TEMPLATE_UNIT=' . $posix($tmp . '/nowhere/opentracker@.service'));
    $wait = [$run('create edge-f 6993 6993 "" 0'), $run('remove edge-e'), $run('create edge-g 80 80 "" 0')];
    check('helper: where units cannot be written, making and removing are left for later, and a refusal is still a refusal',
          !empty($wait[0]['json']['deferred']) && !is_dir($home . '/instances/edge-f') && !empty($wait[1]['json']['deferred']) && is_dir($home . '/instances/edge-e')
          && ($wait[2]['json']['ok'] ?? true) === false, json_encode(array_column($wait, 'json')));

    if ($bash === 'bash' && rootHelperCommandOk('bash ' . $posix($helper))) {
        $live = ['ot_cluster_enabled' => '1', 'ot_cluster_cmd' => 'bash ' . $posix($helper)];
        otClusterQueue(['op' => 'create', 'name' => 'edge-f', 'udp' => 6993, 'tcp' => 6993, 'affinity' => '', 'workers' => 0]);
        otClusterQueue(['op' => 'remove', 'name' => 'edge-e']);
        check('what waits takes its ports out of the proposals', otClusterProposePorts(['ot_cluster_port_base' => '6993'], $roster)['udp'] === 6994);
        otClusterTick($live);
        check('the janitor leaves waiting what it cannot do either', count(otClusterWaiting()) === 2);
        putenv('TEMPLATE_UNIT=' . $posix($tmp . '/systemd/opentracker@.service'));
        $t = otClusterTick($live);
        check('… and does it as soon as it can: the instance is there, the other one is gone, nothing waits',
              $t['did'] !== null && $t['error'] === null && otClusterWaiting() === [] && is_dir($home . '/instances/edge-f') && !is_dir($home . '/instances/edge-e')
              && !empty(otClusterState()['last_change']['ok']), json_encode([$t, otClusterState()['last_change'] ?? null]));
        otClusterQueue(['op' => 'create', 'name' => 'edge-f', 'udp' => 6994, 'tcp' => 6994, 'affinity' => '', 'workers' => 0]);
        $t = otClusterTick($live);
        check('… and what the helper refuses is not tried for ever: the reason is kept for the card', otClusterWaiting() === []
              && str_contains((string)(otClusterState()['last_change']['error'] ?? ''), 'already exists') && str_contains((string)$t['error'], 'edge-f'), json_encode(otClusterState()['last_change'] ?? null));
        if ($stateBackup === null) { @unlink($stateFile); } else { file_put_contents($stateFile, $stateBackup); }
    } else {
        putenv('TEMPLATE_UNIT=' . $posix($tmp . '/systemd/opentracker@.service'));
        $run('remove edge-e');
        skip('the janitor and the helper together', 'the helper cannot be named in the command here');
    }
    $run('remove edge-f');

    $rm2 = $run('remove edge-b');
    check('helper: removing the last one takes the template too — "remove every trace" means it',
          ($rm2['json']['template_removed'] ?? false) === true && !is_file($tmp . '/systemd/opentracker@.service'));
    check('helper: and the primary\'s own files were never touched',
          is_file($home . '/opentracker.conf.white') && is_file($home . '/opentracker.white'));

    putenv('PATH=' . $pathBefore);
    foreach (['TRACKER_HOME', 'INSTANCES_DIR', 'TEMPLATE_UNIT', 'TRACKER_USER', 'OT_DEFAULT_PORT'] as $k) putenv($k);
    $rmrf = static function (string $d) use (&$rmrf) {
        foreach (glob($d . '/*') ?: [] as $f) { is_dir($f) ? $rmrf($f) : @unlink($f); }
        @rmdir($d);
    };
    $rmrf($tmp);
}

finish();
