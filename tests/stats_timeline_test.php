<?php
require_once __DIR__ . '/_lib.php';
$root = dirname(__DIR__);

$db = getDb();
$cfg = getSettings($db);
ensureSchema($db, $cfg);
foreach ([ST_RAW_TABLE, ST_5M_TABLE, ST_1H_TABLE] as $t) $db->exec("TRUNCATE TABLE `$t`");
@unlink(statsTimelineStateFile());

function fakeXml(int $uptime, int $torrents, int $peers, int $seeds, int $completed, int $udpAnn, int $tcpAnn, int $connect, int $udpScr, int $tcpScr): string {
    return "<?xml version=\"1.0\" encoding=\"UTF-8\"?><stats><tracker_id>1234</tracker_id><version>https://example.org/ot</version>"
        . "<uptime>$uptime</uptime><torrents><count_mutex>$torrents</count_mutex><count_iterator>" . ($torrents - 1) . "</count_iterator></torrents>"
        . "<peers><count>$peers</count></peers><seeds><count>$seeds</count></seeds><completed><count>$completed</count></completed>"
        . "<connections><tcp><accept>10</accept><announce>$tcpAnn</announce><scrape>$tcpScr</scrape></tcp>"
        . "<udp><overall>1</overall><connect>$connect</connect><announce>$udpAnn</announce><scrape>$udpScr</scrape><missmatch>3</missmatch></udp>"
        . "<livesync><count>0</count></livesync></connections>"
        . "<debug><renew><count interval=\"00\">5</count><count interval=\"01\">7</count></renew><http_error><count code=\"302 Redirect\">0</count><count code=\"400 Parse Error\">12</count></http_error><mutex_stall><count>0</count></mutex_stall></debug></stats>";
}
$p = parseTrackerStatsXml(fakeXml(3600, 1000, 500, 300, 42, 100000, 2000, 50000, 700, 30));
check('parse: torrents uses max(mutex, iterator)', $p['torrents'] === 1000);
check('parse: peers/seeds/leechers', $p['peers'] === 500 && $p['seeds'] === 300 && $p['leechers'] === 200);
check('parse: counters', $p['connections']['udp']['announce'] === 100000 && $p['connections']['tcp']['announce'] === 2000 && $p['connections']['udp']['connect'] === 50000 && $p['connections']['udp']['mismatch'] === 3);
check('parse: renew intervals + http errors', count($p['renew_intervals']) === 2 && $p['http_errors'][1]['count'] === 12);
check('parse: uptime string', $p['uptime_string'] === formatUptime(3600));
check('parse: invalid XML → null', parseTrackerStatsXml('<not xml') === null);
check('parse: leechers never negative', parseTrackerStatsXml(fakeXml(1, 1, 5, 9, 0, 0, 0, 0, 0, 0))['leechers'] === 0);

$tcfg = ['stats_timeline_enabled' => '1', 'stats_timeline_interval' => '60', 'stats_timeline_raw_days' => '7', 'stats_timeline_keep_days' => '60',
         'stats_timeline_public' => '1', 'tracker_mode' => 'blacklist', 'tracker_stats_url' => 'http://127.0.0.1:1/stats'];
check('interval clamp low', statsTimelineInterval(['stats_timeline_interval' => '5']) === ST_INTERVAL_MIN);
check('interval clamp high', statsTimelineInterval(['stats_timeline_interval' => '99999']) === ST_INTERVAL_MAX);
check('interval garbage → 60', statsTimelineInterval(['stats_timeline_interval' => 'abc']) === 60);
check('ranges: aliases', statsTimelineRangeSeconds('2w') === 14 * 86400 && statsTimelineRangeSeconds('1m') === 30 * 86400 && statsTimelineRangeSeconds('nope') === null);
check('disabled → ingest refuses', statsTimelineIngest($db, ['stats_timeline_enabled' => '0'], $p, 1000)['reason'] === 'disabled');

