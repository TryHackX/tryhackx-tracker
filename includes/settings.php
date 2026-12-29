<?php

function getSettings(PDO $db, bool $forceReload = false): array {
    static $cache = null;
    if ($cache !== null && !$forceReload) return $cache;

    $stmt = $db->query("SELECT `key`, `value` FROM settings");
    $cache = [];
    while ($row = $stmt->fetch()) {
        $cache[$row['key']] = $row['value'];
    }
    return $cache;
}

const SCHEMA_PAGES = 115;

function schemaReady(PDO $db): bool { return (int)(getSettings($db)['schema_version'] ?? 0) >= SCHEMA_PAGES; }

function setSetting(PDO $db, string $key, string $value): void {
    $stmt = $db->prepare("INSERT INTO settings (`key`, `value`) VALUES (?, ?) ON DUPLICATE KEY UPDATE `value` = VALUES(`value`)");
    $stmt->execute([$key, $value]);
    getSettings($db, true);
}

function setSettings(PDO $db, array $data): void {
    $own = !$db->inTransaction() && $db->beginTransaction();
    try {
        $stmt = $db->prepare("INSERT INTO settings (`key`, `value`) VALUES (?, ?) ON DUPLICATE KEY UPDATE `value` = VALUES(`value`)");
        foreach ($data as $k => $v) $stmt->execute([$k, (string)$v]);
        if ($own) $db->commit();
    } catch (\Throwable $e) {
        if ($own) $db->rollBack();
        throw $e;
    }
    getSettings($db, true);
}
