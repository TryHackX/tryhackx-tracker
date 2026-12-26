<?php
require_once __DIR__ . '/_lib.php';
$root = dirname(__DIR__);

function row(int $ts, int $entries, int $skip, bool $truncated, int $ms, ?int $total, ?string $partial = null, ?string $error = null, int $kept = -1): array {
    return ['ts' => $ts, 'entries' => $entries, 'skip_from' => $skip, 'kept' => $kept >= 0 ? $kept : intdiv($entries - min($entries, $skip), 2),
            'bytes' => 43000000, 'ms' => $ms, 'truncated' => $truncated ? 1 : 0, 'partial' => $partial, 'removed_wl' => 0,
            'removed_ban' => 0, 'rows_total' => $total, 'index_rows' => 4500000, 'error' => $error];
}
function passesOf(array $rows): array { return indexPollPasses(array_map('indexPollPoint', $rows)); }

$p = indexPollPoint(row(100, 1586043, 0, true, 126000, 1656646));
check('row: a poll the budget cut starts at 0 and delivered what it walked', $p['start'] === 0 && $p['delivered'] === 1586043 && $p['restart']);
check('row: … it is a cut — not a short download, not a failure', $p['cut'] && $p['kind'] === 'start' && $p['partial'] === null && $p['error'] === null);
$p = indexPollPoint(row(200, 1668105, 1586043, false, 14000, 1668187));
check('row: a continuation starts at the cursor and delivered what lies past it (82 062)', $p['start'] === 1586043 && $p['delivered'] === 82062 && !$p['restart']);
check('row: … its kind is resume, and an un-cut resume is not a cut', $p['kind'] === 'resume' && !$p['cut']);
$p = indexPollPoint(row(300, 432703, 0, true, 60000, 1650000, 'the transfer ended early'));
check('row: a download that ended early read from 0, is "short", and is never counted a cut', $p['start'] === 0 && $p['kind'] === 'short' && !$p['cut'] && $p['truncated']);
$p = indexPollPoint(row(400, 900000, 0, false, 50000, 1640000, null, 'Poll failed: gone away'));
check('row: a failed poll is an error and not a cut', $p['kind'] === 'error' && !$p['cut'] && $p['error'] === 'Poll failed: gone away');
$p = indexPollPoint(row(500, 432703, 1500000, true, 60000, 1386870, 'Operation timed out'));
check('row: the 1.29.0 cursor rule — a short download with a stored cursor above its entries read from 0 (delivered all 432 703)',
      $p['start'] === 0 && $p['delivered'] === 432703 && $p['restart']);
$p = indexPollPoint(row(501, 900000, 300000, true, 60000, 1386870, 'Operation timed out'));
check('row: … and one whose stored cursor sat BELOW its entries read from 0 as well (not 600 000)', $p['start'] === 0 && $p['delivered'] === 900000);
$p = indexPollPoint(row(600, 1550000, 1600000, false, 20000, 1549000));
check('row: a resume on a scrape that shrank below the cursor delivered nothing and is not a restart',
      $p['start'] === 1600000 && $p['delivered'] === 0 && !$p['restart'] && $p['kind'] === 'resume');
$p = indexPollPoint(row(700, 1000, 0, false, 22, null));
check('row: an unknown tracker count stays null, never 0', $p['rows_total'] === null);

$prod = [
    row(1000, 1679566, 0, false, 115000, 1679187),
    row(2800, 1586043, 0, true, 126000, 1656646),
    row(4600, 1668105, 1586043, false, 14000, 1668187),
    row(6400, 1598549, 0, true, 126000, 1597619),
    row(8200, 1600002, 1598549, false, 9000, 1599807),
    row(10000, 1421325, 0, true, 128016, 1946691),
];
$g = passesOf($prod);
$P = $g['passes'];
check('passes: six polls make four passes', count($P) === 4, (string)count($P));
check('passes: a poll that walked everything alone is a pass of one, complete, at 100 %',
      $P[0]['polls'] === 1 && $P[0]['status'] === 'complete' && $P[0]['coverage'] == 100.0 && $P[0]['counted']);
check('passes: cut at 1 586 043 + 82 062 more = ONE pass, complete, 1 668 105 walked, 100 %',
      $P[1]['polls'] === 2 && $P[1]['status'] === 'complete' && $P[1]['walked'] === 1668105 && $P[1]['delivered'] === 1668105 && $P[1]['coverage'] == 100.0,
      json_encode($P[1]));