$base = 1800000000 - (1800000000 % 3600);
$i = 0;
$fetcher = function () use (&$i) {
    $restartAt = 100;
    $up = $i < $restartAt ? 1000 + $i * 60 : ($i - $restartAt) * 60 + 5;
    $k = $i < $restartAt ? $i : ($i - $restartAt);
    return ['body' => fakeXml($up, 1000 + $i, 500 + $i, 300 + $i, 42 + $i, 600 * $k, 60 * $k, 50 * $k, 7 * $k, $k), 'error' => null];
};
$modeCfg = $tcfg;
for ($i = 0; $i < 180; $i++) {
    $modeCfg['tracker_mode'] = ($i >= 60 && $i < 120) ? 'whitelist' : 'blacklist';
    $r = statsTimelineTick($db, $modeCfg, $fetcher, $base + $i * 60);
    if ($i === 0) check('tick 0 sampled from upstream', $r['sampled'] && $r['source'] === 'upstream', json_encode($r));
}
$rawCount = (int)$db->query("SELECT COUNT(*) FROM `" . ST_RAW_TABLE . "`")->fetchColumn();
check('180 ticks → 180 raw samples', $rawCount === 180, (string)$rawCount);
$st = statsTimelineStateRead();
check('state: last_sample_at = last tick', (int)$st['last_sample_at'] === $base + 179 * 60);
check('state: samples_total = 180', (int)$st['samples_total'] === 180);
check('state: no error', $st['last_error'] === null, (string)$st['last_error']);

$r = statsTimelineTick($db, $modeCfg, $fetcher, $base + 179 * 60 + 20);
check('tick within interval → not sampled', !$r['sampled'] && $r['source'] === null);
$r = statsTimelineTick($db, $modeCfg, $fetcher, $base + 180 * 60 - 4);
check('tick 56 s after last sample (timer jitter) → sampled', $r['sampled']);
$i = 181;
$r = statsTimelineTick($db, $modeCfg, $fetcher, $base + 181 * 60);
check('next minute → sampled', $r['sampled']);

$bad = function () { return ['body' => null, 'error' => 'cURL error: connection refused']; };
$r = statsTimelineTick($db, $modeCfg, $bad, $base + 182 * 60);
check('fetch failure → error recorded, no sample', !$r['sampled'] && str_contains((string)$r['error'], 'refused'));
check('state: last_error set', str_contains((string)statsTimelineStateRead()['last_error'], 'refused'));
$r = statsTimelineTick($db, $modeCfg, function () { return ['body' => '<garbage', 'error' => null]; }, $base + 183 * 60);
check('invalid XML → error recorded', !$r['sampled'] && str_contains((string)$r['error'], 'not its statistics'));
$i = 184;
$r = statsTimelineTick($db, $modeCfg, $fetcher, $base + 184 * 60);
check('recovery → sampled, error cleared', $r['sampled'] && statsTimelineStateRead()['last_error'] === null);

$c5 = (int)$db->query("SELECT COUNT(*) FROM `" . ST_5M_TABLE . "`")->fetchColumn();
$c1 = (int)$db->query("SELECT COUNT(*) FROM `" . ST_1H_TABLE . "`")->fetchColumn();
check('5m buckets rolled = 36 (complete ones only)', $c5 === 36, (string)$c5);
check('1h buckets rolled = 3', $c1 === 3, (string)$c1);
$b = $db->query("SELECT * FROM `" . ST_5M_TABLE . "` WHERE ts = $base")->fetch(PDO::FETCH_ASSOC);
check('5m bucket 0: 5 samples, seeds avg 302 min 300 max 304', (int)$b['samples'] === 5 && (int)$b['seeds_avg'] === 302 && (int)$b['seeds_min'] === 300 && (int)$b['seeds_max'] === 304, json_encode($b));
check('5m bucket 0: counters = last value (udp 2400)', (int)$b['udp_announces'] === 2400 && (int)$b['tcp_announces'] === 240, json_encode($b));
$h = $db->query("SELECT ts, samples, wl_share, torrents_avg FROM `" . ST_1H_TABLE . "` ORDER BY ts")->fetchAll(PDO::FETCH_ASSOC);
check('1h bucket 0: 60 samples, wl_share 0', (int)$h[0]['samples'] === 60 && (int)$h[0]['wl_share'] === 0, json_encode($h[0]));
check('1h bucket 1: wl_share 100 (whitelist hour)', (int)$h[1]['wl_share'] === 100, json_encode($h[1]));
check('1h bucket 2: wl_share 0', (int)$h[2]['wl_share'] === 0);
check('1h torrents avg bucket 1 = 1000+89.5→1090 (ROUND)', (int)$h[1]['torrents_avg'] === 1090, (string)$h[1]['torrents_avg']);
$before = $db->query("SELECT COUNT(*), SUM(samples) FROM `" . ST_5M_TABLE . "`")->fetch(PDO::FETCH_NUM);
statsTimelineRollup($db, $modeCfg, $base + 184 * 60);
$after = $db->query("SELECT COUNT(*), SUM(samples) FROM `" . ST_5M_TABLE . "`")->fetch(PDO::FETCH_NUM);
check('roll-up idempotent', $before == $after);
check('rollup cursor 5m = start of current bucket', (int)statsTimelineStateRead()['rollup_5m_until'] === $base + 180 * 60);

