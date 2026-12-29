<?php
require_once __DIR__ . '/_lib.php';
$log = tempnam(sys_get_temp_dir(), 'state');
ini_set('log_errors', '1');
ini_set('error_log', $log);

$files = [
    'the index' => [indexStateFile(), 'indexStateUpdate', 'indexStateRead', 'last_error'],
    'the chart' => [statsTimelineStateFile(), 'statsTimelineStateUpdate', 'statsTimelineStateRead', 'last_error'],
    'the whitelist' => [whitelistStateFile(), 'whitelistStateUpdate', 'whitelistStateRead', 'last_error'],
    'the backups' => [backupStateFile(), 'backupStateUpdate', 'backupStateRead', 'last_error'],
    'the firewall' => [netlimitStateFile(), 'netlimitStateUpdate', 'netlimitStateRead', 'last_error'],
    'the database memory' => [dbmemStateFile(), 'dbmemStateUpdate', 'dbmemStateRead', 'last_error'],
    'the search for the limit' => [tunerStateFile(), 'tunerStateUpdate', 'tunerStateRead', 'message'],
];
foreach ($files as $name => [$file, $update, $read, $key]) {
    $update(function (array &$s) use ($key) { $s[$key] = 'before'; return true; });
    $good = (string)file_get_contents($file);
    check("$name: a state is written", $read()[$key] === 'before');

    $update(function (array &$s) use ($key) { $s[$key] = "disk \xB1 full"; return true; });
    check('… a message that is not UTF-8 does not empty it', str_starts_with((string)$read()[$key], 'disk ') && count(json_decode((string)file_get_contents($file), true) ?: []) > 1, (string)$read()[$key]);

    file_put_contents($file, $good);
    file_put_contents($log, '');
    $tmp = $file . '.tmp.' . getmypid();
    mkdir($tmp);
    $update(function (array &$s) use ($key) { $s[$key] = 'after'; return true; });
    check('… when there is no room for the new one the old one stays, and the log says so', file_get_contents($file) === $good && str_contains((string)file_get_contents($log), basename($file)), (string)file_get_contents($log));
    rmdir($tmp);

    $update(function (array &$s) use ($key) { $s[$key] = INF; return true; });
    check('… and so it does when the new one cannot be put into words', file_get_contents($file) === $good && !file_exists($tmp));

    $update(function (array &$s) use ($key) { $s[$key] = 'after'; return true; });
    check('… and the next one goes in again', $read()[$key] === 'after');
}

netlimitStateUpdate(function (array &$s) { $s['panic'] = ['until' => 5, 'restore_pps' => 90000, 'restore_enabled' => 1, 'restore_mode' => 'all']; return true; });
mkdir($tmp = netlimitStateFile() . '.tmp.' . getmypid());
netlimitStateUpdate(function (array &$s) { $s['last_error'] = "no \xB1 room"; return true; });
rmdir($tmp);
check('the limit to go back to after "Throttle hard" outlives a full disk', netlimitStateRead()['panic']['restore_pps'] === 90000);

jobRun('state', fn() => "broken \xB1 words");
jobsStateSave('tick');
check('the list of jobs keeps an error in a strange encoding', str_starts_with((string)(jobsStateRead()['tick']['failed']['state']['error'] ?? ''), 'broken '), json_encode(jobsStateRead(), JSON_INVALID_UTF8_SUBSTITUTE));
@unlink(jobsStateFile());
ini_restore('error_log');
@unlink($log);
finish();
