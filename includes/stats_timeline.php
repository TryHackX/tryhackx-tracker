<?php
const ST_INTERVAL_MIN   = 30;
const ST_INTERVAL_MAX   = 600;
const ST_RAW_TABLE      = 'stats_samples';
const ST_5M_TABLE       = 'stats_samples_5m';
const ST_1H_TABLE       = 'stats_samples_1h';
const ST_ROLLUP_MAX_BUCKETS = 2000;
const ST_PRUNE_EVERY    = 3600;
const ST_API_CACHE_TTL  = 90;
const ST_MAX_RAW_POINTS = 3000;
const ST_MAX_5M_POINTS  = 4500;

const ST_INDEX_ROWS_TTL = 300;

function statsTimelineRanges(): array {
    return ['24h' => 86400, '7d' => 7 * 86400, '14d' => 14 * 86400, '2w' => 14 * 86400,
            '30d' => 30 * 86400, '1m' => 30 * 86400, '60d' => 60 * 86400, '2m' => 60 * 86400,
            '90d' => 90 * 86400, '3m' => 90 * 86400, 'all' => 20 * 365 * 86400];
}

function statsTimelineRangeButtons(): array {
    return ['24h' => '24h', '7d' => '7d', '14d' => '2w', '30d' => '1m', '90d' => '3m', 'all' => 'All'];
}

function statsTimelineRangeLabel(string $key): string {
    $k = ['24h' => 'range_24h', '7d' => 'range_7d', '14d' => 'range_2w', '30d' => 'range_1m', '90d' => 'range_3m', 'all' => 'range_all'][$key] ?? null;
    return $k !== null ? __('js.timeline.' . $k) : (statsTimelineRangeButtons()[$key] ?? $key);
}

function statsTimelineEnabledRanges(array $cfg): array {
    $all = array_keys(statsTimelineRangeButtons());
    $raw = trim((string)($cfg['stats_timeline_ranges'] ?? ''));
    if ($raw === '') return $all;
    $want = array_filter(array_map('trim', explode(',', strtolower($raw))));
    $keep = array_values(array_intersect($all, $want));
    return $keep ?: $all;
}

function statsTimelineDefaultRange(array $cfg): string {
    $enabled = statsTimelineEnabledRanges($cfg);
    $def = strtolower(trim((string)($cfg['stats_timeline_default_range'] ?? '24h')));
    return in_array($def, $enabled, true) ? $def : $enabled[0];
}

function statsTimelineCustomRange(array $cfg): bool { return (($cfg['stats_timeline_custom_range'] ?? '0') === '1'); }

function statsTimelineCustomStops(): array {
    return [3600, 7200, 10800, 21600, 43200, 86400, 172800, 259200, 432000, 604800,
            864000, 1209600, 1814400, 2592000, 3888000, 5184000, 7776000, 10368000, 15552000, 23328000,
            31536000, 47304000, 63072000, 94608000, 157680000];
}

function statsTimelineSnapSpan(int $seconds): int {
    $best = statsTimelineCustomStops()[0];
    foreach (statsTimelineCustomStops() as $stop) {
        if (abs($stop - $seconds) < abs($best - $seconds)) $best = $stop;
    }
    return $best;
}

function statsTimelineMountAttrs(array $cfg, bool $compact = false): string {
    $attrs = ' data-timeline'
        . ' data-range="' . htmlspecialchars(statsTimelineDefaultRange($cfg), ENT_QUOTES, 'UTF-8') . '"'
        . ' data-ranges="' . htmlspecialchars(implode(',', statsTimelineEnabledRanges($cfg)), ENT_QUOTES, 'UTF-8') . '"'
        . ' data-custom="' . (statsTimelineCustomRange($cfg) ? '1' : '0') . '"';
    if ($compact) $attrs .= ' data-compact="1"';
    return $attrs;
}

function statsTimelineEnabled(array $cfg): bool { return (($cfg['stats_timeline_enabled'] ?? '0') === '1'); }
function statsTimelinePublic(array $cfg): bool  { return (($cfg['stats_timeline_public'] ?? '1') === '1'); }
function statsTimelineVisible(PDO $db, array $cfg): bool {
    return ($cfg['tracker_stats_enabled'] ?? '0') === '1' && statsTimelineEnabled($cfg) && statsTimelinePublic($cfg)
        && userCan($db, $cfg, 'stats.view') && userCan($db, $cfg, 'stats.timeline');
}
function statsTimelineInterval(array $cfg): int {
    $n = (int)($cfg['stats_timeline_interval'] ?? 60);
    return max(ST_INTERVAL_MIN, min(ST_INTERVAL_MAX, $n > 0 ? $n : 60));
}
function statsTimelineRawDays(array $cfg): int  { return max(1, min(30, (int)($cfg['stats_timeline_raw_days'] ?? 7) ?: 7)); }
function statsTimelineKeepDays(array $cfg): int { return max(7, min(3650, (int)($cfg['stats_timeline_keep_days'] ?? 60) ?: 60)); }