$nowS = $base + 184 * 60;
$s = statsTimelineSeries($db, $modeCfg, 86400, $nowS);
check('series 24h: raw table', $s['table'] === 'raw' && $s['step'] === 60, json_encode([$s['table'], $s['step']]));
check('series 24h: points = 183', $s['points'] === 183, (string)$s['points']);
check('series: t strictly increasing', $s['t'] === array_values(array_unique($s['t'])) && $s['t'][0] === $base);
check('series: mode flags (minute 0 = 0, minute 60 = 1, minute 120 = 0)', $s['mode'][0] === 0 && $s['mode'][60] === 1 && $s['mode'][120] === 0);
check('series: udp_rps first point null, then 10/s', $s['udp_rps'][0] === null && abs($s['udp_rps'][1] - 10.0) < 0.01 && abs($s['tcp_rps'][5] - 1.0) < 0.01, json_encode([$s['udp_rps'][0], $s['udp_rps'][1], $s['tcp_rps'][5]]));
check('series: restart at minute 100 → null rate, then 10/s again', $s['udp_rps'][100] === null && abs($s['udp_rps'][101] - 10.0) < 0.01, json_encode([$s['udp_rps'][100], $s['udp_rps'][101]]));
check('series: scrape/connect rates present', abs($s['connect_rps'][2] - (50 / 60)) < 0.01 && abs($s['scrape_rps'][2] - (8 / 60)) < 0.01, json_encode([$s['connect_rps'][2], $s['scrape_rps'][2]]));
check('series: seeds values', $s['seeds'][0] === 300 && $s['seeds'][179] === 479);
$s7 = statsTimelineSeries($db, $modeCfg, 7 * 86400, $nowS);
check('series 7d: 5m table (10080 raw points > cap)', $s7['table'] === '5m' && $s7['step'] === 300);
check('series 7d: 36 bucket points, avg values, mode from wl_share', $s7['points'] === 36 && $s7['seeds'][0] === 302 && $s7['mode'][12] === 1 && $s7['mode'][0] === 0, json_encode([$s7['points'], $s7['seeds'][0] ?? null]));
$s14 = statsTimelineSeries($db, $modeCfg, 14 * 86400, $nowS);
check('series 14d: 5m table (4032 ≤ cap)', $s14['table'] === '5m');
$s30 = statsTimelineSeries($db, $modeCfg, 30 * 86400, $nowS);
check('series 30d: stays within the point cap', $s30['points'] <= ST_MAX_5M_POINTS, (string)$s30['points']);
check('series 30d: with only a few buckets stored, it does NOT fall back to hourly',
      $s30['table'] === '5m', $s30['table'] . ' / ' . $s30['points'] . ' points');
$s60 = statsTimelineSeries($db, $modeCfg, 60 * 86400, $nowS);
check('series 60d: also within the cap', $s60['points'] <= ST_MAX_5M_POINTS, (string)$s60['points']);

$nominal = statsTimelineChooseTable($modeCfg, 30 * 86400, null, $nowS);
check('without a row count to consult, a month falls back to hourly as before',
      $nominal[2] === '1h', $nominal[2]);
$withData = statsTimelineChooseTable($modeCfg, 30 * 86400, $db, $nowS);
check('with a row count, the same month keeps five-minute detail while the data is sparse',
      $withData[2] === '5m', $withData[2]);
check('a range beyond the retention window stays five-minute while all history is inside it',
      statsTimelineChooseTable(['stats_timeline_keep_days' => '7'] + $modeCfg, 30 * 86400, $db, $nowS)[2] === '5m');
$db->exec("INSERT IGNORE INTO `" . ST_1H_TABLE . "` (ts) VALUES (" . ($nowS - 20 * 86400) . ")");
check('… and becomes hourly the moment history outgrows the retention',
      statsTimelineChooseTable(['stats_timeline_keep_days' => '7'] + $modeCfg, 30 * 86400, $db, $nowS)[2] === '1h');
$db->exec("DELETE FROM `" . ST_1H_TABLE . "` WHERE ts = " . ($nowS - 20 * 86400));
check('choose: 24h @30s → raw', statsTimelineChooseTable(['stats_timeline_interval' => '30'] + $modeCfg, 86400)[2] === 'raw');
check('choose: 7d @ raw_days=1 → 5m', statsTimelineChooseTable(['stats_timeline_raw_days' => '1'] + $modeCfg, 7 * 86400)[2] === '5m');
check('choose: 30d @ keep_days=7 → 1h', statsTimelineChooseTable(['stats_timeline_keep_days' => '7'] + $modeCfg, 30 * 86400)[2] === '1h');

