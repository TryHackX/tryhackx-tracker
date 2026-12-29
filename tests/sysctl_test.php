<?php
require_once __DIR__ . '/_lib.php';
$root = dirname(__DIR__);

$keys = sysctlKeys();
check('exactly the eight keys the operator asked for, and no others',
      count($keys) === 8 && array_diff(array_keys($keys), [
          'rmem_max', 'wmem_max', 'rmem_default', 'wmem_default',
          'netdev_max_backlog', 'udp_mem', 'udp_rmem_min', 'udp_wmem_min']) === [],
      implode(',', array_keys($keys)));
check('every key names a real sysctl and a unit', (function () use ($keys) {
    foreach ($keys as $k => $m) {
        if (!preg_match('/^net\.(core|ipv4)\.[a-z_]+$/', $m['sysctl'])) return false;
        if (!in_array($m['unit'], ['bytes', 'packets', 'pages3'], true)) return false;
        if ($m['what'] === '' || $m['label'] === '') return false;
    }
    return true;
})());
check('the two keys that touch every socket on the machine demand an acknowledgement',
      !empty($keys['rmem_default']['ack']) && !empty($keys['wmem_default']['ack']));
check('the ceilings do NOT, because raising a cap allocates nothing',
      empty($keys['rmem_max']['ack']) && empty($keys['wmem_max']['ack']));

check('the helper command is empty by default, so the feature does not exist until asked for',
      sysctlCommand([]) === '' && sysctlEnabled([]) === false);
check('enabling without a command still counts as off',
      sysctlEnabled(['sysctl_enabled' => '1']) === false);
check('enabled only with both', sysctlEnabled(['sysctl_enabled' => '1', 'sysctl_cmd' => 'sudo -n /x.sh']) === true);
check('a command with a shell metacharacter is refused', rootHelperCommandOk('sudo -n /x.sh; rm -rf /') === false);
check('without a command it is off', !sysctlEnabled(['sysctl_enabled' => '1', 'sysctl_cmd' => '']));
check('the confirmation window never goes below two minutes', sysctlConfirmSeconds(['sysctl_confirm_seconds' => '30']) === 120);
check('… and is rounded to whole minutes', sysctlConfirmSeconds(['sysctl_confirm_seconds' => '200']) === 180);
check('… and is capped', sysctlConfirmSeconds(['sysctl_confirm_seconds' => '99999']) === 900);

$st = ['mem_total_kb' => 11963528, 'page_size' => 4096, 'cpus' => 6,
       'values' => ['rmem_max' => '212992', 'rmem_default' => '212992', 'udp_mem' => '277407 369877 554814'],
       'socket' => ['rb' => 212992, 'drops' => 714562]];

check('a sane buffer is accepted', sysctlValidate('rmem_max', '8388608', $st) === '');
check('a buffer below one page is refused', sysctlValidate('rmem_max', '100', $st) !== '');
check('a buffer over the absolute ceiling is refused',
      str_contains(sysctlValidate('rmem_max', '4294967296', $st), 'above'));
$small = $st; $small['mem_total_kb'] = 524288;
check('… and on a small machine an eighth of RAM asks whether KiB was meant',
      str_contains(sysctlValidate('rmem_max', '100000000', $small), 'KiB'),
      sysctlValidate('rmem_max', '100000000', $small));
check('the backlog is refused above its ceiling, and the message shows the PER CPU multiplication',
      str_contains(sysctlValidate('netdev_max_backlog', '1000000', $st), 'per CPU'));
check('a sane backlog is accepted', sysctlValidate('netdev_max_backlog', '4000', $st) === '');

check('udp_mem: the value from the tuning guide is refused on this machine',
      sysctlValidate('udp_mem', '3145728 4194304 6291456', $st) !== '',
      sysctlValidate('udp_mem', '3145728 4194304 6291456', $st));
check('udp_mem: values that do not increase are refused',
      str_contains(sysctlValidate('udp_mem', '500000 400000 600000', $st), 'increasing'));
check('udp_mem: two numbers instead of three are refused',
      str_contains(sysctlValidate('udp_mem', '100 200', $st), 'three'));
check('udp_mem: doubling what the kernel itself chose is allowed',
      sysctlValidate('udp_mem', '554814 739754 1109628', $st) === '',
      sysctlValidate('udp_mem', '554814 739754 1109628', $st));
check('udp_mem: TRIPLING the min is refused, even though it is only 28% of RAM',
      str_contains(sysctlValidate('udp_mem', '832221 900000 1000000', $st), 'min'),
      sysctlValidate('udp_mem', '832221 900000 1000000', $st));
check('udp_mem: … and the refusal quotes the largest value it would accept',
      str_contains(sysctlValidate('udp_mem', '832221 900000 1000000', $st), 'pages'));
check('udp_mem: what this machine already has is acceptable',
      sysctlValidate('udp_mem', '277407 369877 554814', $st) === '');
check('an unknown key cannot be validated into existence',
      str_contains(sysctlValidate('kernel.panic', '1', $st), 'unknown'));

