<?php

const NET_LIVE_MIN_SPAN  = 2;
const NET_LIVE_MAX_SPAN  = 900;
const NET_SAMPLE_TABLE   = 'net_samples';
const NET_MAX_POINTS     = 3000;
const NET_LOAD_BUSY = 0.85;
const NET_LOAD_MIN_SAMPLES = 120;
const NET_LOAD_MIN_BUCKET = 5;
const NET_LOAD_MIN_SPREAD = 0.25;

function netlimitLoadPerCore(): ?float {
    if (!function_exists('sys_getloadavg')) return null;
    $la = @sys_getloadavg();
    if (!is_array($la) || !isset($la[0])) return null;
    $cpus = netlimitCpuCount();
    if ($cpus < 1) return null;
    return round(((float)$la[0]) / $cpus, 3);
}

function netlimitCounterPackets(array $counters, array $keys): array {
    $out = [];
    foreach ($keys as $k) $out[$k] = isset($counters[$k]['packets']) ? (int)$counters[$k]['packets'] : 0;
    return $out;
}

function netlimitRates(array $prev, array $cur, int $span, int $minSpan = NET_LIVE_MIN_SPAN, int $maxSpan = NET_LIVE_MAX_SPAN): ?array {
    if ($span < $minSpan || $span > $maxSpan) return null;
    $out = [];
    foreach ($cur as $k => $v) {
        if (!isset($prev[$k])) { $out[$k] = 0; continue; }
        $p = (int)$prev[$k];
        $v = (int)$v;
        if ($v < $p) return null;
        $out[$k] = (int)round(($v - $p) / $span);
    }
    return $out;
}

function netlimitPercentile(array $values, float $pct): int {
    $values = array_values(array_map('intval', $values));
    if (!$values) return 0;
    sort($values, SORT_NUMERIC);
    $rank = (int)ceil(($pct / 100) * count($values));
    $rank = max(1, min(count($values), $rank));
    return (int)$values[$rank - 1];
}

function netlimitRoundStep(int $pps): int {
    $step = $pps >= 100000 ? 5000 : 1000;
    return (int)max(NET_PPS_MIN, min(NET_PPS_MAX, (int)round($pps / $step) * $step));
}

function netlimitRecommendFrom(array $pps): array {
    $pps = array_values(array_filter(array_map('intval', $pps), fn($v) => $v >= 0));
    $n = count($pps);
    if ($n === 0) {
        return ['samples' => 0, 'median' => 0, 'p95' => 0, 'peak' => 0, 'suggested' => 0, 'floor' => 0, 'enough' => false];
    }
    $median = netlimitPercentile($pps, 50);
    $p95    = netlimitPercentile($pps, 95);
    $peak   = max($pps);
    return [
        'samples'   => $n,
        'median'    => $median,
        'p95'       => $p95,
        'peak'      => $peak,
        'suggested' => netlimitRoundStep((int)round($p95 * 1.05)),
        'floor'     => netlimitRoundStep((int)round($median * 1.10)),
        'enough'    => $n >= 60,
    ];
}

const NET_IN_COUNTERS  = ['in_total', 'in_passed', 'in_capped', 'in_blocked', 'in_softcap'];
const NET_OUT_COUNTERS = ['announce_ok', 'passed_good', 'capped'];

function netlimitLive(array $status, ?int $now = null): array {
    $now = $now ?? time();
    $in  = netlimitCounterPackets((array)($status['counters'] ?? []), NET_IN_COUNTERS);
    $out = netlimitCounterPackets((array)($status['egress']['counters'] ?? []), NET_OUT_COUNTERS);
    $result = ['ts' => $now, 'span' => 0, 'pps' => [], 'epps' => []];

    netlimitStateUpdate(function (array &$s) use ($in, $out, $now, &$result) {
        $prev = $s['live'] ?? [];
        $prevTs = (int)($prev['ts'] ?? 0);
        if ($prevTs === 0) {
            $s['live'] = ['ts' => $now, 'counters' => $in, 'egress' => $out, 'pps' => [], 'epps' => [], 'span' => 0];
            return true;
        }
        $span = $now - $prevTs;
        if ($span < NET_LIVE_MIN_SPAN) {
            $result['pps']  = (array)($prev['pps'] ?? []);
            $result['epps'] = (array)($prev['epps'] ?? []);
            $result['span'] = (int)($prev['span'] ?? 0);
            $result['ts']   = $prevTs ?: $now;
            return false;
        }
        $pps  = netlimitRates((array)($prev['counters'] ?? []), $in, $span) ?? [];
        $epps = netlimitRates((array)($prev['egress'] ?? []), $out, $span) ?? [];
        $result['pps'] = $pps; $result['epps'] = $epps; $result['span'] = $span;
        $s['live'] = ['ts' => $now, 'counters' => $in, 'egress' => $out, 'pps' => $pps, 'epps' => $epps, 'span' => $span];
        return true;
    });
    return $result;
}

