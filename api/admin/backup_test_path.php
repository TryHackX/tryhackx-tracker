<?php
$input = readJsonBody();
$dir = trim((string)($input['backup_dir'] ?? ''));
if ($dir === '') $dir = backupDir($cfg);
$dir = str_replace(["\r", "\n", "\0"], '', $dir);

$result = backupTestPath($cfg, $dir);
$result['path'] = $result['path'] ?? $dir;
$result['os'] = PHP_OS_FAMILY;
$result['php_user'] = webUserName();

if (empty($result['local'])) {
    $check = backupCheck($cfg);
    $result['check'] = $check;
    if (empty($check['script']) && empty($check['mariadb_dump'])) {
        $result['ok'] = false;
        $result['errors'][] = __('api.test.bk_no_tool');
        $result['suggestions'][] = 'sudo apt install mariadb-client   (' . __('api.test.bk_built_in') . ')';
        $result['suggestions'][] = __('api.test.bk_toolkit', ['cmd' => 'sudo install -m 0755 Backup-serwera.sh /usr/local/sbin/']);
    } elseif (empty($check['script'])) {
        $result['suggestions'][] = __('api.test.bk_db_only', ['path' => (string)($check['script_path'] ?? '')]);
    }
    if (empty($check['gpg']) && backupGpgRecipient($cfg) !== '') {
        $result['suggestions'][] = __('api.test.bk_no_gpg');
    }
}

jsonResponse($result);
