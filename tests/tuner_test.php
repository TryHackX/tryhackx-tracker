<?php
require_once __DIR__ . '/_lib.php';
$root = dirname(__DIR__);

$tmp = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'tuner_test_' . getmypid();
@mkdir($tmp . '/bin', 0777, true);
$stateFile = $tmp . DIRECTORY_SEPARATOR . 'tuner_state.json';
putenv('TRACKER_TUNER_STATE=' . $stateFile);
$write = static function (array $st) use ($stateFile): void { file_put_contents($stateFile, json_encode($st)); };
$read  = static function () use ($stateFile): array { return json_decode((string)@file_get_contents($stateFile), true) ?: []; };

check('the state file honours the override', tunerStateFile() === $stateFile, tunerStateFile());
$write([]);

check('a run that wrote recently is alive', tunerIsAlive(['running' => true, 'updated_at' => time() - (TUNER_STALE_S - 5)]));
check('a run that stopped writing is not, whatever the flag says', !tunerIsAlive(['running' => true, 'updated_at' => time() - (TUNER_STALE_S + 1)]));
check('a panel touch does not count as a heartbeat',
      !tunerIsAlive(['running' => true, 'updated_at' => time() - 3600, 'panel_at' => time()]));

$r = tunerRequest(['steps' => 3, 'dwell' => 45, 'dry_run' => true, 'what' => 'outbound']);
$st = $read();
check('a request on an idle state is recorded', !empty($r['ok']) && ($st['requested']['steps'] ?? 0) === 3 && ($st['phase'] ?? '') === 'requested', json_encode($st));
check('… clamped', ($st['requested']['dwell'] ?? 0) === 45 && ($st['requested']['what'] ?? '') === 'outbound');
check('… and stamps panel_at, not the heartbeat', isset($st['panel_at']) && !isset($st['updated_at']), json_encode($st));

$write(['running' => true, 'phase' => 'baseline', 'updated_at' => time() - 3600, 'started_at' => time() - 3600, 'cancel' => time() - 1800]);
$r = tunerRequest(['steps' => 6, 'dwell' => 180]);
$st = $read();
check('a request on top of a dead run is accepted', !empty($r['ok']), json_encode($r));
check('… closes the dead run instead of leaving its flag', ($st['running'] ?? null) === false, json_encode($st));
check('… does not revive its heartbeat', (int)($st['updated_at'] ?? 0) <= time() - 3500, json_encode($st));
check('… and drops the old Stop flag, which would have ended the new run at its first sample', !isset($st['cancel']), json_encode($st));
check('… so the janitor may start it', !tunerIsAlive($st) && !empty($st['requested']));

$write(['running' => true, 'phase' => 'running', 'updated_at' => time() - 10]);
$r = tunerRequest(['steps' => 6, 'dwell' => 180]);
check('a request while a run is alive is refused', !empty($r['error']) && empty($read()['requested']), json_encode($r));

$write(['running' => true, 'phase' => 'running', 'updated_at' => time() - 10, 'requested' => ['steps' => 6]]);
tunerCancel();
$st = $read();
check('a Stop on a live run writes the flag the run reads between samples', !empty($st['cancel']) && ($st['running'] ?? null) === true, json_encode($st));
check('… and withdraws any pending request', !isset($st['requested']));

$write(['running' => true, 'phase' => 'baseline', 'updated_at' => time() - 3600]);
tunerCancel();
$st = $read();
check('a Stop on a dead run closes it rather than flagging it', ($st['running'] ?? null) === false && ($st['phase'] ?? '') === 'aborted' && !isset($st['cancel']), json_encode($st));
check('… and says what happened', !empty($st['error']), json_encode($st));

$write(['requested' => ['steps' => 6], 'phase' => 'requested']);
tunerCancel();
check('a Stop before the start simply withdraws the request', !isset($read()['requested']) && !isset($read()['cancel']));

$cfg = ['tuner_enabled' => '1'];
$write([]);
check('nothing to reap on an idle state', empty(tunerReap($cfg)['reaped']));
$write(['running' => true, 'updated_at' => time() - 5, 'restore' => ['mode' => 'limit', 'pps' => 1000]]);
check('a live run with a marker is left alone — the marker is normal while it runs', empty(tunerReap($cfg)['reaped']));
check('… and untouched', !empty($read()['restore']) && ($read()['running'] ?? null) === true);