const NET_LOSS_MIN_SEGMENTS = 300;
const NET_LOSS_WARN_PCT     = 4.0;
const NET_LOSS_BAD_PCT      = 8.0;
const NET_LOSS_HOUR_S       = 3600;
const NET_LOSS_HOUR_MIN     = 5;
const NET_LOSS_LOWER        = 0.8;
const NET_LOSS_SAFE_DAYS    = 7;

function netlimitProcSnmpFile(): string {
    $e = getenv('TRACKER_PROC_SNMP');
    return is_string($e) && $e !== '' ? $e : '/proc/net/snmp';
}

function netlimitSnmpTcp(string $raw): ?array {
    $head = null;
    foreach (preg_split('/\R/', $raw) ?: [] as $line) {
        if (strncmp($line, 'Tcp:', 4) !== 0) continue;
        $f = preg_split('/\s+/', trim(substr($line, 4)), -1, PREG_SPLIT_NO_EMPTY) ?: [];
        if ($head === null) { $head = $f; continue; }
        if (count($f) !== count($head)) return null;
        $row = array_combine($head, $f);
        if (!isset($row['OutSegs'], $row['RetransSegs']) || !ctype_digit($row['OutSegs']) || !ctype_digit($row['RetransSegs'])) return null;
        return ['out' => (int)$row['OutSegs'], 'retrans' => (int)$row['RetransSegs']];
    }
    return null;
}

function netlimitTcpRead(): ?array {
    $f = netlimitProcSnmpFile();
    if (!@is_readable($f)) return null;
    $raw = @file_get_contents($f);
    return is_string($raw) ? netlimitSnmpTcp($raw) : null;
}

function netlimitRetransX10(?array $prev, ?array $cur, int $span, int $maxSpan = NET_LIVE_MAX_SPAN): ?int {
    if (!$prev || !$cur || $span < NET_LIVE_MIN_SPAN || $span > $maxSpan) return null;
    $out = (int)($cur['out'] ?? 0) - (int)($prev['out'] ?? 0);
    $re  = (int)($cur['retrans'] ?? 0) - (int)($prev['retrans'] ?? 0);
    if ($out < NET_LOSS_MIN_SEGMENTS || $re < 0) return null;
    return min(65535, (int)round(1000 * $re / $out));
}

function netlimitLossLevel(?float $pct): ?string {
    if ($pct === null) return null;
    return $pct >= NET_LOSS_BAD_PCT ? 'bad' : ($pct >= NET_LOSS_WARN_PCT ? 'warn' : 'ok');
}

function netlimitOutsideLoss(?array $now, ?array $hour, int $at, int $sampleSeconds = 60): ?array {
    $out = ['pct' => null, 'level' => null, 'at' => 0, 'why' => 'none', 'segs' => null,
            'hour_pct' => null, 'hour_level' => null, 'hour_n' => 0, 'guard' => false, 'guard_pct' => null];
    if (is_array($now) && (int)($now['at'] ?? 0) > 0) {
        $out['at'] = (int)$now['at'];
        $out['segs'] = isset($now['segs']) ? (int)$now['segs'] : null;
        if ($at - $out['at'] > max(600, 3 * $sampleSeconds)) $out['why'] = 'stale';
        elseif (empty($now['read'])) $out['why'] = 'unreadable';
        elseif (!isset($now['x10']) || $now['x10'] === null) $out['why'] = 'few';
        else {
            $out['pct'] = round((int)$now['x10'] / 10, 1);
            $out['level'] = netlimitLossLevel($out['pct']);
            $out['why'] = '';
        }
    }
    if (is_array($hour) && (int)($hour['n'] ?? 0) >= NET_LOSS_HOUR_MIN && ($hour['median_x10'] ?? null) !== null) {
        $out['hour_pct'] = round((int)$hour['median_x10'] / 10, 1);
        $out['hour_level'] = netlimitLossLevel($out['hour_pct']);
        $out['hour_n'] = (int)$hour['n'];
    }
    $hurts = static fn(?string $l): bool => $l === 'warn' || $l === 'bad';
    if ($hurts($out['level']) || $hurts($out['hour_level'])) {
        $out['guard'] = true;
        $out['guard_pct'] = max($hurts($out['level']) ? (float)$out['pct'] : 0.0, $hurts($out['hour_level']) ? (float)$out['hour_pct'] : 0.0);
    }
    return ($out['at'] === 0 && $out['hour_pct'] === null) ? null : $out;
}

