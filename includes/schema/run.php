<?php
function schemaHeavyAllowed(?bool $allow = null): bool {
    static $may = null;
    if ($allow !== null) $may = $allow;
    return $may ?? defined('TRACKER_SCHEMA_FORCE_HEAVY');
}

function schemaDeferHeavy(?string $what = null, bool $forget = false): array {
    static $deferred = [];
    if ($forget) $deferred = [];
    if ($what !== null) $deferred[] = $what;
    return $deferred;
}

const SCHEMA_WEB_RETRY_SECONDS = 60;
const SCHEMA_HEAVY_RETRY_SECONDS = [300, 1800, 21600];

function schemaRetryMarker(): string {
    return defined('TRACKER_SCHEMA_RETRY_MARKER') ? (string)TRACKER_SCHEMA_RETRY_MARKER : dirname(__DIR__, 2) . '/config/schema_retry.marker';
}

function schemaRetryState(): array {
    $s = is_file(schemaRetryMarker()) ? json_decode((string)@file_get_contents(schemaRetryMarker()), true) : null;
    return (is_array($s) ? $s : []) + ['until' => 0, 'heavy_until' => 0, 'heavy_tries' => 0, 'error' => null];
}

function schemaRetryPaused(?int $now = null, bool $heavy = false): bool {
    return (int)schemaRetryState()[$heavy ? 'heavy_until' : 'until'] > ($now ?? time());
}

function schemaRetryPause(?int $now = null, ?string $error = null, bool $heavy = false): void {
    $now ??= time();
    $s = schemaRetryState();
    $s['until'] = $now + SCHEMA_WEB_RETRY_SECONDS;
    if ($error !== null) $s['error'] = mb_substr($error, 0, 500);
    if ($heavy) {
        $s['heavy_until'] = $now + SCHEMA_HEAVY_RETRY_SECONDS[min((int)$s['heavy_tries'], count(SCHEMA_HEAVY_RETRY_SECONDS) - 1)];
        $s['heavy_tries']++;
    }
    @file_put_contents(schemaRetryMarker(), json_encode($s, JSON_INVALID_UTF8_SUBSTITUTE | JSON_UNESCAPED_UNICODE), LOCK_EX);
}

function schemaRetryClear(): void {
    if (is_file(schemaRetryMarker())) @unlink(schemaRetryMarker());
}

function schemaProblem(array $cfg): ?array {
    $have = (int)($cfg['schema_version'] ?? 0);
    if ($have >= TRACKER_SCHEMA_VERSION) return null;
    return ['have' => $have, 'want' => TRACKER_SCHEMA_VERSION, 'error' => schemaRetryState()['error']];
}

function schemaApplyGuarded(PDO $db): void {
    $done = [];
    for ($pass = 0; $pass < 4; $pass++) {
        $todo = trackerSchemaGuardedStatements($db);
        $changes = array_values(array_filter($todo, static fn($sql): bool => preg_match('/^\s*(ALTER|DROP|CREATE(?! TABLE IF NOT EXISTS))\b/i', is_array($sql) ? $sql[0] : $sql) === 1));
        if ($pass > 0 && ($changes === [] || $changes === $done)) break;
        foreach ($todo as $sql) {
            $tries = is_array($sql) ? $sql : [$sql];
            foreach ($tries as $i => $one) {
                try { $db->exec($one); break; }
                catch (PDOException $e) {
                    if ($i === count($tries) - 1) throw $e;
                    error_log('[tracker schema] retrying without: ' . $e->getMessage());
                }
            }
        }
        if ($changes === []) break;
        $done = $changes;
    }
    if ($changes) error_log('[tracker schema] these ran and are still asked for: ' . mb_substr((string)json_encode($changes), 0, 500));
}

function ensureSchema(PDO $db, array &$cfg): void {
    if ((int)($cfg['schema_version'] ?? 0) >= TRACKER_SCHEMA_VERSION) return;
    if (PHP_SAPI !== 'cli' && !schemaHeavyAllowed() && schemaRetryPaused()) return;
    try {
        $lockWait = PHP_SAPI === 'cli' || schemaHeavyAllowed() ? 5 : 0;
        $st = $db->prepare("SELECT GET_LOCK(CONCAT('tracker_schema:', MD5(DATABASE())), ?)");
        $st->execute([$lockWait]);
        $lock = $st->fetchColumn();
        if ((int)$lock !== 1) {
            if ($lockWait > 0) error_log('[tracker schema] another process is upgrading this database');
            return;
        }
        $limit = (float)$db->query('SELECT @@SESSION.max_statement_time')->fetchColumn();
        try {
            $db->exec('SET SESSION max_statement_time = 0');
            $cur = (int)($db->query("SELECT `value` FROM settings WHERE `key` = 'schema_version'")->fetchColumn() ?: 0);
            if ($cur >= TRACKER_SCHEMA_VERSION) {
                $cfg = getSettings($db, true);
                return;
            }
            schemaDeferHeavy(null, true);
            foreach (trackerSchemaStatements() as $sql) $db->exec($sql);
            schemaApplyGuarded($db);
            $db->beginTransaction();
            trackerSchemaDataMigrations($db, $cfg);
            $ins = $db->prepare("INSERT IGNORE INTO settings (`key`, `value`) VALUES (?, ?)");
            foreach (settingsFresh() as $k => $v) {
                $ins->execute([$k, $v]);
            }
            $whole = !schemaDeferHeavy();
            if ($whole) {
                $db->prepare("INSERT INTO settings (`key`, `value`) VALUES ('schema_version', ?) ON DUPLICATE KEY UPDATE `value` = VALUES(`value`)")
                   ->execute([(string)TRACKER_SCHEMA_VERSION]);
            }
            $db->commit();
            if ($whole) schemaRetryClear();
            else schemaRetryPause();
            $cfg = getSettings($db, true);
        } finally {
            try {
                if ($db->inTransaction()) $db->rollBack();
                $db->exec('SET SESSION max_statement_time = ' . $limit);
                $db->query("SELECT RELEASE_LOCK(CONCAT('tracker_schema:', MD5(DATABASE())))");
            } catch (\Throwable $e) {}
        }
    } catch (\Throwable $e) {
        error_log('[tracker schema] upgrade failed: ' . $e->getMessage() . ' — the web retries in ' . SCHEMA_WEB_RETRY_SECONDS . ' s');
        schemaRetryPause(null, $e->getMessage(), schemaHeavyAllowed());
    }
}

function trackerSchemaStatements(): array { return require __DIR__ . '/tables.php'; }

function trackerSchemaGuardedStatements(PDO $db): array {
    require_once __DIR__ . '/alters.php';
    return schemaAlters($db);
}

function trackerSchemaDataMigrations(PDO $db, array $cfg): void {
    require_once __DIR__ . '/steps.php';
    schemaSteps($db, $cfg);
}