check('passes: … the resuming half is part 2 of 2 of it, not a pass of its own', $g['points'][2]['pass'] === 1 && $g['points'][2]['pos'] === 2 && $g['points'][2]['of'] === 2);
check('passes: the 1 453-entry tail ("worst poll 0.1 %") is the end of a pass at 100 %',
      $g['points'][4]['delivered'] === 1453 && $P[2]['coverage'] == 100.0 && $P[2]['status'] === 'complete');
check('passes: its duration runs from the first start to the last end (1 800 s + 9 s)', $P[2]['duration'] === 1809 && $P[2]['seconds'] == 135.0, json_encode([$P[2]['duration'], $P[2]['seconds']]));
check('passes: coverage is measured against the LAST poll\'s tracker count', $P[1]['rows_total'] === 1668187);
check('passes: the newest poll cut and not yet continued = a pass IN PROGRESS, never counted',
      $P[3]['status'] === 'in_progress' && !$P[3]['counted'] && $P[3]['walked'] === 1421325);
check('passes: the cut polls are counted as cuts (3), the rest as not', array_sum(array_column($P, 'cut')) === 3);

$g = passesOf([row(100, 432703, 0, true, 60000, 1650000, 'the transfer ended early'),
               row(200, 1650100, 432703, false, 90000, 1650050)]);
check('short: a download that ended early can start a pass, and the next poll completes it',
      count($g['passes']) === 1 && $g['passes'][0]['status'] === 'complete' && $g['passes'][0]['short'] === 1 && $g['passes'][0]['coverage'] == 100.0,
      json_encode($g['passes']));
$g = passesOf([row(100, 1500000, 0, true, 126000, 1950000),
               row(200, 432703, 0, true, 60000, 1950000, 'the transfer ended early'),
               row(300, 1950500, 1500000, false, 40000, 1950400)]);
check('short: a short download while a pass is open belongs to that pass — one pass, 100 %',
      count($g['passes']) === 1 && $g['passes'][0]['polls'] === 3 && $g['passes'][0]['coverage'] == 100.0 && $g['passes'][0]['status'] === 'complete',
      json_encode($g['passes']));
check('short: … and "walked" is the furthest entry reached, not the sum', $g['passes'][0]['walked'] === 1950500 && $g['passes'][0]['delivered'] === 1500000 + 432703 + 450500);
$g = passesOf([row(100, 1500000, 0, true, 126000, 1950000),
               row(200, 1600000, 1500000, false, 20000, 1950000, null, 'Poll failed: MySQL server has gone away'),
               row(300, 1949000, 0, false, 150000, 1950000)]);
check('error: a failed poll ends the pass it continued — status error, counted, its coverage what it reached',
      count($g['passes']) === 2 && $g['passes'][0]['status'] === 'error' && $g['passes'][0]['failed'] === 1 && $g['passes'][0]['counted']
      && abs($g['passes'][0]['coverage'] - 82.05) < 0.01, json_encode($g['passes'][0]));
check('error: … and the next poll opens a fresh pass', $g['passes'][1]['polls'] === 1 && $g['passes'][1]['status'] === 'complete');
$g = passesOf([row(100, 1500000, 0, true, 126000, 1950000), row(200, 1949000, 0, false, 150000, 1950000)]);
check('abandoned: a pass left open by a fresh start is "abandoned", counted at what it reached',
      $g['passes'][0]['status'] === 'abandoned' && $g['passes'][0]['counted'] && abs($g['passes'][0]['coverage'] - 76.92) < 0.01, json_encode($g['passes'][0]));
$g = passesOf([row(100, 1668105, 1586043, false, 14000, 1668187)]);
check('began before: a continuation without its start is flagged and never counted',
      $g['passes'][0]['began_before'] && !$g['passes'][0]['counted'] && $g['passes'][0]['status'] === 'complete');
$g = passesOf([row(100, 1600000, 0, true, 126000, 1590000), row(200, 1550000, 1600000, false, 20000, 1549000)]);
check('shrank: a continuation that found nothing past the cursor completes the pass at 100 %',
      count($g['passes']) === 1 && $g['passes'][0]['status'] === 'complete' && $g['passes'][0]['coverage'] == 100.0, json_encode($g['passes']));
$g = passesOf([row(100, 1500000, 0, true, 126000, 1386870), row(200, 432703, 1500000, true, 60000, 1386870, 'Operation timed out'),
               row(300, 1387000, 1500000, false, 5000, 1386870)]);
check('old rows: the 1.29.0 cursor on a short download is read as the restart it was, inside the open pass',
      count($g['passes']) === 1 && $g['points'][1]['delivered'] === 432703 && $g['passes'][0]['coverage'] == 100.0, json_encode($g['passes']));
$g = passesOf([row(100, 1000, 0, false, 22, null)]);
check('no count: a pass with no tracker count has no coverage (null), not 0', $g['passes'][0]['coverage'] === null);