function netlimitLossHour(PDO $db, int $now): array {
    $st = $db->prepare("SELECT tcp_retrans_x10, pps_passed FROM `" . NET_SAMPLE_TABLE . "` WHERE ts > ? AND ts <= ?");
    $st->execute([$now - NET_LOSS_HOUR_S, $now]);
    $x = []; $passed = [];
    foreach ($st->fetchAll(PDO::FETCH_NUM) ?: [] as [$rx, $pp]) {
        if ($rx !== null) $x[] = (int)$rx;
        $passed[] = (int)$pp;
    }
    return ['median_x10' => $x ? netlimitPercentile($x, 50) : null, 'n' => count($x),
            'passed' => $passed ? netlimitPercentile($passed, 50) : null];
}

function netlimitSafeHistoryCap(PDO $db, int $now, int $days = NET_LOSS_SAFE_DAYS): ?int {
    $st = $db->prepare("SELECT AVG(pps_passed) AS passed, AVG(tcp_retrans_x10) AS rx, COUNT(tcp_retrans_x10) AS n
                        FROM `" . NET_SAMPLE_TABLE . "` WHERE ts > ? AND ts <= ? GROUP BY FLOOR(ts / 3600)");
    $st->execute([$now - $days * 86400, $now]);
    $best = null;
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) ?: [] as $r) {
        if ((int)$r['n'] < NET_LOSS_HOUR_MIN || $r['rx'] === null || (float)$r['rx'] >= NET_LOSS_WARN_PCT * 10) continue;
        $best = max($best ?? 0, (int)round((float)$r['passed']));
    }
    return $best ?: null;
}

function netlimitLossBase(int $limitInForce, int $passed): int {
    if ($limitInForce > 0 && $passed > 0) return min($limitInForce, $passed);
    return max(0, $limitInForce, $passed);
}

function netlimitRecommendGuard(array $rec, ?array $loss, int $base, ?int $safeCap): array {
    $rec['guard'] = null;
    if (empty($rec['samples'])) return $rec;
    if (is_array($loss) && !empty($loss['guard'])) {
        $rec['guard'] = 'loss';
        $rec['suggested_was'] = (int)$rec['suggested'];
        $rec['loss_pct'] = (float)($loss['guard_pct'] ?? 0);
        $rec['loss_base'] = max(0, $base);
        $rec['suggested'] = $base > 0 ? netlimitRoundStep((int)round($base * NET_LOSS_LOWER)) : 0;
        return $rec;
    }
    if ($safeCap !== null && $safeCap > 0 && (int)$rec['suggested'] > $safeCap) {
        $cap = netlimitRoundStep($safeCap);
        if ($cap > $safeCap) $cap -= $cap >= 100000 ? 5000 : 1000;
        $cap = max(NET_PPS_MIN, $cap);
        if ($cap < (int)$rec['suggested']) {
            $rec['guard'] = 'cap';
            $rec['suggested_was'] = (int)$rec['suggested'];
            $rec['safe_cap'] = $safeCap;
            $rec['suggested'] = $cap;
        }
    }
    return $rec;
}

