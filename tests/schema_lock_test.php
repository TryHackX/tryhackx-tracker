<?php
require_once __DIR__ . '/_lib.php';
$root = dirname(__DIR__);

$db = getDb();
$version = fn(): int => (int)$db->query("SELECT `value` FROM settings WHERE `key` = 'schema_version'")->fetchColumn();
$back = fn() => $db->exec("UPDATE settings SET `value` = '" . (TRACKER_SCHEMA_VERSION - 1) . "' WHERE `key` = 'schema_version'");
$marker = $root . '/config/schema_retry.marker';
$ask = static function (): array {
    $start = microtime(true);
    $body = @file_get_contents(testSite() . '?action=tos', false, stream_context_create(['http' => ['ignore_errors' => true, 'timeout' => 30]]));
    return [$body !== false && str_contains($body, '</html>'), microtime(true) - $start];
};

$port = (int)$db->query('SELECT @@port')->fetchColumn();
$holder = proc_open([PHP_BINARY, '-r', <<<'X'
    require $argv[1] . '/config/database.php';
    $db = getDb();
    $lock = $db->prepare("SELECT GET_LOCK(CONCAT('tracker_schema:', MD5(COALESCE(?, DATABASE()))), 5)");
    while (($line = fgets(STDIN)) !== false) {
        $line = trim($line);
        if ($line === 'end') break;
        if ($line === 'free') { $db->query('SELECT RELEASE_ALL_LOCKS()'); echo "free\n"; continue; }
        $lock->execute([$line === 'own' ? null : $line]);
        echo $lock->fetchColumn(), "\n";
    }
    X, $root], [['pipe', 'r'], ['pipe', 'w'], STDERR], $pipes);
$say = static function (string $line) use ($pipes): string { fwrite($pipes[0], $line . "\n"); return trim((string)fgets($pipes[1])); };

try {
    check('the schema is current before the test', $version() === TRACKER_SCHEMA_VERSION, (string)$version());
    $ask();

    check('another process holds the lock of this database', $say('own') === '1');
    $back();
    @unlink($marker);
    [$page, $seconds] = $ask();
    check('a page comes at once on the schema there is, it does not wait for the upgrade', $page && $seconds < 3, round($seconds, 1) . ' s');
    check('… and leaves the version alone', $version() === TRACKER_SCHEMA_VERSION - 1);
    $cfg = getSettings($db, true);
    $start = microtime(true);
    ini_set('error_log', PHP_OS_FAMILY === 'Windows' ? 'NUL' : '/dev/null');
    ensureSchema($db, $cfg);
    check('a command waits a few seconds and then gives way', microtime(true) - $start > 3 && $version() === TRACKER_SCHEMA_VERSION - 1);
    $say('free');

    check('the lock of another database is taken', $say('some_other_tracker') === '1');
    ensureSchema($db, $cfg);
    check('an upgrade of another tracker on the same server does not hold this one back', $version() === TRACKER_SCHEMA_VERSION, (string)$version());
    $say('free');

    $back();
    @unlink($marker);
    $ask();
    check('without anybody in the way the next page brings the schema up to date', $version() === TRACKER_SCHEMA_VERSION, (string)$version());
} finally {
    fwrite($pipes[0], "end\n");
    proc_close($holder);
    @unlink($marker);
    $db->exec("UPDATE settings SET `value` = '" . TRACKER_SCHEMA_VERSION . "' WHERE `key` = 'schema_version'");
}

finish();