$db->exec("DELETE FROM `" . ST_RAW_TABLE . "` WHERE ts BETWEEN " . ($base + 30 * 60) . " AND " . ($base + 40 * 60));
$sg = statsTimelineSeries($db, $modeCfg, 86400, $nowS);
$gapIdx = array_search($base + 30 * 60, $sg['t'], true);
check('series: gap → explicit null point at prev+step', $gapIdx !== false && $sg['seeds'][$gapIdx] === null && $sg['t'][$gapIdx + 1] === $base + 41 * 60, json_encode([$gapIdx, $sg['seeds'][$gapIdx] ?? 'x']));
check('series: rate after a gap is null', $sg['udp_rps'][$gapIdx + 1] === null);

$then = $base - 5 * 86400;
$rare = $db->prepare("INSERT INTO `" . ST_RAW_TABLE . "` (ts, torrents, peers, seeds, leechers, completed, udp_announces, tcp_announces, connects, scrapes, uptime) VALUES (?, 1, 2, 1, 1, 1, ?, 0, 0, 0, ?)");
$when = array_merge(array_map(static fn(int $n): int => $n * 600, range(0, 35)), array_map(static fn(int $n): int => 35 * 600 + $n * 60, range(1, 20)), [35 * 600 + 20 * 60 + 5400]);
foreach ($when as $n => $at) $rare->execute([$then + $at, $at * 10, 1000 + $at]);
$old = statsTimelineSeries($db, ['stats_timeline_raw_days' => '30'] + $modeCfg, 86400, $nowS, $then - 60, $then + 10 * 3600);
$breaks = array_values(array_filter(array_keys($old['t']), static fn(int $n): bool => $old['seeds'][$n] === null));
check('samples from before the interval was made shorter keep their line: only a real pause breaks it',
      $old['table'] === 'raw' && $old['points'] === count($when) && array_map(static fn(int $n): int => $old['t'][$n] - $then, array_slice($breaks, 0, 2)) === [60, 35 * 600 + 21 * 60], json_encode([$old['table'], $old['points'], array_map(static fn(int $n): int => $old['t'][$n] - $then, $breaks)]));
check('… and their rates are there', $old['udp_rps'][3] !== null && abs($old['udp_rps'][3] - 10.0) < 0.01, json_encode(array_slice($old['udp_rps'], 0, 6)));
$db->exec("DELETE FROM `" . ST_RAW_TABLE . "` WHERE ts < " . ($then + 86400));

$r = statsTimelineIngest($db, $modeCfg, $p, $nowS + 10, 'web');
check('web ingest 10 s after the last sample → not due', !$r['stored'] && $r['reason'] === 'not_due');
$r = statsTimelineIngest($db, $modeCfg, $p, $nowS + 60, 'web');
check('web ingest 60 s later → stored', $r['stored']);
check('state: source = web', statsTimelineStateRead()['last_sample_source'] === 'web');
$cacheFile = $root . '/config/stats_cache.json';
$hadCache = is_file($cacheFile) ? file_get_contents($cacheFile) : null;
file_put_contents($cacheFile, json_encode(['success' => true, 'fetched_at' => $nowS + 120] + $p));
$r = statsTimelineTick($db, $modeCfg, null, $nowS + 125);
check('tick with a fresh stats cache → sampled from cache (no upstream fetch)', $r['sampled'] && $r['source'] === 'cache', json_encode($r));
check('cache sample is stamped with fetched_at, not the tick time', (int)statsTimelineStateRead()['last_sample_at'] === $nowS + 120
    && (int)$db->query("SELECT COUNT(*) FROM `" . ST_RAW_TABLE . "` WHERE ts = " . ($nowS + 120))->fetchColumn() === 1);
file_put_contents($cacheFile, json_encode(['success' => true, 'fetched_at' => $nowS + 150] + $p));
$i = 200;
$r = statsTimelineTick($db, $modeCfg, null, $nowS + 200);
check('fresh-but-not-due cache → upstream fetch instead (no stats server here → error, nothing stored)', !$r['sampled'] && $r['source'] !== 'cache', json_encode($r));
check('state: last_sample_at unchanged', (int)statsTimelineStateRead()['last_sample_at'] === $nowS + 120);
$held = trackerStatsLock();
$r = statsTimelineTick($db, $modeCfg, null, $nowS + 205);
check('web fetch in flight → janitor does not double-scrape', !$r['sampled'] && $r['source'] === 'web-inflight' && $r['error'] === null, json_encode($r));
fclose($held);
if ($hadCache !== null) file_put_contents($cacheFile, $hadCache); else @unlink($cacheFile);

