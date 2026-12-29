<?php

function indexStateFile(): string { return __DIR__ . '/../../config/index_state.json'; }
function indexStateLockFile(): string { return __DIR__ . '/../../config/index_state.lock'; }
function indexPollLockFile(): string { return __DIR__ . '/../../config/index_poll.lock'; }
function indexPruneLockFile(): string { return __DIR__ . '/../../config/index_prune.lock'; }

function indexStateDefaults(): array {
    return [
        'last_poll_at' => 0, 'last_poll' => null, 'last_partial' => null, 'last_error' => null, 'last_error_at' => 0,
        'fail_count' => 0, 'last_try_at' => 0, 'poll_skip' => 0, 'last_tick_at' => 0, 'max_rows_seen' => 0,
        'last_prune_at' => 0, 'last_prune' => null, 'protect_backfill_at' => 0, 'orphan_sweep_at' => 0, 'force_idle_until' => 0,
        'meta_budget_day' => '', 'meta_budget_used' => 0, 'meta_retry_day' => '', 'meta_bulk' => null,
        'catalog_cursor' => '', 'catalog_pass_at' => 0, 'catalog_hurry' => false, 'catalog_recent_from' => '', 'block_words' => null,
        'tidy_cursor' => '', 'fed_tags' => false, 'names_back_from' => null,
        'names_dropped_at' => 0, 'names_rebuilt_at' => 0, 'names_try_at' => 0, 'old_way_from' => 0, 'old_way_gone' => false, 'compact' => null,
    ];
}

function indexStateRead(): array {
    $f = indexStateFile();
    $data = [];
    if (is_file($f)) { $raw = @file_get_contents($f); $data = $raw ? (json_decode($raw, true) ?: []) : []; }
    return array_merge(indexStateDefaults(), is_array($data) ? $data : []);
}

function indexStateUpdate(callable $fn): array {
    $lockH = @fopen(indexStateLockFile(), 'c');
    if ($lockH) @flock($lockH, LOCK_EX);
    try {
        $state = indexStateRead();
        $r = $fn($state);
        if ($r !== false) {
            stateFileWrite(indexStateFile(), $state);
        }
        return $state;
    } finally {
        if ($lockH) { @flock($lockH, LOCK_UN); @fclose($lockH); }
    }
}

function indexRowsCount(PDO $db): int {
    try { return (int)$db->query("SELECT COUNT(*) FROM index_hashes")->fetchColumn(); } catch (\Throwable $e) { return 0; }
}

function indexTotalCacheFile(): string { return __DIR__ . '/../../config/index_count.json'; }
function indexTotalCacheDrop(): void { @unlink(indexTotalCacheFile()); }

function indexTotalCached(PDO $db, int $ttl = 30): int {
    $file = indexTotalCacheFile();
    if (is_file($file)) {
        $c = json_decode((string)@file_get_contents($file), true);
        if (is_array($c) && isset($c['at'], $c['total']) && (time() - (int)$c['at']) < $ttl) {
            return (int)$c['total'];
        }
    }
    try {
        $total = (int)$db->query("SELECT COUNT(*) FROM index_hashes")->fetchColumn();
    } catch (\Throwable $e) {
        return 0;
    }
    @file_put_contents($file, json_encode(['at' => time(), 'total' => $total]), LOCK_EX);
    return $total;
}

function indexRowsEstimate(PDO $db): int {
    static $est = null;
    if ($est === null) {
        try {
            $est = (int)$db->query("SELECT COALESCE(TABLE_ROWS, 0) FROM information_schema.TABLES
                                     WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'index_hashes'")->fetchColumn();
        } catch (\Throwable $e) {
            $est = 0;
        }
    }
    return $est;
}

function indexStatusCacheFile(string $key = 'counts'): string {
    return __DIR__ . '/../../config/index_' . preg_replace('/[^a-z0-9_]/', '', $key) . '_cache.json';
}

function indexStatusCacheRead(string $key): ?array {
    $file = indexStatusCacheFile($key);
    $c = is_file($file) ? json_decode((string)@file_get_contents($file), true) : null;
    return is_array($c) && isset($c['at'], $c['v']) && is_array($c['v']) ? $c + ['stale' => false] : null;
}

function indexStatusCached(PDO $db, string $key, callable $compute, int $ttl = 30): array {
    $c = indexStatusCacheRead($key);
    if ($c && time() - (int)$c['at'] < $ttl) return $c['v'];
    $v = $compute();
    indexStatusCacheWrite($key, $v);
    return $v;
}

function indexStatusCacheWrite(string $key, array $v, bool $stale = false, ?int $at = null): void {
    $file = indexStatusCacheFile($key);
    $tmp = $file . '.tmp.' . getmypid();
    if (@file_put_contents($tmp, json_encode(['at' => $at ?? time(), 'v' => $v, 'stale' => $stale])) !== false) @rename($tmp, $file);
}

function indexStatusCacheDrop(): void {
    foreach (['counts', 'flow'] as $k) {
        $c = indexStatusCacheRead($k);
        if ($c && !$c['stale']) indexStatusCacheWrite($k, $c['v'], true, (int)$c['at']);
    }
}

const IDX_STATUS_TTL = 300;
const IDX_COUNTS_INLINE_ROWS = 200000;
const IDX_COUNTS_SEEN_WINDOW = 900;
function indexCountsSeenFile(): string { return __DIR__ . '/../../config/index_counts_seen'; }

function indexSharedCounts(PDO $db, string $key, callable $compute): array {
    $seen = indexCountsSeenFile();
    if (!is_file($seen) || time() - (int)@filemtime($seen) >= 30) @touch($seen);
    $c = indexStatusCacheRead($key);
    $stale = !$c || $c['stale'] || time() - (int)$c['at'] >= IDX_STATUS_TTL;
    if ($stale && indexRowsEstimate($db) < IDX_COUNTS_INLINE_ROWS) {
        $v = $compute($db);
        indexStatusCacheWrite($key, $v);
        return [$v, false, time()];
    }
    if ($c) return [$c['v'], $stale, (int)$c['at']];
    throw new RuntimeException('the index counts are not computed yet');
}

function indexSharedCount(PDO $db, string $key): ?array {
    try {
        [$v, , $at] = indexSharedCounts($db, 'counts', 'indexCountsCompute');
        return isset($v[$key]) ? [(int)$v[$key], $at] : null;
    } catch (\Throwable $e) {
        return null;
    }
}

function indexCountsTick(PDO $db): bool {
    $seen = indexCountsSeenFile();
    if (!is_file($seen) || time() - (int)@filemtime($seen) > IDX_COUNTS_SEEN_WINDOW) return false;
    $ran = false;
    foreach (['counts' => 'indexCountsCompute', 'flow' => 'indexFlowCompute'] as $key => $fn) {
        $c = indexStatusCacheRead($key);
        if ($c && !$c['stale'] && time() - (int)$c['at'] < IDX_STATUS_TTL) continue;
        try {
            indexStatusCacheWrite($key, $fn($db));
            $ran = true;
        } catch (\Throwable $e) {
            error_log('[index] the shared counts were not refreshed: ' . $e->getMessage());
        }
    }
    return $ran;
}
