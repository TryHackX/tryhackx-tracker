<?php
require_once __DIR__ . '/_lib.php';
$root = dirname(__DIR__);

check('nice: default is -2', otNice([]) === -2);
check('nice: clamped to systemd\'s range', otNice(['ot_nice' => '-99']) === OT_NICE_MIN && otNice(['ot_nice' => '99']) === OT_NICE_MAX);
check('cpu weight: default 100', otCpuWeight([]) === 100);
check('cpu weight: clamped', otCpuWeight(['ot_cpu_weight' => '0']) === OT_WEIGHT_MIN && otCpuWeight(['ot_cpu_weight' => '999999']) === OT_WEIGHT_MAX);
check('nofile: default 65536', otLimitNofile([]) === 65536);
check('nofile: clamped', otLimitNofile(['ot_limit_nofile' => '1']) === OT_NOFILE_MIN);
check('workers: empty means leave alone', otUdpWorkers([]) === 0 && otUdpWorkers(['ot_udp_workers' => '']) === 0);
check('workers: a number is kept', otUdpWorkers(['ot_udp_workers' => '6']) === 6);
check('workers: rubbish is not a number', otUdpWorkers(['ot_udp_workers' => 'four']) === 0);

check('affinity: empty is fine', otValidAffinity(''));
check('affinity: a range', otValidAffinity('2-5'));
check('affinity: a list', otValidAffinity('0 2 4'));
check('affinity: a comma list', otValidAffinity('0,2,4'));
check('affinity: mixed', otValidAffinity('0,2-5'));
check('affinity: letters are refused', !otValidAffinity('two'));
check('affinity: a shell metacharacter is refused', !otValidAffinity('2-5; rm -rf /'));
check('affinity: a backwards range is refused', !otValidAffinity('5-2'));
check('affinity: a semicolon is refused', !otValidAffinity('0;1'));

check('command: the default is accepted', rootHelperCommandOk('sudo -n /usr/local/sbin/tracker-instance.sh'));
check('command: empty is refused', !rootHelperCommandOk(''));
check('command: a pipe is refused', !rootHelperCommandOk('sudo -n /bin/x | tee /etc/passwd'));
check('command: a semicolon is refused', !rootHelperCommandOk('sudo -n /bin/x; id'));
check('command: backticks are refused', !rootHelperCommandOk('sudo -n `id`'));

$a = otAdvice(['cpus' => 6, 'workers' => 4, 'workers_consistent' => true, 'rmem_max' => 212992, 'socket_drops' => 555378]);
$txt = implode(' ', array_column($a, 'text'));
check('advice: names the worker/core ratio', str_contains($txt, '4 UDP worker threads on 6 cores'), $txt);
check('advice: reports the receive-buffer cap', str_contains($txt, '212,992'), $txt);
check('advice: says packets were actually lost there', str_contains($txt, '555,378'), $txt);
check('advice: sends to the card that changes it, with no command to type', str_contains($txt, langFor('en', 'a.traffic.sy_head')) && !str_contains($txt, 'sudo'), $txt);
check('advice: a full buffer is a warning, not a note',
      in_array('warn', array_column($a, 'level'), true));

$b = otAdvice(['cpus' => 6, 'workers' => 4, 'workers_consistent' => false, 'rmem_max' => 8388608, 'socket_drops' => 0]);
$btxt = implode(' ', array_column($b, 'text'));
check('advice: disagreeing config files are called out', str_contains($btxt, 'disagree about the worker count'), $btxt);
check('advice: a big enough buffer is not mentioned at all', !str_contains($btxt, 'rmem_max'), $btxt);
$c = otAdvice(['cpus' => 2, 'workers' => 8, 'workers_consistent' => true, 'rmem_max' => 8388608, 'socket_drops' => 0]);
check('advice: more workers than cores is a warning',
      str_contains(implode(' ', array_column($c, 'text')), 'compete with each other'));
$d = otAdvice(['cpus' => 6, 'workers' => 4, 'workers_consistent' => true, 'rmem_max' => 8388608,
               'socket_drops' => 0, 'other_dropins' => ['override.conf', 'limits.conf']]);
check('advice: other drop-ins are named and declared untouched',
      str_contains(implode(' ', array_column($d, 'text')), 'never touched by the panel'));
$dtxt = implode(' ', array_column($d, 'text'));
check('advice: drop-in order is explained by name, not by "highest-numbered"',
      str_contains($dtxt, 'order of their names') && str_contains($dtxt, '10-limits.conf') && !str_contains($dtxt, 'highest-numbered'), $dtxt);
