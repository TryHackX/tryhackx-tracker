<?php

const IDX_POLL_HISTORY_MAX = 4000;
const IDX_POLL_LOOKBACK = 200;
const IDX_POLL_RECENT = 86400;

function indexPollRanges(): array {
    return ['6h' => 21600, '24h' => 86400, '7d' => 604800, '2w' => 1209600, '1m' => 2592000];
}

function indexPollPoint(array $r): array {
    $entries = (int)$r['entries'];
    $skip = (int)$r['skip_from'];
    $partial = isset($r['partial']) ? (string)$r['partial'] : null;
    $error = isset($r['error']) ? (string)$r['error'] : null;
    $restart = $skip === 0 || $partial !== null;
    $start = $restart ? 0 : $skip;
    $truncated = (int)$r['truncated'] === 1;
    return [
        'ts'         => (int)$r['ts'],
        'entries'    => $entries,
        'skip_from'  => $skip,
        'start'      => $start,
        'delivered'  => max(0, $entries - $start),
        'kept'       => (int)$r['kept'],
        'bytes'      => (int)$r['bytes'],
        'ms'         => (int)$r['ms'],
        'truncated'  => $truncated,
        'cut'        => $truncated && $partial === null && $error === null,
        'partial'    => $partial,
        'restart'    => $restart,
        'kind'       => $error !== null ? 'error' : ($partial !== null ? 'short' : ($restart ? 'start' : 'resume')),
        'gap'        => $error !== null && $entries === 0 && (int)$r['bytes'] === 0,
        'rows_total' => $r['rows_total'] !== null ? (int)$r['rows_total'] : null,
        'index_rows' => $r['index_rows'] !== null ? (int)$r['index_rows'] : null,
        'error'      => $error,
    ];
}

function indexPollPasses(array $points): array {
    $passes = [];
    $open = null;
    foreach ($points as $i => $p) {
        $join = null;
        if ($p['gap']) {
            $join = $open;
        } elseif (!$p['restart']) {
            $join = $open;
        } elseif ($p['partial'] !== null && $open !== null) {
            $join = $open;
        } elseif ($open !== null) {
            $passes[$open]['status'] = 'abandoned';
            $open = null;
        }
        if ($join === null) {
            $passes[] = ['first_ts' => $p['ts'], 'last_ts' => $p['ts'], 'end_ts' => $p['ts'], 'polls' => 0,
                         'walked' => 0, 'ground' => 0, 'delivered' => 0, 'kept' => 0, 'kept_new' => 0, 'ms' => 0, 'cut' => 0,
                         'short' => 0, 'failed' => 0, 'rows_total' => null, 'began_before' => !$p['restart'] && !$p['gap'], 'status' => 'open'];
            $join = count($passes) - 1;
        }
        $x = &$passes[$join];
        $reachBefore = $x['walked'];
        $newFrom = max($p['start'], $reachBefore);
        $new = max(0, $p['entries'] - $newFrom);
        $points[$i]['new_from'] = $newFrom;
        $points[$i]['new'] = $new;
        $points[$i]['again'] = max(0, min($p['entries'], $reachBefore) - $p['start']);
        $points[$i]['kept_new'] = $p['delivered'] > 0 ? (int)round($p['kept'] * $new / $p['delivered']) : 0;
        $x['polls']++;
        $x['walked'] = max($x['walked'], $p['entries']);
        $x['ground'] += $new;
        $x['delivered'] += $p['delivered'];
        $x['kept'] += $p['kept'];
        $x['kept_new'] += $points[$i]['kept_new'];
        $x['ms'] += $p['ms'];
        if ($p['cut']) $x['cut']++;
        if ($p['partial'] !== null) $x['short']++;
        if ($p['error'] !== null) $x['failed']++;
        if ($p['rows_total'] !== null) $x['rows_total'] = $p['rows_total'];
        $x['last_ts'] = $p['ts'];
        $x['end_ts'] = $p['ts'] + (int)ceil($p['ms'] / 1000);
        if ($p['gap'] && $open !== null) {}
        elseif ($p['error'] !== null) { $x['status'] = 'error'; $open = null; }
        elseif ($p['truncated'])   { $x['status'] = 'open'; $open = $join; }
        else                       { $x['status'] = 'complete'; $open = null; }
        $points[$i]['pass'] = $join;
        $points[$i]['pos'] = $x['polls'];
        unset($x);
    }
    foreach ($passes as $k => $x) {
        if ($x['status'] === 'open') $x['status'] = 'in_progress';
        $x['coverage'] = ($x['rows_total'] !== null && $x['rows_total'] > 0)
            ? min(100.0, round(100 * $x['walked'] / $x['rows_total'], 2)) : null;
        $x['seconds'] = round($x['ms'] / 1000, 1);
        $x['duration'] = $x['end_ts'] - $x['first_ts'];
        $x['counted'] = !$x['began_before'] && $x['status'] !== 'in_progress';
        $passes[$k] = $x;
    }
    foreach ($points as $i => $p) $points[$i]['of'] = $passes[$p['pass']]['polls'];
    return ['passes' => $passes, 'points' => $points];
}