$far = $nowS + 8 * 86400;
$st0 = statsTimelineStateRead();
$safeCut = min((int)$st0['rollup_5m_until'], (int)$st0['rollup_1h_until']);
$unrolled = (int)$db->query("SELECT COUNT(*) FROM `" . ST_RAW_TABLE . "` WHERE ts >= $safeCut")->fetchColumn();
$pr0 = statsTimelinePrune($db, $modeCfg, $far, true);
check('prune keeps raw rows the roll-ups have not consumed', $unrolled > 0 && (int)$db->query("SELECT COUNT(*) FROM `" . ST_RAW_TABLE . "`")->fetchColumn() === $unrolled, json_encode([$unrolled, $pr0]));
statsTimelineRollup($db, $modeCfg, $far);
$c5 = (int)$db->query("SELECT COUNT(*) FROM `" . ST_5M_TABLE . "`")->fetchColumn();
$c1 = (int)$db->query("SELECT COUNT(*) FROM `" . ST_1H_TABLE . "`")->fetchColumn();
$pr = statsTimelinePrune($db, $modeCfg, $far, true);
$rawLeft = (int)$db->query("SELECT COUNT(*) FROM `" . ST_RAW_TABLE . "`")->fetchColumn();
$c5b = (int)$db->query("SELECT COUNT(*) FROM `" . ST_5M_TABLE . "`")->fetchColumn();
check('prune after 8 days: raw rows deleted', $rawLeft === 0 && $pr['raw'] > 0, json_encode([$rawLeft, $pr]));
check('prune after 8 days: 5m roll-ups kept', $c5b === $c5, (string)$c5b);
$pr2 = statsTimelinePrune($db, $modeCfg, $far + 10);
check('prune throttled to once per hour', $pr2 === null);
$pr3 = statsTimelinePrune($db, $modeCfg, $far + 61 * 86400, true);
check('prune after 61 more days: 5m roll-ups gone, 1h kept', (int)$db->query("SELECT COUNT(*) FROM `" . ST_5M_TABLE . "`")->fetchColumn() === 0
    && (int)$db->query("SELECT COUNT(*) FROM `" . ST_1H_TABLE . "`")->fetchColumn() === $c1 && $c1 >= 3);
$i = 300;
statsTimelineTick($db, $modeCfg, $fetcher, $far + 61 * 86400 + 7200);
$cur = (int)statsTimelineStateRead()['rollup_5m_until'];
check('rollup cursor jumped past the pruned history', $cur >= $far + 61 * 86400 - 8 * 86400, date('Y-m-d H:i', $cur));

$status = statsTimelineStatus($db, $modeCfg);
check('status: counts + state', isset($status['counts']['raw'], $status['state']['last_sample_at']) && $status['enabled']);

$buttons = statsTimelineRangeButtons();
check('range buttons: known set', array_keys($buttons) === ['24h', '7d', '14d', '30d', '90d', 'all']);
foreach (array_keys($buttons) as $key) {
    check("range button '$key' is a valid API range", statsTimelineRangeSeconds($key) !== null);
}
check('enabled ranges: empty setting = all buttons', statsTimelineEnabledRanges([]) === array_keys($buttons));
check('enabled ranges: subset kept in display order', statsTimelineEnabledRanges(['stats_timeline_ranges' => 'all,24h']) === ['24h', 'all']);
check('enabled ranges: unknown keys dropped', statsTimelineEnabledRanges(['stats_timeline_ranges' => '7d,bogus']) === ['7d']);
check('enabled ranges: nothing valid falls back to all', statsTimelineEnabledRanges(['stats_timeline_ranges' => 'bogus,nope']) === array_keys($buttons));
check('default range: 24h out of the box', statsTimelineDefaultRange([]) === '24h');
check('default range: honoured when enabled', statsTimelineDefaultRange(['stats_timeline_ranges' => '24h,7d,all', 'stats_timeline_default_range' => '7d']) === '7d');
check('default range: falls back to the first enabled button when switched off',
    statsTimelineDefaultRange(['stats_timeline_ranges' => '7d,all', 'stats_timeline_default_range' => '24h']) === '7d');
check('custom slider off by default', statsTimelineCustomRange([]) === false);
check('custom slider on', statsTimelineCustomRange(['stats_timeline_custom_range' => '1']) === true);

