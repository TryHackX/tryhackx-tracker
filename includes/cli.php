<?php

function cliArguments(array $argv, array $known, int $words, string $usage): array {
    $args = $opts = [];
    $wrong = null;
    foreach (array_slice($argv, 1) as $a) {
        [$name, $value] = explode('=', $a, 2) + [1 => true];
        if (!str_starts_with($a, '-')) $args[] = $a;
        elseif (in_array($name, $known, true)) $opts[ltrim($name, '-')] = $value;
        else $wrong ??= 'unknown option: ' . $name;
    }
    if (count($args) > $words) $wrong ??= 'not understood: ' . $args[$words];
    if ($wrong !== null) { fwrite(STDERR, $wrong . "\n" . $usage . "\n"); exit(2); }
    return [$args, $opts];
}