function indexPollHistory(PDO $db, array $cfg, string $range = '24h', ?int $now = null): array {
    $now = $now ?? time();
    $ranges = indexPollRanges();
    $key = $range;
    if ($key === 'all') {
        $from = $now - max(1, min(3650, (int)($cfg['index_poll_keep_days'] ?? 90))) * 86400;
    } else {
        if (!isset($ranges[$key])) $key = '24h';
        $from = $now - $ranges[$key];
    }
    $cols = 'ts, entries, skip_from, kept, bytes, ms, truncated, partial, removed_wl, removed_ban, rows_total, index_rows, error';
    $st = $db->prepare("SELECT $cols FROM index_polls WHERE ts >= ? AND ts <= ? ORDER BY ts DESC LIMIT " . IDX_POLL_HISTORY_MAX);
    $st->execute([$from, $now]);
    $rows = array_reverse($st->fetchAll(PDO::FETCH_ASSOC));
    $window = array_map('indexPollPoint', $rows);
    $back = [];
    if ($window && !($window[0]['restart'] && $window[0]['partial'] === null)) {
        $st = $db->prepare("SELECT $cols FROM index_polls WHERE ts < ? ORDER BY ts DESC LIMIT " . IDX_POLL_LOOKBACK);
        $st->execute([$window[0]['ts']]);
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $p = indexPollPoint($r);
            if (!$p['truncated'] || $p['error'] !== null) break;
            array_unshift($back, $p);
            if ($p['restart'] && $p['partial'] === null) break;
        }
    }
    $g = indexPollPasses(array_merge($back, $window));
    $passes = $g['passes'];
    $points = array_slice($g['points'], count($back));
    $counted = array_values(array_filter($passes, static fn($x) => $x['counted'] && $x['coverage'] !== null));
    $cov = array_column($counted, 'coverage');
    $lastPass = $passes ? $passes[count($passes) - 1] : null;
    $complete = array_values(array_filter($passes, static fn($x) => $x['status'] === 'complete' && !$x['began_before']));
    $scrape = null;
    foreach (array_reverse($points) as $p) { if ($p['rows_total'] !== null) { $scrape = $p['rows_total']; break; } }
    $budget = indexPollBudget($cfg);
    $recentFrom = $now - IDX_POLL_RECENT;
    $shortTs = array_values(array_map(static fn($p) => $p['ts'], array_filter($points, static fn($p) => $p['partial'] !== null)));
    $failTs = array_values(array_map(static fn($p) => $p['ts'], array_filter($points, static fn($p) => $p['error'] !== null)));
    $worst = null;
    foreach ($counted as $x) { if ($worst === null || $x['coverage'] <= $worst['coverage']) $worst = $x; }
    $summary = [
        'polls'        => count($points),
        'passes'       => count($passes),
        'counted'      => count($counted),
        'failed'       => count(array_filter($points, static fn($p) => $p['error'] !== null)),
        'cut'          => count(array_filter($points, static fn($p) => $p['cut'])),
        'short'        => count(array_filter($points, static fn($p) => $p['partial'] !== null)),
        'truncated'    => count(array_filter($points, static fn($p) => $p['truncated'])),
        'avg_coverage' => $cov ? round(array_sum($cov) / count($cov), 1) : null,
        'min_coverage' => $cov ? min($cov) : null,
        'min_polls'    => $counted ? min(array_column($counted, 'polls')) : null,
        'max_polls'    => $counted ? max(array_column($counted, 'polls')) : null,
        'last'         => $points ? $points[count($points) - 1] : null,
        'last_pass'    => $lastPass,
        'in_progress'  => ($lastPass !== null && $lastPass['status'] === 'in_progress') ? $lastPass : null,
        'budget'       => $budget,
        'budget_max'   => IDX_POLL_BUDGET_MAX,
        'estimate'     => indexPollEstimate($complete ? $complete[count($complete) - 1] : null, $scrape, $budget),
        'recent_s'     => IDX_POLL_RECENT,
        'short_last'   => $shortTs ? max($shortTs) : null,
        'short_recent' => count(array_filter($shortTs, static fn($t) => $t >= $recentFrom)),
        'failed_last'  => $failTs ? max($failTs) : null,
        'failed_recent'=> count(array_filter($failTs, static fn($t) => $t >= $recentFrom)),
        'worst_ts'     => $worst !== null ? $worst['first_ts'] : null,
        'worst_recent' => $worst !== null && $worst['last_ts'] >= $recentFrom,
    ];
    return ['success' => true, 'range' => $key, 'from' => $from, 'now' => $now, 'points' => $points,
            'lead' => array_slice($g['points'], 0, count($back)), 'passes' => $passes, 'summary' => $summary];
}