function trackerStatsTimeout(array $cfg): int { return max(2, (int)($cfg['tracker_stats_timeout'] ?? 30)); }

function fetchTrackerStatsXml(string $url, int $timeout = 30): array {
    $t0 = microtime(true);
    $out = ['body' => null, 'error' => null, 'ms' => 0, 'http_code' => 0];
    $timeout = max(2, $timeout);
    if (function_exists('curl_init')) {
        $ch = curl_init();
        curl_setopt_array($ch, [
            CURLOPT_URL => $url, CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => $timeout,
            CURLOPT_CONNECTTIMEOUT => 5, CURLOPT_USERAGENT => 'TryHackX Tracker Status Bot/1.0',
            CURLOPT_SSL_VERIFYPEER => true, CURLOPT_SSL_VERIFYHOST => 2, CURLOPT_FOLLOWLOCATION => false,
        ]);
        $body = curl_exec($ch);
        $code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $err  = curl_error($ch);
        $out['http_code'] = $code;
        if ($body === false) $out['error'] = __('api.stats.why_curl', ['error' => $err]);
        elseif ($code !== 200) $out['error'] = __('api.stats.why_http', ['code' => $code]);
        else $out['body'] = $body;
    } elseif (ini_get('allow_url_fopen')) {
        $ctx = stream_context_create(['http' => ['timeout' => $timeout, 'follow_location' => 0, 'header' => "User-Agent: TryHackX Tracker Status Bot/1.0\r\n"]]);
        $fetched = @file_get_contents($url, false, $ctx);
        if ($fetched === false) $out['error'] = __('api.stats.why_fetch');
        else $out['body'] = $fetched;
    } else {
        $out['error'] = __('api.stats.why_client');
    }
    if (is_string($out['body']) && trim($out['body']) === '') { $out['body'] = null; $out['error'] = __('api.stats.why_empty'); }
    $out['ms'] = (int)round((microtime(true) - $t0) * 1000);
    return $out;
}

function parseTrackerStatsXml(string $xmlContent): ?array {
    libxml_use_internal_errors(true);
    $xml = simplexml_load_string(trim($xmlContent));
    if ($xml === false) { libxml_clear_errors(); return null; }

    $uptimeSeconds = (int)($xml->uptime ?? 0);
    $torrentsMutex    = (int)($xml->torrents->count_mutex ?? 0);
    $torrentsIterator = (int)($xml->torrents->count_iterator ?? 0);
    $peers = (int)($xml->peers->count ?? 0);
    $seeds = (int)($xml->seeds->count ?? 0);

    $httpErrors = [];
    if (isset($xml->debug->http_error->count)) {
        foreach ($xml->debug->http_error->count as $err) {
            $code  = (string)($err['code'] ?? 'Unknown');
            $count = (int)$err;
            if ($count > 0 || $code !== 'Unknown') $httpErrors[] = ['code' => $code, 'count' => $count];
        }
    }
    $renewIntervals = [];
    if (isset($xml->debug->renew->count)) {
        foreach ($xml->debug->renew->count as $renew) {
            $renewIntervals[] = ['interval' => (string)($renew['interval'] ?? ''), 'count' => (int)$renew];
        }
    }
    return [
        'tracker_id'     => (string)($xml->tracker_id ?? ''),
        'version'        => trim((string)($xml->version ?? '')),
        'uptime_seconds' => $uptimeSeconds,
        'uptime_string'  => formatUptime($uptimeSeconds),
        'torrents'       => max($torrentsMutex, $torrentsIterator),
        'peers'          => $peers,
        'seeds'          => $seeds,
        'leechers'       => max(0, $peers - $seeds),
        'completed'      => (int)($xml->completed->count ?? 0),
        'connections'    => [
            'tcp' => [
                'accept'   => (int)($xml->connections->tcp->accept ?? 0),
                'announce' => (int)($xml->connections->tcp->announce ?? 0),
                'scrape'   => (int)($xml->connections->tcp->scrape ?? 0),
            ],
            'udp' => [
                'overall'  => (int)($xml->connections->udp->overall ?? 0),
                'connect'  => (int)($xml->connections->udp->connect ?? 0),
                'announce' => (int)($xml->connections->udp->announce ?? 0),
                'scrape'   => (int)($xml->connections->udp->scrape ?? 0),
                'mismatch' => (int)($xml->connections->udp->missmatch ?? 0),
            ],
            'livesync'    => (int)($xml->connections->livesync->count ?? 0),
        ],
        'http_errors'    => $httpErrors,
        'renew_intervals'=> $renewIntervals,
    ];
}

const TRACKER_STATS_PAUSE = 20;