$write(['running' => true, 'phase' => 'baseline', 'updated_at' => time() - 3600, 'started_at' => time() - 3600]);
$r = tunerReap($cfg);
$st = $read();
check('a dead run with nothing to restore is still closed', !empty($r['reaped']) && empty($r['restored']), json_encode($r));
check('… running=false, phase=aborted, and a reason', ($st['running'] ?? null) === false && ($st['phase'] ?? '') === 'aborted' && !empty($st['error']), json_encode($st));
check('… which stops the card from saying "stopped without finishing" for a week', !tunerStatus($cfg)['stale']);
check('a second reap does nothing', empty(tunerReap($cfg)['reaped']));

$py = '';
foreach (['python3', 'python'] as $cand) {
    $v = (string)@shell_exec($cand . ' --version 2>&1');
    if (preg_match('/^Python 3/', trim($v))) { $py = $cand; break; }
}
if ($py === '') {
    skip('reap with a marker', 'no python 3 on PATH');
} else {
    $asked = $tmp . DIRECTORY_SEPARATOR . 'firewall.args';
    $win = PHP_OS_FAMILY === 'Windows';
    $stub = $tmp . '/bin/firewall-stub' . ($win ? '.cmd' : '');
    $answers = static function (string $json, int $code) use ($stub, $asked, $win): void {
        file_put_contents($stub, $win ? "@echo off\r\necho %*>> \"$asked\"\r\necho $json\r\nexit /b $code\r\n" : "#!/bin/sh\necho \"\$@\" >> '$asked'\necho '$json'\nexit $code\n");
        @chmod($stub, 0755);
    };
    $pathWas = (string)getenv('PATH');
    putenv('PATH=' . $tmp . DIRECTORY_SEPARATOR . 'bin' . PATH_SEPARATOR . $pathWas);
    putenv('TRACKER_NET_LIMIT_CMD=' . basename($stub));
    $write(['running' => true, 'phase' => 'running', 'updated_at' => time() - 3600,
            'restore' => ['mode' => 'limit', 'pps' => 80000, 'burst' => 100, 'port' => 6969, 'egress_pps' => 0]]);
    $answers('{"ok":false,"error":"nft is busy"}', 1);
    $r = tunerReap($cfg + ['tuner_python' => $py]);
    $st = $read();
    check('a restore the firewall refuses is not called done, and the way back stays', !empty($r['reaped']) && $r['restored'] === false && !empty($st['restore']), json_encode([$r, $st]));
    check('… the card says it in red, with the reason', tunerStatus($cfg)['restore_failed'] === true && str_contains((string)$st['restore_result']['out'], 'nft is busy'), json_encode($st));
    check('… and no new run starts over it', tunerBlocked(['tuner_enabled' => '1']) === __('api.tuner.not_put_back'));
    $answers('{"ok":true}', 0);
    @unlink($asked);
    $r = tunerReap($cfg + ['tuner_python' => $py]);
    putenv('TRACKER_NET_LIMIT_CMD');
    putenv('PATH=' . $pathWas);
    check('… the next minute the firewall helper is asked for the old limit, and only through the command of this test',
          str_starts_with(trim((string)@file_get_contents($asked)), 'set 80000 100 6969'), (string)@file_get_contents($asked));
    $st = $read();
    check('a dead run with a marker is restored through tuner.py --restore', !empty($r['restored']), json_encode($r));
    check('… the marker is consumed', !isset($st['restore']), json_encode($st));
    check('… the result is recorded', isset($st['restore_result']), json_encode($st));
    check('… and the run is closed', ($st['running'] ?? null) === false && ($st['phase'] ?? '') === 'aborted', json_encode($st));
}

