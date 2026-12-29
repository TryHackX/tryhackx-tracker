<?php
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
$root = dirname(__DIR__);
require_once $root . '/config/app.php';
require_once $root . '/includes/twofa.php';

$op = count($argv) > 2 ? '' : ($argv[1] ?? 'status');
$dir = dirname(twofaFile());
if (@scandir($dir) === false || (file_exists(twofaFile()) && !is_readable(twofaFile()))) {
    $web = function_exists('posix_getpwuid') ? (posix_getpwuid((int)@fileowner($dir))['name'] ?? 'www-data') : 'www-data';
    fwrite(STDERR, "This user cannot read " . $dir . ". Run it as the web server's user:\n  sudo -u " . $web . " php tools/twofa_cli.php " . $op . "\n");
    exit(1);
}
switch ($op) {
    case 'status':
        $s = twofaState();
        echo 'two-factor authentication: ', twofaEnabled() ? "ON\n" : "off\n";
        if (twofaEnabled()) {
            echo '  confirmed at : ', $s['confirmed_at'] ? date('Y-m-d H:i:s', (int)$s['confirmed_at']) : '?', "\n";
            echo '  recovery left: ', twofaRecoveryLeft(), "\n";
        }
        echo '  state file   : ', twofaFile(), is_file(twofaFile()) ? "\n" : " (absent)\n";
        exit(0);
    case 'off':
        if (!twofaEnabled()) { echo "It is already off.\n"; exit(0); }
        if (!twofaDisable() || twofaEnabled()) {
            fwrite(STDERR, "It is still ON: " . twofaFile() . " could not be written. Deleting that file turns it off as well.\n");
            exit(1);
        }
        echo "Two-factor authentication is off. The secret and every recovery code are gone.\n";
        echo "The settings row is corrected on the next panel request.\n";
        exit(0);
    default:
        fwrite(STDERR, "usage: php tools/twofa_cli.php status|off\n");
        exit(2);
}