$ovr = otAdvice(['cpus' => 6, 'workers' => 6, 'workers_consistent' => true, 'rmem_max' => 8388608, 'socket_drops' => 0,
                 'overridden' => [['key' => 'Nice', 'wanted' => '-5', 'effective' => '-2', 'by' => ['override.conf']],
                                  ['key' => 'LimitNOFILE', 'wanted' => '200000', 'effective' => '65536', 'by' => ['limits.conf', 'override.conf']]]]);
$ovTxt = implode(' ', array_column($ovr, 'text'));
check('advice: a drop-in that wins over the panel\'s is a warning',
      count($ovr) === 1 && $ovr[0]['level'] === 'warn', json_encode($ovr));
check('advice: … naming the values and the files',
      str_contains($ovTxt, 'Nice, LimitNOFILE') && str_contains($ovTxt, 'override.conf, limits.conf') && str_contains($ovTxt, '90-tracker-panel.conf'), $ovTxt);
$ovr2 = otAdvice(['cpus' => 6, 'workers' => 6, 'workers_consistent' => true, 'rmem_max' => 8388608, 'socket_drops' => 0,
                  'overridden' => [['key' => 'CPUWeight', 'wanted' => '300', 'effective' => '100', 'by' => []]]]);
check('advice: … and says where to look when no file here is the cause',
      count($ovr2) === 1 && str_contains($ovr2[0]['text'], 'CPUWeight') && str_contains($ovr2[0]['text'], '/usr/lib') && !str_contains($ovr2[0]['text'], ':files'), json_encode($ovr2));
check('advice: nothing overruled means nothing said',
      otAdvice(['cpus' => 6, 'workers' => 6, 'workers_consistent' => true, 'rmem_max' => 8388608, 'socket_drops' => 0, 'overridden' => []]) === []);
$GLOBALS['__lang']['current'] = null; langInvalidate(); langInit(['default_language' => 'pl']);
$aPl = implode(' ', array_column(otAdvice(['cpus' => 6, 'workers' => 4, 'workers_consistent' => false, 'rmem_max' => 212992, 'socket_drops' => 555378,
                                           'other_dropins' => ['override.conf']]), 'text'));
$GLOBALS['__lang']['current'] = null; langInvalidate(); langInit(['default_language' => 'en'], null);
check('advice: said in the reader\'s language (Polish here), the numbers its way, the file names as they are',
      str_contains($aPl, 'Wątki UDP opentrackera: 4, rdzenie: 6') && str_contains($aPl, "212\u{00A0}992 B (net.core.rmem_max)")
      && str_contains($aPl, "zgubiło już pakiety: 555\u{00A0}378") && str_contains($aPl, langFor('pl', 'a.traffic.sy_head'))
      && str_contains($aPl, 'override.conf') && !str_contains($aPl, 'worker threads') && !str_contains($aPl, 'disagree'), $aPl);
$otSrc = implode('', array_map(fn($f) => (string)file_get_contents("$root/$f"), ['includes/opentracker.php', 'includes/roothelper.php', 'api/admin/ot_status.php']));
check('… and the card\'s failures are the dictionary\'s too (otRun(), admin/ot_status)',
      !str_contains($otSrc, "'No OpenTracker helper command is configured") && !str_contains($otSrc, "'PHP exec() is disabled")
      && !str_contains($otSrc, "'The helper did not answer") && str_contains($otSrc, "__('api.ot.no_helper')") && str_contains($otSrc, "__('api.helper.exec_disabled')"));

if (is_file($root . '/config/database.php')) {
    require_once $root . '/config/database.php';
    require_once $root . '/includes/settings.php';
    otMarkPending('');
    check('deferred apply: nothing pending to begin with', otPending() === '');
    $t = otTick(['ot_perf_cmd' => 'sudo -n /usr/local/sbin/tracker-instance.sh']);
    check('deferred apply: the tick does nothing when nothing is pending',
          $t['pending'] === false && $t['applied'] === false, json_encode($t));
    otMarkPending('apply');
    check('deferred apply: what was asked for survives a round trip through the state file', otPending() === 'apply');
    $t = otTick(['ot_perf_cmd' => '']);
    check('deferred apply: with no helper configured the tick stays quiet', $t['pending'] === false, json_encode($t));
    $t = otTick(['ot_perf_cmd' => '/nonexistent/nope.sh']);
    check('deferred apply: a broken helper is reported, not swallowed',
          $t['pending'] === true && $t['applied'] === false && $t['error'] !== null, json_encode($t));
    check('deferred apply: … and it stays pending so the next tick retries', otPending() === 'apply');
    netlimitStateUpdate(static function (array &$s): bool { $s['ot_apply_pending'] = true; return true; });
    check('deferred apply: what an older version left waiting is still an apply', otPending() === 'apply');
    otMarkPending('');
} else {
    skip('deferred apply', 'no local database configured — that half needs the state file');
}

