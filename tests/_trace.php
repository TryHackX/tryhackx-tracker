<?php
if (PHP_SAPI !== 'cli' && basename((string)($_SERVER['SCRIPT_FILENAME'] ?? '')) === basename(__FILE__)) { http_response_code(404); exit; }

if (!function_exists('traceRan')) {
    function traceRan(?string $name = null): array {
        static $names = [];
        if ($name !== null) $names[$name] = true;
        return array_keys($names);
    }

    function traceWrite(string $folder): void {
        $code = http_response_code() ?: 200;
        foreach (get_included_files() as $file) {
            if (preg_match('~/(api/[a-z0-9_/]+\.php)$~', strtr($file, '\\', '/'), $m)) @file_put_contents("$folder/routes.txt", "$code $m[1]\n", FILE_APPEND | LOCK_EX);
        }
        if (!($names = traceRan())) return;
        $known = is_file("$folder/functions.txt") ? (array)@file("$folder/functions.txt", FILE_IGNORE_NEW_LINES) : [];
        if ($new = array_diff($names, $known)) @file_put_contents("$folder/functions.txt", implode("\n", $new) . "\n", FILE_APPEND | LOCK_EX);
    }

    if ($folder = (string)getenv('TEST_TRACE')) register_shutdown_function(static function () use ($folder): void { register_shutdown_function('traceWrite', $folder); });
}

if (PHP_SAPI !== 'cli' || realpath($_SERVER['argv'][0] ?? '') !== __FILE__) return;

foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($argv[1], FilesystemIterator::SKIP_DOTS)) as $file) {
    if ($file->getExtension() !== 'php') continue;
    $tokens = token_get_all((string)file_get_contents($file->getPathname()));
    $out = '';
    $name = null;
    $depth = 0;
    foreach ($tokens as $i => $token) {
        $text = is_array($token) ? $token[1] : $token;
        if (is_array($token) && $token[0] === T_FUNCTION) {
            for ($k = $i + 1; is_array($tokens[$k]) && $tokens[$k][0] === T_WHITESPACE || $tokens[$k] === '&'; $k++);
            if (is_array($tokens[$k]) && $tokens[$k][0] === T_STRING) [$name, $depth] = [$tokens[$k][1], 0];
        } elseif ($name !== null && $token === ';' && $depth === 0) {
            $name = null;
        } elseif ($name !== null && ($token === '(' || $token === ')')) {
            $depth += $token === '(' ? 1 : -1;
        } elseif ($name !== null && $token === '{' && $depth === 0) {
            $space = is_array($tokens[$i + 1]) && $tokens[$i + 1][0] === T_WHITESPACE ? $tokens[$i + 1][1] : ' ';
            echo $label = $file->getBasename() . " $name", "\n";
            $out .= '{' . $space . "if (\\function_exists('traceRan')) \\traceRan('$label');";
            $name = null;
            continue;
        }
        $out .= $text;
    }
    file_put_contents($file->getPathname(), $out);
}
