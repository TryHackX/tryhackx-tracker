<?php
ignore_user_abort(true);

$home = ($_GET['source'] ?? '') === 'home';
$allowed = userCan($db, $cfg, $home ? 'home.stats' : 'stats.view');
$why = isLoggedIn() && adminPageAllowed($db, $cfg, 'settings');
if (session_status() === PHP_SESSION_ACTIVE) session_write_close();

if (($cfg['tracker_stats_enabled'] ?? '0') !== '1' || ($home && ($cfg['tracker_stats_show_home'] ?? '1') !== '1')) {
    jsonResponse(['error' => __('api.stats.disabled')], 403);
}
if (!$allowed) jsonResponse(['error' => __('api.stats.no_access')], 403);
if (trim((string)($cfg['tracker_stats_url'] ?? '')) === '') jsonResponse(['error' => __('api.stats.url_missing')], 400);

$copy = trackerStatsCopy();
$clock = trackerStatsClock($cfg, $copy, $home);
$busy = false;
if ($clock['old'] && ($_GET['stale_ok'] ?? '') === '1') {
    $busy = trackerStatsBusy();
} elseif ($clock['old']) {
    $timeout = trackerStatsTimeout($cfg);
    @set_time_limit($timeout + 30);
    ['copy' => $copy, 'busy' => $busy, 'new' => $new] = trackerStatsRefresh($cfg, $timeout, (int)($copy['fetched_at'] ?? 0));
    if ($new) {
        $clock = ['old' => false, 'late' => false, 'left' => $clock['every']] + $clock;
        register_shutdown_function(static function () use ($db, $cfg, $copy): void {
            if (function_exists('fastcgi_finish_request')) fastcgi_finish_request();
            try { statsTimelineIngest($db, $cfg, $copy, (int)$copy['fetched_at'], 'web'); }
            catch (\Throwable $e) { error_log('[stats timeline] ingest: ' . $e->getMessage()); }
        });
    }
}
$waits = trackerStatsWaits($copy);

$min = (int)($cfg['tracker_stats_min_loading'] ?? 1000);
$answer = [
    'syncing_in_background' => $busy,
    'sync_required' => $clock['old'] && !$busy && !$waits,
    'remaining_seconds' => $clock['old'] && $waits ? $clock['every'] : $clock['left'],
    'late' => $clock['late'],
    'min_loading_ms' => rand($min, max($min, (int)($cfg['tracker_stats_max_loading'] ?? $min))),
];
if (empty($copy['success'])) {
    $error = $waits ? 'api.stats.fetch_failed' : ($busy ? 'api.stats.updating' : 'api.stats.no_cache');
    jsonResponse(['success' => false, 'error' => __($error)] + ($waits && $why ? ['last_fetch_error' => $copy['last_fetch_error']] : []) + $answer, $waits ? 502 : 503);
}
jsonResponse(trackerStatsAnswer($copy, $home, $why) + $answer);