$st = ['cpus' => 6, 'workers' => 6, 'nice' => -2, 'limit_nofile' => 65536, 'cpu_affinity' => '', 'running' => ['pid' => 9, 'workers' => 4, 'nice' => -2, 'limit_nofile' => 65536, 'cpu_affinity' => '0-5']];
check('waiting for a restart: more workers in the file than run', otWaitingForRestart($st) === [['key' => 'workers', 'now' => 4, 'next' => 6]], json_encode(otWaitingForRestart($st)));
$st['running'] = ['pid' => 9, 'workers' => null, 'nice' => 0, 'limit_nofile' => 1024, 'cpu_affinity' => '0-1'];
check('… the other three as well, and nothing about workers nobody could count', array_column(otWaitingForRestart($st), 'now') === [1024, 0, '0-1'], json_encode(otWaitingForRestart($st)));
check('… and nothing at all while the tracker does not run', otWaitingForRestart(['running' => null] + $st) === []);
check('cores: the spelling of Settings and the one of systemd are the same set', otAffinitySet('0,2-5') === otAffinitySet('0 2-5') && otAffinitySet('0 1 2') === otAffinitySet('0-2') && otAffinitySet('0-3') !== otAffinitySet('0-2')
      && otAffinitySet('') === []);

$bash = testBash();
$helper = $root . '/tools/opentracker/tracker-instance.sh';
check('helper script is in the repo', is_file($helper));

if ($bash === null || !trackerExecAvailable()) {
    skip('helper: end to end against a stub systemctl', 'no usable bash (or exec() disabled) — run this suite on the server for that half');
} else {
    $tmp = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'ot_test_' . getmypid();
    @mkdir($tmp . '/bin', 0777, true);
    @mkdir($tmp . '/dropin', 0777, true);
    $posix = static fn(string $p): string => str_replace('\\', '/', $p);

    file_put_contents($tmp . '/bin/systemctl', <<<'STUB'
#!/bin/bash
S="${OT_STUB_STATE:?}"
case "$1" in
  show) for a in "$@"; do case "$a" in -p) shift; k="$2";; esac; done
        k=""; for i in $(seq 1 $#); do :; done
        # -p NAME --value
        prev=""; for a in "$@"; do [ "$prev" = "-p" ] && k="$a"; prev="$a"; done
        grep -E "^$k=" "$S/props" 2>/dev/null | head -1 | cut -d= -f2- ; exit 0 ;;
  is-active) cat "$S/active" 2>/dev/null || echo inactive; exit 0 ;;
  cat) [ -f "$S/unit" ] && cat "$S/unit" && exit 0; exit 1 ;;
  daemon-reload) touch "$S/reloaded"; exit 0 ;;
  restart) echo active > "$S/active"; touch "$S/restarted"; exit 0 ;;