function trackerStatsLock() {
    $lock = @fopen(__DIR__ . '/../config/stats_fetch.lock', 'c');
    if ($lock && !flock($lock, LOCK_EX | LOCK_NB)) { fclose($lock); return null; }
    return $lock;
}

function trackerStatsBusy(): bool {
    $lock = @fopen(__DIR__ . '/../config/stats_fetch.lock', 'c');
    if (!$lock) return false;
    $free = flock($lock, LOCK_SH | LOCK_NB);
    fclose($lock);
    return !$free;
}

function trackerStatsFailed(array $copy): bool { return (int)($copy['last_fetch_error_at'] ?? 0) > (int)($copy['fetched_at'] ?? 0); }

function trackerStatsWaits(array $copy): bool { return trackerStatsFailed($copy) && time() - (int)$copy['last_fetch_error_at'] < TRACKER_STATS_PAUSE; }

function trackerStatsRefresh(array $cfg, int $timeout, int $seen = 0): array {
    $lock = trackerStatsLock();
    $copy = trackerStatsCopy();
    if ($lock === null) return ['copy' => $copy, 'new' => false, 'busy' => true];
    try {
        if ((int)($copy['fetched_at'] ?? 0) > $seen) return ['copy' => $copy, 'new' => true, 'busy' => false];
        if (trackerStatsWaits($copy)) return ['copy' => $copy, 'new' => false, 'busy' => false];
        $r = $lock ? fetchTrackerStatsXml(trim((string)($cfg['tracker_stats_url'] ?? '')), $timeout) : ['body' => null, 'error' => __('api.stats.why_lock')];
        $read = $r['body'] === null ? null : parseTrackerStatsXml($r['body']);
        $copy = $read === null ? ['last_fetch_error' => $r['error'] ?? __('api.stats.why_xml'), 'last_fetch_error_at' => time()] + $copy
            : trackerStatsMake($cfg, $read, $r['ms'], $copy);
        $tmp = dirname(trackerStatsFile()) . '/.stats_cache.' . bin2hex(random_bytes(6)) . '.tmp';
        if (@file_put_contents($tmp, json_encode($copy)) === false || !@rename($tmp, trackerStatsFile())) @unlink($tmp);
        return ['copy' => $copy, 'new' => $read !== null, 'busy' => false];
    } finally {
        if ($lock) fclose($lock);
    }
}

function trackerStatsMake(array $cfg, array $read, int $ms, array $was): array {
    $copy = ['success' => true] + $read + ['fetched_at' => time(), 'last_fetch_duration_ms' => $ms];
    if (($cfg['tracker_stats_livesync_mode'] ?? 'upstream') === 'local') {
        $restarted = $read['uptime_seconds'] < (int)($was['uptime_seconds'] ?? 0) - 30;
        $copy['livesync_local_count'] = $copy['connections']['livesync'] = $restarted ? 1 : (int)($was['livesync_local_count'] ?? 0) + 1;
    }
    return $copy;
}

function trackerStatsClock(array $cfg, ?array $copy, bool $home): array {
    $every = max(2, (int)($cfg[$home ? 'tracker_stats_interval' : 'tracker_stats_page_interval'] ?? $cfg['tracker_stats_interval'] ?? 10));
    $good = max(2, (int)($cfg['tracker_stats_cache_ttl'] ?? 60));
    $age = max(0, time() - (int)($copy['fetched_at'] ?? 0));
    return ['every' => $every, 'left' => max(0, min($every, $good - $age)), 'old' => $age >= $good, 'late' => $age > max(300, 3 * $good)];
}

function trackerStatsAnswer(array $copy, bool $home, bool $why): array {
    $inside = ['last_fetch_error' => 1, 'last_fetch_error_at' => 1, 'last_fetch_duration_ms' => 1, 'livesync_local_count' => 1];
    $out = $home ? array_intersect_key($copy, array_flip(['success', 'torrents', 'seeds', 'leechers', 'peers', 'completed', 'uptime_string', 'fetched_at']))
        : array_diff_key($copy, $inside);
    return $out + ($why ? array_intersect_key($copy, $inside) : []) + ['fetch_error' => trackerStatsFailed($copy)];
}

function statsTimelineStateFile(): string { return __DIR__ . '/../config/stats_timeline_state.json'; }
function statsTimelineStateLockFile(): string { return __DIR__ . '/../config/stats_timeline_state.lock'; }

function statsTimelineStateDefaults(): array {
    return [
        'last_sample_at' => 0, 'last_sample_source' => '', 'last_sample' => null, 'samples_total' => 0,
        'last_error' => null, 'last_error_at' => 0, 'last_tick_at' => 0,
        'rollup_5m_until' => 0, 'rollup_1h_until' => 0, 'last_rollup_at' => 0,
        'last_prune_at' => 0, 'last_prune' => null,
    ];
}