$stops = statsTimelineCustomStops();
check('custom stops: sorted, 1 h … 5 years', $stops[0] === 3600 && $stops === array_values(array_unique($stops)) && $stops[count($stops) - 1] === 157680000);
check('snap: exact stop kept', statsTimelineSnapSpan(86400) === 86400);
check('snap: nearest stop wins', statsTimelineSnapSpan(80000) === 86400, (string)statsTimelineSnapSpan(80000));
check('snap: below the floor', statsTimelineSnapSpan(1) === 3600);
check('snap: above the ceiling', statsTimelineSnapSpan(PHP_INT_MAX >> 4) === 157680000);
check('snap: negative', statsTimelineSnapSpan(-99) === 3600);

$attrs = statsTimelineMountAttrs(['stats_timeline_ranges' => '24h,all', 'stats_timeline_default_range' => 'all', 'stats_timeline_custom_range' => '1'], true);
check('mount attrs: range + ranges + custom + compact',
    str_contains($attrs, 'data-timeline') && str_contains($attrs, 'data-range="all"')
    && str_contains($attrs, 'data-ranges="24h,all"') && str_contains($attrs, 'data-custom="1"')
    && str_contains($attrs, 'data-compact="1"'), $attrs);
check('mount attrs: not compact by default', !str_contains(statsTimelineMountAttrs([]), 'data-compact'));
check('mount attrs: html-escaped', !str_contains(statsTimelineMountAttrs(['stats_timeline_default_range' => '"><b>']), '<b>'));

$js = (string)@file_get_contents(dirname(__DIR__) . '/assets/js/stats-timeline.js');
check('JS RANGES mirrors the PHP button list', (bool)preg_match('/const RANGES = \[(.+?)\];/s', $js, $mm)
    && count(array_intersect(array_keys($buttons), preg_split('/\W+/', $mm[1], -1, PREG_SPLIT_NO_EMPTY))) === count($buttons));
check('JS CUSTOM_STOPS mirrors the PHP stop list', (bool)preg_match('/const CUSTOM_STOPS = \[(.+?)\];/s', $js, $ms2)
    && array_map('intval', preg_split('/[^0-9]+/', $ms2[1], -1, PREG_SPLIT_NO_EMPTY)) === $stops);

$empty = function () use ($db): void {
    foreach ([ST_RAW_TABLE, ST_5M_TABLE, ST_1H_TABLE] as $t) $db->exec("TRUNCATE TABLE `$t`");
    @unlink(statsTimelineStateFile());
};
$run = function (int $from, int $hours, int $every, array $restarts = [], ?callable $rate = null) use ($db): int {
    $rows = [];
    [$up, $sum] = [5000, 5000000.0];
    for ($s = 0; $s < $hours * 3600; $s++) {
        if (in_array($s, $restarts, true)) [$up, $sum] = [0, 0.0];
        if ($s % $every === 0) $rows[] = '(' . ($from + $s) . ", 9, 9, 5, 4, 1, " . (int)$sum . ', ' . (int)$sum . ', ' . (int)$sum . ', ' . (int)$sum . ", $up, 'blacklist')";
        $up++;
        $sum += $rate ? $rate($s) : 1000;
    }
    foreach (array_chunk($rows, 1000) as $part) {
        $db->exec('INSERT INTO `' . ST_RAW_TABLE . '` (ts, torrents, peers, seeds, leechers, completed, udp_announces, tcp_announces, connects, scrapes, uptime, mode) VALUES ' . implode(',', $part));
    }
    return $from + $hours * 3600;
};
$three = [86400 => 'raw', 7 * 86400 => '5m', 30 * 86400 => '1h'];
$short = ['stats_timeline_keep_days' => '7'] + $tcfg;
$from = intdiv(1910000000, 86400) * 86400;
foreach (['no restart' => [], 'a restart' => [9 * 3600 + 33 * 60 + 20], 'two restarts' => [5 * 3600 + 100, 9 * 3600 + 33 * 60]] as $what => $restarts) {
    $empty();
    $end = $run($from, 12, 60, $restarts);
    statsTimelineRollup($db, $short, $end);
    $db->exec('INSERT INTO `' . ST_1H_TABLE . '` (ts) VALUES (' . ($end - 20 * 86400) . ')');
    foreach ($three as $range => $table) {
        $s = statsTimelineSeries($db, $short, $range, $end);
        $first = $range === 30 * 86400 ? 3 : 1;
        $odd = array_filter(array_slice($s['udp_rps'], $first), fn($v) => $v !== null && abs($v - 1000) > 0.01);
        $holes = count(array_filter(array_slice($s['udp_rps'], $first), fn($v) => $v === null));
        check("$what: the rate stays what it was ($table)", $s['table'] === $table && $odd === [] && $holes === count($restarts), json_encode([$s['table'], array_values($odd), $holes]));
    }
}
$empty();
$end = $run($from, 24, 60, [13 * 3600 + 600], fn(int $s): float => 1000 + 500 * sin($s / 13750));
statsTimelineRollup($db, $short, $end);
$db->exec('INSERT INTO `' . ST_1H_TABLE . '` (ts) VALUES (' . ($end - 20 * 86400) . ')');
$s = statsTimelineSeries($db, $short, 30 * 86400, $end);
$far = 0;
foreach ($s['udp_rps'] as $i => $v) if ($v !== null && $i > 2) $far = max($far, abs($v / (1000 + 500 * sin(($s['t'][$i] - $from + 1800) / 13750)) - 1));
check('a rate that changes through the day is followed over a restart', $far > 0 && $far < 0.1, (string)$far);