esac
exit 0
STUB);
    @chmod($tmp . '/bin/systemctl', 0755);
    @mkdir($tmp . '/state', 0777, true);
    file_put_contents($tmp . '/state/unit', "[Service]\n");
    file_put_contents($tmp . '/state/active', "active\n");
    file_put_contents($tmp . '/state/props', "Nice=-2\nCPUWeight=100\nCPUAffinity=\nLimitNOFILE=65536\n");
    file_put_contents($tmp . '/opentracker.conf.white', "listen.udp.workers 4\naccess.whitelist /x\n");
    file_put_contents($tmp . '/opentracker.conf.black', "listen.udp.workers 4\naccess.blacklist /y\n");

    putenv('OT_STUB_STATE=' . $posix($tmp . '/state'));
    putenv('OT_UNIT=opentracker');
    putenv('OT_DROPIN_DIR=' . $posix($tmp . '/dropin'));
    putenv('OT_CONFS=' . $posix($tmp . '/opentracker.conf.white') . ' ' . $posix($tmp . '/opentracker.conf.black'));
    putenv('SYSTEMCTL_BIN=' . $posix($tmp . '/bin/systemctl'));
    file_put_contents($tmp . '/bin/id', "#!/bin/bash\n[ \"\$1\" = \"-u\" ] && { echo 0; exit 0; }\nexec /usr/bin/id \"\$@\"\n");
    @chmod($tmp . '/bin/id', 0755);
    $pathBefore = (string)getenv('PATH');
    putenv('PATH=' . $tmp . DIRECTORY_SEPARATOR . 'bin' . PATH_SEPARATOR . $pathBefore);

    $run = static function (string $args) use ($bash, $helper, $posix): array {
        $cmd = $bash . ' ' . escapeshellarg($posix($helper)) . ' ' . $args . ' 2>&1';
        $out = []; $rc = null;
        @exec($cmd, $out, $rc);
        $txt = implode("\n", $out);
        $json = null;
        foreach (array_reverse($out) as $line) {
            $line = trim($line);
            if ($line !== '' && $line[0] === '{') { $json = json_decode($line, true); if (is_array($json)) break; $json = null; }
        }
        return ['rc' => (int)$rc, 'out' => $txt, 'json' => $json];
    };

    $r = $run('status');
    check('helper: status answers with JSON', is_array($r['json']) && ($r['json']['ok'] ?? null) === true, $r['out']);
    check('helper: reads the worker count out of the config', (int)($r['json']['workers'] ?? 0) === 4, $r['out']);
    check('helper: notices the two config files agree', ($r['json']['workers_consistent'] ?? null) === true);
    check('helper: no drop-in of ours yet', ($r['json']['dropin_present'] ?? null) === false);
    check('helper: … so nothing can be overruled', ($r['json']['overridden'] ?? null) === [], json_encode($r['json']['overridden'] ?? null));
    check('helper: every numeric field really is a number',
          is_int($r['json']['rmem_max'] ?? null) && is_int($r['json']['socket_drops'] ?? null)
          && is_int($r['json']['udp_sockets'] ?? null), json_encode($r['json']));

    check('helper: reports the clock ticks a second, or the panel cannot convert anything',
          is_int($r['json']['clk_tck'] ?? null), json_encode($r['json']['clk_tck'] ?? null));
    check('helper: reports machine-wide busy and idle ticks from the same clock',
          is_int($r['json']['cpu_busy_ticks'] ?? null) && is_int($r['json']['cpu_idle_ticks'] ?? null),
          json_encode([$r['json']['cpu_busy_ticks'] ?? null, $r['json']['cpu_idle_ticks'] ?? null]));
    check('helper: threads is always a list, even where there is no tracker to look at',
          is_array($r['json']['threads'] ?? null), json_encode($r['json']['threads'] ?? null));
    foreach ((array)($r['json']['threads'] ?? []) as $t) {
        check('helper: a thread entry carries tid, name and ticks, all of the right type',
              is_int($t['tid'] ?? null) && is_string($t['name'] ?? null) && is_int($t['ticks'] ?? null),
              json_encode($t));
        break;
    }

    $ssStub = "#!/bin/bash
cat <<'OUT'
UNCONN 1280   5376   *:6969   *:*
	 skmem:(r1280,rb212992,t5376,tb212992,f2816,w0,o0,bl0,d618712)
