<?php
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
$root = dirname(__DIR__);
if (!file_exists($root . '/config/installed.lock')) { fwrite(STDERR, "not installed\n"); exit(2); }
if (function_exists('posix_geteuid') && posix_geteuid() === 0) {
    $owner = (int)fileowner($root . '/config/installed.lock');
    if ($owner === 0) { fwrite(STDERR, "config/installed.lock belongs to root: give config/ to the user the site runs as\n"); exit(2); }
    posix_initgroups((string)(posix_getpwuid($owner)['name'] ?? ''), (int)(posix_getpwuid($owner)['gid'] ?? filegroup($root . '/config/installed.lock')));
    posix_setgid((int)(posix_getpwuid($owner)['gid'] ?? filegroup($root . '/config/installed.lock')));
    posix_setuid($owner);
}
require_once $root . '/includes/bootstrap.php';
siteLoad();
require_once $root . '/includes/sitestate.php';
try {
    $db = getDb();
    $cfg = getSettings($db);
} catch (Throwable $e) {
    fwrite(STDERR, 'the database does not answer: ' . $e->getMessage() . "\n");
    exit(2);
}
langInit($cfg);
$checks = siteStateChecks($db, $cfg);
$level = siteStateLevel($checks);
if (in_array('--json', $argv, true)) {
    echo json_encode(['level' => $level, 'version' => TRACKER_VERSION, 'checks' => $checks], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT), "\n";
} else {
    $colour = stream_isatty(STDOUT) ? ['fail' => "\e[31m", 'warn' => "\e[33m", 'ok' => "\e[32m", 'off' => "\e[90m", '' => "\e[0m"] : array_fill_keys(['fail', 'warn', 'ok', 'off', ''], '');
    foreach ($checks as $c) {
        printf("%s[%-4s]%s %s: %s\n", $colour[$c['level']], $c['level'], $colour[''], __('api.state.t_' . $c['id']), implode("\n       ", $c['text']));
    }
}
exit(['ok' => 0, 'warn' => 1, 'fail' => 2][$level]);
