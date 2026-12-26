<?php
require_once __DIR__ . '/health.php';
require_once __DIR__ . '/settings_registry.php';

const SETTINGS_OWN_FORM = ['tracker_schedule', 'donation_fields', 'backup_schedule', 'fa_pack_styles', 'icon_library', 'fa_source', 'fa_style'];

const SETTINGS_LISTS = ['users_email_allow' => '/[\s,;]+/', 'users_email_deny' => '/[\s,;]+/', 'users_reserved_names' => '/[\s,;]+/', 'api_ban_exempt_ips' => '/[\s,;]+/',
                        'whitelist_tracker_hosts' => '/[\s,;]+/', 'index_block_words' => '/\n+/', 'index_block_minor' => '/\n+/'];

function settingsLines(string $v): string { return str_replace(["\r\n", "\r"], "\n", $v); }
function settingsMark(string $v): string { return hash('crc32b', settingsLines($v)); }

function settingsMarks(array $cfg): array {
    $out = [];
    foreach ($cfg as $k => $v) if (!auditIsSecretKey((string)$k)) $out[$k] = settingsMark((string)$v);
    return $out;
}

function settingRefuse(string $field, string $said): never {
    jsonResponse(['error' => $said, 'field' => $field], 400);
}

function settingsLeftOut(string $key, string $typed, string $stored): array {
    $between = SETTINGS_LISTS[$key] ?? null;
    if ($between === null) return [];
    $entries = fn(string $v) => array_values(array_unique(array_filter(array_map('trim', preg_split($between, settingsLines($v)) ?: []), 'strlen')));
    $kept = array_map('mb_strtolower', $entries($stored));
    return array_slice(array_values(array_filter($entries($typed), fn($e) => !in_array(mb_strtolower($e), $kept, true))), 0, 12);
}

function settingsAdjusted(array $typed, array $stored): array {
    $out = [];
    foreach ($stored as $k => $v) {
        if (($typed[$k] ?? null) === $v || auditIsSecretKey($k) || in_array($k, SETTINGS_OWN_FORM, true)) continue;
        $out[$k] = ['value' => $v];
        $left = isset($typed[$k]) ? settingsLeftOut($k, $typed[$k], $v) : [];
        if ($left) $out[$k]['left_out'] = $left;
    }
    return $out;
}

const SETTINGS_HISTORY = 20;

function settingsHistoryAdd(PDO $db, array $before, array $after): void {
    $defaults = settingsFresh();
    $changes = [];
    foreach ($after as $k => $v) {
        $was = (string)($before[$k] ?? $defaults[$k] ?? '');
        if ($was !== (string)$v) $changes[$k] = auditIsSecretKey((string)$k) ? null : [$was, (string)$v];
    }
    if ($changes === []) return;
    $db->prepare('INSERT INTO settings_history (ts, who, changes) VALUES (?, ?, ?)')
       ->execute([time(), mb_substr((string)auditActor($db)['name'], 0, 64), (string)json_encode($changes, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE)]);
    $old = $db->query('SELECT id FROM settings_history ORDER BY id DESC LIMIT 1 OFFSET ' . SETTINGS_HISTORY)->fetchColumn();
    if ($old !== false) $db->prepare('DELETE FROM settings_history WHERE id <= ?')->execute([$old]);
}

function settingsHistory(PDO $db): array {
    return array_map(static fn(array $r): array => ['id' => (int)$r['id'], 'at' => (int)$r['ts'], 'who' => $r['who'], 'changes' => (array)json_decode($r['changes'], true)],
                     $db->query('SELECT id, ts, who, changes FROM settings_history ORDER BY id DESC LIMIT ' . SETTINGS_HISTORY)->fetchAll(PDO::FETCH_ASSOC));
}

function settingsDefaults(): array {
    return array_filter(settingsFresh(), static fn(string $k): bool => !auditIsSecretKey($k), ARRAY_FILTER_USE_KEY);
}
