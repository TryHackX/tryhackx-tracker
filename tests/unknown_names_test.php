<?php
require_once __DIR__ . '/_lib.php';
$root = str_replace('\\', '/', dirname(__DIR__));
$files = [];
foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS)) as $f) {
    $name = str_replace('\\', '/', substr((string)$f, strlen($root) + 1));
    if (preg_match('~^(?:(?:includes|api|templates|tools|config)/.+|\w[\w-]*)\.php$~', $name)) $files[] = $name;
}
$list = tempnam(sys_get_temp_dir(), 'names');
file_put_contents($list, json_encode($files));
$steps = tempnam(sys_get_temp_dir(), 'names');
$p = proc_open([PHP_BINARY, '-d', 'opcache.enable=1', '-d', 'opcache.enable_cli=1', '-d', 'opcache.file_update_protection=0', '-d', 'opcache.opt_debug_level=0x10000', '-r',
                'foreach (json_decode(file_get_contents($argv[1])) as $f) { fwrite(STDERR, "\n@ $f\n"); opcache_compile_file($f); }', '--', $list], [1 => ['file', PHP_OS_FAMILY === 'Windows' ? 'NUL' : '/dev/null', 'w'], 2 => ['file', $steps, 'w']], $pipes, $root);
proc_close($p);
$said = (string)file_get_contents($steps);
array_map('unlink', [$list, $steps]);
if (!str_contains($said, '= RECV ')) { skip('the names in the code', 'this PHP cannot write out its steps (no opcache)'); finish(); }

const WRITES = '/^(?:ASSIGN\w*|BIND_STATIC|BIND_GLOBAL|BIND_INIT_STATIC_OR_JMP|SEND_REF|MAKE_REF|FE_RESET_RW|UNSET_CV|FETCH_(?:DIM|OBJ|LIST)_(?:W|RW|UNSET))$/';
const ASKS = '/^(?:ISSET_ISEMPTY\w*|COALESCE|FETCH_(?:DIM|OBJ)_IS|UNSET_CV)$/';
const ONLY_ELSEWHERE = '/^(?:posix_|pcntl_|apache_|fastcgi_|sys_getloadavg$)/';

$byReference = [];
foreach ($files as $f) {
    preg_match_all('/function\s+&?(\w+)\s*\(([^{;]*?)\)\s*[:{]/', (string)file_get_contents("$root/$f"), $m, PREG_SET_ORDER);
    foreach ($m as [, $name, $given]) foreach (preg_split('/,(?![^(\[]*[)\]])/', $given) as $i => $one) if (str_contains($one, '&$') || str_contains($one, '&...$')) $byReference[strtolower($name)][$i + 1] = true;
}

$file = $in = '';
$set = $read = $inside = $functions = $calls = $constants = $names = $open = [];
foreach (preg_split('/\R/', $said) as $line) {
    if (preg_match('/^@ (.+)$/', $line, $m)) { $file = $m[1]; continue; }
    if (preg_match('/^(\$_main|\{closure.*\}|[\w\\\\:]+):$/', $line, $m) && !str_ends_with($line, 'TABLE:') && $line !== 'LIVE RANGES:') {
        $in = "$file\n$m[1]\n" . count($read); $read[$in] = $set[$in] = $open = [];
        $functions[strtolower($m[1])] = true;
        continue;
    }
    if (!preg_match('/^\d{4} (?:CV\d+\(\$(\w+)\) = |[TV]\d+ = )?([A-Z_]+)(.*)$/', $line, $m)) continue;
    [, $result, $step, $with] = $m;
    if ($result !== '') $set[$in][$result] = true;
    if ($step === 'ASSIGN' && str_contains($in, '{closure') && preg_match('/^ CV\d+\(\$(\w+)\)/', $with, $n)) $inside[$file][$n[1]] = true;
    if (preg_match('/^(?:INIT_\w*CALL\w*|NEW)$/', $step)) $open[] = preg_match('/^INIT_(?:NS_)?FCALL/', $step) && preg_match('/string\("([^"]+)"\)$/', $with, $n) ? strtolower($n[1]) : '';
    if ($step === 'INIT_FCALL_BY_NAME' && end($open) !== '') $calls[end($open)][$file] = true;
    if ($step === 'SEND_VAL' && end($open) === 'define' && preg_match('/^ string\("(\w+)"\) 1$/', $with, $n)) $names[$n[1]] = true;
    if (in_array($step, ['DECLARE_CONST', 'DEFINED'], true) && preg_match('/string\("(\w+)"\)/', $with, $n)) $names[$n[1]] = true;
    if ($step === 'FETCH_CONSTANT' && preg_match('/string\("(\w+)"\)/', $with, $n)) $constants[$n[1]][$file] = true;
    preg_match_all('/CV\d+\(\$(\w+)\)/', $with, $m);
    foreach ($m[1] as $i => $v) {
        $given = in_array($step, ['SEND_VAR_EX', 'SEND_FUNC_ARG', 'FETCH_DIM_FUNC_ARG', 'FETCH_OBJ_FUNC_ARG'], true) && preg_match('/(\d+)$/', $with, $n) && isset($byReference[(string)end($open)][(int)$n[1]]);
        if ($given || $i === 0 && preg_match(WRITES, $step) || str_contains($with, '(ref)') || $step === 'ASSIGN_REF' || str_starts_with($step, 'FE_FETCH')) $set[$in][$v] = true;
        elseif ($step === 'BIND_LEXICAL') $read[$in][$v] ??= false;
        elseif (!preg_match(ASKS, $step)) $read[$in][$v] = true;
    }
    if (preg_match('/^(?:DO_\w*CALL\w*|CALLABLE_CONVERT\w*)$/', $step)) array_pop($open);
}
$told = array_map(static fn(string $where): string => strtok($where, "\n"), array_keys($read));
check('PHP told of every file', count($read) > 4000 && array_diff($files, $told) === [], count($read) . ' functions, nothing of ' . implode(', ', array_diff($files, $told)));

$shared = ['templates' => ['this' => true], 'api' => ['this' => true]];
foreach ($set as $where => $names2) {
    [$f, $function] = explode("\n", $where);
    if ($f === 'index.php' || $function === '$_main' && str_starts_with($f, 'templates/')) $shared['templates'] += $names2;
    if ($function === '$_main' && $f === 'api.php') $shared['api'] += $names2;
}
$lost = [];
foreach ($read as $where => $names2) {
    [$f, $function] = explode("\n", $where);
    $known = $set[$where] + ['this' => true, 'GLOBALS' => true] + ($function === '$_main' ? $shared[strtok($f, '/')] ?? ['argv' => true] : []);
    foreach (array_diff_key($names2, $known) as $v => $sure) if ($sure || !isset($inside[$f][$v])) $lost[] = "\$$v in $f" . ($function === '$_main' ? '' : ", $function");
}
check('every variable that is read is set in the same function', $lost === [], implode('; ', $lost));
$gone = array_filter(array_keys($calls), static fn(string $n): bool => !isset($functions[$n]) && !function_exists($n) && !preg_match(ONLY_ELSEWHERE, $n));
check('every function that is called exists', $gone === [], implode('; ', array_map(static fn(string $n): string => "$n() in " . implode(', ', array_keys($calls[$n])), $gone)));
$gone = array_filter(array_keys($constants), static fn(string $n): bool => !isset($names[$n]) && !defined($n));
check('every constant that is named exists', $gone === [], implode('; ', array_map(static fn(string $n): string => "$n in " . implode(', ', array_keys($constants[$n])), $gone)));
finish();
