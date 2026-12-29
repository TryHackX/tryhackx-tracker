<?php
require_once __DIR__ . '/sitestate.php';

const HEALTH_TOKEN_MIN = 16;

function healthToken(array $cfg): string
{
    $t = trim((string)($cfg['health_token'] ?? ''));
    return strlen($t) >= HEALTH_TOKEN_MIN ? $t : '';
}

function healthAuthorised(array $cfg, mixed $header, mixed $query): bool
{
    $want = healthToken($cfg);
    if ($want === '') return false;
    foreach ([$header, $query] as $given) {
        if (is_string($given) && $given !== '' && hash_equals($want, $given)) return true;
    }
    return false;
}

function healthSeenFile(): string { return __DIR__ . '/../config/health_seen.json'; }
function healthSeen(?string $told = null): array {
    if ($told !== null) @file_put_contents(healthSeenFile(), json_encode(['at' => time(), 'told' => $told]), LOCK_EX);
    $s = is_file(healthSeenFile()) ? json_decode((string)@file_get_contents(healthSeenFile()), true) : null;
    return ['at' => (int)($s['at'] ?? 0), 'told' => (string)($s['told'] ?? '')];
}

function healthReport(PDO $db, array $cfg): array
{
    $have = (int)($cfg['schema_version'] ?? 0);
    $want = (int)TRACKER_SCHEMA_VERSION;
    $st = null;
    try { $st = whitelistStatus($db, $cfg); } catch (\Throwable $e) { error_log('[health] ' . $e->getMessage()); }
    $checks = array_values(array_filter(siteStateChecks($db, $cfg, $st), static fn(array $c): bool => $c['id'] !== 'settings'));
    $level = siteStateLevel($checks);
    $problems = array_merge(...array_map(static fn(array $c): array => in_array($c['level'], ['fail', 'warn'], true) ? $c['text'] : [], $checks));
    $agree = scheduleModeAgreement($cfg, false);

    $ping = trackerPingEnabled($cfg) ? trackerPingState() : [];
    $file = $st['file'] ?? [];
    $state = $st['state'] ?? [];
    $queues = queueCounts($db, $cfg) + array_fill_keys(array_keys(queueList($cfg)), 0);
    $queues['meta_pending'] = (int)($st['counts']['pending_meta'] ?? 0);

    return [
        'status' => $level,
        'http'   => $level === 'fail' ? 503 : 200,
        'body'   => [
            'ok'      => $level !== 'fail',
            'status'  => $level,
            'version' => TRACKER_VERSION,
            'schema'  => ['version' => $have, 'expected' => $want, 'ok' => $have >= $want],
            'mode'    => ['panel' => $agree['panel'], 'actual' => $agree['actual'], 'match' => $agree['match']],
            'tracker' => ['answers' => $ping['ok'] ?? null, 'ms' => $ping['ms'] ?? null, 'age' => !empty($ping['at']) ? time() - (int)$ping['at'] : null],
            'accesslist' => [
                'entries'        => (int)($st['counts']['active'] ?? 0),
                'file_bytes'     => (int)($file['size'] ?? 0),
                'written_age'    => isset($file['mtime']) && $file['mtime'] ? time() - (int)$file['mtime'] : null,
                'regen_needed'   => (bool)($state['regen_needed'] ?? false),
                'pending_reload' => (bool)($state['pending_reload'] ?? false),
                'last_reload_ok' => $state['last_reload_ok'] ?? null,
                'fail_count'     => (int)($state['fail_count'] ?? 0),
            ],
            'worker'   => ['heartbeat_age' => $st['worker_heartbeat_age'] ?? null],
            'queues'   => $queues,
            'problems' => array_values(array_filter($problems)),
            'server_time' => time(),
        ],
    ];
}