function netlimitStoreSample(PDO $db, array $cfg, array $status, int $now): array {
    $maxSpan = max(NET_LIVE_MAX_SPAN, netlimitSampleSeconds($cfg) * 5);
    $tcp = netlimitTcpRead();
    $retrans = null;
    netlimitStateUpdate(function (array &$s) use ($tcp, $now, $maxSpan, &$retrans) {
        $prev = is_array($s['tcp_prev'] ?? null) ? $s['tcp_prev'] : null;
        $span = $prev ? $now - (int)($prev['at'] ?? 0) : 0;
        $retrans = netlimitRetransX10($prev, $tcp, $span, $maxSpan);
        $s['tcp_prev'] = $tcp !== null ? ['out' => $tcp['out'], 'retrans' => $tcp['retrans'], 'at' => $now] : null;
        $s['tcp_retrans_now'] = ['x10' => $retrans, 'at' => $now, 'span' => $span, 'read' => $tcp !== null,
                                 'segs' => ($prev && $tcp) ? $tcp['out'] - (int)($prev['out'] ?? 0) : null];
        return true;
    });
    if (empty($status['table'])) {
        netlimitStateUpdate(function (array &$s) { $s['sample'] = ['ts' => 0, 'counters' => []]; return true; });
        return ['stored' => false, 'reason' => 'nothing is counting — no rules of ours are loaded', 'pps' => null, 'retrans_x10' => $retrans];
    }
    $in  = netlimitCounterPackets((array)($status['counters'] ?? []), NET_IN_COUNTERS);
    $out = netlimitCounterPackets((array)($status['egress']['counters'] ?? []), NET_OUT_COUNTERS);
    $state = netlimitStateRead();
    $prevTs = (int)($state['sample']['ts'] ?? 0);
    $span = $prevTs > 0 ? ($now - $prevTs) : 0;
    $rates  = netlimitRates((array)($state['sample']['counters'] ?? []), $in, $span, NET_LIVE_MIN_SPAN, $maxSpan);
    $erates = netlimitRates((array)($state['sample']['egress'] ?? []), $out, $span, NET_LIVE_MIN_SPAN, $maxSpan);

    netlimitStateUpdate(function (array &$s) use ($in, $out, $now) {
        $s['sample'] = ['ts' => $now, 'counters' => $in, 'egress' => $out];
        return true;
    });
    if ($rates === null) return ['stored' => false, 'reason' => $prevTs === 0 ? 'first reading' : 'counters restarted', 'pps' => null, 'retrans_x10' => $retrans];

    $sql = "INSERT INTO `" . NET_SAMPLE_TABLE . "`
                (ts, span, in_total, in_passed, in_capped, out_ok, out_capped,
                 pps_total, pps_passed, pps_capped, pps_listed, epps_ok, epps_capped, limit_pps, load_x100, tcp_retrans_x10, ping_x10)
            VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?,?)
            ON DUPLICATE KEY UPDATE span = VALUES(span), in_total = VALUES(in_total), in_passed = VALUES(in_passed),
                 in_capped = VALUES(in_capped), out_ok = VALUES(out_ok), out_capped = VALUES(out_capped),
                 pps_total = VALUES(pps_total), pps_passed = VALUES(pps_passed), pps_capped = VALUES(pps_capped), pps_listed = VALUES(pps_listed),
                 epps_ok = VALUES(epps_ok), epps_capped = VALUES(epps_capped), limit_pps = VALUES(limit_pps),
                 load_x100 = VALUES(load_x100), tcp_retrans_x10 = VALUES(tcp_retrans_x10), ping_x10 = VALUES(ping_x10)";
    $db->prepare($sql)->execute([
        $now, $span,
        $in['in_total'], $in['in_passed'], $in['in_capped'],
        $out['announce_ok'] + $out['passed_good'], $out['capped'],
        $rates['in_total'], $rates['in_passed'], $rates['in_capped'], ($rates['in_blocked'] ?? 0) + ($rates['in_softcap'] ?? 0),
        $erates === null ? 0 : ($erates['announce_ok'] + $erates['passed_good']),
        $erates === null ? 0 : $erates['capped'],
        (int)($status['pps'] ?? 0),
        (function () { $l = netlimitLoadPerCore(); return $l === null ? null : (int)round($l * 100); })(),
        $retrans,
        trackerPingSample($cfg, $now),
    ]);
    return ['stored' => true, 'reason' => '', 'pps' => $rates, 'retrans_x10' => $retrans];
}