$g = passesOf([row(100, 1500000, 0, true, 126000, 1950000),
               row(200, 432703, 0, true, 60000, 1950000, 'the transfer ended early'),
               row(300, 1950500, 1500000, false, 40000, 1950400)]);
$q = $g['points'];
check('new ground: a short download inside an open pass walked 432 703 entries again and nothing new',
      $q[1]['new_from'] === 1500000 && $q[1]['new'] === 0 && $q[1]['again'] === 432703 && $q[1]['kept_new'] === 0, json_encode($q[1]));
check('new ground: … the poll that finished the pass is new from where the pass had got (1 500 000 → 1 950 500)',
      $q[2]['new_from'] === 1500000 && $q[2]['new'] === 450500 && $q[2]['again'] === 0, json_encode($q[2]));
check('new ground: … so the pass\'s ground is its walked (1 950 500), not the 2 383 203 its polls delivered between them',
      $g['passes'][0]['ground'] === 1950500 && $g['passes'][0]['walked'] === 1950500 && $g['passes'][0]['delivered'] === 2383203, json_encode($g['passes'][0]));
$g = passesOf([row(100, 400000, 0, true, 60000, 1000000), row(200, 600000, 0, true, 60000, 1000000, 'the transfer ended early', null, 300000),
               row(300, 1000000, 600000, false, 60000, 1000100)]);
$q = $g['points'];
check('new ground: a short download reaching past the pass (to 600 000 over 400 000) adds 200 000 and re-read 400 000',
      $q[1]['new_from'] === 400000 && $q[1]['new'] === 200000 && $q[1]['again'] === 400000, json_encode($q[1]));
check('new ground: … its kept share of the new ground is kept × new / delivered (300 000 × 1/3 = 100 000)', $q[1]['kept_new'] === 100000, json_encode($q[1]));
check('new ground: … and the pass\'s parts add up to the scrape it walked (1 000 000)', $g['passes'][0]['ground'] === 1000000
      && array_sum(array_column($q, 'new')) === 1000000);
$p94 = [[1788506973, 288392, 125593, 26360, 1449508], [1788509084, 48088, 20892, 5169, 1455921], [1788510894, 432812, 188274, 43680, 1446188],
        [1788512697, 48090, 20721, 5036, 1446028], [1788514501, 529109, 227933, 56643, 1447170], [1788516305, 192295, 83257, 18598, 1447258],
        [1788518121, 808436, 350252, 94665, 1447573], [1788519962, 240364, 103788, 22908, 1453042], [1788521766, 1018020, 444739, 95165, 1450994],
        [1788523610, 192275, 83552, 19042, 1455765], [1788525413, 48068, 20796, 5180, 1447632], [1788527213, 576811, 253467, 58427, 1461704],
        [1788529027, 144165, 63036, 16092, 1468323]];
$rows94 = array_map(static fn($r) => row($r[0], $r[1], 0, true, $r[3], $r[4], 'chunk hex-length char not a hex digit', null, $r[2]), $p94);
$rows94[] = row(1788530830, 1468888, 1018020, false, 49535, 1468935, null, null, 197960);
$g = passesOf($rows94);
$x = $g['passes'][0];
check('production 04.09: fourteen polls, one pass, complete at 100 %', count($g['passes']) === 1 && $x['polls'] === 14 && $x['coverage'] == 100.0);
check('production 04.09: what the polls delivered between them is the old spike (5 017 793)', $x['delivered'] === 5017793, (string)$x['delivered']);
check('production 04.09: the new ground is the scrape walked (1 468 888) — the stack cannot exceed it',
      $x['ground'] === 1468888 && $x['walked'] === 1468888 && array_sum(array_column($g['points'], 'new')) === 1468888, json_encode([$x['ground'], $x['walked']]));
check('production 04.09: eight of the short downloads added nothing (they re-read ground the pass had), five added what lay past it',
      count(array_filter($g['points'], static fn($p) => $p['kind'] === 'short' && $p['new'] === 0)) === 8
      && count(array_filter($g['points'], static fn($p) => $p['kind'] === 'short' && $p['new'] > 0)) === 5);
check('production 04.09: every part stands where the one before it stopped (no gap, no overlap)',
      (static function (array $pts): bool { $reach = 0; foreach ($pts as $p) { if ($p['new'] > 0 && $p['new_from'] !== $reach) return false; $reach = max($reach, $p['new_from'] + $p['new']); } return true; })($g['points']));