$write([]);
$netFile = netlimitStateFile();
$netWas = is_file($netFile) ? (string)file_get_contents($netFile) : null;
$on = ['tuner_enabled' => '1'];
check('an idle probe may start', tunerBlocked($on) === null && !tunerBusy(), (string)tunerBlocked($on));
check('… not next to the automatic mode, which moves the same limit', tunerBlocked($on + ['net_auto_enabled' => '1', 'net_limit_enabled' => '1']) === __('api.tuner.auto_on'));
netlimitStateUpdate(static function (array &$s): bool { $s['panic']['until'] = time() + 600; return true; });
check('… nor during "Throttle hard"', tunerBlocked($on) === __('api.tuner.window_on'));
$netWas === null ? @unlink($netFile) : file_put_contents($netFile, $netWas);
$write(['requested' => ['steps' => 6], 'phase' => 'requested']);
check('a run that is asked for already owns the limit', tunerBusy());
$write(['restore' => ['mode' => 'limit', 'pps' => 80000], 'restore_result' => ['ok' => false]]);
tunerForgetRestore();
check('a limit the owner sets afterwards is not undone by an old run', empty($read()['restore']) && !tunerStatus($on)['restore_failed']);
if ($py !== '') {
    $cases = [[170000, 95000, 0], [170000, 95000, 110000], [170000, 150000, 100000], [20000, 95000, 0], [0, 50000, 0], [200000, 0, 0], [1, 0, 0]];
    $code = 'import sys,json; sys.path.insert(0, sys.argv[1]); import tuner; print(json.dumps([[p[0], p[-1]] for p in (tuner.build_plan(a, l, 6, c) for a, l, c in json.loads(sys.argv[2].replace(chr(39), chr(34))))]))';
    $theirs = json_decode((string)shell_exec($py . ' -c ' . escapeshellarg($code) . ' ' . escapeshellarg($root . '/tools') . ' ' . escapeshellarg(json_encode($cases))), true);
    $ours = array_map(static fn(array $c): array => tunerBounds(...$c), $cases);
    check('the ends of the plan the owner reads before the start are the ones the probe tries', $ours === $theirs, json_encode([$ours, $theirs]));
}
check('without "Never more than" the probe stays under the limit in force', tunerBounds(170000, 95000, 0) === [76000, 95000]);

$stubOut = $tmp . DIRECTORY_SEPARATOR . 'helper.args'; $stubReply = $tmp . DIRECTORY_SEPARATOR . 'helper.reply';
file_put_contents($tmp . '/bin/probe-helper-stub', "#!/bin/sh\necho \"\$@\" >> \"\$STUB_OUT\"\ncat \"\$STUB_REPLY\"\n");
file_put_contents($tmp . '/bin/probe-helper-stub.cmd', "@echo off\r\necho %* >> \"%STUB_OUT%\"\r\ntype \"%STUB_REPLY%\"\r\n");
@chmod($tmp . '/bin/probe-helper-stub', 0755);
$pathBefore = (string)getenv('PATH');
putenv('PATH=' . $tmp . DIRECTORY_SEPARATOR . 'bin' . PATH_SEPARATOR . $pathBefore);
putenv('STUB_OUT=' . $stubOut);
putenv('STUB_REPLY=' . $stubReply);
putenv('INVOCATION_ID');
$cfgRun = ['tuner_enabled' => '1', 'net_limit_cmd' => 'probe-helper-stub', 'tuner_python' => 'python3'];

$write(['requested' => ['steps' => 4, 'dwell' => 60, 'dry_run' => true, 'what' => 'both', 'at' => time()], 'phase' => 'requested',
        'cancel' => time() - 100]);
file_put_contents($stubReply, "{\"ok\":true,\"started\":true,\"via\":\"unit\",\"unit\":\"tracker-probe.service\"}\n");
@unlink($stubOut);
$r = tunerSpawn($cfgRun);
$st = $read();
$asked = (string)@file_get_contents($stubOut);
check('the janitor asks the helper to start the probe as a unit', !empty($r['started']) && ($r['via'] ?? '') === 'unit', json_encode($r));
check('… with probe-start, the script, the mode and the request\'s numbers',
      str_contains($asked, 'probe-start') && str_contains($asked, 'tuner.py') && str_contains($asked, '--dry-run')
      && str_contains($asked, '--steps') && str_contains($asked, '4') && str_contains($asked, '--dwell') && str_contains($asked, '60')
      && str_contains($asked, '--what') && str_contains($asked, 'both'), $asked);
check('… the request is consumed and the launch recorded', !isset($st['requested']) && ($st['launch']['via'] ?? '') === 'unit' && ($st['phase'] ?? '') === 'starting', json_encode($st));
check('… and a stale Stop flag does not travel into the new run', !isset($st['cancel']), json_encode($st));

