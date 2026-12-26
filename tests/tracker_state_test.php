<?php
require_once __DIR__ . '/_backup.php';
$root = dirname(__DIR__);
foreach (['config/database.php', 'includes/settings.php', 'includes/schema.php', 'includes/whitelist.php', 'includes/schedule.php', 'includes/digest.php', 'includes/health.php', 'includes/cluster.php'] as $f) require_once "$root/$f";
$db = getDb();
langInit(getSettings($db));
$post = (getenv('TEST_FILES') ?: sys_get_temp_dir()) . '/mail/*.eml';
$before = glob($post) ?: [];
$mails = static fn(): array => array_map(static function (string $file): string {
    $text = (string)file_get_contents($file);
    preg_match_all('/base64\s+([A-Za-z0-9+\/=\s]+)/', $text, $parts);
    return $text . implode("\n", array_map(static fn(string $part): string => (string)base64_decode($part), $parts[1])) . quoted_printable_decode($text);
}, array_values(array_diff(glob($post) ?: [], $before)));
$b = new BackupBench();
if ($b->command() === null) { skip('the state of the tracker', 'the folder for temporary files has a space in its name'); finish(); }
$says = $b->tmp . '/says';
mkdir($says);
$program = static function (string $name, string $text) use ($b): string {
    file_put_contents("$b->tmp/bin/$name", "#!/bin/bash\n$text\n");
    chmod("$b->tmp/bin/$name", 0755);
    if (DIRECTORY_SEPARATOR === '\\') file_put_contents("$b->tmp/bin/$name.bat", '@bash "%~dp0' . $name . '" %*' . "\r\n");
    return 'bash ' . $b->posix("$b->tmp/bin/$name");
};
$program('systemctl', 'echo "$*" >> "$BENCH/says/asked"
case "$1" in
  show) case "$*" in *--value*) grep NRestarts= "$BENCH/says/show" | cut -d= -f2 ;; *) cat "$BENCH/says/show" ;; esac ;;
  is-active) grep -q "ActiveState=active" "$BENCH/says/show" ;;
  status) printf "opentracker.service\\nline one\\nline two\\nthe address is taken\\n" ;;
  *) exit 0 ;;
esac');
$service = static function (string $active, int $again = 0, string $load = 'loaded') use ($says): void { file_put_contents("$says/show", "LoadState=$load\nActiveState=$active\nNRestarts=$again\n"); };
$cfg = array_replace(getSettings($db), ['opentracker_service_name' => 'opentracker', 'opentracker_restart_use_sudo' => '0', 'tracker_mode' => 'blacklist', 'site_email' => 'owner@example.org',
                                        'tracker_mode_switch_cmd' => $program('switcher', 'echo "$*" >> "$BENCH/says/switched"; [ "$1" = --all ] && shift; cat "$BENCH/says/$1"; exit "$(cat "$BENCH/says/$1.code" 2>/dev/null || echo 0)"')]);
$GLOBALS['cfg'] = $cfg;
$switcher = static function (string $what, string $text, int $code = 0) use ($says): void { file_put_contents("$says/$what", $text . "\n"); file_put_contents("$says/$what.code", (string)$code); };

foreach ([['active', 0, 'active'], ['inactive', 0, 'stopped'], ['failed', 3, 'stopped'], ['activating', 7, 'looping'], ['activating', 0, 'active']] as [$active, $again, $want]) {
    $service($active, $again);
    check("a unit that is $active, started again $again times: $want", trackerServiceState($cfg, true) === $want, (string)trackerServiceState($cfg, true));
}
$service('inactive', 0, 'not-found');
check('a unit systemd does not know says nothing about the tracker', trackerServiceState($cfg, true) === null);
$service('active');
trackerServiceState($cfg, true);
$service('inactive');
check('the answer is kept for half a minute', trackerServiceState($cfg) === 'active');

$service('inactive');
trackerServiceState($cfg, true);
$w = getTrackerServiceWarnings($cfg);
check('the dashboard says it first, in red, and counts no more uptime', $w['level'] === 'danger' && $w['items'][0]['text'] === __('api.schedule.not_running') && $w['uptime_string'] === null, json_encode($w));
$switcher('status', 'black');
$h = healthReport($db, $cfg);
check('whoever watches this site from outside gets a 503', $h['http'] === 503 && in_array('The tracker is not running.', $h['body']['problems'], true), json_encode($h['body']['problems']));