foreach ($three as $range => $table) {
    $s = statsTimelineSeries($db, $short, $range, $end + 5 * 3600);
    $last = count($s['t']) - 1;
    check("five hours of silence are on the chart ($table)", $s['table'] === $table && $s['t'][$last] === $s['to'] && $s['to'] === $end + 5 * 3600 && $s['seeds'][$last] === null && $s['udp_rps'][$last] === null
          && $s['seeds'][$last - 1] === null && $s['seeds'][$last - 2] === 5 && $s['points'] === $last - ($range === 30 * 86400 ? 2 : 1), json_encode([$s['table'], $s['points'], $last]));
}
foreach ([60, 59 * 60 + 59] as $later) {
    foreach ($three as $range => $table) {
        if ($table !== '1h' && $later > 60) continue;
        $s = statsTimelineSeries($db, $short, $range, $end + $later);
        check("a tracker that answers has no hole at the end ($table, $later s)", $s['seeds'][count($s['t']) - 1] === 5);
    }
}
$s = statsTimelineSeries($db, $tcfg, 86400, $end, $from + 3600, $from + 7200);
check('a look at one hour of the past does not either', $s['windowed'] && $s['seeds'][count($s['t']) - 1] === 5);

$empty();
$hours = [];
for ($i = 0; $i < 6000; $i++) $hours[] = '(' . ($from + $i * 3600) . ', 100, ' . ($i === 3001 ? 1100 : 100) . ', 5, ' . (3600000 * $i) . ', ' . (3600 * $i + 1) . ')';
foreach (array_chunk($hours, 1000) as $part) $db->exec('INSERT INTO `' . ST_1H_TABLE . '` (ts, peers_avg, torrents_avg, seeds_avg, udp_announces, uptime) VALUES ' . implode(',', $part));
$s = statsTimelineSeries($db, $short, 20 * 365 * 86400, $from + 6000 * 3600);
$peak = array_search(max($s['torrents']), $s['torrents'], true);
check('months of hours are thinned to means: the peak of an odd hour is in one', $s['table'] === '1h' && $s['step'] === 7200 && $s['points'] === 3000 && $s['torrents'][$peak] === 600 && $s['t'][$peak] === $from + 3000 * 3600,
      json_encode([$s['step'], $s['points'], $s['torrents'][$peak]]));
check('… and the rate is still a rate', abs($s['udp_rps'][100] - 1000) < 0.01 && !array_filter($s['udp_rps'], fn($v) => $v !== null && abs($v - 1000) > 0.01), (string)$s['udp_rps'][100]);

$empty();

foreach (['stats_samples', 'stats_samples_5m', 'stats_samples_1h'] as $tbl) {
    check("$tbl has index_fetched", schemaColumnExists($db, $tbl, 'index_fetched'));
}

$row = statsTimelineRowFromParsed($db, $cfg, ['torrents' => 5, 'peers' => 9, 'seeds' => 4,
    'completed' => 1, 'uptime_seconds' => 60, 'connections' => []], time());
check('the sampler produces index_fetched', array_key_exists('index_fetched', $row));
check('and it is a count, not a flag', is_int($row['index_fetched']) && $row['index_fetched'] >= 0);
$db->exec("INSERT INTO index_hashes (info_hash, last_seen, grace_until, meta_status) VALUES ('" . str_repeat('5a', 20) . "', NOW(), NULL, 'done')");
$again = statsTimelineRowFromParsed($db, $cfg, ['torrents' => 5], time())['index_fetched'];
@unlink(indexStatusCacheFile('done'));
$counted = statsTimelineRowFromParsed($db, $cfg, ['torrents' => 5], time())['index_fetched'];
check('it is counted once in five minutes, not for every sample', $again === $row['index_fetched'] && $counted === $row['index_fetched'] + 1, "$again $counted");
$db->exec("DELETE FROM index_hashes WHERE info_hash = '" . str_repeat('5a', 20) . "'");