check('bytes are rendered the way a human checks them', sysctlHumanBytes(212992) === '208 KiB' && sysctlHumanBytes(8388608) === '8 MiB',
      sysctlHumanBytes(212992) . ' / ' . sysctlHumanBytes(8388608));
check('pages convert by the live page size', sysctlPagesToBytes(554814, 4096) === 2272518144);
check('a fourfold step is flagged', sysctlBigStep('rmem_max', '8388608', '212992') === true);
check('… and a modest one is not', sysctlBigStep('rmem_max', '262144', '212992') === false);

$vNoAsk = sysctlSocketVerdict(['socket' => ['rb' => 212992], 'values' => ['rmem_max' => '212992', 'rmem_default' => '212992']]);
check('verdict: a socket at the default means the program never asked',
      $vNoAsk['known'] === true && $vNoAsk['asks'] === false);
check('verdict: … and it says raising the ceiling alone would change nothing',
      str_contains($vNoAsk['text'], 'change nothing'));

$vClamped = sysctlSocketVerdict(['socket' => ['rb' => 425984], 'values' => ['rmem_max' => '212992', 'rmem_default' => '212992']]);
check('verdict: a socket at twice the ceiling is being clamped',
      $vClamped['asks'] === true && str_contains($vClamped['text'], 'clamped'));

$vFine = sysctlSocketVerdict(['socket' => ['rb' => 1000000], 'values' => ['rmem_max' => '8388608', 'rmem_default' => '212992']]);
check('verdict: a socket that chose its own size is neither',
      $vFine['asks'] === true && str_contains($vFine['text'], 'not being clamped'));
check('verdict: no measurement, no verdict', sysctlSocketVerdict([])['known'] === false);

if (is_dir($root . '/config')) {
    sysctlStateChange(static function (array &$s): void { $s = []; });
    $sock = static fn(int $drops): array => ['socket' => ['drops' => $drops]];
    check('losses: the first reading counts all there were', sysctlDropsLately($sock(714562)) === ['n' => 714562, 'since' => 0]);
    check('… and so does the one after it', sysctlDropsLately($sock(714562))['n'] === 714562);
    sysctlStateChange(static function (array &$s): void { $s['drops']['newer']['at'] = time() - 90000; });
    sysctlDropsLately($sock(714562));
    sysctlStateChange(static function (array &$s): void { $s['drops']['newer']['at'] = time() - 90000; });
    check('losses: what was lost long ago is not counted any more', sysctlDropsLately($sock(714562))['n'] === 0, json_encode(sysctlState()));
    check('… what is lost now is', sysctlDropsLately($sock(714700))['n'] === 138);
    check('losses: a restarted tracker starts from its own zero', sysctlDropsLately($sock(12)) === ['n' => 12, 'since' => 0]);
    sysctlStateChange(static function (array &$s): void { $s = []; });
}
$one = [10, 4000000000, 10, 10]; $even = [100010, 4000100000, 100010, 100010];
check('one core: work spread evenly since the last reading is spread, whatever the totals say', abs(sysctlSpreadFrom($one, $even, 15)['share'] - 0.25) < 0.001, json_encode(sysctlSpreadFrom($one, $even, 15)));
check('… a core that did it all is named', sysctlSpreadFrom([0, 0], [10, 990], 15) === ['busiest' => 1, 'share' => 0.99, 'new' => true]);
check('… a counter that ran over its 32 bits is not a core standing still', sysctlSpreadFrom([0, 4294967000], [100, 704], 15)['share'] > 0.9);
check('… and nothing is said from one reading, or from two an hour apart', sysctlSpreadFrom([1], [1, 2], 15) === null && sysctlSpreadFrom([0, 0], [1, 1], 7200) === null);

$stQuiet = $st + ['softnet_dropped' => 0, 'udp_pages_used' => 374, 'netns_shared' => true, 'systemd_run' => true, 'conflicts' => []];
$adv = sysctlAdvice($stQuiet, []);
$text = implode(' ', array_column($adv, 'text'));
check('advice: a queue that never overflowed is left alone, in as many words',
      str_contains($text, 'never overflowed') && str_contains($text, 'Leave it alone'));
check('advice: it names the SSH symptom, because that is what the operator actually saw',
      str_contains($text, 'SSH'));
check('advice: udp_mem is dismissed when nothing is near the pressure threshold',
      str_contains($text, 'raising udp_mem would change nothing'));
check('advice: the socket drops are reported as the one loss these buffers can fix',
      str_contains($text, 'discarded') && str_contains($text, '714,562'));

$stBusy = $stQuiet; $stBusy['softnet_dropped'] = 4211;
check('advice: a queue that HAS overflowed gets the opposite advice, and the per-CPU warning',
      str_contains(implode(' ', array_column(sysctlAdvice($stBusy, []), 'text')), 'only measurement that justifies'));

$stNs = $stQuiet; $stNs['netns_shared'] = false;
check('advice: a private network namespace is called out as a refusal, not a warning',
      (function ($a) { foreach ($a as $x) if ($x['level'] === 'bad' && str_contains($x['text'], 'namespace')) return true; return false; })(sysctlAdvice($stNs, [])));