function indexPollEstimate(?array $pass, ?int $scrape, int $budget): ?array {
    if ($pass === null || ($pass['status'] ?? '') !== 'complete' || !empty($pass['began_before'])) return null;
    $walked = (int)($pass['walked'] ?? 0);
    $seconds = isset($pass['ms']) ? (int)$pass['ms'] / 1000 : (float)($pass['seconds'] ?? 0);
    if ($walked <= 0 || $seconds <= 0) return null;
    $rate = $walked / $seconds;
    $scrape = ($scrape !== null && $scrape > 0) ? $scrape : $walked;
    $needs = max(1, (int)ceil($scrape / $rate));
    $budget = max(1, $budget);
    return ['rate' => (int)round($rate), 'scrape' => $scrape, 'needs' => $needs, 'budget' => $budget,
            'polls' => max(1, (int)ceil($needs / $budget)), 'pass_ts' => (int)$pass['first_ts'], 'pass_polls' => (int)$pass['polls']];
}

function indexPollEstimateNow(PDO $db, array $cfg, ?int $now = null): ?array {
    try {
        $h = indexPollHistory($db, $cfg, '7d', $now);
    } catch (\Throwable $e) {
        return null;
    }
    $pass = null;
    foreach (array_reverse($h['passes']) as $x) {
        if ($x['status'] === 'complete' && !$x['began_before']) { $pass = $x; break; }
    }
    $scrape = null;
    foreach (array_reverse($h['points']) as $p) { if ($p['rows_total'] !== null) { $scrape = $p['rows_total']; break; } }
    if ($scrape === null) {
        $ls = statsTimelineStateRead()['last_sample'] ?? null;
        if (is_array($ls) && !empty($ls['torrents'])) $scrape = (int)$ls['torrents'];
    }
    return indexPollEstimate($pass, $scrape, indexPollBudget($cfg));
}