$write(['requested' => ['steps' => 6, 'dwell' => 180, 'dry_run' => false, 'what' => 'inbound', 'at' => time()], 'phase' => 'requested']);
file_put_contents($stubReply, "{\"ok\":false,\"error\":\"unknown action 'probe-start' — use: status | check\"}\n");
putenv('INVOCATION_ID=abcdef0123456789');
$r = tunerSpawn($cfgRun);
$st = $read();
check('an old helper under a systemd janitor is a recorded failure, not a background child that dies',
      empty($r['started']) && ($st['phase'] ?? '') === 'failed' && !empty($st['error']) && !isset($st['requested']), json_encode($st));
check('… naming what to do about it', str_contains((string)($st['error'] ?? ''), 'tracker-netlimit.sh'), (string)($st['error'] ?? ''));
check('… and the card is not "stale" over it', !tunerStatus($cfgRun)['stale'] && !tunerStatus($cfgRun)['running']);

$write(['requested' => ['steps' => 6, 'dwell' => 180, 'dry_run' => false, 'what' => 'inbound', 'at' => time()], 'phase' => 'requested']);
file_put_contents($stubReply, "{\"ok\":false,\"error\":\"a probe is already running as tracker-probe.service\"}\n");
$r = tunerSpawn($cfgRun);
$st = $read();
check('a refusal from the helper is carried to the card', ($st['phase'] ?? '') === 'failed' && str_contains((string)($st['error'] ?? ''), 'already running'), json_encode($st));

putenv('INVOCATION_ID');
if (PHP_OS_FAMILY === 'Windows') {
    skip('background fallback under cron', 'exec("… &") is a POSIX shape; not started from cmd.exe');
} else {
    $write(['requested' => ['steps' => 2, 'dwell' => 30, 'dry_run' => true, 'what' => 'inbound', 'at' => time()], 'phase' => 'requested']);
    file_put_contents($stubReply, "{\"ok\":false,\"no_systemd\":true,\"error\":\"systemd-run is not available here\"}\n");
    file_put_contents($tmp . '/bin/pystub', "#!/bin/sh\nexit 0\n"); @chmod($tmp . '/bin/pystub', 0755);
    $r = tunerSpawn($cfgRun + ['tuner_python' => 'pystub']);
    $st = $read();
    check('without systemd-run and outside systemd the probe is a background job', ($r['via'] ?? '') === 'background' && ($st['launch']['via'] ?? '') === 'background', json_encode($st));
}

$write(['requested' => ['steps' => 6, 'dwell' => 180, 'at' => time()], 'phase' => 'requested']);
check('a disabled probe is not started', empty(tunerSpawn(['tuner_enabled' => '0'])['started']) && !empty($read()['requested']));
$write(['requested' => ['steps' => 6, 'dwell' => 180, 'at' => time()], 'running' => true, 'updated_at' => time() - 5]);
check('nothing is started over a live run', empty(tunerSpawn($cfgRun)['started']));

$write(['running' => true, 'phase' => 'running', 'updated_at' => time() - 3600, 'panel_at' => time() - 10, 'launch' => ['via' => 'unit', 'at' => 1]]);
$s = tunerStatus($cfgRun);
check('stale = flagged running but silent', $s['stale'] && !$s['running']);
check('"updated" on the card is the newer of the two stamps', $s['updated_at'] >= time() - 15, (string)$s['updated_at']);
check('the card learns how the process was started, and the unit\'s name', ($s['launch']['via'] ?? '') === 'unit' && $s['unit'] === 'tracker-probe');
check('the card learns whether the helper is configured', $s['helper'] === true && tunerStatus(['tuner_enabled' => '1', 'net_limit_cmd' => ''])['helper'] === false);

check('targets: addresses and host names', tunerValidTarget('1.1.1.1') && tunerValidTarget('2606:4700:4700::1111')
      && tunerValidTarget('one.one.one.one') && tunerValidTarget('dns9.quad9.net.'));
check('targets: never anything ping could read as an option, nor anything that is not a name',
      !tunerValidTarget('-f') && !tunerValidTarget('--flood') && !tunerValidTarget('x$(id)') && !tunerValidTarget('')
      && !tunerValidTarget('a..b') && !tunerValidTarget('host-') && !tunerValidTarget(str_repeat('a', 64) . '.com'));