function statsTimelineStateRead(): array {
    $f = statsTimelineStateFile();
    $data = [];
    if (is_file($f)) {
        $raw = @file_get_contents($f);
        $data = $raw ? (json_decode($raw, true) ?: []) : [];
    }
    return array_merge(statsTimelineStateDefaults(), is_array($data) ? $data : []);
}

function statsTimelineStateUpdate(callable $fn): array {
    $lockH = @fopen(statsTimelineStateLockFile(), 'c');
    if ($lockH) @flock($lockH, LOCK_EX);
    try {
        $state = statsTimelineStateRead();
        $r = $fn($state);
        if ($r !== false) {
            stateFileWrite(statsTimelineStateFile(), $state);
        }
        return $state;
    } finally {
        if ($lockH) { @flock($lockH, LOCK_UN); @fclose($lockH); }
    }
}

function statsTimelineSampleDue(array $state, array $cfg, int $now): bool {
    $interval = statsTimelineInterval($cfg);
    $slack = min(5, intdiv($interval, 4));
    return $now >= (int)$state['last_sample_at'] + $interval - $slack;
}

function statsTimelineRowFromParsed(PDO $db, array $cfg, array $p, int $now): array {
    $udp = $p['connections']['udp'] ?? [];
    $tcp = $p['connections']['tcp'] ?? [];
    $wl = 0;
    try { $wl = (int)$db->query("SELECT COUNT(*) FROM whitelist WHERE banned = 0")->fetchColumn(); }
    catch (\Throwable $e) { error_log('[timeline] the whitelist count of a sample failed: ' . $e->getMessage()); }
    $idx = 0;
    try { $idx = (int)indexTotalCached($db, ST_INDEX_ROWS_TTL); }
    catch (\Throwable $e) { error_log('[timeline] the index count of a sample failed: ' . $e->getMessage()); }
    $idxFetched = null;
    try {
        $idxFetched = (int)indexStatusCached($db, 'done', static fn(): array => ['n' => (int)$db->query("SELECT COUNT(*) FROM index_hashes WHERE meta_status = 'done'")->fetchColumn()], ST_INDEX_ROWS_TTL)['n'];
    } catch (\Throwable $e) { error_log('[timeline] the resolved-index count of a sample failed: ' . $e->getMessage()); }
    $peers = max(0, (int)($p['peers'] ?? 0));
    $seeds = max(0, (int)($p['seeds'] ?? 0));
    return [
        'ts' => $now,
        'torrents' => max(0, (int)($p['torrents'] ?? 0)),
        'peers' => $peers, 'seeds' => $seeds,
        'leechers' => max(0, (int)($p['leechers'] ?? ($peers - $seeds))),
        'completed' => max(0, (int)($p['completed'] ?? 0)),
        'udp_announces' => max(0, (int)($udp['announce'] ?? 0)),
        'tcp_announces' => max(0, (int)($tcp['announce'] ?? 0)),
        'connects' => max(0, (int)($udp['connect'] ?? 0)),
        'scrapes' => max(0, (int)($udp['scrape'] ?? 0)) + max(0, (int)($tcp['scrape'] ?? 0)),
        'uptime' => max(0, (int)($p['uptime_seconds'] ?? 0)),
        'mode' => trackerMode($cfg),
        'whitelist_count' => $wl,
        'index_rows' => $idx,
        'index_fetched' => $idxFetched,
    ];
}

function statsTimelineIngest(PDO $db, array $cfg, array $parsed, ?int $now = null, string $source = 'web', bool $force = false): array {
    if (!statsTimelineEnabled($cfg)) return ['stored' => false, 'reason' => 'disabled'];
    $now = $now ?? time();
    $result = ['stored' => false, 'reason' => 'not_due'];
    statsTimelineStateUpdate(function (array &$st) use ($db, $cfg, $parsed, $now, $source, $force, &$result) {
        if (!$force && !statsTimelineSampleDue($st, $cfg, $now)) return false;
        if (!$force && $now <= (int)$st['last_sample_at']) { $result['reason'] = 'duplicate_ts'; return false; }
        try {
            $row = statsTimelineRowFromParsed($db, $cfg, $parsed, $now);
            $cols = array_keys($row);
            $sql = "INSERT IGNORE INTO `" . ST_RAW_TABLE . "` (`" . implode('`,`', $cols) . "`) VALUES (" . implode(',', array_fill(0, count($cols), '?')) . ")";
            $db->prepare($sql)->execute(array_values($row));
            $st['last_sample_at'] = max((int)$st['last_sample_at'], $now);
            $st['last_sample_source'] = $source;
            $st['last_sample'] = ['torrents' => $row['torrents'], 'peers' => $row['peers'], 'seeds' => $row['seeds'], 'leechers' => $row['leechers'], 'mode' => $row['mode']];
            $st['samples_total'] = (int)$st['samples_total'] + 1;
            $st['last_error'] = null;
            $result = ['stored' => true, 'reason' => 'ok'];
            return true;
        } catch (\Throwable $e) {
            $st['last_error'] = 'insert: ' . $e->getMessage();
            $st['last_error_at'] = $now;
            $result = ['stored' => false, 'reason' => 'error: ' . $e->getMessage()];
            return true;
        }
    });
    return $result;
}