function netlimitLoadCurve(PDO $db, array $cfg, int $days = 7, ?int $now = null): array {
    $now = $now ?? time();
    $days = max(1, min(netlimitKeepDays($cfg), $days));
    $out = ['samples' => 0, 'buckets' => [], 'busy_pps' => null, 'peak_load' => null,
            'quiet_load' => null, 'confident' => false, 'why' => '', 'why_part' => null, 'thin_part' => null];

    $st = $db->prepare("SELECT pps_passed, load_x100 FROM `" . NET_SAMPLE_TABLE . "`
                        WHERE ts >= ? AND load_x100 IS NOT NULL AND pps_passed > 0");
    $st->execute([$now - $days * 86400]);
    $rows = $st->fetchAll(PDO::FETCH_NUM);
    $st->closeCursor();

    $why = static function (array &$out, string $key, array $vars): void {
        $out['why_part'] = ['key' => 'api.net.' . $key, 'vars' => $vars];
        $out['why'] = netlimitSayParts([$out['why_part']]);
    };
    $out['samples'] = count($rows);
    if ($out['samples'] < NET_LOAD_MIN_SAMPLES) {
        $why($out, 'load_few', ['min' => NET_LOAD_MIN_SAMPLES, 'n' => $out['samples']]);
        return $out;
    }

    $rates = array_map(static fn($r) => (int)$r[0], $rows);
    $lo = min($rates); $hi = max($rates);
    if ($hi <= 0 || ($hi - $lo) < $hi * NET_LOAD_MIN_SPREAD) {
        $why($out, 'load_flat', ['lo' => $lo, 'hi' => $hi]);
        return $out;
    }

    $step = max(1, (int)ceil(($hi - $lo) / 10));
    $bins = [];
    foreach ($rows as [$pps, $load]) {
        $b = (int)floor(((int)$pps - $lo) / $step);
        $bins[$b][] = (int)$load / 100;
    }
    ksort($bins);
    foreach ($bins as $b => $loads) {
        sort($loads);
        $mid = count($loads) >> 1;
        $median = count($loads) % 2 ? $loads[$mid] : ($loads[$mid - 1] + $loads[$mid]) / 2;
        $out['buckets'][] = ['pps' => $lo + $b * $step + intdiv($step, 2),
                             'load' => round($median, 2), 'n' => count($loads)];
    }
    $loadsAll = array_map(static fn($r) => (int)$r[1] / 100, $rows);
    $out['peak_load'] = round(max($loadsAll), 2);
    $out['quiet_load'] = round(min($loadsAll), 2);

    foreach ($out['buckets'] as $bkt) {
        if ($bkt['load'] >= NET_LOAD_BUSY && $bkt['n'] >= NET_LOAD_MIN_BUCKET) {
            $out['busy_pps'] = $bkt['pps'];
            break;
        }
    }
    if ($out['busy_pps'] === null) {
        $counted = array_filter($out['buckets'], static fn($b) => $b['n'] >= NET_LOAD_MIN_BUCKET);
        $maxCounted = $counted ? max(array_column($counted, 'load')) : 0.0;
        $why($out, 'load_never', ['busy' => (string)NET_LOAD_BUSY, 'max' => number_format($maxCounted, 2, '.', '')]);
        $thin = null;
        foreach ($out['buckets'] as $b) {
            if ($b['n'] < NET_LOAD_MIN_BUCKET && $b['load'] >= NET_LOAD_BUSY && ($thin === null || $b['load'] > $thin['load'])) $thin = $b;
        }
        if ($thin !== null) {
            $out['thin_part'] = ['key' => 'api.net.load_thin', 'vars' => ['pps' => (int)$thin['pps'], 'n' => (int)$thin['n'],
                                 'load' => number_format((float)$thin['load'], 2, '.', ''), 'min' => NET_LOAD_MIN_BUCKET]];
            $out['why'] = netlimitSayParts([$out['why_part'], $out['thin_part']]);
        }
    }
    $out['confident'] = $out['busy_pps'] !== null;
    return $out;
}

function netlimitPrune(PDO $db, array $cfg, int $now): int {
    $cutoff = $now - netlimitKeepDays($cfg) * 86400;
    $st = $db->prepare("DELETE FROM `" . NET_SAMPLE_TABLE . "` WHERE ts < ? LIMIT 20000");
    $st->execute([$cutoff]);
    return $st->rowCount();
}

function netlimitBucketFor(int $span, int $sampleSeconds, int $maxPoints = NET_MAX_POINTS): int {
    $sampleSeconds = max(1, $sampleSeconds);
    $need = (int)ceil($span / $sampleSeconds);
    if ($need <= $maxPoints) return 0;
    $bucket = (int)ceil($span / $maxPoints);
    foreach ([60, 300, 900, 1800, 3600, 10800, 21600, 86400] as $step) {
        if ($bucket <= $step) return $step;
    }
    return 86400;
}

function netlimitSeries(PDO $db, array $cfg, int $from, int $to): array {
    $from = max(0, $from); $to = max($from + 1, $to);
    $bucket = netlimitBucketFor($to - $from, netlimitSampleSeconds($cfg));
    if ($bucket > 0) {
        $sql = "SELECT (ts - ts % :b) AS t,
                       ROUND(AVG(pps_total)) AS pps_total, ROUND(AVG(pps_passed)) AS pps_passed,
                       MAX(pps_capped) AS pps_capped, MAX(pps_listed) AS pps_listed, ROUND(AVG(epps_ok)) AS epps_ok, MAX(epps_capped) AS epps_capped,
                       MAX(limit_pps) AS limit_pps, AVG(NULLIF(ping_x10, 65535)) AS ping_x10, SUM(ping_x10 = 65535) AS ping_missed, COUNT(*) AS n
                FROM `" . NET_SAMPLE_TABLE . "` WHERE ts BETWEEN :f AND :t GROUP BY t ORDER BY t";
        $st = $db->prepare($sql);
        $st->bindValue(':b', $bucket, PDO::PARAM_INT);
    } else {
        $sql = "SELECT ts AS t, pps_total, pps_passed, pps_capped, pps_listed, epps_ok, epps_capped, limit_pps, NULLIF(ping_x10, 65535) AS ping_x10, (ping_x10 = 65535) AS ping_missed, 1 AS n
                FROM `" . NET_SAMPLE_TABLE . "` WHERE ts BETWEEN :f AND :t ORDER BY t";
        $st = $db->prepare($sql);
    }
    $st->bindValue(':f', $from, PDO::PARAM_INT);
    $st->bindValue(':t', $to, PDO::PARAM_INT);
    $st->execute();
    $series = netlimitSeriesFromRows($st->fetchAll(PDO::FETCH_ASSOC) ?: [], $bucket > 0 ? $bucket : netlimitSampleSeconds($cfg));
    return ['from' => $from, 'to' => $to, 'bucket' => $bucket, 'points' => count($series['t']), 'series' => $series];
}

function netlimitGapLimit(array $ts, int $step): int {
    $d = [];
    for ($i = 1, $n = count($ts); $i < $n; $i++) $d[] = $ts[$i] - $ts[$i - 1];
    sort($d);
    return 3 * max(1, $step, $d ? $d[intdiv(count($d), 2)] : 0);
}

function netlimitSeriesFromRows(array $rows, int $step): array {
    $keys = ['pps_total', 'pps_passed', 'pps_capped', 'pps_listed', 'epps_ok', 'epps_capped', 'limit_pps'];
    $series = array_fill_keys(array_merge(['t', 'ping_ms', 'ping_missed'], $keys), []);
    $rows = array_values($rows);
    $ts = array_map(static fn(array $r): int => (int)$r['t'], $rows);
    $gap = netlimitGapLimit($ts, $step);
    foreach ($rows as $i => $row) {
        if ($i > 0 && $ts[$i] - $ts[$i - 1] > $gap) {
            $series['t'][] = $ts[$i - 1] + max(1, $step);
            foreach (['ping_ms', 'ping_missed', ...$keys] as $k) $series[$k][] = null;
        }
        $series['t'][] = $ts[$i];
        foreach ($keys as $k) $series[$k][] = (int)($row[$k] ?? 0);
        $series['ping_ms'][] = isset($row['ping_x10']) ? round((float)$row['ping_x10'] / 10, 1) : null;
        $series['ping_missed'][] = !empty($row['ping_missed']) ? (int)$row['ping_missed'] : null;
    }
    return $series;
}

function netlimitRecommend(PDO $db, array $cfg, int $days = 7, ?int $now = null): array {
    $now = $now ?? time();
    $days = max(1, min(netlimitKeepDays($cfg), $days));
    $st = $db->prepare("SELECT pps_total FROM `" . NET_SAMPLE_TABLE . "` WHERE ts >= ?");
    $st->execute([$now - $days * 86400]);
    $rec = netlimitRecommendFrom($st->fetchAll(PDO::FETCH_COLUMN) ?: []);
    $rec['days'] = $days;
    return $rec;
}

function netlimitHistory(PDO $db, array $cfg, int $days, int $now): array {
    $set = array_filter($cfg, static fn($k): bool => str_starts_with((string)$k, 'net_'), ARRAY_FILTER_USE_KEY);
    $about = sha1((string)json_encode([netlimitStateRead()['sample']['ts'], $days, langCurrent(), $set]));
    return answerKept('net_history', $about, 3600, static function () use ($db, $cfg, $days, $now): array {
        $out = ['ok' => true, 'error' => ''];
        foreach (['load_curve' => fn() => netlimitLoadCurve($db, $cfg, $days, $now), 'recommend' => fn() => netlimitRecommend($db, $cfg, $days, $now),
                  'safe_cap' => fn() => netlimitSafeHistoryCap($db, $now)] as $what => $work) {
            try { $out[$what] = $work(); }
            catch (\Throwable $e) { $out = [$what => null, 'ok' => false, 'error' => $e->getMessage()] + $out; }
        }
        return $out;
    }, false, $now);
}

function netlimitRecommendParts(array $rec, bool $flood = false, int $passed = 0): array {
    $part = static fn(string $key, array $vars = []): array => ['key' => 'api.net.' . $key, 'vars' => $vars];
    if (!$rec['samples']) return [$part('rec_none')];
    $days = (int)($rec['days'] ?? 7);
    $out = [$part($days === 1 ? 'rec_stats_day' : 'rec_stats',
                  ['days' => $days, 'median' => (int)$rec['median'], 'p95' => (int)$rec['p95'], 'peak' => (int)$rec['peak']])];

    if (($rec['guard'] ?? null) === 'loss') {
        $out[] = $part('rec_loss', ['pct' => number_format((float)($rec['loss_pct'] ?? 0), 1, '.', ''),
                                    'warn' => number_format(NET_LOSS_WARN_PCT, 0, '.', '')]);
        $out[] = (int)$rec['suggested'] > 0
            ? $part('rec_loss_lower', ['n' => (int)$rec['suggested'], 'base' => (int)($rec['loss_base'] ?? 0)])
            : $part('rec_loss_probe');
        return $out;
    }
    if (!$rec['enough']) { $out[] = $part('rec_few'); return $out; }
    $fromArrivals = (int)($rec['suggested_was'] ?? $rec['suggested']);
    $cap = ($rec['guard'] ?? null) === 'cap'
        ? $part('rec_cap', ['n' => (int)$rec['suggested'], 'safe' => (int)($rec['safe_cap'] ?? 0), 'days' => NET_LOSS_SAFE_DAYS,
                            'warn' => number_format(NET_LOSS_WARN_PCT, 0, '.', '')])
        : null;

    if ($flood) {
        $out[] = $part('rec_flood');
        $out[] = $passed > 0 ? $part('rec_flood_passed', ['passed' => $passed]) : $part('rec_flood_pick');
        $out[] = $part('rec_flood_ref', ['n' => $fromArrivals]);
        if ($cap) $out[] = $cap;
        return $out;
    }
    $out[] = $part('rec_normal', ['suggested' => $fromArrivals, 'floor' => (int)$rec['floor']]);
    if ($cap) $out[] = $cap;
    return $out;
}

function netlimitSayParts(array $parts): string {
    $said = [];
    foreach ($parts as $p) {
        $vars = [];
        foreach ((array)($p['vars'] ?? []) as $k => $v) $vars[$k] = is_int($v) ? netlimitNum($v) : (string)$v;
        $said[] = __((string)$p['key'], $vars);
    }
    return implode(' ', $said);
}

function netlimitNum(int $n): string {
    return langNumber($n);
}

function netlimitSourceWords(string $code): string {
    $code = trim($code);
    if ($code === '') return '';
    if (preg_match('/^[a-z]+(?:-[a-z]+)*(?::[a-z]+)?$/', $code) === 1) {
        $key = 'api.net.src.' . str_replace(['-', ':'], ['_', '.'], $code);
        if (langHas($key)) return __($key);
    }
    return $code;
}

const NET_BURST_HINT_SERVED   = 0.95;
const NET_BURST_HINT_DROPPED  = 0.05;
const NET_BURST_HINT_FACTOR   = 0.022;
const NET_BURST_HINT_WINDOW   = 3600;
const NET_BURST_HINT_MIN_SAMPLES = 5;

function netlimitBurstSuggest(int $pps): int {
    $raw = max(0, $pps) * NET_BURST_HINT_FACTOR;
    $step = $raw >= 1000 ? 100 : ($raw >= 100 ? 10 : 1);
    return max(NET_BURST_MIN, min(NET_BURST_MAX, (int)(round($raw / $step) * $step)));
}

function netlimitBurstHintFrom(array $rows, int $burst, bool $limitOn): ?array {
    if (!$limitOn) return null;
    $rows = array_values(array_filter($rows, static fn($r) => (int)($r['limit_pps'] ?? 0) > 0));
    $n = count($rows);
    if ($n < NET_BURST_HINT_MIN_SAMPLES) return null;
    $limit = (int)round(array_sum(array_map(static fn($r) => (int)$r['limit_pps'], $rows)) / $n);
    $served = (int)round(array_sum(array_map(static fn($r) => (int)$r['pps_passed'], $rows)) / $n);
    $arrived = array_sum(array_map(static fn($r) => (int)$r['pps_total'], $rows));
    $dropped = array_sum(array_map(static fn($r) => (int)$r['pps_capped'], $rows));
    if ($limit <= 0 || $arrived <= 0) return null;
    $servedShare = $served / $limit;
    $droppedShare = $dropped / $arrived;
    $suggested = netlimitBurstSuggest($limit);
    if ($servedShare >= NET_BURST_HINT_SERVED || $droppedShare <= NET_BURST_HINT_DROPPED || $burst >= $suggested) return null;
    return ['limit' => $limit, 'served' => $served, 'served_pct' => round(100 * $servedShare, 1),
            'dropped_pct' => round(100 * $droppedShare, 1), 'burst' => $burst, 'suggested' => $suggested,
            'ms' => (int)round(1000 * $suggested / $limit), 'samples' => $n];
}

function netlimitBurstHint(PDO $db, array $cfg, ?int $now = null, ?int $burstInForce = null): ?array {
    if (!netlimitEnabled($cfg)) return null;
    $now = $now ?? time();
    $st = $db->prepare("SELECT pps_total, pps_passed, pps_capped, limit_pps FROM `" . NET_SAMPLE_TABLE . "` WHERE ts > ? AND ts <= ?");
    $st->execute([$now - NET_BURST_HINT_WINDOW, $now]);
    return netlimitBurstHintFrom($st->fetchAll(PDO::FETCH_ASSOC) ?: [],
        $burstInForce !== null && $burstInForce > 0 ? $burstInForce : netlimitBurst($cfg), true);
}

function netlimitHandshakesFrom(array $rows, int $window): ?array {
    $rows = array_values($rows);
    $n = count($rows);
    if ($n < 2) return null;
    $first = $rows[0]; $last = $rows[$n - 1];
    $span = (int)$last['ts'] - (int)$first['ts'];
    if ($span < $window * 0.75) return null;
    for ($i = 1; $i < $n; $i++) {
        foreach (['uptime', 'connects', 'udp_announces'] as $c) {
            if ((int)$rows[$i][$c] < (int)$rows[$i - 1][$c]) return null;
        }
    }
    $connects = (int)$last['connects'] - (int)$first['connects'];
    $announces = (int)$last['udp_announces'] - (int)$first['udp_announces'];
    if ($announces <= 0) return null;
    return ['ratio' => round($connects / $announces, 2), 'connects' => $connects, 'announces' => $announces,
            'from' => (int)$first['ts'], 'to' => (int)$last['ts']];
}

function netlimitHandshakes(PDO $db, array $cfg, ?int $now = null): ?array {
    if (!statsTimelineEnabled($cfg)) return null;
    $now = $now ?? time();
    $newest = $db->query("SELECT MAX(ts) FROM `stats_samples_1h`")->fetchColumn();
    if ($newest === null || $newest === false || (int)$newest < $now - 3 * 3600) return null;
    $newest = (int)$newest;
    $st = $db->prepare("SELECT ts, connects, udp_announces, uptime FROM `stats_samples_1h` WHERE ts >= ? AND ts <= ? ORDER BY ts");
    $st->execute([$newest - 86400, $newest]);
    $rows = $st->fetchAll(PDO::FETCH_ASSOC) ?: [];
    $hour = netlimitHandshakesFrom(array_filter($rows, static fn($r) => (int)$r['ts'] >= $newest - 3600), 3600);
    $day = netlimitHandshakesFrom($rows, 86400);
    return ($hour === null && $day === null) ? null : ['hour' => $hour, 'day' => $day];
}