$pt = tunerParseTargets(" 1.1.1.1, 9.9.9.9;1.1.1.1\n ");
check('targets: split on spaces, commas or semicolons, de-duplicated in order', $pt['targets'] === ['1.1.1.1', '9.9.9.9'] && !$pt['bad'] && !$pt['too_many'], json_encode($pt));
check('targets: a bad entry is named (the save refuses it by name), never dropped quietly', tunerParseTargets('1.1.1.1 -f')['bad'] === ['-f']);
check('targets: more than ' . TUNER_TARGETS_MAX . ' is refused, ' . TUNER_TARGETS_MAX . ' are fine',
      tunerParseTargets('a b c d e')['too_many'] === true && tunerParseTargets('a b c d')['too_many'] === false);
check('targets: empty is a real answer — no pings', tunerParseTargets('') === ['targets' => [], 'bad' => [], 'too_many' => false]);

check('the schema adds the column to a site that has none, and only there',
      str_contains(schemaSource(), "if (!schemaColumnExists(\$db, 'net_samples', 'tcp_retrans_x10'))"));
$enT = langLoad('en'); $plT = langLoad('pl');
$tw = ['settings.tuner_targets', 'settings.tuner_targets_hint', 'settings.tuner_retrans_max', 'settings.tuner_retrans_max_hint',
       'settings.tuner_ping_loss_max', 'settings.tuner_ping_loss_max_hint', 'api.settings.tuner_target_invalid', 'api.settings.tuner_targets_too_many',
       'js.tuner.step_retrans', 'js.tuner.step_ping', 'js.tuner.outside_first', 'js.tuner.harm_outside', 'js.tuner.outside_rule'];
$missing = array_values(array_filter($tw, static fn($k) => empty($enT[$k]) || empty($plT[$k]) || $enT[$k] === $plT[$k]));
check('… its words, in English and in Polish', $missing === [], implode(', ', $missing));

$write(['running' => false, 'phase' => 'done', 'updated_at' => time() - 5,
        'baseline' => ['arriving_pps' => 170000, 'outside' => ['retrans_pct' => 15.6, 'ping_loss_pct' => 70.0]],
        'steps' => [['limit_pps' => 102000, 'ok' => false, 'outside' => true, 'harm_kind' => 'outside', 'harm' => 'the provider …',
                     'retrans_pct' => 15.6, 'ping_loss_pct' => 70.0]],
        'report' => ['outside_first' => 102000, 'outside_dry' => false, 'retrans_max' => 5.0, 'ping_loss_max' => 10.0,
                     'suggested_safe' => null, 'suggested_minimum' => null, 'summary' => 'Even at 102,000 pps …']]);
$s = tunerStatus($cfgRun);
check('the card gets the steps\' figures, the baseline outside and the report\'s verdict as the probe wrote them',
      ($s['steps'][0]['retrans_pct'] ?? null) === 15.6 && ($s['steps'][0]['harm_kind'] ?? '') === 'outside'
      && (float)($s['baseline']['outside']['ping_loss_pct'] ?? -1) === 70.0 && ($s['report']['outside_first'] ?? null) === 102000, json_encode($s['report']));
$tnJs = (string)file_get_contents($root . '/assets/js/admin-tuner.js');
check('… and writes them: two figures per step ("—" when there is none), the verdict and the first step\'s loss in the reader\'s language',
      str_contains($tnJs, 'text: retransWord(s.retrans_pct)') && str_contains($tnJs, 'text: pingWord(s.ping_loss_pct)')
      && str_contains($tnJs, "t.key('js.tuner.step_retrans_none')") && str_contains($tnJs, "s.harm_kind === 'outside' ? t.key('js.tuner.harm_outside')")
      && str_contains($tnJs, "t.key('js.tuner.outside_first', {n: num(rep.outside_first)})") && str_contains($tnJs, "t.key('js.tuner.no_value_outside')"));

