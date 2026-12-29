<?php
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

[, $what, $file] = $argv;
$lane = json_decode((string)getenv('LANE_SQL'), true);
$pdo = new PDO($lane['dsn'], $lane['user'], $lane['pass'], [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_EMULATE_PREPARES => true]);
$name = (string)$pdo->query('SELECT DATABASE()')->fetchColumn();
if (!preg_match('/^tracker_lane\d+_[0-9a-f]+$/', $name)) exit(2);

if ($what === 'save') {
    $sql = "SET SESSION foreign_key_checks=0, unique_checks=0, sql_mode='NO_AUTO_VALUE_ON_ZERO', lock_wait_timeout=20;\n";
    foreach ($pdo->query('SHOW FULL TABLES')->fetchAll(PDO::FETCH_NUM) as [$table, $kind]) {
        if ($kind !== 'BASE TABLE') continue;
        $sql .= $pdo->query("SHOW CREATE TABLE `$table`")->fetch(PDO::FETCH_NUM)[1] . ";\n";
        foreach ($pdo->query("SELECT * FROM `$table`", PDO::FETCH_ASSOC) as $row) {
            $sql .= "INSERT INTO `$table` (`" . implode('`,`', array_keys($row)) . '`) VALUES ('
                  . implode(',', array_map(static fn($v) => $v === null ? 'NULL' : (mb_check_encoding((string)$v, 'UTF-8') ? $pdo->quote((string)$v) : '0x' . bin2hex((string)$v)), $row)) . ");\n";
        }
    }
    foreach ($pdo->query('SHOW TRIGGERS')->fetchAll(PDO::FETCH_ASSOC) as $trigger) {
        $sql .= $pdo->query('SHOW CREATE TRIGGER `' . $trigger['Trigger'] . '`')->fetch(PDO::FETCH_NUM)[2] . ";\n";
    }
    file_put_contents($file, $sql);
    exit;
}

$pdo->exec("SET SESSION lock_wait_timeout=20");
$pdo->exec("DROP DATABASE `$name`");
$pdo->exec("CREATE DATABASE `$name` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
$pdo->exec("USE `$name`");
$done = $pdo->query((string)file_get_contents($file));
while ($done->nextRowset()) {}
