<?php
require_once __DIR__ . '/_lib.php';
testSite();
$root = dirname(__DIR__);
$run = static function (string $tool, string ...$args) use ($root): array {
    $p = proc_open([PHP_BINARY, "$root/tools/$tool.php", ...$args], [0 => ['file', "$root/config/installed.lock", 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $root);
    $said = [stream_get_contents($pipes[1]), stream_get_contents($pipes[2])];
    array_map('fclose', $pipes);
    return [proc_close($p), ...$said];
};

$db = getDb();
$db->exec("INSERT INTO settings (`key`, `value`) VALUES ('schedule_enabled', '0') ON DUPLICATE KEY UPDATE `value` = '0'");
$list = getenv('TEST_FILES') . '/cli_list.txt';
$db->exec("INSERT INTO settings (`key`, `value`) VALUES ('whitelist_path', " . $db->quote($list) . ") ON DUPLICATE KEY UPDATE `value` = VALUES(`value`)");
$db->exec("INSERT INTO whitelist (info_hash, name, source) VALUES ('" . str_repeat('ab', 20) . "', 'Film', 'admin')");
foreach ([
    ['whitelist_cli', 'regen', '--dry-run'], ['whitelist_cli', 'regen', 'now'], ['whitelist_cli', 'mode', '--Apply'], ['iconpack', 'delete', 'fa-pro', '--dry-run'], ['iconpack', 'delete', 'fa-pro', 'please'],
    ['facts', '--ALL'], ['facts', 'names'], ['index_compact', 'start', '--dry-run'], ['twofa_cli', 'off', '--dry-run'],
    ['janitor', '--migrat'], ['janitor', '--verbose'], ['emoji_data', $root, '--Out=x'],
] as $line) {
    [$code, $out, $err] = $run(...$line);
    check(implode(' ', array_map(static fn($x) => $x === $root ? '<folder>' : $x, $line)) . ' is refused with the usage', $code === 2 && $out === '' && str_contains($err, 'usage: php tools/' . $line[0] . '.php'), "$code | $out | $err");
}
check('the tracker\'s list was not written by any of them', !file_exists($list));
[$code, $out] = $run('whitelist_cli', 'regen');
check('… and is by the command itself', $code === 0 && str_contains((string)@file_get_contents($list), str_repeat('ab', 20)), "$code $out");
@unlink($list);
finish();