if ($py === '') {
    skip('tuner.py: the rules outside the machine', 'no python 3 on PATH');
} else {
    $probe = $tmp . DIRECTORY_SEPARATOR . 'outside_cases.py';
    file_put_contents($probe, str_replace('@TOOLS@', str_replace('\\', '/', $root . '/tools'), <<<'PY'
import json, sys
sys.path.insert(0, '@TOOLS@')
import tuner

base = {'sockets': {'6969': 100}, 'softnet': {'dropped': 0}, 'load': {'per_core': 0.3}}
cfg = {'_tracker_port': '6969'}
def at(out, re_, p1, p2):
    return dict(base, tcp={'out': out, 'retrans': re_}, ping={'1.1.1.1': p1, '9.9.9.9': p2})
st0 = {'tcp': {'out': 100000, 'retrans': 1000}, 'ping': {'1.1.1.1': 0.0, '9.9.9.9': 0.0}}
cases = {
    'over_retrans': at(110000, 1600, 0.0, 0.0),     # 6.0 % resent
    'over_ping': at(110000, 1100, 40.0, 20.0),      # 1 % resent, pings 0, 0, 40, 20 -> 15 %
    'under_both': at(110000, 1400, 20.0, 0.0),      # 4 % resent, pings 5 %
    'missing': dict(base, tcp=None, ping=None),
}
out = {}
for name, now in cases.items():
    start = st0 if name != 'missing' else {'tcp': None, 'ping': None}
    out[name] = list(tuner.harm_detail(base, now, cfg, step_start=start, step_samples=[start, now]))
steps = [
    {'limit_pps': 60000, 'ok': True, 'harm': '', 'dropped_pps': 50000},
    {'limit_pps': 80000, 'ok': True, 'harm': '', 'dropped_pps': 30000},
    {'limit_pps': 100000, 'ok': False, 'outside': True, 'harm': 'x', 'dropped_pps': 10000},
]
later = tuner.summarise(steps, 110000, 175000, '')
first = tuner.summarise([dict(steps[2])], 170000, 175000, '')
out['later'] = {'safe': later['suggested_safe'], 'first': later['outside_first']}
out['first'] = {'safe': first['suggested_safe'], 'minimum': first['suggested_minimum'], 'first': first['outside_first'], 'summary': first['summary']}
print(json.dumps(out))
PY
    ));
    $raw = (string)@shell_exec($py . ' ' . escapeshellarg($probe) . ' 2>&1');
    $res = json_decode(trim($raw), true);
    $isNull = static fn($a, string $k): bool => is_array($a) && array_key_exists($k, $a) && $a[$k] === null;
    check('tuner.py: a step over tuner_retrans_max (6 % resent) is harm — outside the machine',
          is_array($res) && ($res['over_retrans'][0] ?? '') === 'outside' && str_contains($res['over_retrans'][1] ?? '', '6 %'), $raw);
    check('tuner.py: a step over tuner_ping_loss_max (15 % of pings lost) is harm too',
          is_array($res) && ($res['over_ping'][0] ?? '') === 'outside' && str_contains($res['over_ping'][1] ?? '', '15 %'), $raw);
    check('tuner.py: under both (4 % resent, 5 % lost) is not harm, and missing readings are not harm',
          is_array($res) && ($res['under_both'] ?? null) === ['', ''] && ($res['missing'] ?? null) === ['', ''], $raw);
    check('tuner.py: the suggestion is the highest step that passed every rule (80 000 below the step that lost packets)',
          is_array($res) && ($res['later']['safe'] ?? null) === 80000 && $isNull($res['later'] ?? null, 'first'), $raw);
    check('tuner.py: the first step already lost packets → said plainly, nothing suggested',
          is_array($res) && ($res['first']['first'] ?? null) === 100000 && $isNull($res['first'] ?? null, 'safe')
          && $isNull($res['first'] ?? null, 'minimum') && str_contains($res['first']['summary'] ?? '', 'Even at 100,000 pps this machine loses packets outside it'), $raw);
    @unlink($probe);
}

putenv('PATH=' . $pathBefore);
foreach (['TRACKER_TUNER_STATE', 'STUB_OUT', 'STUB_REPLY', 'INVOCATION_ID'] as $v) putenv($v);
foreach (glob($tmp . '/bin/*') ?: [] as $f) @unlink($f);
foreach ([$stateFile, $stateFile . '.tmp', $stubOut, $stubReply] as $f) @unlink($f);
@rmdir($tmp . '/bin'); @rmdir($tmp);

finish();