function statsTimelineRollupTable(PDO $db, int $bucket, string $table, array &$state, string $key, int $now): int {
    $end = intdiv($now, $bucket) * $bucket;
    $until = (int)($state[$key] ?? 0);
    $min = $db->query("SELECT MIN(ts) FROM `" . ST_RAW_TABLE . "`")->fetchColumn();
    if ($min === null || $min === false) return 0;
    $min = (int)$min;
    if ($until === 0) {
        $until = intdiv($min + $bucket - 1, $bucket) * $bucket;
    } elseif ($until < intdiv($min, $bucket) * $bucket) {
        $until = intdiv($min, $bucket) * $bucket;
    }
    if ($until >= $end) { $state[$key] = $until; return 0; }
    $to = min($end, $until + $bucket * ST_ROLLUP_MAX_BUCKETS);
    $sql = "INSERT INTO `$table` (ts, samples, torrents_avg, torrents_min, torrents_max, peers_avg, peers_min, peers_max,
                seeds_avg, seeds_min, seeds_max, leechers_avg, leechers_min, leechers_max, completed, udp_announces, tcp_announces,
                connects, scrapes, uptime, wl_share, whitelist_count, index_rows, index_fetched)
            SELECT FLOOR(ts / $bucket) * $bucket AS b, COUNT(*), ROUND(AVG(torrents)), MIN(torrents), MAX(torrents),
                ROUND(AVG(peers)), MIN(peers), MAX(peers), ROUND(AVG(seeds)), MIN(seeds), MAX(seeds),
                ROUND(AVG(leechers)), MIN(leechers), MAX(leechers), MAX(completed), MAX(udp_announces), MAX(tcp_announces),
                MAX(connects), MAX(scrapes), MAX(uptime), ROUND(AVG(mode = 'whitelist') * 100), MAX(whitelist_count), MAX(index_rows), MAX(index_fetched)
            FROM `" . ST_RAW_TABLE . "` WHERE ts >= ? AND ts < ? GROUP BY b
            ON DUPLICATE KEY UPDATE samples = VALUES(samples), torrents_avg = VALUES(torrents_avg), torrents_min = VALUES(torrents_min),
                torrents_max = VALUES(torrents_max), peers_avg = VALUES(peers_avg), peers_min = VALUES(peers_min), peers_max = VALUES(peers_max),
                seeds_avg = VALUES(seeds_avg), seeds_min = VALUES(seeds_min), seeds_max = VALUES(seeds_max), leechers_avg = VALUES(leechers_avg),
                leechers_min = VALUES(leechers_min), leechers_max = VALUES(leechers_max), completed = VALUES(completed),
                udp_announces = VALUES(udp_announces), tcp_announces = VALUES(tcp_announces), connects = VALUES(connects),
                scrapes = VALUES(scrapes), uptime = VALUES(uptime), wl_share = VALUES(wl_share), whitelist_count = VALUES(whitelist_count),
                index_rows = VALUES(index_rows), index_fetched = VALUES(index_fetched)";
    $st = $db->prepare($sql);
    $st->execute([$until, $to]);
    $n = intdiv($to - $until, $bucket);
    $state[$key] = $to;
    return $n;
}

function statsTimelineRollup(PDO $db, array $cfg, ?int $now = null): array {
    $now = $now ?? time();
    $out = ['5m' => 0, '1h' => 0];
    statsTimelineStateUpdate(function (array &$st) use ($db, $now, &$out) {
        $out['5m'] = statsTimelineRollupTable($db, 300, ST_5M_TABLE, $st, 'rollup_5m_until', $now);
        $out['1h'] = statsTimelineRollupTable($db, 3600, ST_1H_TABLE, $st, 'rollup_1h_until', $now);
        $st['last_rollup_at'] = $now;
        return true;
    });
    return $out;
}

function statsTimelinePrune(PDO $db, array $cfg, ?int $now = null, bool $force = false): ?array {
    $now = $now ?? time();
    $st = statsTimelineStateRead();
    if (!$force && $now - (int)$st['last_prune_at'] < ST_PRUNE_EVERY) return null;
    $res = ['raw' => 0, '5m' => 0];
    $cut = $now - statsTimelineRawDays($cfg) * 86400;
    foreach (['rollup_5m_until', 'rollup_1h_until'] as $k) if ((int)$st[$k] > 0) $cut = min($cut, (int)$st[$k]);
    $d = $db->prepare("DELETE FROM `" . ST_RAW_TABLE . "` WHERE ts < ?");
    $d->execute([$cut]);
    $res['raw'] = $d->rowCount();
    $d = $db->prepare("DELETE FROM `" . ST_5M_TABLE . "` WHERE ts < ?");
    $d->execute([$now - statsTimelineKeepDays($cfg) * 86400]);
    $res['5m'] = $d->rowCount();
    statsTimelineStateUpdate(function (array &$s) use ($now, $res) { $s['last_prune_at'] = $now; $s['last_prune'] = $res; return true; });
    return $res;
}

