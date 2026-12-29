<?php
require_once __DIR__ . '/_lib.php';
$root = strtr(dirname(__DIR__), '\\', '/');

[$found, $files] = [[], 0];
$old = static function (string $name): bool {
    static $known = [];
    return $known[$name] ??= $name === 'curl_close' || $name === 'curl_share_close' || (function_exists($name) && ($f = new ReflectionFunction($name))->isInternal() && $f->isDeprecated());
};
foreach (new RecursiveIteratorIterator(new RecursiveCallbackFilterIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS),
             static fn(SplFileInfo $f): bool => !in_array($f->getFilename(), ['.git', 'config', 'scratchpad', '__pycache__'], true))) as $file) {
    if ($file->getExtension() !== 'php') continue;
    $files++;
    $tokens = array_values(array_filter(token_get_all((string)file_get_contents($file->getPathname())), static fn($t): bool => !is_array($t) || !in_array($t[0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true)));
    foreach ($tokens as $i => $t) {
        if (!is_array($t)) continue;
        $before = $tokens[$i - 1] ?? '';
        $called = in_array($t[0], [T_STRING, T_NAME_FULLY_QUALIFIED], true) && ($tokens[$i + 1] ?? '') === '(' && !(is_array($before) && in_array($before[0], [T_OBJECT_OPERATOR, T_NULLSAFE_OBJECT_OPERATOR, T_DOUBLE_COLON, T_FUNCTION, T_NEW], true));
        if ($called ? $old(ltrim(strtolower($t[1]), '\\')) : preg_match('/^\(\s*(integer|boolean|double|binary)\s*\)$/i', $t[1])) $found[] = substr(strtr($file->getPathname(), '\\', '/'), strlen($root) + 1) . ":$t[2] $t[1]";
    }
}
check("every file of PHP was read ($files)", $files > 400, (string)$files);
check('none of them calls what PHP ' . PHP_VERSION . ' calls old', $found === [], implode(', ', array_slice($found, 0, 20)));

finish();