$service('active');
$r = runTrackerServiceCommand('restart', $cfg, true);
check('a restart that holds is a success', $r['ok'] && !$r['gone'], json_encode($r));
$service('failed');
$r = runTrackerServiceCommand('restart', $cfg, true);
check('one that ends right away is not, and its last words are handed on', !$r['ok'] && $r['gone'] && str_ends_with($r['output'], 'the address is taken'), json_encode($r));
$service('active', 2);
check('nor one that systemd has to start again and again', runTrackerServiceCommand('restart', $cfg, true)['gone'] === true);
check('a reload does not mind that', runTrackerServiceCommand('reload', $cfg, true)['ok'] === true);

$service('active');
$switcher('status', "primary: white (running: black)\nblack");
check('the mode is that of the process', scheduleModeAgreement($cfg, true)['match'] === true);
$switcher('status', "primary: white (running: stopped)\nstopped", 5);
$agree = scheduleModeAgreement($cfg, true);
check('a tracker that does not run is neither a match nor unknown', $agree['known'] && $agree['stopped'] && $agree['match'] === false && scheduleAgreementText($agree) === __('api.schedule.not_running'), json_encode($agree));
$switcher('status', 'white');
check('the answer of an older switcher is still understood', scheduleModeAgreement($cfg, true)['match'] === false);

$cfg['tracker_schedule_enabled'] = '1';
$cfg['tracker_schedule'] = json_encode(array_fill_keys(SCHEDULE_DAYS, 'all'));
$cfg['whitelist_path'] = $b->tmp . '/whitelist';
whitelistAddHashes($db, $cfg, [['hash' => str_repeat('ab', 20), 'name' => 'One', 'input' => '']], ['source' => 'admin', 'ip' => '', 'auto_meta' => false]);
$cfg['blacklist_path'] = $b->tmp . '/blacklist';
file_put_contents($cfg['blacklist_path'], '');
$db->prepare("INSERT INTO whitelist (info_hash, name, source, created_at) VALUES (?, 'Served', 'admin', NOW())")->execute([str_repeat('7c', 20)]);
$switcher('white', "the white build did not start\nthe tracker is back in black\nblack", 6);
$hour = static function (int $ago): void { whitelistStateUpdate(function (&$s) use ($ago) { $s['schedule_last_attempt_at'] = time() - $ago; }); };
$first = scheduleApply($db, $cfg);
check('a switch that went back is a failure in words, and the setting stays', !$first['ok'] && str_contains((string)$first['error'], 'went back to blacklist') && getSettings($db, true)['tracker_mode'] !== 'whitelist', json_encode($first));
$hour(61); scheduleApply($db, $cfg);
check('two in a row are tried again without a word', $mails() === []);
$hour(61); scheduleApply($db, $cfg);
check('the third one sends a mail', count($mails()) === 1 && str_contains($mails()[0], 'went back to blacklist'), json_encode($mails()));
$hour(61);
check('… and from then on it is tried once an hour', scheduleApply($db, $cfg)['skipped'] === 'throttled');
$hour(3601);
check('… without another mail', scheduleApply($db, $cfg)['skipped'] === null && count($mails()) === 1);
$switcher('white', 'white');
$hour(3601);
check('once it works everything is as usual', scheduleApply($db, $cfg)['changed'] === true && (int)whitelistStateRead()['schedule_failures'] === 0);

$switched = static function () use ($says): string { $c = (string)@file_get_contents("$says/switched"); @unlink("$says/switched"); return trim($c); };
$one = static function (array $more) use ($db, $cfg, $switched, $switcher): string {
    $switcher('white', 'white');
    setSetting($db, 'tracker_mode', 'blacklist');
    $switched();
    $was = $GLOBALS['cfg'];
    $now = $more + ['tracker_mode' => 'blacklist'] + $cfg;
    $out = ['ok' => true, 'notes' => []];
    scheduleSwitchTo($db, $now, 'whitelist', $out);
    $GLOBALS['cfg'] = $was;
    return $switched();
};
check('with one tracker the switcher gets the mode alone', $one([]) === 'white');
$on = ['ot_cluster_enabled' => '1', 'ot_cluster_cmd' => 'sudo -n /x.sh'];
check('… with extra instances it is told to switch them all', $one($on) === '--all white');
check('… and an owner who wrote it into the command does not get it twice', $one(['tracker_mode_switch_cmd' => $cfg['tracker_mode_switch_cmd'] . ' --all'] + $on) === '--all white');

finish();