check('production 04.09: the kept share of the new ground is at most what was kept, and what the finishing poll kept is all new',
      $x['kept_new'] <= $x['kept'] && $g['points'][13]['kept_new'] === 197960 && $x['kept_new'] === 640436, json_encode([$x['kept_new'], $x['kept']]));
$g = passesOf([row(1788479770, 817099, 1003054, true, 65572, 1385091, 'chunk hex-length char not a hex digit: 0xffffffdf', null, 359103),
               row(1788481581, 432703, 1003054, true, 40288, 1385207, 'chunk hex-length char not a hex digit: 0xffffff90', null, 189434),
               row(1788486990, 1373465, 1003054, false, 37797, 1373558, null, null, 162693)]);
$q = $g['points'];
check('new ground: a resume at a cursor beyond the pass\'s reach stands at its own start (1 003 054), leaving the gap it did not walk',
      $q[2]['new_from'] === 1003054 && $q[2]['new'] === 370411 && $g['passes'][0]['ground'] === 817099 + 370411 && $g['passes'][0]['walked'] === 1373465,
      json_encode([$q[2], $g['passes'][0]['ground']]));
$g = passesOf([row(1788603759, 769163, 0, true, 63989, 1639043, 'chunk hex-length char not a hex digit: 0x68', null, 321788),
               row(1788605488, 310700, 769163, false, 1354, null, null, null, 0)]);
$q = $g['points'];
check('new ground: a resume on a scrape that shrank below the cursor adds nothing and re-reads nothing',
      $q[1]['new'] === 0 && $q[1]['again'] === 0 && $q[1]['new_from'] === 769163, json_encode($q[1]));
check('no count: production\'s NULL row (05.09 12:51) stays null, and its pass is measured against the count before it (1 639 043 → 46.93 %)',
      $q[1]['rows_total'] === null && $g['passes'][0]['rows_total'] === 1639043 && abs($g['passes'][0]['coverage'] - 46.93) < 0.01, json_encode($g['passes'][0]));
$g = passesOf([row(100, 1668105, 1586043, false, 14000, 1668187)]);
check('new ground: a continuation without its start stands at the cursor (1 586 043), not at 0', $g['points'][0]['new_from'] === 1586043
      && $g['points'][0]['new'] === 82062 && $g['passes'][0]['ground'] === 82062);