function statsTimelineTick(PDO $db, array $cfg, ?callable $fetcher = null, ?int $now = null): array {
    $clockGiven = $now !== null;
    $now = $now ?? time();
    $out = ['enabled' => statsTimelineEnabled($cfg), 'sampled' => false, 'source' => null, 'error' => null, 'rollup' => null, 'prune' => null];
    if (!$out['enabled']) return $out;
    try {
        $state = statsTimelineStateRead();
        if (statsTimelineSampleDue($state, $cfg, $now)) {
            $parsed = null;
            $sampleTs = $now;
            $copy = readTrackerStatsCache() ?? [];
            $at = (int)($copy['fetched_at'] ?? 0);
            if ($fetcher !== null) {
                $r = $fetcher();
                $parsed = empty($r['body']) ? null : parseTrackerStatsXml($r['body']);
                if ($parsed === null) $out['error'] = empty($r['body']) ? ($r['error'] ?? __('api.stats.why_fetch')) : __('api.stats.why_xml');
                else $out['source'] = 'upstream';
            } elseif ($copy && statsTimelineSampleDue($state, $cfg, $at) && $now - $at < statsTimelineInterval($cfg)) {
                $parsed = $copy; $out['source'] = 'cache'; $sampleTs = $at;
            } elseif (trim((string)($cfg['tracker_stats_url'] ?? '')) === '') {
                $out['error'] = __('api.stats.url_missing');
            } else {
                $usual = intdiv((int)($copy['last_fetch_duration_ms'] ?? 0) * 3, 1000);
                $got = trackerStatsRefresh($cfg, min(45, trackerStatsTimeout($cfg), $copy ? max(10, $usual) : 45), $at);
                if ($got['busy']) $out['source'] = 'web-inflight';
                elseif (!$got['new']) $out['error'] = (string)$got['copy']['last_fetch_error'];
                else {
                    $parsed = $got['copy']; $out['source'] = 'upstream';
                    if (!$clockGiven) $sampleTs = (int)$parsed['fetched_at'];
                }
            }
            if ($parsed !== null) {
                $ing = statsTimelineIngest($db, $cfg, $parsed, $sampleTs, $out['source'] ?? 'janitor');
                $out['sampled'] = $ing['stored'];
                if (!$ing['stored'] && str_starts_with($ing['reason'], 'error')) $out['error'] = $ing['reason'];
            }
            if ($out['error'] !== null) {
                $err = $out['error'];
                statsTimelineStateUpdate(function (array &$s) use ($err, $now) { $s['last_error'] = $err; $s['last_error_at'] = $now; return true; });
            }
        }
        $out['rollup'] = statsTimelineRollup($db, $cfg, $now);
        $out['prune'] = statsTimelinePrune($db, $cfg, $now);
        statsTimelineStateUpdate(function (array &$s) use ($now) { $s['last_tick_at'] = $now; return true; });
    } catch (\Throwable $e) {
        $out['error'] = $e->getMessage();
        error_log('[stats timeline] ' . $e->getMessage());
    }
    return $out;
}

function statsTimelineRangeSeconds(string $range): ?int {
    $r = statsTimelineRanges();
    return $r[strtolower(trim($range))] ?? null;
}

function statsTimelineRangeKey(string $range): string {
    $k = preg_replace('/[^a-z0-9]/', '', strtolower($range));
    $canon = ['2w' => '14d', '1m' => '30d', '2m' => '60d', '3m' => '90d'];
    return $canon[$k] ?? $k;
}