$autoOn = sysctlAdvice($stQuiet, ['net_auto_enabled' => '1']);
check('advice: the automatic limiter is called out, because it reads this change as distress',
      (function ($a) { foreach ($a as $x) if ($x['level'] === 'bad' && str_contains($x['text'], 'automatic')) return true; return false; })($autoOn));
check('advice: … and is silent when it is off',
      !str_contains(implode(' ', array_column(sysctlAdvice($stQuiet, ['net_auto_enabled' => '0']), 'text')), 'automatic inbound limiter'));

$stConf = $stQuiet; $stConf['conflicts'] = ['/etc/sysctl.d/98-other.conf'];
check('advice: another file setting the same keys is reported, because it wins at the next boot',
      str_contains(implode(' ', array_column(sysctlAdvice($stConf, []), 'text')), '98-other.conf'));

$stNoRun = $stQuiet; $stNoRun['systemd_run'] = false;
check('advice: a missing systemd-run is stated plainly — the watchdog would be the janitor alone',
      str_contains(implode(' ', array_column(sysctlAdvice($stNoRun, []), 'text')), 'janitor timer'));

$sug = sysctlSuggest($stQuiet);
check('suggest: the ceiling is offered when the socket is losing packets', isset($sug['rmem_max']));
check('suggest: the default is offered ONLY because this socket never asks',
      isset($sug['rmem_default']) && str_contains($sug['rmem_default']['why'], 'never asks'));
$stAsks = $stQuiet; $stAsks['socket']['rb'] = 425984;
check('suggest: a tracker that DOES ask is not sent to the expensive key',
      !isset(sysctlSuggest($stAsks)['rmem_default']));
$stNoDrops = $stQuiet; $stNoDrops['socket']['drops'] = 0;
check('suggest: nothing at all is suggested when nothing is being lost', sysctlSuggest($stNoDrops) === []);
check('suggest: nothing about the send side while nobody has looked at it', !isset($sug['wmem_max']) && !isset($sug['wmem_default']));
$stSend = $stQuiet; $stSend['socket'] = ['rb' => 8388608, 'tb' => 212992, 'drops' => 900, 'waiting' => 0];
$stSend['values'] = ['rmem_max' => '8388608', 'rmem_default' => '8388608', 'wmem_max' => '212992', 'wmem_default' => '212992', 'udp_rmem_min' => '16384'];
sysctlStateChange(static function (array &$s): void { $s = []; });
$sendSug = sysctlSuggest($stSend);
check('suggest: packets lost behind a send buffer smaller than the receive one point at the send side, both keys',
      ($sendSug['wmem_max']['value'] ?? '') === '8388608' && ($sendSug['wmem_default']['value'] ?? '') === '8388608' && !isset($sendSug['rmem_max']), json_encode($sendSug));
$stSend['socket']['tb'] = 8388608; $stSend['values']['wmem_max'] = $stSend['values']['wmem_default'] = '8388608';
check('… and not once it is as large', !isset(sysctlSuggest($stSend)['wmem_default']));
$stWait = $stSend; $stWait['socket']['drops'] = 0; $stWait['socket']['waiting'] = 3;
sysctlStateChange(static function (array &$s): void { $s = []; });
check('advice: threads that stand waiting for the send buffer are named', str_contains(implode(' ', array_column(sysctlAdvice($stWait, []), 'text')), 'waiting for room in the send buffer right now: 3'));
$stBig = $stQuiet; $stBig['values'] = ['rmem_max' => '16777216', 'rmem_default' => '16777216', 'udp_rmem_min' => '65536']; $stBig['socket'] = ['rb' => 16777216, 'drops' => 900];
sysctlStateChange(static function (array &$s): void { $s = []; });
$bigSug = sysctlSuggest($stBig);
check('suggest: never less than there is', $bigSug !== [] && !array_filter($bigSug, static fn(array $x, string $k): bool => (int)$x['value'] <= (int)($stBig['values'][$k] ?? 0), ARRAY_FILTER_USE_BOTH), json_encode($bigSug));
$stBlind = $stQuiet; $stBlind['softnet_dropped'] = null;
check('advice: a counter that could not be read is not a zero', str_contains(implode(' ', array_column(sysctlAdvice($stBlind, []), 'text')), 'could not be read')
      && !str_contains(implode(' ', array_column(sysctlAdvice($stBlind, []), 'text')), 'never overflowed'));
sysctlStateChange(static function (array &$s): void { $s = []; });
check('suggest: the backlog is never suggested from here either', !isset($sug['netdev_max_backlog']));

