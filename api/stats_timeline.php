<?php
if (!statsTimelineEnabled($cfg)) jsonResponse(['error' => __('api.timeline.disabled')], 403);
$public = statsTimelineVisible($db, $cfg);
$allowed = $public || adminSessionValid($cfg);
if (session_status() === PHP_SESSION_ACTIVE) session_write_close();
if (!$allowed) jsonResponse(['error' => __('api.timeline.not_public')], 403);
if (!rateLimitAllow('timeline', ipBucket(getClientIp($cfg)), 60, 60)) jsonResponse(['error' => __('api.timeline.too_many')], 429);

$range = strInput($_GET, 'range', '24h');
if ($range === 'custom') {
    $spanRaw = isset($_GET['span']) && is_numeric($_GET['span']) ? (int)$_GET['span'] : 0;
    if ($spanRaw <= 0) jsonResponse(['error' => __('api.timeline.custom_needs_span')], 400);
    $rangeSec = statsTimelineSnapSpan($spanRaw);
    $rangeKey = 'custom' . $rangeSec;
} else {
    $rangeSec = statsTimelineRangeSeconds($range);
    if ($rangeSec === null) jsonResponse(['error' => __('api.timeline.unknown_range')], 400);
    $rangeKey = statsTimelineRangeKey($range);
}

$wanted = null;
if (trim($series = strInput($_GET, 'series')) !== '') {
    $wanted = array_values(array_filter(array_map('trim', explode(',', strtolower($series))), fn($s) => preg_match('/^[a-z_]{1,32}$/', $s)));
}

$winFrom = isset($_GET['from']) && is_numeric($_GET['from']) ? (int)$_GET['from'] : null;
$winTo = isset($_GET['to']) && is_numeric($_GET['to']) ? (int)$_GET['to'] : null;
if ($winFrom !== null && $winTo !== null && $winTo > $winFrom && ($winTo - $winFrom) >= 60) {
    try {
        $payload = statsTimelineSeries($db, $cfg, $rangeSec, time(), $winFrom, $winTo);
    } catch (\Throwable $e) {
        error_log('[stats timeline] window series: ' . $e->getMessage());
        jsonResponse(['error' => __('api.timeline.query_failed')], 500);
    }
    $payload['range'] = $rangeKey;
    $payload['cache_age'] = 0;
    if ($wanted !== null) {
        $keep = array_flip(array_merge(['success', 'range', 'range_seconds', 'from', 'to', 'step', 'table', 'windowed', 'points', 'interval', 'raw_days', 'keep_days', 'generated_at', 'cache_age', 't', 'mode'], $wanted));
        $payload = array_intersect_key($payload, $keep);
    }
    while (ob_get_level()) ob_end_clean();
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: private, no-store');
    $json = json_encode($payload);
    if (strlen($json) > 4096 && !ini_get('zlib.output_compression')) ob_start('ob_gzhandler');
    echo $json;
    exit;
}

$emit = function (string $json, int $cacheAge) use ($public): void {
    while (ob_get_level()) ob_end_clean();
    http_response_code(200);
    header('Content-Type: application/json; charset=utf-8');
    header('Cache-Control: ' . ($public ? 'public, max-age=' . ST_API_CACHE_TTL : 'private, no-store'));
    header('X-Cache-Age: ' . $cacheAge);
    if (strlen($json) > 4096 && !ini_get('zlib.output_compression')) ob_start('ob_gzhandler');
    echo $json;
    exit;
};

$cacheFile = __DIR__ . '/../config/stats_timeline_' . $rangeKey . '.json';
$now = time();
clearstatcache(true, $cacheFile);
$age = is_file($cacheFile) ? max(0, $now - (int)@filemtime($cacheFile)) : PHP_INT_MAX;

if ($wanted === null && $age < ST_API_CACHE_TTL) {
    $raw = @file_get_contents($cacheFile);
    if ($raw !== false && $raw !== '' && $raw[0] === '{') $emit($raw, $age);
}

$payload = null;
if ($age < ST_API_CACHE_TTL) {
    $c = json_decode((string)@file_get_contents($cacheFile), true);
    if (is_array($c) && !empty($c['success'])) $payload = $c;
}
if ($payload === null) {
    $lh = @fopen($cacheFile . '.lock', 'c');
    $locked = $lh && @flock($lh, LOCK_EX | LOCK_NB);
    if (!$locked && $lh && is_file($cacheFile)) {
        $c = json_decode((string)@file_get_contents($cacheFile), true);
        if (is_array($c) && !empty($c['success'])) { $payload = $c; $age = max(0, $now - (int)@filemtime($cacheFile)); }
    }
    if ($payload === null) {
        if (!$locked && $lh) { @flock($lh, LOCK_EX); $locked = true; clearstatcache(true, $cacheFile);
            if (is_file($cacheFile) && ($now - (int)@filemtime($cacheFile)) < ST_API_CACHE_TTL) {
                $c = json_decode((string)@file_get_contents($cacheFile), true);
                if (is_array($c) && !empty($c['success'])) $payload = $c;
            }
        }
        if ($payload === null) {
            try {
                $payload = statsTimelineSeries($db, $cfg, $rangeSec, $now);
            } catch (\Throwable $e) {
                if ($lh) { @flock($lh, LOCK_UN); @fclose($lh); }
                error_log('[stats timeline] series: ' . $e->getMessage());
                jsonResponse(['error' => __('api.timeline.query_failed')], 500);
            }
            $payload['range'] = $rangeKey;
            $tmp = $cacheFile . '.tmp.' . getmypid();
            if (@file_put_contents($tmp, json_encode($payload), LOCK_EX) !== false) @rename($tmp, $cacheFile); else @unlink($tmp);
            $age = 0;
        }
    }
    if ($lh) { @flock($lh, LOCK_UN); @fclose($lh); }
}
$payload['cache_age'] = $age === PHP_INT_MAX ? 0 : $age;
$payload['range'] = $rangeKey;
if ($wanted !== null) {
    $keep = array_flip(array_merge(['success', 'range', 'range_seconds', 'from', 'to', 'step', 'table', 'points', 'interval', 'raw_days', 'keep_days', 'generated_at', 'cache_age', 't', 'mode'], $wanted));
    $payload = array_intersect_key($payload, $keep);
}
$emit(json_encode($payload), $payload['cache_age']);