function statsTimelineChooseTable(array $cfg, int $rangeSec, ?PDO $db = null, ?int $now = null): array {
    $interval = statsTimelineInterval($cfg);
    $rawDays = statsTimelineRawDays($cfg); $keepDays = statsTimelineKeepDays($cfg);
    if ($rangeSec <= $rawDays * 86400 && intdiv($rangeSec, $interval) <= ST_MAX_RAW_POINTS) {
        $ok = true;
        if ($db !== null) {
            $st = $db->prepare("SELECT COUNT(*) FROM `" . ST_RAW_TABLE . "` WHERE ts >= ?");
            $st->execute([($now ?? time()) - $rangeSec]);
            $ok = (int)$st->fetchColumn() <= ST_MAX_RAW_POINTS;
        }
        if ($ok) return [ST_RAW_TABLE, $interval, 'raw'];
    }
    if ($rangeSec <= $keepDays * 86400) {
        $fits = intdiv($rangeSec, 300) <= ST_MAX_5M_POINTS;
        if (!$fits && $db !== null) {
            try {
                $st = $db->prepare("SELECT COUNT(*) FROM `" . ST_5M_TABLE . "` WHERE ts >= ?");
                $st->execute([($now ?? time()) - $rangeSec]);
                $fits = (int)$st->fetchColumn() <= ST_MAX_5M_POINTS;
            } catch (\Throwable $e) { $fits = false; }
        }
        if ($fits) return [ST_5M_TABLE, 300, '5m'];
    }
    if ($db !== null && $rangeSec > $keepDays * 86400) {
        try {
            $oldest = (int)$db->query("SELECT MIN(ts) FROM `" . ST_1H_TABLE . "`")->fetchColumn();
            $cut = ($now ?? time()) - $keepDays * 86400;
            if ($oldest > 0 && $oldest >= $cut) {
                $st = $db->prepare("SELECT COUNT(*) FROM `" . ST_5M_TABLE . "` WHERE ts >= ?");
                $st->execute([$cut]);
                if ((int)$st->fetchColumn() <= ST_MAX_5M_POINTS) return [ST_5M_TABLE, 300, '5m'];
            }
        } catch (\Throwable $e) {}
    }
    return [ST_1H_TABLE, 3600, '1h'];
}