$db = getDb(); $cfg = getSettings($db); ensureSchema($db, $cfg);
$cfg = getSettings($db, true);
$T = 2000000000;
$fixtures = [
    row($T - 100000, 1500000, 0, false, 100000, null),
    row($T - 40000, 1640000, 0, false, 118000, 1640500),
    row($T - 36000, 1645000, 1000000, false, 60000, 1645100),
    row($T - 25800, 1586043, 0, true, 126000, 1656646),
    row($T - 21000, 1668105, 1586043, false, 14000, 1668187),
    row($T - 18000, 1679566, 0, false, 115000, 1679187),
    row($T - 14400, 1598549, 0, true, 126000, 1597619),
    row($T - 12600, 1600002, 1598549, false, 9000, 1599807),
    row($T - 9000, 432703, 0, true, 60000, 1650000, 'the transfer ended early'),
    row($T - 7200, 1650100, 432703, false, 90000, 1650050),
    row($T - 5400, 900000, 0, false, 50000, 1640000, null, 'Poll failed: MySQL server has gone away'),
    row($T - 3600, 1705602, 0, true, 127000, 1955285),
    row($T - 1800, 1955578, 1705602, false, 25000, 1955727),
    row($T - 300, 1421325, 0, true, 128016, 1946691),
];
$tsList = implode(',', array_map(static fn($r) => (int)$r['ts'], $fixtures));
$clash = (int)$db->query("SELECT COUNT(*) FROM index_polls WHERE ts BETWEEN " . ($T - 200000) . " AND " . ($T + 200000))->fetchColumn();
check('db: no row of the database sits in the fixtures\' time (2033)', $clash === 0, (string)$clash);
$before = $db->query("SELECT COUNT(*), COALESCE(SUM(ts), 0), COALESCE(SUM(entries), 0) FROM index_polls")->fetch(PDO::FETCH_NUM);
$ins = $db->prepare("INSERT INTO index_polls (ts, entries, skip_from, kept, bytes, ms, truncated, partial, removed_wl, removed_ban, rows_total, index_rows, error)
                     VALUES (?,?,?,?,?,?,?,?,?,?,?,?,?)");
try {
    if ($clash === 0) {
        foreach ($fixtures as $r) $ins->execute([$r['ts'], $r['entries'], $r['skip_from'], $r['kept'], $r['bytes'], $r['ms'], $r['truncated'],
                                                 $r['partial'], 0, 0, $r['rows_total'], $r['index_rows'], $r['error']]);
        $h = indexPollHistory($db, $cfg, '6h', $T);
        $s = $h['summary'];
        check('history: the 6-hour window holds its ten polls (the one before it is not a point)', count($h['points']) === 10 && $s['polls'] === 10,
              (string)count($h['points']));
        check('history: the first point continues a pass whose start is BEFORE the window — read back as `lead`',
              count($h['lead']) === 1 && $h['lead'][0]['ts'] === $T - 25800 && $h['points'][0]['pass'] === 0);
        check('history: … so that pass is whole: two polls, complete, 100 %, counted',
              $h['passes'][0]['polls'] === 2 && $h['passes'][0]['coverage'] == 100.0 && $h['passes'][0]['counted'] && !$h['passes'][0]['began_before'],
              json_encode($h['passes'][0]));
        check('history: seven passes — five complete, one ended by a failed poll, one in progress',
              count($h['passes']) === 7 && count(array_filter($h['passes'], static fn($x) => $x['status'] === 'complete')) === 5
              && count(array_filter($h['passes'], static fn($x) => $x['status'] === 'error')) === 1 && $s['in_progress'] !== null,
              json_encode(array_column($h['passes'], 'status')));
        check('history: the worst PASS is the failed one (54.88 %), not a continuing half', abs($s['min_coverage'] - 54.88) < 0.01, json_encode($s['min_coverage']));
        check('history: the average is over the six finished passes', $s['counted'] === 6 && abs($s['avg_coverage'] - 92.5) < 0.05, json_encode([$s['counted'], $s['avg_coverage']]));
        check('history: cuts (3 in the window), short downloads (1), failed polls (1) counted apart', $s['cut'] === 3 && $s['short'] === 1 && $s['failed'] === 1,
              json_encode([$s['cut'], $s['short'], $s['failed']]));
        check('history: the last pass is the one in progress, 1 421 325 walked so far', $s['last_pass']['status'] === 'in_progress' && $s['last_pass']['walked'] === 1421325);
        check('history: the estimate comes from the newest COMPLETE pass (1 955 578 in 152 s) against the newest count',
              $s['estimate'] !== null && $s['estimate']['rate'] === 12866 && $s['estimate']['scrape'] === 1946691 && $s['estimate']['needs'] === 152,
              json_encode($s['estimate']));
        check('history: at the budget in force (' . indexPollBudget($cfg) . ' s) that is ' . (int)ceil(152 / indexPollBudget($cfg)) . ' polls',
              $s['estimate']['polls'] === (int)ceil(152 / indexPollBudget($cfg)) && $s['budget'] === indexPollBudget($cfg) && $s['budget_max'] === IDX_POLL_BUDGET_MAX);
        check('history: some pass took one poll, so min_polls is 1 (the "every pass needed more" note stays away)', $s['min_polls'] === 1 && $s['max_polls'] === 2);
        check('recency: the reply says when its window ends, and "recent" is the last day of it', $h['now'] === $T && $s['recent_s'] === IDX_POLL_RECENT
              && IDX_POLL_RECENT === 86400);
        check('recency: the short download (2 h 30 min before the end) and the failed poll (1 h 30 min) are the newest, and recent',
              $s['short_last'] === $T - 9000 && $s['short_recent'] === 1 && $s['failed_last'] === $T - 5400 && $s['failed_recent'] === 1,
              json_encode([$s['short_last'], $s['short_recent'], $s['failed_last'], $s['failed_recent']]));
        check('recency: the worst pass (the failed one) says when it began, and that it is recent', $s['worst_ts'] === $T - 5400 && $s['worst_recent'] === true,
              json_encode([$s['worst_ts'], $s['worst_recent']]));
        check('new ground in the reply: every point carries new_from / new / again / kept_new, every pass its ground and kept_new',
              !array_filter($h['points'], static fn($p) => !isset($p['new_from'], $p['new'], $p['again'], $p['kept_new']))
              && !array_filter($h['passes'], static fn($x) => !isset($x['ground'], $x['kept_new'])));
        check('new ground in the reply: the look-back poll carries it too (the lower part of the first bar)', isset($h['lead'][0]['new']) && $h['lead'][0]['new'] === 1586043);
        $hw = indexPollHistory($db, $cfg, '7d', $T + 2 * 86400);
        $sw = $hw['summary'];
        check('recency: two days on, the week still counts them — and none of them is recent any more',
              $sw['short'] === 1 && $sw['short_last'] === $T - 9000 && $sw['short_recent'] === 0 && $sw['failed'] === 1 && $sw['failed_recent'] === 0
              && $sw['worst_ts'] === $T - 5400 && $sw['worst_recent'] === false,
              json_encode([$sw['short'], $sw['short_last'], $sw['short_recent'], $sw['failed_recent'], $sw['worst_ts'], $sw['worst_recent']]));
        $nullPt = array_values(array_filter($hw['points'], static fn($p) => $p['ts'] === $T - 100000));
        check('no count in the reply: the row without a tracker count arrives as null (a gap on the chart), never 0',
              count($nullPt) === 1 && $nullPt[0]['rows_total'] === null && str_contains(json_encode($nullPt[0]), '"rows_total":null'));
        $nullPass = $hw['passes'][$nullPt[0]['pass']] ?? null;
        check('no count in the reply: … its pass has no coverage and is left out of the average and the worst',
              $nullPass !== null && $nullPass['coverage'] === null && $sw['min_coverage'] !== null && abs($sw['min_coverage'] - 54.88) < 0.01);
        $h2 = indexPollHistory($db, $cfg, '6h', $T - 14900);
        check('history: a continuation whose start is gone reads nothing back and is flagged',
              count($h2['points']) === 4 && count($h2['lead']) === 0 && $h2['passes'][0]['began_before'] === true,
              json_encode(['points' => count($h2['points']), 'lead' => count($h2['lead']), 'passes' => $h2['passes']]));
        check('history: … and is not counted beside the two whole ones', count($h2['passes']) === 3 && $h2['passes'][0]['counted'] === false && $h2['summary']['counted'] === 2, json_encode($h2['summary']));
        $h4 = indexPollHistory($db, $cfg, '6h', $T + 12000);
        check('history: a window opening on a short download reads back only what kept a pass open (nothing here)',
              count($h4['lead']) === 0 && $h4['points'][0]['kind'] === 'short', json_encode(['lead' => count($h4['lead']), 'first' => $h4['points'][0]['kind'] ?? null]));
        check('history: … the short download starts its pass, the next poll completes it at 100 %',
              $h4['passes'][0]['polls'] === 2 && $h4['passes'][0]['status'] === 'complete' && $h4['passes'][0]['short'] === 1
              && $h4['passes'][0]['coverage'] == 100.0 && $h4['summary']['short'] === 1, json_encode($h4['passes']));
        $h3 = indexPollHistory($db, $cfg, '24h', $T - 6000);
        check('history: nothing after the window\'s end is in it', max(array_column($h3['points'], 'ts')) <= $T - 6000 && count($h3['points']) === 9,
              (string)count($h3['points']));
        check('history: an unknown range reads as 24h', indexPollHistory($db, $cfg, 'nonsense', $T)['range'] === '24h');
        check('history: "all" reaches back the whole retention', indexPollHistory($db, $cfg, 'all', $T)['from'] === $T - max(1, min(3650, (int)($cfg['index_poll_keep_days'] ?? 90))) * 86400);
        $ep = (string)file_get_contents($root . '/api/admin/index_polls.php');
        check('endpoint: api/admin/index_polls.php answers with indexPollHistory()', str_contains($ep, 'indexPollHistory($db, $cfg,') && !str_contains($ep, 'SELECT'));
    }
} finally {
    $db->exec("DELETE FROM index_polls WHERE ts IN ($tsList)");
    $after = $db->query("SELECT COUNT(*), COALESCE(SUM(ts), 0), COALESCE(SUM(entries), 0) FROM index_polls")->fetch(PDO::FETCH_NUM);
    check('db: the table is exactly as it was (rows, their times, their entries)', $after == $before, json_encode([$before, $after]));
}

check('budget: the default is 45 s', indexPollBudget([]) === 45);
check('budget: the ceiling is 300 (was 120)', IDX_POLL_BUDGET_MAX === 300 && indexPollBudget(['index_poll_budget' => '300']) === 300
      && indexPollBudget(['index_poll_budget' => '301']) === 300 && indexPollBudget(['index_poll_budget' => '99999']) === 300);
check('budget: 121–300 is kept as asked', indexPollBudget(['index_poll_budget' => '121']) === 121 && indexPollBudget(['index_poll_budget' => '240']) === 240);
check('budget: the floor is 5', IDX_POLL_BUDGET_MIN === 5 && indexPollBudget(['index_poll_budget' => '4']) === 5 && indexPollBudget(['index_poll_budget' => '-10']) === 5);
check('budget: nothing, 0 and garbage fall back to 45', indexPollBudget(['index_poll_budget' => '0']) === 45 && indexPollBudget(['index_poll_budget' => 'abc']) === 45
      && indexPollBudget(['index_poll_budget' => '']) === 45);
$idx = (string)file_get_contents($root . '/includes/index/poll.php');
check('budget: the download keeps its own ceiling, min(90, …)', str_contains($idx, 'indexFetchFullScrape(indexSourceUrl($cfg), min(90, max(5, indexPollBudget($cfg))), $tmpDir)'));

$pass = ['status' => 'complete', 'began_before' => false, 'walked' => 1955578, 'seconds' => 152.0, 'ms' => 152000, 'first_ts' => 1, 'polls' => 2];
$e = indexPollEstimate($pass, 1955727, 120);
check('estimate: 1 955 578 walked in 152 s = 12 866 entries/s', $e['rate'] === 12866, json_encode($e));
check('estimate: the scrape of 1 955 727 needs about 153 s — at 120 s that is 2 polls', $e['needs'] === 153 && $e['polls'] === 2, json_encode($e));
check('estimate: at 300 s one poll walks it', indexPollEstimate($pass, 1955727, 300)['polls'] === 1);
check('estimate: at 45 s it takes 4', indexPollEstimate($pass, 1955727, 45)['polls'] === 4);
check('estimate: without a count, the pass\'s own length is the scrape', indexPollEstimate($pass, null, 300)['scrape'] === 1955578);
check('estimate: none from a pass in progress, one that began before, or none at all',
      indexPollEstimate(['status' => 'in_progress'] + $pass, 1, 120) === null && indexPollEstimate(['began_before' => true] + $pass, 1, 120) === null
      && indexPollEstimate(null, 1955727, 120) === null);
check('estimate: none from a pass with no time or nothing walked',
      indexPollEstimate(['ms' => 0, 'seconds' => 0] + $pass, 1, 120) === null && indexPollEstimate(['walked' => 0] + $pass, 1, 120) === null);
check('estimate: the Settings line is drawn under the field, and the script redoes its last clause',
      str_contains(testSettingsPage('section-index'), 'id="idx-budget-estimate"')
      && str_contains((string)file_get_contents($root . '/assets/js/admin-settings.js'), "document.getElementById('idx-budget-estimate')"));

$en = langLoad('en'); $pl = langLoad('pl');
$cut = ['js.coverage.all_truncated_alert', 'js.coverage.arrived_truncated', 'js.coverage.truncated_note', 'js.index.truncated_resumes', 'js.index.truncated_suffix'];
foreach ($cut as $k) {
    check("words: $k says cut / continues and never truncated (EN)", isset($en[$k]) && preg_match('/\bcut\b|continu/i', $en[$k]) && stripos($en[$k], 'truncat') === false, $en[$k] ?? 'missing');
    check("words: $k — przycięte / kontynuuje, never obcięte / ucięte (PL)", isset($pl[$k]) && preg_match('/przycię|kontynu/iu', $pl[$k])
          && !preg_match('/obci[ęe]t|uci[ęe]t/iu', $pl[$k]), $pl[$k] ?? 'missing');
}
check('words: the one-poll line says exactly what the brief asked', ($en['js.index.truncated_resumes'] ?? '') === 'cut by the time budget — the next poll continues where this one stopped');
check('words: a continuing poll\'s tooltip reads "continues the previous poll from entry … — together …"',
      __('js.coverage.tip_resume', ['from' => '1 586 043', 'pct' => '100 %']) === 'continues the previous poll from entry 1 586 043 — together 100 %',
      __('js.coverage.tip_resume', ['from' => '1 586 043', 'pct' => '100 %']));
check('words: … and in Polish', langFor('pl', 'js.coverage.tip_resume', ['from' => '1 586 043', 'pct' => '100 %']) === 'kontynuuje poprzednie odpytanie od wpisu 1 586 043 — razem 100 %');
foreach (['js.coverage.ended_early', 'js.coverage.legend_short', 'js.index.ended_early_badge', 'js.index.partial_fetch'] as $k) {
    check("words: a short download keeps its own words — $k", stripos($en[$k] ?? '', 'ended early') !== false && str_contains($pl[$k] ?? '', 'urwa')
          && stripos($en[$k] ?? '', 'cut') === false, ($en[$k] ?? 'missing') . ' / ' . ($pl[$k] ?? 'missing'));
}
$coverageEn = array_filter($en, static fn($v, $k) => str_starts_with($k, 'js.coverage.'), ARRAY_FILTER_USE_BOTH);
check('words: no line of the coverage card says "truncated" any more', !array_filter($coverageEn, static fn($v) => stripos($v, 'truncat') !== false),
      implode(' | ', array_keys(array_filter($coverageEn, static fn($v) => stripos($v, 'truncat') !== false))));
check('words: the per-poll figures are gone (worst poll, polls in window, series)', !isset($en['js.coverage.worst_poll']) && !isset($en['js.coverage.polls_in_window'])
      && !isset($en['js.coverage.series_delivered']) && isset($en['js.coverage.worst_pass']) && isset($en['js.coverage.passes_in_window']));
check('words: the budget hint names its range', (bool)preg_match('/\b5\b.*\b300\b/', __('settings.index_poll_budget_hint', ['min' => 5, 'max' => 300])));
check('words: the intro counts per pass (EN / PL)', str_contains($en['a.index.cov_intro'] ?? '', 'pass') && str_contains($pl['a.index.cov_intro'] ?? '', 'przebieg')
      && stripos($en['a.index.cov_intro'] ?? '', 'truncated') === false);
foreach (['assets/js/admin-index-coverage.js', 'assets/js/admin-index.js', 'assets/js/admin-settings.js'] as $f) {
    $js = (string)file_get_contents($root . '/' . $f);
    preg_match_all("/t\\('((?:js)\\.[a-z_]+\\.[a-z0-9_.]+)'/", $js, $mm);
    $asked = array_filter(array_unique($mm[1]), static fn($k) => !str_ends_with($k, '_') && !str_ends_with($k, '.'));
    $missing = array_values(array_filter($asked, static fn($k) => !isset($en[$k]) || !isset($pl[$k])));
    check("words: every key $f asks for exists in both languages", $missing === [], implode(', ', $missing));
}
foreach (['pass_complete', 'pass_in_progress', 'pass_error', 'pass_abandoned', 'pass_began_before', 'legend_start', 'legend_resume',
          'legend_short', 'legend_error', 'legend_kept', 'legend_tracker', 'legend_progress'] as $k) {
    check("words: js.coverage.$k (built from a prefix) exists", isset($en['js.coverage.' . $k], $pl['js.coverage.' . $k]));
}
foreach (['complete', 'in_progress', 'error', 'abandoned'] as $st) {
    check("words: every pass status the server can send ($st) has words", isset($en['js.coverage.pass_' . $st]) && str_contains((string)file_get_contents($root . '/includes/index/history.php'), "'" . $st . "'"));
}
check('words: a recent short download is a warning that says how long ago, and "if it keeps happening" (EN / PL)',
      str_contains($en['js.coverage.ended_early_alert'] ?? '', ':ago ago') && str_contains($en['js.coverage.ended_early_alert'] ?? '', 'If it keeps happening')
      && str_contains($pl['js.coverage.ended_early_alert'] ?? '', ':ago temu') && str_contains($pl['js.coverage.ended_early_alert'] ?? '', 'Jeśli to się powtarza'));
check('words: an old one gives its date and "none since", and no "if it keeps happening" (EN / PL)',
      str_contains($en['js.coverage.ended_early_old_alert'] ?? '', 'the last on :when — none since') && stripos($en['js.coverage.ended_early_old_alert'] ?? '', 'keeps happening') === false
      && str_contains($pl['js.coverage.ended_early_old_alert'] ?? '', 'od tamtej pory żadnego') && !str_contains($pl['js.coverage.ended_early_old_alert'] ?? '', 'powtarza'));
check('words: under the tiles, "the last … ago" and "the last on … — none since" (EN / PL)',
      __('js.coverage.last_old', ['when' => '05.09 12:22']) === 'the last on 05.09 12:22 — none since'
      && langFor('pl', 'js.coverage.last_old', ['when' => '05.09 12:22']) === 'ostatnie 05.09 12:22 — od tamtej pory żadnego'
      && __('js.coverage.last_ago', ['ago' => '2 h 5 min']) === 'the last 2 h 5 min ago' && langFor('pl', 'js.coverage.last_ago', ['ago' => '2 h 5 min']) === 'ostatnie 2 h 5 min temu');
check('words: a re-read poll says "read again from the start: N entries, M of them new" (or none)',
      __('js.coverage.tip_again', ['n' => '432,703', 'm' => '47,907']) === 'read again from the start: 432,703 entries, 47,907 of them new'
      && str_contains($en['js.coverage.tip_again_none'] ?? '', 'none of them new') && str_contains($pl['js.coverage.tip_again'] ?? '', 'ponownie od początku')
      && str_contains($pl['js.coverage.tip_again_none'] ?? '', 'żadnego nowego'));
foreach (['span_hours', 'span_day', 'span_two_days', 'span_week', 'legend_bucket', 'legend_worst', 'bucket_passes', 'chart_aria_buckets', 'worst_when'] as $k) {
    check("words: js.coverage.$k (1.72.1) exists in both languages", isset($en['js.coverage.' . $k], $pl['js.coverage.' . $k]));
}

finish();