OUT
";
    file_put_contents($tmp . '/bin/ss', $ssStub);
    @chmod($tmp . '/bin/ss', 0755);
    $r2 = $run('status');
    check('helper: the socket drop counter is really parsed out of ss output',
          (int)($r2['json']['socket_drops'] ?? -1) === 618712, json_encode($r2['json']['socket_drops'] ?? null));

    file_put_contents($tmp . '/bin/ss', "#!/bin/bash
echo 'UNCONN 0 0 *:6969 *:*'
");
    @chmod($tmp . '/bin/ss', 0755);
    $r3 = $run('status');
    check('helper: a socket with no drop counter reads 0 rather than breaking the JSON',
          ($r3['json']['ok'] ?? null) === true && (int)($r3['json']['socket_drops'] ?? -1) === 0,
          json_encode($r3['json']['socket_drops'] ?? null));

    file_put_contents($tmp . '/bin/ss', "#!/bin/bash
cat <<'OUT'
UNCONN 0      0      *:6969   *:*
	 skmem:(r0,rb212992,t0,tb212992,f0,w0,o0,bl0,d100)
UNCONN 0      0      *:6969   *:*
	 skmem:(r0,rb212992,t0,tb212992,f0,w0,o0,bl0,d250)
OUT
");
    @chmod($tmp . '/bin/ss', 0755);
    $r4 = $run('status');
    check('helper: the drop counters of every socket on the port are summed (one socket per UDP worker)',
          (int)($r4['json']['socket_drops'] ?? -1) === 350, json_encode($r4['json']['socket_drops'] ?? null));
    check('helper: counts the UDP sockets on the tracker port', ($r4['json']['udp_sockets'] ?? null) === 2,
          json_encode($r4['json']['udp_sockets'] ?? null));
    check('helper: … and one socket is one', ($r3['json']['udp_sockets'] ?? null) === 1, json_encode($r3['json']['udp_sockets'] ?? null));

    $proc = $tmp . '/proc';
    foreach (['/4242/task/4242', '/4242/task/4250', '/4242/task/4251', '/4242/task/4252', '/4242/fd', '/net'] as $d) @mkdir($proc . $d, 0777, true);
    $stat = static fn(int $tid, int $u, int $s): string => "$tid (opentracker) S 1 4242 4242 0 -1 4194624 100 0 0 0 $u $s 0 0 20 0 11 0 100 0 0\n";
    file_put_contents("$proc/4242/task/4242/stat", $stat(4242, 10, 5));
    file_put_contents("$proc/4242/task/4250/stat", $stat(4250, 900, 100));
    file_put_contents("$proc/4242/task/4251/stat", $stat(4251, 1, 1));
    file_put_contents("$proc/4242/task/4252/stat", $stat(4252, 2, 0));
    file_put_contents("$proc/4242/task/4242/syscall", "232 0x3 0x7f0000 0x400 0xffffffff 0x0 0x0 0x7ffd0000 0x7f120000\n");
    file_put_contents("$proc/4242/task/4250/syscall", "45 0x7 0x7f2a0000 0x2000 0x0 0x7f2b0000 0x7f2c0000 0x7f2d0000 0x7f2e0000\n");
    file_put_contents("$proc/4242/task/4251/syscall", "202 0x5550000 0x80 0x0 0x0 0x0 0x0 0x7ffd0000 0x7f120000\n");
    file_put_contents("$proc/4242/task/4252/syscall", "45 0x9 0x7f2a0000 0x2000 0x0 0x7f2b0000 0x7f2c0000 0x7f2d0000 0x7f2e0000\n");
    file_put_contents("$proc/4242/fd/7", "socket:[777001]\n");
    file_put_contents("$proc/4242/fd/9", "socket:[888001]\n");
    file_put_contents("$proc/net/udp", "  sl  local_address rem_address   st tx_queue rx_queue tr tm->when retrnsmt   uid  timeout inode ref pointer drops\n"
        . "  1: 00000000:1B39 00000000:0000 07 00000000:00000000 00:00000000 00000000   107        0 777001 2 0000000000000000 0\n");
    file_put_contents("$proc/net/udp6", "  sl  local_address                         remote_address                        st tx_queue rx_queue tr tm->when retrnsmt   uid  timeout inode ref pointer drops\n");
    file_put_contents("$proc/uptime", "12345.67 54321.00\n");
    file_put_contents("$proc/4242/stat", $stat(4242, 10, 5));
    file_put_contents("$proc/4242/limits", "Limit                     Soft Limit           Hard Limit           Units     \nMax open files            1024                 524288               files     \n");
    file_put_contents("$proc/4242/status", "Name:\topentracker\nCpus_allowed_list:\t0-3\n");
    file_put_contents("$proc/stat", "cpu  100 20 30 5000 400 5 6 70 0 0\n");
    file_put_contents($tmp . '/state/props', "Nice=-2\nCPUWeight=100\nCPUAffinity=\nLimitNOFILE=65536\nMainPID=4242\n");
    file_put_contents($tmp . '/bin/pgrep', "#!/bin/bash\necho 9999\n");
    file_put_contents($tmp . '/bin/readlink', "#!/bin/bash\nf=\"\${@: -1}\"\n[ -f \"\$f\" ] || exit 1\nhead -1 \"\$f\"\n");
    file_put_contents($tmp . '/bin/uname', "#!/bin/bash\n[ \"\${1-}\" = -m ] && { echo x86_64; exit 0; }\nexec /usr/bin/uname \"\$@\"\n");
    foreach (['pgrep', 'readlink', 'uname'] as $b) @chmod($tmp . '/bin/' . $b, 0755);
    putenv('OT_PROC=' . $posix($proc));
    $r5 = $run('status');
    $byTid = [];
    foreach ((array)($r5['json']['threads'] ?? []) as $th) $byTid[(int)($th['tid'] ?? 0)] = $th;
    $dump = json_encode($r5['json']['threads'] ?? $r5['out']);
    check('helper: the thread whose id is the process id is the main thread', ($byTid[4242]['role'] ?? null) === 'main', $dump);
    check('helper: a thread waiting in recvfrom on a UDP socket is a UDP worker', ($byTid[4250]['role'] ?? null) === 'udp', $dump);
    check('helper: a thread waiting on anything else is a helper thread', ($byTid[4251]['role'] ?? null) === 'other', $dump);
    check('helper: a recvfrom on a socket that is not UDP is not a UDP worker', ($byTid[4252]['role'] ?? null) === 'other', $dump);
    check('helper: the ticks are still utime + stime', ($byTid[4250]['ticks'] ?? null) === 1000, $dump);
    check('helper: says when the sample was taken, so a reused answer is not taken for a new reading',
          ($r5['json']['uptime_cs'] ?? null) === 1234567, json_encode($r5['json']['uptime_cs'] ?? null));
    check('helper: what the running process has, beside what it will be started with', ($r5['json']['running'] ?? null) === ['pid' => 4242, 'nice' => 0, 'limit_nofile' => 1024, 'cpu_affinity' => '0-3', 'workers' => 2]
          && ($r5['json']['limit_nofile'] ?? null) === 65536 && ($r5['json']['nice'] ?? null) === -2, json_encode($r5['json']['running'] ?? null));
    check('helper: waiting for the disk is idle time, time taken by the host is not; together they are all of it',
          ($r5['json']['cpu_busy_ticks'] ?? null) === 231 && ($r5['json']['cpu_idle_ticks'] ?? null) === 5400 && ($r5['json']['cpu_iowait_ticks'] ?? null) === 400, json_encode([$r5['json']['cpu_busy_ticks'] ?? null, $r5['json']['cpu_idle_ticks'] ?? null]));
    $r7 = $run('status 7000');
    check('helper: sockets are counted on the port it is asked about', ($r7['json']['udp_sockets'] ?? null) === 0 && ($r5['json']['udp_sockets'] ?? null) === 2, json_encode($r7['json']['udp_sockets'] ?? null));
    file_put_contents($tmp . '/state/props', "Nice=-2\nCPUWeight=100\nCPUAffinity=\nLimitNOFILE=65536\nMainPID=0\n");
    check('helper: with nothing running there is nothing to compare', array_key_exists('running', (array)($run('status')['json'] ?? [])) && $run('status')['json']['running'] === null);
    file_put_contents($tmp . '/state/props', "Nice=-2\nCPUWeight=100\nCPUAffinity=\nLimitNOFILE=65536\n");
    putenv('OT_PROC');
    foreach (['pgrep', 'readlink', 'uname'] as $b) @unlink($tmp . '/bin/' . $b);
    $rm = static function (string $p) use (&$rm): void {
        if (is_dir($p)) { foreach ((array)scandir($p) as $e) if ($e !== '.' && $e !== '..') $rm($p . '/' . $e); @rmdir($p); }
        else @unlink($p);
    };
    $rm($proc);

    foreach (['apply 99 100 "" 65536' => 'nice out of range',
              'apply -2 0 "" 65536' => 'weight out of range',
              'apply -2 100 "nonsense" 65536' => 'affinity that systemd cannot parse',
              'apply -2 100 "" 10' => 'file limit too small',
              'workers 0' => 'zero workers',
              'workers 9999' => 'absurd worker count'] as $args => $what) {
        $bad = $run($args);
        check("helper: refuses $what", $bad['rc'] !== 0 && ($bad['json']['ok'] ?? null) === false, $bad['out']);
    }
    foreach (["0\\n0", "0\\rExecStartPre=+/x/y", "0\\n0-0\\rExecStartPre=+/x/y\\r#-0"] as $n => $value) {
        file_put_contents($tmp . '/lines.sh', "#!/bin/bash\nexec \"\$BASH\" \"\$1\" apply 0 100 \$'$value' 65536\n");
        $out = []; $rc = null;
        @exec($bash . ' ' . escapeshellarg($posix($tmp . '/lines.sh')) . ' ' . escapeshellarg($posix($helper)) . ' 2>&1', $out, $rc);
        check('helper: refuses more than one line in the list of cores, ' . ($n + 1), $rc !== 0 && str_contains(implode("\n", $out), '"ok":false'), implode("\n", $out));
    }
    @unlink($tmp . '/lines.sh');
    check('helper: nothing was written while validating', !is_file($tmp . '/dropin/90-tracker-panel.conf'));

    $r = $run('apply -5 200 "0-3" 131072 --dry-run');
    check('helper: dry-run renders without writing', ($r['json']['dry_run'] ?? null) === true && !is_file($tmp . '/dropin/90-tracker-panel.conf'));
    $content = (string)($r['json']['content'] ?? '');
    check('helper: the drop-in carries every value', str_contains($content, 'Nice=-5') && str_contains($content, 'CPUWeight=200')
          && str_contains($content, 'LimitNOFILE=131072') && str_contains($content, 'CPUAffinity=0-3'), $content);
    check('helper: it says whose file it is', str_contains($content, '[Service]') && str_contains($content, 'do not edit by hand'), $content);

    $r = $run('apply -2 100 "" 65536 --dry-run');
    check('helper: an unset affinity is omitted entirely', !str_contains((string)($r['json']['content'] ?? ''), 'CPUAffinity'), (string)($r['json']['content'] ?? ''));

    $r = $run('apply -5 200 "0-3" 131072');
    check('helper: apply writes the drop-in', $r['rc'] === 0 && is_file($tmp . '/dropin/90-tracker-panel.conf'), $r['out']);
    check('helper: … and reloads systemd', is_file($tmp . '/state/reloaded'));
    putenv('OT_DROPIN_DIR=' . $posix($tmp . '/opentracker.conf.white') . '/no-such-place');
    $owed = $run('apply -5 200 "0-3" 131072');
    check('helper: a folder that cannot be made is left to the janitor, like a file that cannot be written', ($owed['json']['ok'] ?? null) === true && ($owed['json']['deferred'] ?? null) === true, $owed['out']);
    putenv('OT_DROPIN_DIR=' . $posix($tmp . '/dropin'));

    file_put_contents($tmp . '/dropin/override.conf', "[Service]\nNice=-2\n");
    file_put_contents($tmp . '/dropin/limits.conf', "[Service]\nLimitNOFILE=65536\n");
    $r = $run('apply -1 300 "" 200000');
    check('helper: a second apply still only touches our file', $r['rc'] === 0
          && file_get_contents($tmp . '/dropin/override.conf') === "[Service]\nNice=-2\n"
          && file_get_contents($tmp . '/dropin/limits.conf') === "[Service]\nLimitNOFILE=65536\n");
    $r = $run('status');
    check('helper: status lists the files it does not own',
          in_array('override.conf', (array)($r['json']['other_dropins'] ?? []), true)
          && in_array('limits.conf', (array)($r['json']['other_dropins'] ?? []), true), json_encode($r['json']['other_dropins'] ?? null));

    $ovByKey = static function (array $json): array {
        $m = [];
        foreach ((array)($json['overridden'] ?? []) as $o) $m[(string)($o['key'] ?? '')] = $o;
        return $m;
    };
    $ov = $ovByKey((array)$r['json']);
    check('helper: status lists the values the loaded unit does not have as written',
          array_keys($ov) === ['Nice', 'CPUWeight', 'LimitNOFILE'], json_encode($r['json']['overridden'] ?? null));
    check('helper: … each with what the panel wrote and what systemd runs',
          ($ov['Nice']['wanted'] ?? '') === '-1' && ($ov['Nice']['effective'] ?? '') === '-2'
          && ($ov['LimitNOFILE']['wanted'] ?? '') === '200000' && ($ov['LimitNOFILE']['effective'] ?? '') === '65536', json_encode($ov));
    check('helper: … naming the file that wins', ($ov['Nice']['by'] ?? null) === ['override.conf']
          && ($ov['LimitNOFILE']['by'] ?? null) === ['limits.conf'], json_encode($ov));
    check('helper: … and naming nobody when the winner is not in this directory', ($ov['CPUWeight']['by'] ?? null) === [], json_encode($ov['CPUWeight'] ?? null));
    file_put_contents($tmp . '/dropin/10-extra.conf', "[Service]\nNice=-3\nCPUWeight=50\n");
    $r10 = $run('status');
    $ov10 = $ovByKey((array)$r10['json']);
    check('helper: a drop-in that sorts before ours is never blamed (10-extra.conf)',
          ($ov10['Nice']['by'] ?? null) === ['override.conf'] && ($ov10['CPUWeight']['by'] ?? null) === [], json_encode($ov10));
    check('helper: … but it is still listed as a drop-in the panel does not own',
          in_array('10-extra.conf', (array)($r10['json']['other_dropins'] ?? []), true));
    @unlink($tmp . '/dropin/10-extra.conf');
    file_put_contents($tmp . '/state/props', "Nice=-2\nCPUWeight=100\nCPUAffinity=\nLimitNOFILE=65536\nNeedDaemonReload=yes\n");
    check('helper: nothing is claimed while systemd still needs a daemon-reload',
          ($run('status')['json']['overridden'] ?? null) === []);
    file_put_contents($tmp . '/state/props', "Nice=-1\nCPUWeight=300\nCPUAffinity=\nLimitNOFILE=200000\n");
    check('helper: nothing is reported when systemd runs what the panel wrote',
          ($run('status')['json']['overridden'] ?? null) === []);
    file_put_contents($tmp . '/state/props', "Nice=-2\nCPUWeight=100\nCPUAffinity=\nLimitNOFILE=65536\n");

    $r = $run('workers 6');
    check('helper: workers written', $r['rc'] === 0 && (int)($r['json']['workers'] ?? 0) === 6, $r['out']);
    check('helper: … to BOTH mode files',
          str_contains((string)@file_get_contents($tmp . '/opentracker.conf.white'), 'listen.udp.workers 6')
          && str_contains((string)@file_get_contents($tmp . '/opentracker.conf.black'), 'listen.udp.workers 6'));
    check('helper: … without disturbing the rest of the config',
          str_contains((string)@file_get_contents($tmp . '/opentracker.conf.white'), 'access.whitelist /x')
          && str_contains((string)@file_get_contents($tmp . '/opentracker.conf.black'), 'access.blacklist /y'));
    check('helper: … and says opentracker will not notice until a restart',
          str_contains((string)($r['json']['why'] ?? ''), 'a reload does not pick it up'), $r['out']);

    file_put_contents($tmp . '/opentracker.conf.white', "access.whitelist /x\n");
    $r = $run('workers 3');
    check('helper: a config without the line gets it added',
          str_contains((string)@file_get_contents($tmp . '/opentracker.conf.white'), 'listen.udp.workers 3'), $r['out']);

    $r = $run('reset --dry-run');
    check('helper: reset --dry-run changes nothing', ($r['json']['dry_run'] ?? null) === true && is_file($tmp . '/dropin/90-tracker-panel.conf'));
    $r = $run('reset');
    check('helper: reset removes our drop-in', $r['rc'] === 0 && !is_file($tmp . '/dropin/90-tracker-panel.conf'), $r['out']);
    check('helper: reset leaves everybody else\'s files alone',
          is_file($tmp . '/dropin/override.conf') && is_file($tmp . '/dropin/limits.conf'));
    check('helper: reset does NOT undo the worker count',
          str_contains((string)@file_get_contents($tmp . '/opentracker.conf.black'), 'listen.udp.workers 3'),
          (string)@file_get_contents($tmp . '/opentracker.conf.black'));
    check('helper: … and says why', str_contains((string)($r['json']['note'] ?? ''), 'opentracker'), (string)($r['json']['note'] ?? ''));

    $r = $run('restart');
    check('helper: restart reports the service came back', $r['rc'] === 0 && ($r['json']['active'] ?? null) === true, $r['out']);

    $r = $run('check');
    check('helper: check answers with JSON', is_array($r['json']) && isset($r['json']['systemctl']), $r['out']);

    foreach (['/bin/systemctl', '/bin/id', '/dropin/override.conf', '/dropin/limits.conf', '/dropin/90-tracker-panel.conf',
              '/opentracker.conf.white', '/opentracker.conf.black', '/state/unit', '/state/active', '/state/props',
              '/state/reloaded', '/state/restarted'] as $f) @unlink($tmp . $f);
    foreach (['/bin', '/dropin', '/state', ''] as $d) @rmdir($tmp . $d);
    putenv('PATH=' . $pathBefore);
    foreach (['OT_STUB_STATE', 'OT_UNIT', 'OT_DROPIN_DIR', 'OT_CONFS', 'SYSTEMCTL_BIN'] as $v) putenv($v);
}

finish();