function statsTimelineSeries(PDO $db, array $cfg, int $rangeSec, ?int $now = null, ?int $winFrom = null, ?int $winTo = null): array {
    $now = $now ?? time();
    $from = $now - $rangeSec;
    $to = $now;
    $windowed = false;
    if ($winFrom !== null && $winTo !== null && $winTo > $winFrom) {
        $winTo = min($winTo, $now);
        $winFrom = max($winFrom, $now - 20 * 365 * 86400);
        if ($winTo > $winFrom) { $from = $winFrom; $to = $winTo; $windowed = true; }
    }
    if ($windowed) {
        $span = $to - $from;
        $interval = max(1, statsTimelineInterval($cfg));
        $rawOk = false;
        if ($from >= $now - statsTimelineRawDays($cfg) * 86400 && intdiv($span, $interval) <= ST_MAX_RAW_POINTS) {
            $cs = $db->prepare("SELECT COUNT(*) FROM `" . ST_RAW_TABLE . "` WHERE ts >= ? AND ts <= ?");
            $cs->execute([$from, $to]);
            $rawOk = (int)$cs->fetchColumn() <= ST_MAX_RAW_POINTS;
        }
        if ($rawOk) {
            [$table, $step, $kind] = [ST_RAW_TABLE, $interval, 'raw'];
        } elseif ($from >= $now - statsTimelineKeepDays($cfg) * 86400 && intdiv($span, 300) <= ST_MAX_5M_POINTS) {
            [$table, $step, $kind] = [ST_5M_TABLE, 300, '5m'];
        } else {
            [$table, $step, $kind] = [ST_1H_TABLE, 3600, '1h'];
        }
    } else {
        [$table, $step, $kind] = statsTimelineChooseTable($cfg, $rangeSec, $db, $now);
    }
    if ($kind === '1h') {
        $cs = $db->prepare("SELECT COUNT(*) FROM `$table` WHERE ts >= ? AND ts <= ?");
        $cs->execute([$from, $to]);
        $cnt = (int)$cs->fetchColumn();
        if ($cnt > 5000) $step = 3600 * (int)ceil($cnt / 5000);
    }
    if ($kind === 'raw') {
        $sql = "SELECT ts, torrents, peers, seeds, leechers, completed, udp_announces, tcp_announces, connects, scrapes, uptime,
                       (mode = 'whitelist') AS wl, whitelist_count, index_rows, index_fetched FROM `$table` WHERE ts >= ? AND ts <= ? ORDER BY ts";
    } elseif ($step > 3600) {
        $sql = "SELECT FLOOR(ts / $step) * $step AS ts, ROUND(AVG(torrents_avg)) AS torrents, ROUND(AVG(peers_avg)) AS peers, ROUND(AVG(seeds_avg)) AS seeds,
                       ROUND(AVG(leechers_avg)) AS leechers, MAX(completed) AS completed, MAX(udp_announces) AS udp_announces, MAX(tcp_announces) AS tcp_announces,
                       MAX(connects) AS connects, MAX(scrapes) AS scrapes, MAX(uptime) AS uptime, (AVG(wl_share) >= 50) AS wl,
                       MAX(whitelist_count) AS whitelist_count, MAX(index_rows) AS index_rows, MAX(index_fetched) AS index_fetched
                FROM `$table` WHERE ts >= ? AND ts <= ? GROUP BY FLOOR(ts / $step) ORDER BY 1";
    } else {
        $sql = "SELECT ts, torrents_avg AS torrents, peers_avg AS peers, seeds_avg AS seeds, leechers_avg AS leechers, completed,
                       udp_announces, tcp_announces, connects, scrapes, uptime, (wl_share >= 50) AS wl, whitelist_count, index_rows, index_fetched
                FROM `$table` WHERE ts >= ? AND ts <= ? ORDER BY ts";
    }
    $st = $db->prepare($sql);
    $st->execute([$from, $to]);
    $keys = ['t', 'torrents', 'peers', 'seeds', 'leechers', 'completed', 'whitelist_count', 'index_rows', 'index_fetched', 'mode', 'udp_rps', 'tcp_rps', 'scrape_rps', 'connect_rps'];
    $out = array_fill_keys($keys, []);
    $prev = null;
    $rows = 0;
    $typicalDt = $step;
    $lastDt = 0;
    while ($r = $st->fetch(PDO::FETCH_ASSOC)) {
        $ts = (int)$r['ts'];
        $dt = $prev === null ? 0 : $ts - $prev['ts'];
        $steady = $lastDt > 0 && $dt <= max($step, ST_INTERVAL_MAX) && abs($dt - $lastDt) <= $lastDt / 2;
        $gap = $dt > 3 * max($step, $typicalDt) && !$steady;
        $lastDt = $dt;
        if ($gap) {
            $out['t'][] = $prev['ts'] + $step;
            foreach ($keys as $k) if ($k !== 't') $out[$k][] = null;
        } elseif ($prev !== null) {
            $typicalDt = $dt;
        }
        $out['t'][] = $ts;
        $out['torrents'][] = (int)$r['torrents'];
        $out['peers'][] = (int)$r['peers'];
        $out['seeds'][] = (int)$r['seeds'];
        $out['leechers'][] = (int)$r['leechers'];
        $out['completed'][] = (int)$r['completed'];
        $out['whitelist_count'][] = (int)$r['whitelist_count'];
        $out['index_rows'][] = (int)$r['index_rows'];
        $out['index_fetched'][] = $r['index_fetched'] === null ? null : (int)$r['index_fetched'];
        $out['mode'][] = (int)$r['wl'] ? 1 : 0;
        $rates = [null, null, null, null];
        if ($prev !== null) {
            $ran = (int)$r['uptime'] - $prev['uptime'];
            if (!$gap && $ran > 0) {
                foreach (['udp_announces', 'tcp_announces', 'scrapes', 'connects'] as $i => $c) {
                    $d = (int)$r[$c] - (int)$prev[$c];
                    $rates[$i] = $d >= 0 ? round($d / $ran, 2) : null;
                }
            }
        }
        $out['udp_rps'][] = $rates[0]; $out['tcp_rps'][] = $rates[1]; $out['scrape_rps'][] = $rates[2]; $out['connect_rps'][] = $rates[3];
        $prev = ['ts' => $ts, 'uptime' => (int)$r['uptime'], 'udp_announces' => (int)$r['udp_announces'], 'tcp_announces' => (int)$r['tcp_announces'],
                 'scrapes' => (int)$r['scrapes'], 'connects' => (int)$r['connects']];
        $rows++;
    }
    if ($prev !== null && $to - $prev['ts'] > 3 * max($step, $typicalDt)) {
        foreach ([$prev['ts'] + $step, $to] as $ts) {
            $out['t'][] = $ts;
            foreach ($keys as $k) if ($k !== 't') $out[$k][] = null;
        }
    }
    return ['success' => true, 'range_seconds' => $rangeSec, 'from' => $from, 'to' => $to, 'step' => $step, 'table' => $kind,
            'windowed' => $windowed, 'points' => $rows, 'interval' => statsTimelineInterval($cfg),
            'raw_days' => statsTimelineRawDays($cfg), 'keep_days' => statsTimelineKeepDays($cfg),
            'generated_at' => $now] + $out;
}

function statsTimelineStatus(PDO $db, array $cfg): array {
    $counts = ['raw' => 0, '5m' => 0, '1h' => 0];
    try {
        $counts['raw'] = (int)$db->query("SELECT COUNT(*) FROM `" . ST_RAW_TABLE . "`")->fetchColumn();
        $counts['5m'] = (int)$db->query("SELECT COUNT(*) FROM `" . ST_5M_TABLE . "`")->fetchColumn();
        $counts['1h'] = (int)$db->query("SELECT COUNT(*) FROM `" . ST_1H_TABLE . "`")->fetchColumn();
    } catch (\Throwable $e) {
        error_log('[timeline] the status counts failed: ' . $e->getMessage());
        $counts = ['raw' => null, '5m' => null, '1h' => null];
    }
    return ['enabled' => statsTimelineEnabled($cfg), 'public' => statsTimelinePublic($cfg), 'interval' => statsTimelineInterval($cfg),
            'raw_days' => statsTimelineRawDays($cfg), 'keep_days' => statsTimelineKeepDays($cfg), 'counts' => $counts, 'state' => statsTimelineStateRead()];
}
