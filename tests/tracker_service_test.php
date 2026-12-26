<?php
require_once __DIR__ . '/_lib.php';
[$db, $cfg] = testStart();

$bin = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'service' . bin2hex(random_bytes(3));
mkdir($bin);
file_put_contents("$bin/systemctl.cmd", "@echo off\r\n>>\"%~dp0calls.txt\" echo %*\r\nif \"%1\"==\"is-active\" if exist \"%~dp0dead\" exit /b 3\r\nif \"%1\"==\"show\" echo 0\r\nif \"%1\"==\"status\" echo the port is taken\r\nif \"%1\"==\"reload\" if exist \"%~dp0refuses\" exit /b 5\r\nexit /b 0\r\n");
file_put_contents("$bin/systemctl", "#!/bin/sh\nd=\$(dirname \"\$0\"); echo \"\$*\" >> \"\$d/calls.txt\"\ncase \"\$1\" in\n  is-active) [ -e \"\$d/dead\" ] && exit 3 ;;\n  show) echo 0 ;;\n  status) echo 'the port is taken' ;;\n  reload) [ -e \"\$d/refuses\" ] && exit 5 ;;\nesac\nexit 0\n");
chmod("$bin/systemctl", 0755);
putenv('PATH=' . $bin . PATH_SEPARATOR . getenv('PATH'));
register_shutdown_function(static function () use ($bin): void { array_map('unlink', glob("$bin/*") ?: []); rmdir($bin); });

setSettings($db, ['opentracker_service_name' => 'tracker-of-the-test', 'opentracker_restart_use_sudo' => '0']);
$press = static fn(string $button, array $more = []): array => testRoute("admin/{$button}_tracker", ['panel' => true, 'body' => $more + ['password' => (string)getenv('SMOKE_ADMIN_PASS')]]);
$asked = static function () use ($bin): array {
    $lines = is_file("$bin/calls.txt") ? array_map(static fn(string $l): string => trim(str_replace(['"', "'"], '', $l)), file("$bin/calls.txt")) : [];
    file_put_contents("$bin/calls.txt", '');
    return $lines;
};

$wrong = $press('restart', ['password' => 'not this one']);
check('without the password of the owner nothing happens', $wrong['code'] === 403 && $asked() === [], $wrong['text']);
foreach (['reload', 'restart'] as $button) {
    whitelistStateUpdate(static function (array &$s): void { $s['pending_reload'] = true; });
    $r = $press($button);
    $calls = $asked();
    check("$button: the service of the tracker, and no other, is told so, and asked whether it runs", $r['code'] === 200 && !empty($r['json']['success']) && $calls[0] === "$button tracker-of-the-test"
          && in_array('is-active --quiet tracker-of-the-test', $calls, true), json_encode([$r['text'], $calls]));
    check('… and the lists no longer wait for it', empty(whitelistStateRead()['pending_reload']));
}
touch("$bin/dead");
$r = $press('restart');
check('a tracker that does not come back is an error, with the reason', $r['code'] === 500 && str_contains((string)($r['json']['output'] ?? ''), 'the port is taken') && str_contains((string)$r['json']['error'], 'tracker-of-the-test'), $r['text']);
unlink("$bin/dead");
touch("$bin/refuses");
$r = $press('reload');
check('a refusal says what the site needs to be allowed', $r['code'] === 500 && ($r['json']['hint'] ?? '') === __('api.reload.hint_nosudo', ['service' => 'tracker-of-the-test']), $r['text']);
setSettings($db, ['opentracker_service_name' => '']);
$asked();
check('without a name of the service nothing is run', $press('reload')['code'] === 400 && $asked() === []);

finish();