if (is_dir($root . '/config')) {
    sysctlStateChange(static function (array &$s): void { $s = ['armed' => ['nonce' => 'x', 'deadline' => time() + 60], 'last_error' => 'e']; });
    sysctlStateChange(static function (array &$s): void { unset($s['armed']); });
    check('state: what was removed stays removed, the rest stays', !isset(sysctlState()['armed']) && sysctlState()['last_error'] === 'e', json_encode(sysctlState()));
    sysctlRequest('arm', ['nonce' => 'deadbeef', 'seconds' => 120, 'pairs' => ['rmem_max=8388608']]);
    check('state: a request records the operation and its arguments',
          (sysctlState()['request']['op'] ?? '') === 'arm' && (sysctlState()['request']['nonce'] ?? '') === 'deadbeef');
} else {
    skip('state file', 'no config/ directory in this checkout');
}

check('the janitor tick refuses to run under anything but the CLI',
      str_contains(file_get_contents($root . '/includes/sysctl.php'), "if (PHP_SAPI !== 'cli') return \$out;"));

check('a new site leaves the kernel alone', !sysctlEnabled(settingsFresh()));
check('the values themselves are no settings, so a form cannot change the kernel', array_intersect(array_keys(settingsRegistry()), array_keys(sysctlKeys())) === []);
foreach (['admin/sysctl_status', 'admin/sysctl_apply', 'admin/sysctl_test'] as $ep) check('routing: ' . $ep, apiKnows($ep));
check('the janitor performs the writes', str_contains(file_get_contents($root . '/tools/janitor.php'), 'sysctlTick($cfg)'));