$payload = statsTimelineSeries($db, $cfg, 3600, time());
check('the payload carries the index_fetched series', array_key_exists('index_fetched', $payload));
check('and it is the same length as every other series',
      count($payload['index_fetched'] ?? []) === count($payload['t'] ?? []));

$js = (string)file_get_contents($root . '/assets/js/stats-timeline.js');
check('the chart declares the series and leaves it off by default',
      preg_match("/key: 'index_fetched'.*?on: false/s", $js) === 1);

$db->exec("TRUNCATE TABLE `" . ST_RAW_TABLE . "`");
$tlCfg = ['stats_timeline_enabled' => '1', 'stats_timeline_interval' => '60', 'tracker_mode' => 'blacklist'];
$rowsRead = function () use ($db): int {
    $r = $db->query("SHOW SESSION STATUS LIKE 'Handler_read_next'")->fetch(PDO::FETCH_NUM);
    return (int)($r[1] ?? 0);
};
check('the TTL is above the sample interval, or it buys nothing',
      ST_INDEX_ROWS_TTL > statsTimelineInterval([]), ST_INDEX_ROWS_TTL . ' vs ' . statsTimelineInterval([]));

$K = 2000;
$hx = function (int $i): string { return substr(sprintf('%040x', $i * 0x9E3779B1 + 7), -40); };
$mine = [];
$vals = [];
for ($i = 1; $i <= $K; $i++) { $mine[] = $hx(70000 + $i); $vals[] = "('" . $hx(70000 + $i) . "', NOW(), NOW() + INTERVAL 3 DAY, 'none')"; }
foreach (array_chunk($vals, 1000) as $chunk) {
    $db->exec("INSERT INTO index_hashes (info_hash, last_seen, grace_until, meta_status) VALUES " . implode(',', $chunk));
}
$live = indexRowsCount($db);
$tsA = 1900000000;
indexTotalCacheDrop();
$b = $rowsRead();
statsTimelineIngest($db, $tlCfg, $p, $tsA, 'test', true);
$dA = $rowsRead() - $b;
$storedA = (int)$db->query("SELECT index_rows FROM `" . ST_RAW_TABLE . "` WHERE ts = $tsA")->fetchColumn();
check('the stored sample is the catalogue\'s true size', $storedA === $live && $live >= $K, "$storedA vs $live");
check('control: that first sample really did walk the table', $dA >= $K, "read=$dA of $K");

$b = $rowsRead();
statsTimelineIngest($db, $tlCfg, $p, $tsA + 60, 'test', true);
$dB = $rowsRead() - $b;
$storedB = (int)$db->query("SELECT index_rows FROM `" . ST_RAW_TABLE . "` WHERE ts = " . ($tsA + 60))->fetchColumn();
check('a second sample inside the TTL records the same true number for free', $storedB === $live && $dB < intdiv($K, 10), "read=$dB, stored=$storedB");

$gone = indexDelete($db, array_slice($mine, 0, 500));
$live2 = indexRowsCount($db);
statsTimelineIngest($db, $tlCfg, $p, $tsA + 120, 'test', true);
$storedC = (int)$db->query("SELECT index_rows FROM `" . ST_RAW_TABLE . "` WHERE ts = " . ($tsA + 120))->fetchColumn();
check('a change reaches the VERY NEXT sample, not the next TTL', $gone === 500 && $storedC === $live2 && $storedC < $storedA, "$storedA -> $storedC (live $live2)");

$probe = $root . '/config/_tl_guard_probe.php';
@file_put_contents($probe, "<?php\n\$root = " . var_export($root, true) . ";\n"
    . "require \$root . '/config/database.php';\nrequire \$root . '/includes/settings.php';\n"
    . "require \$root . '/includes/functions.php';\nrequire \$root . '/includes/schema.php';\n"
    . "require \$root . '/includes/whitelist.php';\nrequire \$root . '/includes/stats_timeline.php';\n"
    . "\$r = statsTimelineRowFromParsed(getDb(), ['tracker_mode' => 'blacklist'], ['torrents' => 1], 1);\n"
    . "echo 'OK:' . \$r['index_rows'];\n");
$out = (string)shell_exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($probe) . ' 2>&1');
@unlink($probe);
check('a sampler without includes/index.php still builds a row (index_rows 0, no fatal)', trim($out) === 'OK:0', $out);

indexDelete($db, $mine);
$db->exec("TRUNCATE TABLE `" . ST_RAW_TABLE . "`");
indexTotalCacheDrop();

finish();
