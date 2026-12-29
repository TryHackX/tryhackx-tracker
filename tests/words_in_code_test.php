<?php
require_once __DIR__ . '/_lib.php';
$root = dirname(__DIR__);

const ALLOWED_FILES = [
    'api/v1/'                     => 'a partner\'s program reads it',
    'includes/api_auth.php'       => 'a partner\'s program reads it',
    'templates/pages/apidocs.php' => 'examples of what a partner sends and gets',
];
const ALLOWED = [
    'includes/forumdescs.php' => ['not an info hash', 'the first post is empty'],
];
const COMMAND = '/^(?:sudo |echo \'| ?\| sudo |include ")/';
const FIELDS = 'error|errors|message|text|detail|why|hint|note|notes|warning|warnings|suggestions|output|said|summary|last_error|label_text';

function phpSentences(string $code): array {
    $out = [];
    $t = array_values(array_filter(token_get_all($code), static fn($x) => !is_array($x) || !in_array($x[0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true)));
    foreach ($t as $i => $x) {
        if (!is_array($x) || !in_array($x[0], [T_CONSTANT_ENCAPSED_STRING, T_ENCAPSED_AND_WHITESPACE], true)) continue;
        $text = trim($x[1], "'\"");
        if (!preg_match('/(?:^|[ (])[A-Za-z][a-z\']+ [a-z\']{2,}/', $text) || preg_match(COMMAND, $text)) continue;
        $before = '';
        for ($j = max(0, $i - 12); $j < $i; $j++) $before .= is_array($t[$j]) ? $t[$j][1] : $t[$j];
        if (!preg_match('/\[?\'(?:' . FIELDS . ')\'\]?(?:\[\])?(?:=>|=|\.=)[^;]*$/', $before)) continue;
        $since = (string)preg_replace('/^.*\'(?:' . FIELDS . ')\'\]?(?:\[\])?(?:=>|=|\.=)/s', '', $before);
        if (preg_match('/=>|\bcase\b/', $since) || preg_match('/(?:__|_h|langFor|mailT|settingRefuse|preg_\w+|str_\w+|in_array)\([^()]*$/', $since)) continue;
        $out[] = [$x[2], $text];
    }
    return $out;
}

function jsStrings(string $code): array {
    $out = [];
    $line = 1;
    $prev = '';
    for ($i = 0, $n = strlen($code); $i < $n; $i++) {
        $c = $code[$i];
        if ($c === "\n") { $line++; continue; }
        if ($c === '/' && ($code[$i + 1] ?? '') === '/') { $i = (strpos($code, "\n", $i) ?: $n) - 1; continue; }
        if ($c === '/' && ($code[$i + 1] ?? '') === '*') {
            $end = strpos($code, '*/', $i + 2);
            $end = $end === false ? $n : $end + 1;
            $line += substr_count(substr($code, $i, $end - $i), "\n");
            $i = $end;
            continue;
        }
        if ($c === '/' && ($prev === '' || str_contains('(,=:[!&|?{};+', $prev))) {
            for ($set = false, $i++; $i < $n && ($code[$i] !== '/' || $set) && $code[$i] !== "\n"; $i++) {
                if ($code[$i] === '\\') $i++;
                elseif ($code[$i] === '[') $set = true;
                elseif ($code[$i] === ']') $set = false;
            }
            $prev = 'x';
            continue;
        }
        if ($c === "'" || $c === '"' || $c === '`') {
            for ($from = ++$i; $i < $n && $code[$i] !== $c; $i++) if ($code[$i] === '\\') $i++;
            $text = substr($code, $from, $i - $from);
            $out[] = [$line, $text];
            $line += substr_count($text, "\n");
            $prev = 'x';
            continue;
        }
        if (!ctype_space($c)) $prev = $c;
    }
    return $out;
}

check('the scan sees a sentence given to a field', count(phpSentences('<?php $o = ["error" => 1]; jsonResponse([\'error\' => \'The door is closed.\'], 400); $r[\'errors\'][] = $x ?? \'no answer came\';')) === 2);
check('… and lets a key of the dictionary be', phpSentences('<?php jsonResponse([\'error\' => __(\'api.common.not_found\')]); $m = [\'text\' => __($a ? \'x.one\' : \'x.two\')];') === []);
check('the scan reads a script\'s strings and not its comments', array_column(jsStrings("// 'not this'\nconst a = 'One two three'; /* \"nor this\" */ x = /['\"]/.test(b) ? `four` : '';"), 1) === ['One two three', 'four', '']);

$found = [];
foreach (['api', 'includes', 'templates'] as $dir) {
    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root . '/' . $dir, FilesystemIterator::SKIP_DOTS)) as $f) {
        if ($f->getExtension() !== 'php') continue;
        $file = substr(str_replace('\\', '/', $f->getPathname()), strlen($root) + 1);
        foreach (array_keys(ALLOWED_FILES) as $skip) if (str_starts_with($file, $skip)) continue 2;
        foreach (phpSentences((string)file_get_contents($f->getPathname())) as [$line, $text]) {
            if (!in_array($text, ALLOWED[$file] ?? [], true)) $found[] = "$file:$line  $text";
        }
    }
}
check('no answer of the site carries a sentence that is not in the dictionary', $found === [], "\n     " . implode("\n     ", array_slice($found, 0, 30)));

$found = [];
foreach (glob($root . '/assets/js/*.js') ?: [] as $path) {
    foreach (jsStrings((string)file_get_contents($path)) as [$line, $text]) {
        $plain = trim((string)preg_replace('/\$\{[^}]*\}|<[^>]*>/', ' ', $text));
        if (preg_match('/(?:^|[>(]\s*)[A-Z][a-z\']+ [a-z\']+ [a-z\']{2,}/', $plain) && basename($path) !== 'captcha.js' && $text !== 'Manual ban from admin panel') $found[] = basename($path) . ":$line  $text";
    }
}
check('… and neither does a script', $found === [], "\n     " . implode("\n     ", array_slice($found, 0, 30)));

finish();