$bash = testBash();
$helper = $root . '/tools/opentracker/tracker-sysctl.sh';
if ($bash === null || !trackerExecAvailable() || !is_file($helper)) {
    skip('helper end to end', 'no usable bash (or exec() disabled) — run this suite on the server for that half');
} else {
    $tmp = sys_get_temp_dir() . '/sysctl_test_' . getmypid();
    @mkdir($tmp . '/bin', 0777, true);
    @mkdir($tmp . '/proc/net/core', 0777, true);
    @mkdir($tmp . '/proc/net/ipv4', 0777, true);
    @mkdir($tmp . '/sysctl.d', 0777, true);
    @mkdir($tmp . '/state', 0777, true);
    $posix = testPosix(...);
    file_put_contents($tmp . '/proc/net/core/rmem_max', "212992\n");
    file_put_contents($tmp . '/proc/net/core/wmem_max', "212992\n");
    file_put_contents($tmp . '/proc/net/core/rmem_default', "212992\n");
    file_put_contents($tmp . '/proc/net/core/wmem_default', "212992\n");
    file_put_contents($tmp . '/proc/net/core/netdev_max_backlog', "1000\n");
    file_put_contents($tmp . '/proc/net/ipv4/udp_mem', "277407\t369877\t554814\n");
    file_put_contents($tmp . '/proc/net/ipv4/udp_rmem_min', "4096\n");
    file_put_contents($tmp . '/proc/net/ipv4/udp_wmem_min', "4096\n");

    file_put_contents($tmp . '/bin/id', "#!/bin/bash\n[ \"\$1\" = \"-u\" ] && { echo 0; exit 0; }\nexec /usr/bin/id \"\$@\"\n");
    file_put_contents($tmp . '/bin/systemctl', "#!/bin/bash\nexit 0\n");
    @chmod($tmp . '/bin/id', 0755);
    @chmod($tmp . '/bin/systemctl', 0755);
    $pathBefore = (string)getenv('PATH');
    putenv('PATH=' . $tmp . DIRECTORY_SEPARATOR . 'bin' . PATH_SEPARATOR . $pathBefore);

    foreach ([
        'SYSCTL_D_DIR'  => $posix($tmp . '/sysctl.d'),
        'CONF_FILE'     => $posix($tmp . '/sysctl.d/99-tracker-panel.conf'),
        'STATE_DIR'     => $posix($tmp . '/state'),
        'BASELINE_FILE' => $posix($tmp . '/state/sysctl-baseline.json'),
        'ARM_FILE'      => $posix($tmp . '/state/sysctl-armed.json'),
        'PROC_SYS'      => $posix($tmp . '/proc'),
        'SYSTEMD_RUN'   => '/nonexistent-systemd-run',
    ] as $ev => $val) putenv($ev . '=' . $val);
    $run = static function (string $args) use ($bash, $helper, $posix): array {
        $cmd = $bash . ' ' . escapeshellarg($posix($helper)) . ' ' . $args . ' 2>&1';
        $out = []; $rc = null;
        @exec($cmd, $out, $rc);
        $json = null;
        foreach (array_reverse($out) as $line) {
            $line = trim($line);
            if ($line !== '' && $line[0] === '{') { $json = json_decode($line, true); if (is_array($json)) break; $json = null; }
        }
        return ['rc' => (int)$rc, 'out' => implode("\n", $out), 'json' => $json];
    };

    $r = $run('status');
    check('helper: status answers with JSON', is_array($r['json']) && ($r['json']['ok'] ?? null) === true, $r['out']);
    check('helper: it reads all eight values out of the tree',
          count((array)($r['json']['values'] ?? [])) === 8, json_encode($r['json']['values'] ?? null));
    check('helper: udp_mem comes back as three numbers on one line',
          ($r['json']['values']['udp_mem'] ?? '') === '277407 369877 554814', $r['json']['values']['udp_mem'] ?? '');
    check('helper: no file of ours yet', ($r['json']['file_present'] ?? null) === false);
    check('helper: it reports the page size rather than assuming one', is_int($r['json']['page_size'] ?? null));

    file_put_contents($tmp . '/bin/ss', "#!/bin/bash
cat <<'OUT'
UNCONN 1280   0      *:6969   *:*
	 skmem:(r1280,rb212992,t0,tb212992,f0,w0,o0,bl0,d100)
UNCONN 0      0      *:6969   *:*
	 users:((\"opentracker\",pid=77,fd=5)) skmem:(r0,rb212992,t0,tb425984,f0,w0,o0,bl0,d250)
OUT
");
    foreach ([1 => 'sock_alloc_send_pskb', 2 => '__skb_wait_for_more_packets', 3 => 'sock_alloc_send_pskb'] as $task => $where) {
        @mkdir("$tmp/kernel/77/task/$task", 0777, true);
        file_put_contents("$tmp/kernel/77/task/$task/wchan", $where);
    }
    @mkdir("$tmp/kernel/net", 0777, true);
    file_put_contents("$tmp/kernel/net/softnet_stat", "0000a1b2 00000010 00000001\n0000ffff 0000000a 00000000\n");
    putenv('PROC_DIR=' . $posix($tmp . '/kernel'));
    @chmod($tmp . '/bin/ss', 0755);
    $rs = $run('status');
    check('helper: drops and queue are summed over every socket on the port, the buffer is read once',
          ($rs['json']['socket']['drops'] ?? null) === 350 && ($rs['json']['socket']['queued'] ?? null) === 1280
          && ($rs['json']['socket']['rb'] ?? null) === 212992, json_encode($rs['json']['socket'] ?? null));
    check('helper: the largest send buffer, and the threads that stand waiting for room in it', ($rs['json']['socket']['tb'] ?? null) === 425984 && ($rs['json']['socket']['waiting'] ?? null) === 2, json_encode($rs['json']['socket'] ?? null));
    check('helper: the overflow counter is read as hexadecimal, without gawk', ($rs['json']['softnet_dropped'] ?? null) === 26, json_encode($rs['json']['softnet_dropped'] ?? null));
    unlink("$tmp/kernel/net/softnet_stat");
    check('… and is null when it cannot be read', array_key_exists('softnet_dropped', (array)$run('status')['json']) && $run('status')['json']['softnet_dropped'] === null);
    @unlink($tmp . '/bin/ss');

    foreach (['preview kernel.panic=1' => 'unknown key',
              'preview rmem_max=10' => 'below',
              'preview udp_mem=600000_500000_700000' => 'increasing',
              'preview netdev_max_backlog=999999' => 'PER CPU'] as $args => $why) {
        $bad = $run($args);
        check('helper: refuses ' . $args . ' and says why', ($bad['json']['ok'] ?? true) === false && str_contains((string)($bad['json']['error'] ?? ''), $why), $bad['out']);
    }
    check('helper: nothing was written by a refused preview', !is_file($tmp . '/sysctl.d/99-tracker-panel.conf'));

    $pv = $run('preview rmem_max=8388608 udp_rmem_min=16384');
    check('helper: preview renders the file it would write',
          ($pv['json']['ok'] ?? false) && str_contains((string)($pv['json']['content'] ?? ''), 'net.core.rmem_max = 8388608'),
          $pv['out']);
    check('helper: preview mentions only the keys asked for',
          !str_contains((string)($pv['json']['content'] ?? ''), 'rmem_default'));
    check('helper: preview writes nothing', !is_file($tmp . '/sysctl.d/99-tracker-panel.conf'));

    $arm = $run('arm 120 abc123 rmem_max=8388608 udp_rmem_min=16384');
    check('helper: arm succeeds against a writable tree', ($arm['json']['ok'] ?? false) === true, $arm['out']);
    check('helper: it reports per-key whether the write actually landed',
          ($arm['json']['keys']['rmem_max']['landed'] ?? null) === true
          && ($arm['json']['all_landed'] ?? null) === true, json_encode($arm['json']['keys'] ?? null));
    check('helper: the running value really changed', trim((string)@file_get_contents($tmp . '/proc/net/core/rmem_max')) === '8388608');
    check('helper: the baseline was captured BEFORE the change', is_file($tmp . '/state/sysctl-baseline.json'));
    $base = json_decode((string)@file_get_contents($tmp . '/state/sysctl-baseline.json'), true);
    check('helper: … and it records what the machine had, not what it has now',
          ($base['values']['rmem_max'] ?? '') === '212992', json_encode($base['values'] ?? null));
    check('helper: with no systemd-run, it says the watchdog could not be scheduled rather than pretending',
          ($arm['json']['watchdog'] ?? '') === 'none', (string)($arm['json']['watchdog'] ?? ''));
    check('helper: still nothing in /etc — a reboot is a complete undo until confirm',
          !is_file($tmp . '/sysctl.d/99-tracker-panel.conf'));

    $two = $run('arm 120 def456 wmem_max=4194304');
    check('helper: a second change is refused while the first one waits', ($two['json']['ok'] ?? true) === false
          && trim((string)@file_get_contents($tmp . '/proc/net/core/wmem_max')) === '212992', $two['out']);
    $over = json_decode((string)file_get_contents($tmp . '/state/sysctl-armed.json'), true);
    file_put_contents($tmp . '/state/sysctl-armed.json', json_encode(['deadline' => time() - 5] + $over));
    $late = $run('confirm abc123');
    check('helper: a change whose time is over cannot be kept any more', ($late['json']['ok'] ?? true) === false, $late['out']);
    $two = $run('arm 120 def456 rmem_max=4194304');
    check('helper: … and once its time is over, it is undone before the next one', ($two['json']['ok'] ?? false) === true
          && trim((string)@file_get_contents($tmp . '/proc/net/ipv4/udp_rmem_min')) === '4096', $two['out']);
    $base2 = json_decode((string)@file_get_contents($tmp . '/state/sysctl-baseline.json'), true);
    check('helper: the next one does NOT overwrite the original baseline',
          ($base2['values']['rmem_max'] ?? '') === '212992', json_encode($base2['values'] ?? null));

    $bad = $run('confirm abc123');
    check('helper: confirm refuses a nonce that is not the armed one', ($bad['json']['ok'] ?? true) === false, $bad['out']);

    $ok = $run('confirm def456');
    check('helper: confirm writes the file', ($ok['json']['ok'] ?? false) === true && is_file($tmp . '/sysctl.d/99-tracker-panel.conf'), $ok['out']);
    $conf = (string)@file_get_contents($tmp . '/sysctl.d/99-tracker-panel.conf');
    check('helper: the file says how to undo it without the panel', str_contains($conf, 'revert'));
    check('helper: the file records the page size it was written with', str_contains($conf, 'page size at write time'));
    check('helper: the file contains only the confirmed key', str_contains($conf, 'net.core.rmem_max = 4194304') && !str_contains($conf, 'udp_rmem_min'));

    $rev = $run('revert');
    check('helper: revert puts back what the panel changed, and only that', ($rev['json']['ok'] ?? false) === true && ($rev['json']['restored'] ?? 0) === 1 && ($rev['json']['expected'] ?? 0) === 1, $rev['out']);
    check('helper: … and forgets the old state of the machine: the next change is made on the machine as it is then', !is_file($tmp . '/state/sysctl-baseline.json'));
    check('helper: the running value is back to the captured one',
          trim((string)@file_get_contents($tmp . '/proc/net/core/rmem_max')) === '212992');
    check('helper: udp_rmem_min is back too', trim((string)@file_get_contents($tmp . '/proc/net/ipv4/udp_rmem_min')) === '4096');
    check('helper: the file is gone', !is_file($tmp . '/sysctl.d/99-tracker-panel.conf') && ($rev['json']['file_removed'] ?? null) === true);
    check('helper: revert is idempotent', ($run('revert')['json']['ok'] ?? false) === true);

    $run('arm 120 a1a1 rmem_max=8388608 rmem_default=8388608');
    $run('confirm a1a1');
    $run('arm 120 b2b2 wmem_max=8388608 wmem_default=8388608');
    $pvm = $run('preview wmem_max=8388608 wmem_default=8388608');
    check('helper: preview shows the keys the file already holds next to the ones being changed',
          str_contains((string)($pvm['json']['content'] ?? ''), 'net.core.rmem_default = 8388608')
          && str_contains((string)($pvm['json']['content'] ?? ''), 'net.core.wmem_default = 8388608'), $pvm['out']);
    $run('confirm b2b2');
    $conf2 = (string)@file_get_contents($tmp . '/sysctl.d/99-tracker-panel.conf');
    check('helper: confirming one change keeps the keys an earlier confirm wrote',
          str_contains($conf2, 'net.core.rmem_max = 8388608') && str_contains($conf2, 'net.core.rmem_default = 8388608')
          && str_contains($conf2, 'net.core.wmem_max = 8388608') && str_contains($conf2, 'net.core.wmem_default = 8388608'), $conf2);
    check('helper: … each of them once',
          substr_count($conf2, 'net.core.rmem_max') === 1 && substr_count($conf2, 'net.core.wmem_default') === 1, $conf2);
    check('helper: status says what the panel holds for good', ($run('status')['json']['managed'] ?? null) == ['rmem_max' => '8388608', 'rmem_default' => '8388608', 'wmem_max' => '8388608', 'wmem_default' => '8388608']);
    $run('arm 120 e5e5 netdev_max_backlog=2000');
    $can = $run('cancel');
    check('helper: "undo now" undoes the change on trial and leaves the four kept ones', ($can['json']['ok'] ?? false) === true
          && trim((string)@file_get_contents($tmp . '/proc/net/core/netdev_max_backlog')) === '1000'
          && trim((string)@file_get_contents($tmp . '/proc/net/core/rmem_max')) === '8388608'
          && (string)@file_get_contents($tmp . '/sysctl.d/99-tracker-panel.conf') === $conf2, $can['out']);
    $run('arm 120 c3c3 wmem_default=4194304');
    $wd2 = $run('revert --watchdog');
    check('helper: a watchdog revert undoes only the unconfirmed change, back to the confirmed value',
          trim((string)@file_get_contents($tmp . '/proc/net/core/wmem_default')) === '8388608', $wd2['out']);
    check('helper: … leaves the confirmed keys running',
          trim((string)@file_get_contents($tmp . '/proc/net/core/rmem_max')) === '8388608');
    check('helper: … and keeps the file the next boot reads',
          (string)@file_get_contents($tmp . '/sysctl.d/99-tracker-panel.conf') === $conf2
          && ($wd2['json']['file_removed'] ?? null) === false, $wd2['out']);
    $idle = $run('revert --watchdog');
    check('helper: a watchdog with nothing armed changes nothing',
          ($idle['json']['ok'] ?? false) === true && ($idle['json']['restored'] ?? null) === 0
          && (string)@file_get_contents($tmp . '/sysctl.d/99-tracker-panel.conf') === $conf2
          && trim((string)@file_get_contents($tmp . '/proc/net/core/rmem_max')) === '8388608', $idle['out']);
    $run('revert');
    check('helper: an explicit revert still restores the captured values and removes the file',
          !is_file($tmp . '/sysctl.d/99-tracker-panel.conf')
          && trim((string)@file_get_contents($tmp . '/proc/net/core/rmem_max')) === '212992');

    $run('arm 120 d4d4 rmem_max=8388608 udp_rmem_min=16384');
    $run('confirm d4d4');
    $was = json_decode((string)file_get_contents($tmp . '/state/sysctl-baseline.json'), true);
    $was['values']['rmem_max'] = '999999999999';
    file_put_contents($tmp . '/state/sysctl-baseline.json', json_encode($was));
    $bad = $run('revert');
    check('helper: revert re-validates the baseline instead of replaying it, and does not call half an undo a whole one',
          ($bad['json']['ok'] ?? true) === false && trim((string)@file_get_contents($tmp . '/proc/net/core/rmem_max')) === '8388608' && is_file($tmp . '/sysctl.d/99-tracker-panel.conf'), $bad['out']);
    check('helper: … while still restoring the values that are sane',
          trim((string)@file_get_contents($tmp . '/proc/net/ipv4/udp_rmem_min')) === '4096');
    $was['values']['rmem_max'] = '212992';
    file_put_contents($tmp . '/state/sysctl-baseline.json', json_encode($was));
    $run('revert');

    file_put_contents($tmp . '/state/sysctl-baseline.json', '');
    check('helper: an empty record is no record, and the answer stays readable', is_array($run('status')['json']) && $run('status')['json']['baseline'] === null);
    $run('arm 120 f6f6 rmem_max=8388608');
    check('helper: … a new one is made before anything changes', (json_decode((string)file_get_contents($tmp . '/state/sysctl-baseline.json'), true)['values']['rmem_max'] ?? '') === '212992');
    $run('confirm f6f6');
    file_put_contents($tmp . '/state/sysctl-baseline.json', '');
    $no = $run('arm 120 a7a7 wmem_max=8388608');
    check('helper: … but not when the panel already keeps something: then it says what to do', ($no['json']['ok'] ?? true) === false && str_contains((string)$no['json']['error'], 'damaged'), $no['out']);
    file_put_contents($tmp . '/state/sysctl-baseline.json', json_encode($was));
    $run('revert');

    $run('arm 120 abab rmem_max=8388608');
    rename($tmp . '/sysctl.d', $tmp . '/sysctl.away');
    $kept = $run('confirm abab');
    check('helper: a change is kept although its file cannot be written yet', ($kept['json']['ok'] ?? false) === true && ($kept['json']['deferred'] ?? false) === true, $kept['out']);
    $run('revert --watchdog');
    check('… the scheduled undo leaves it alone', trim((string)@file_get_contents($tmp . '/proc/net/core/rmem_max')) === '8388608');
    rename($tmp . '/sysctl.away', $tmp . '/sysctl.d');
    check('… and the janitor finishes it', ($run('confirm abab')['json']['confirmed'] ?? false) === true && str_contains((string)file_get_contents($tmp . '/sysctl.d/99-tracker-panel.conf'), 'rmem_max = 8388608') && !is_file($tmp . '/state/sysctl-armed.json'));

    if (is_dir($root . '/config')) {
        $on = ['sysctl_enabled' => '1', 'sysctl_cmd' => 'bash tools/opentracker/tracker-sysctl.sh'];
        chdir($root);
        $state = static function (array $with): void { sysctlStateChange(static function (array &$s) use ($with): void { $s = $with; }); };
        $state(['request' => ['op' => 'arm', 'at' => 5, 'nonce' => 'cdcd', 'seconds' => 120, 'pairs' => ['wmem_max=8388608']], 'last_revert_at' => 7, 'last_revert_reason' => 'not_confirmed']);
        $t = sysctlTick($on);
        $s = sysctlState();
        check('tick: a change that was asked for is made and is on trial', $t['did'] === 'arm' && $t['ok'] && ($s['armed']['nonce'] ?? '') === 'cdcd' && !isset($s['request']), json_encode([$t, $s]));
        check('… and the note about an older one that undid itself is gone', !isset($s['last_revert_at']));
        sysctlStateChange(static function (array &$s): void { $s['armed']['deadline'] = time() - 1; });
        $broken = ['sysctl_cmd' => 'bash tools/opentracker/no-such-helper.sh'] + $on;
        $t = sysctlTick($broken);
        $s = sysctlState();
        check('tick: an undo that failed is not called done: the change stays on the card, with the reason', !$t['ok'] && isset($s['armed']) && !empty($s['last_error']) && !isset($s['last_revert_at']), json_encode([$t, $s]));
        $t = sysctlTick($on);
        $s = sysctlState();
        check('… and is tried again', $t['ok'] && !isset($s['armed']) && $s['last_error'] === null && $s['last_revert_at'] >= time() - 5 && $s['last_revert_reason'] === 'not_confirmed'
              && trim((string)@file_get_contents($tmp . '/proc/net/core/wmem_max')) === '212992', json_encode([$t, $s]));
        sysctlRequest('revert');
        $t = sysctlTick($broken);
        check('tick: a full undo that failed stays asked for', !$t['ok'] && (sysctlState()['request']['op'] ?? '') === 'revert');
        $asked = sysctlState()['request'];
        sysctlRequest('cancel');
        sysctlStateChange(static function (array &$s) use ($asked): void { sysctlServed($s, $asked); });
        check('state: a request that came in while another was served is not lost', (sysctlState()['request']['op'] ?? '') === 'cancel', json_encode(sysctlState()));
        $state([]);
    }

    $chk = $run('check');
    check('helper: check answers with JSON and reports its version',
          is_array($chk['json']) && is_int($chk['json']['version'] ?? null), $chk['out']);
    check('helper: check notices the missing systemd-run', ($chk['json']['systemd_run'] ?? null) === false);

    putenv('PATH=' . $pathBefore);
    foreach (['SYSCTL_D_DIR', 'CONF_FILE', 'STATE_DIR', 'BASELINE_FILE', 'ARM_FILE', 'PROC_SYS', 'SYSTEMD_RUN', 'PROC_DIR'] as $ev) putenv($ev);
    foreach ([1, 2, 3] as $task) { @unlink("$tmp/kernel/77/task/$task/wchan"); @rmdir("$tmp/kernel/77/task/$task"); }
    foreach (['/kernel/77/task', '/kernel/77', '/kernel/net', '/kernel'] as $d) @rmdir($tmp . $d);
    array_map('unlink', glob($tmp . '/proc/net/core/*') ?: []);
    array_map('unlink', glob($tmp . '/proc/net/ipv4/*') ?: []);
    array_map('unlink', glob($tmp . '/sysctl.d/*') ?: []);
    array_map('unlink', glob($tmp . '/state/*') ?: []);
    array_map('unlink', glob($tmp . '/bin/*') ?: []);
    foreach (['/proc/net/core', '/proc/net/ipv4', '/proc/net', '/proc', '/sysctl.d', '/state', '/bin', ''] as $d) @rmdir($tmp . $d);
}

$stale = sysctlSocketVerdict(['socket' => ['rb' => 212992],
                              'values' => ['rmem_max' => 8388608, 'rmem_default' => 8388608]]);
check('a socket smaller than the current default reads as stale, not as a request',
      !empty($stale['stale']) && ($stale['asks'] ?? true) === false, $stale['text'] ?? '');
check('and the verdict names the restart as the fix',
      stripos($stale['text'] ?? '', 'restart') !== false);

$fresh = sysctlSocketVerdict(['socket' => ['rb' => 8388608],
                              'values' => ['rmem_max' => 8388608, 'rmem_default' => 8388608]]);
check('a socket at exactly the default reads as never asking',
      ($fresh['asks'] ?? true) === false && empty($fresh['stale']), $fresh['text'] ?? '');

$clamped = sysctlSocketVerdict(['socket' => ['rb' => 16777216],
                                'values' => ['rmem_max' => 8388608, 'rmem_default' => 212992]]);
check('a socket at twice the ceiling reads as asking and clamped',
      ($clamped['asks'] ?? false) === true && empty($clamped['stale']));

$spread = sysctlPacketSpread();
if (is_array($spread)) {
    check('it reports a share between 0 and 1', $spread['share'] > 0 && $spread['share'] <= 1);
    check('and names which core is busiest', is_int($spread['busiest']));
    check('and says whether RPS is on', is_bool($spread['rps_on']));
} else {
    skip('packet-spread detail', 'no /proc/net/softnet_stat on this machine');
}

finish();
