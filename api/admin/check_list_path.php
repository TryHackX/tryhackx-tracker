<?php
$input = readJsonBody();
$white = strInput($input, 'list') === 'whitelist';
$path = str_replace(["\r", "\n", "\0"], '', trim(strInput($input, 'path'))) ?: (string)($cfg[$white ? 'whitelist_path' : 'blacklist_path'] ?? '');
$result = listFileCheck($path, $white) + ['path' => $path, 'os' => PHP_OS_FAMILY, 'php_user' => webUserName(), 'file' => null];
if ($white && $path !== '' && is_file($path)) {
    $stat = @stat($path) ?: ['uid' => null, 'mode' => 0, 'size' => 0];
    $owner = function_exists('posix_getpwuid') ? (@posix_getpwuid((int)$stat['uid'])['name'] ?? null) : null;
    $result['file'] = ['lines' => intdiv((int)$stat['size'], 41), 'size' => (int)$stat['size'], 'mode' => substr(sprintf('%o', $stat['mode']), -4), 'owner' => $owner ?? (string)$stat['uid']];
}
jsonResponse($result);
