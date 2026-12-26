<?php
require_once __DIR__ . '/_lib.php';
$root = dirname(__DIR__);
$a = str_repeat('a1', 20);
$b = str_repeat('b2', 20);
$ma = 'magnet:?xt=urn:btih:' . $a;
$mb = 'magnet:?xt=urn:btih:' . $b;
$cases = [
    'a name with a space and a comma'       => ["$ma&dn=Film, czesc 2&tr=udp%3A%2F%2Fmine", ["$ma&dn=Film, czesc 2&tr=udp%3A%2F%2Fmine"]],
    'a name with a semicolon'               => ["$ma&dn=One; two", ["$ma&dn=One; two"]],
    'a link copied from the code of a page' => ["$ma&amp;dn=Film%20A&amp;tr=udp%3A%2F%2Fmine", ["$ma&amp;dn=Film%20A&amp;tr=udp%3A%2F%2Fmine"]],
    'two links in one line'                 => ["$ma&dn=One, two, $mb&dn=Three", ["$ma&dn=One, two", "$mb&dn=Three"]],
    'two links with nothing between them'   => [$ma . $mb, [$ma, $mb]],
    'hashes with commas'                    => ["$a, $b", [$a, $b]],
    'hashes with other marks'               => ["$a;$b\t$a", [$a, $b, $a]],
    'a hash before a link'                  => ["$a, $mb&dn=A name", [$a, "$mb&dn=A name"]],
    'hashes after a link'                   => ["$ma&dn=A name, $b $a", ["$ma&dn=A name", $b, $a]],
    'one in a line'                         => ["$ma&dn=A\r\n\r\n$b\n", ["$ma&dn=A", $b]],
    'words that are neither'                => ["see $a", ['see', $a]],
    'a mark some editors put in front'      => ["\u{FEFF}$a", [$a]],
    'nothing'                               => ["  ,; \n ", []],
];
foreach ($cases as $what => [$text, $want]) {
    $got = splitHashInput($text);
    check("the server: $what", $got === $want, json_encode($got, JSON_UNESCAPED_SLASHES));
}

$item = parseHashInput("$ma&amp;dn=Film%2C%20cz.%202 (2008), final&amp;tr=udp%3A%2F%2Fmine.example%3A1337", 5)['items'];
check('the name and the trackers of a link come whole', count($item) === 1 && $item[0]['hash'] === $a && $item[0]['name'] === 'Film, cz. 2 (2008), final'
      && magnetTrackerHosts((string)$item[0]['magnet']) === ['mine.example'], json_encode($item));
$long = str_repeat("$a ", 20000) . $ma . str_repeat(', ' . $b, 20000) . ' x';
$from = microtime(true);
$pieces = count(splitHashInput($long));
check('a megabyte and a half in one line takes no time', $pieces === 20001 && microtime(true) - $from < 2, $pieces . ' pieces, ' . round(microtime(true) - $from, 2) . ' s');

if (!preg_match('/^v\d+/', trim((string)@shell_exec('node --version 2>&1')))) {
    skip('the form cuts the same way', 'node is not here');
    finish();
}
$tmp = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'hin_' . bin2hex(random_bytes(4));
file_put_contents($tmp . '.js', "const window = {};\n" . file_get_contents($root . '/assets/js/hash-input.js')
    . "\nprocess.stdout.write(JSON.stringify(JSON.parse(require('fs').readFileSync(process.argv[2], 'utf8')).map(window.splitHashInput)));\n");
file_put_contents($tmp . '.json', json_encode(array_column(array_values($cases), 0)));
$raw = (string)@shell_exec('node ' . escapeshellarg($tmp . '.js') . ' ' . escapeshellarg($tmp . '.json') . ' 2>&1');
@unlink($tmp . '.js');
@unlink($tmp . '.json');
$got = json_decode($raw, true);
foreach (array_keys($cases) as $i => $what) check("the form: $what", ($got[$i] ?? null) === $cases[$what][1], is_array($got) ? json_encode($got[$i] ?? null, JSON_UNESCAPED_SLASHES) : substr($raw, 0, 300));
finish();
