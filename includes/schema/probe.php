<?php
function schemaTableExists(PDO $db, string $table): bool {
    $st = $db->prepare("SELECT 1 FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? LIMIT 1");
    $st->execute([$table]);
    return (bool)$st->fetchColumn();
}

function schemaColumnExists(PDO $db, string $table, string $column): bool {
    $st = $db->prepare("SELECT 1 FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = ? LIMIT 1");
    $st->execute([$table, $column]);
    return (bool)$st->fetchColumn();
}

function schemaColumnNullable(PDO $db, string $table, string $column): bool {
    $st = $db->prepare("SELECT IS_NULLABLE FROM information_schema.COLUMNS
                         WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = ? LIMIT 1");
    $st->execute([$table, $column]);
    return strtoupper((string)$st->fetchColumn()) === 'YES';
}

function schemaColumnDefault(PDO $db, string $table, string $column): ?string {
    $st = $db->prepare("SELECT COLUMN_DEFAULT FROM information_schema.COLUMNS
                         WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = ? LIMIT 1");
    $st->execute([$table, $column]);
    $v = $st->fetchColumn();
    if ($v === false || $v === null || strtoupper((string)$v) === 'NULL') return null;
    $v = (string)$v;
    if (strlen($v) >= 2 && $v[0] === "'" && substr($v, -1) === "'") $v = str_replace("''", "'", substr($v, 1, -1));
    return $v;
}

function schemaColumnType(PDO $db, string $table, string $column): ?string {
    $st = $db->prepare("SELECT COLUMN_TYPE FROM information_schema.COLUMNS
                         WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = ? LIMIT 1");
    $st->execute([$table, $column]);
    $v = $st->fetchColumn();
    return $v === false || $v === null ? null : strtolower((string)$v);
}

function schemaColumnCollation(PDO $db, string $table, string $column): string {
    $st = $db->prepare("SELECT COLLATION_NAME FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND COLUMN_NAME = ? LIMIT 1");
    $st->execute([$table, $column]);
    return (string)$st->fetchColumn();
}

function schemaIndexExists(PDO $db, string $table, string $index, ?string $column = null): bool {
    $st = $db->prepare("SELECT 1 FROM information_schema.STATISTICS WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND INDEX_NAME = ? AND COLUMN_NAME = COALESCE(?, COLUMN_NAME) LIMIT 1");
    $st->execute([$table, $index, $column]);
    return (bool)$st->fetchColumn();
}

function schemaOnce(PDO $db, string $marker): bool {
    $ins = $db->prepare("INSERT IGNORE INTO settings (`key`, `value`) VALUES (?, ?)");
    $ins->execute(['schema_once_' . $marker, (string)time()]);
    return $ins->rowCount() === 1;
}
