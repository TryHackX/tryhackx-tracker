<?php
require_once __DIR__ . '/_lib.php';
$root = dirname(__DIR__);
require_once $root . '/includes/retention.php';

$db = getDb(); $cfg = getSettings($db); ensureSchema($db, $cfg);
$cfg = getSettings($db, true);
$NOW = 1790000000;

$files = [__DIR__ . '/../config/rate_limits.json', __DIR__ . '/../config/login_attempts.json'];
$saved = [];
foreach ($files as $f) $saved[$f] = is_file($f) ? file_get_contents($f) : null;
$restore = function () use ($saved) {
    foreach ($saved as $f => $body) {
        if ($body === null) @unlink($f); else file_put_contents($f, $body);
    }
};

try {
    $rl = $files[0];
    $P = 'rttest_' . getmypid() . '_';
    $aStale = $P . 'appeal'; $aLive = $P . 'idxsearch'; $aGone = $P . 'forgotten';
    $map = rateLimitReadJson($rl, false)['data'];
    $map[$aStale . '|*'] = ['aaaa0001', $NOW - 100];
    $map[$aLive . '|*'] = ['aaaa0002', $NOW - 100];
    $map[$P . 'nofile|*'] = ['aaaa0004', $NOW - 7200];
    $map[$P . 'nofile_new|*'] = ['aaaa0005', $NOW - 60];
    $map[$P . 'oldshape|203.0.113.7'] = [$NOW - 7200, $NOW - 5000];
    rateLimitWrite($rl, $map);
    rateLimitEnsureDir();
    rateLimitWrite(rateLimitFile($aStale), ['a' => $aStale, 'g' => 'aaaa0001', 'h' => ['203.0.113.7' => [$NOW - 7200, $NOW - 5000]]]);
    rateLimitWrite(rateLimitFile($aLive), ['a' => $aLive, 'g' => 'aaaa0002',
        'h' => ['198.51.100.0/24' => [$NOW - 4000, $NOW - 120, $NOW - 5], '192.0.2.1' => [$NOW - 30]]]);
    rateLimitWrite(rateLimitFile($aGone), ['a' => $aGone, 'g' => 'aaaa0003', 'h' => ['192.0.2.2' => [$NOW - 10]]]);
    $badOld = rateLimitFile($P . 'x') . '.bad.20260101-000000';
    $badNew = rateLimitFile($P . 'x') . '.bad.20260920-000000';
    $tmpOld = rateLimitFile($P . 'y') . '.tmp.12345';
    foreach ([$badOld => $NOW - 8 * 86400, $badNew => $NOW - 86400, $tmpOld => $NOW - 7200] as $f => $mt) { file_put_contents($f, 'x'); touch($f, $mt); }
    $dropped = rateLimitPrune($NOW);
    $after = rateLimitReadJson($rl, false)['data'];
    check('the limits: every hit older than the longest window goes — an action nobody called again, the old map\'s address keys,
           and a file of a generation its line no longer names (6 of this run\'s own)', $dropped >= 6, (string)$dropped);
    check('… a file left with nothing goes, and so does one of a forgotten generation', !is_file(rateLimitFile($aStale)) && !is_file(rateLimitFile($aGone)));
    check('… the live hits stay', rateLimitHits($aLive) === ['198.51.100.0/24' => [$NOW - 120, $NOW - 5], '192.0.2.1' => [$NOW - 30]],
          json_encode(rateLimitHits($aLive)));
    check('… in the reset switch, the old shape\'s address key goes, as does the line of an action with no file for an hour',
          !isset($after[$P . 'oldshape|203.0.113.7']) && !isset($after[$P . 'nofile|*']), json_encode(array_keys($after)));
    check('… but not a line minted a minute ago (a request may be writing its first hit)', isset($after[$P . 'nofile_new|*']) && isset($after[$aLive . '|*']));
    check('… a set-aside file goes after a week, not before; a stale temporary file goes', !is_file($badOld) && is_file($badNew) && !is_file($tmpOld));
    @unlink($badNew);
    touch(rateLimitFile($aStale) . '.lock', $NOW - 7200);
    check('… and a pass with nothing left to drop drops nothing', rateLimitPrune($NOW) === 0);
    check('… while the lock of a file gone for an hour goes with it', !is_file(rateLimitFile($aStale) . '.lock'));
    foreach ([$aStale, $aLive, $aGone, $P . 'nofile', $P . 'nofile_new'] as $a) { rateLimitForget($a); @unlink(rateLimitFile($a) . '.lock'); }
    check('the longest window is an hour', RATE_LIMIT_KEEP_SECONDS === 3600);
    $daily = RATE_LIMIT_DAY_ACTIONS[0];
    rateLimitAllow($daily, 'u1', 5, 86400);
    rateLimitPrune(time() + 7200);
    $kept = count(rateLimitHits($daily)['u1'] ?? []);
    rateLimitPrune(time() + 90000);
    check('… but what is counted by the day is kept for a day', $kept === 1 && !isset(rateLimitHits($daily)['u1']), (string)$kept);
    $longer = []; $calls = 0;
    $paths = [$root . '/index.php', $root . '/api.php'];
    foreach (['api', 'includes', 'templates', 'tools'] as $dir) {
        foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root . '/' . $dir)) as $f) {
            if ($f->isFile() && $f->getExtension() === 'php') $paths[] = $f->getPathname();
        }
    }
    foreach ($paths as $path) {
        $tok = @token_get_all((string)file_get_contents($path));
        $cnt = count($tok);
        for ($i = 0; $i < $cnt; $i++) {
            if (!is_array($tok[$i]) || $tok[$i][0] !== T_STRING || !in_array($tok[$i][1], ['rateLimitAllow', 'rateLimitPeek'], true)) continue;
            $p = $i - 1;
            while ($p >= 0 && is_array($tok[$p]) && $tok[$p][0] === T_WHITESPACE) $p--;
            if ($p >= 0 && is_array($tok[$p]) && $tok[$p][0] === T_FUNCTION) continue;
            $j = $i + 1;
            while ($j < $cnt && is_array($tok[$j]) && $tok[$j][0] === T_WHITESPACE) $j++;
            if (($tok[$j] ?? null) !== '(') continue;
            $depth = 0; $args = [''];
            for ($j++; $j < $cnt; $j++) {
                $t = $tok[$j];
                $s = is_array($t) ? $t[1] : $t;
                if ($s === '(' || $s === '[') $depth++;
                if ($s === ')' || $s === ']') { if ($depth === 0) break; $depth--; }
                if ($s === ',' && $depth === 0) { $args[] = ''; continue; }
                $args[count($args) - 1] .= $s;
            }
            $calls++;
            $win = isset($args[3]) ? trim($args[3]) : '3600';
            if (!preg_match('/^\d+$/', $win)) $longer[] = basename($path) . ': a window that is not a number (' . $win . ')';
            elseif ((int)$win > (in_array(trim($args[0], " '"), RATE_LIMIT_DAY_ACTIONS, true) ? 86400 : RATE_LIMIT_KEEP_SECONDS)) $longer[] = basename($path) . ': ' . $win;
        }
    }
    check('the code\'s limiter calls were found', $calls > 40, (string)$calls);
    check('no caller passes a window longer than the prune keeps', $longer === [], implode(' ; ', $longer));

    $la = $files[1];
    $win = loginLockWindowSec($cfg);
    file_put_contents($la, json_encode([
        '203.0.113.9'  => [$NOW - $win - 60, $NOW - $win - 1],
        '198.51.100.4' => [$NOW - $win - 10, $NOW - 30],
    ]));
    $d = loginAttemptsPrune($cfg, $NOW);
    $after = json_decode((string)file_get_contents($la), true);
    check('the panel\'s failed sign-ins: every address\'s old failures go, not only the one failing now', $d === 3, (string)$d);
    check('… an address left with none is gone', !isset($after['203.0.113.9']), json_encode($after));
    check('… a failure inside the lockout window stays', ($after['198.51.100.4'] ?? null) === [$NOW - 30], json_encode($after));
    check('… nothing more to do the second time', loginAttemptsPrune($cfg, $NOW) === 0);
    check('… and a missing file is not an error', (function () use ($la, $cfg, $NOW) { @unlink($la); return loginAttemptsPrune($cfg, $NOW) === 0 && !is_file($la); })());

    $db->exec("DELETE FROM api_bans WHERE reason = 'retention_test'");
    $ins = $db->prepare("INSERT INTO api_bans (ip, ip_bucket, reason, detail, created_at, expires_at)
                         VALUES (?, ?, 'retention_test', ?, FROM_UNIXTIME(?), FROM_UNIXTIME(?))");
    $ins->execute(['192.0.2.10', '192.0.2.10', 'expired 100 days ago', $NOW - 130 * 86400, $NOW - 100 * 86400]);
    $ins->execute(['192.0.2.11', '192.0.2.11', 'expired 10 days ago', $NOW - 40 * 86400, $NOW - 10 * 86400]);
    $ins->execute(['192.0.2.12', '192.0.2.12', 'still active', $NOW - 86400, $NOW + 29 * 86400]);
    $gone = apiBansPrune($db, $NOW);
    $left = $db->query("SELECT detail FROM api_bans WHERE reason = 'retention_test' ORDER BY id")->fetchAll(PDO::FETCH_COLUMN);
    check('API bans: a row that ran out more than ' . API_BAN_KEEP_DAYS . ' days ago goes', $gone >= 1 && !in_array('expired 100 days ago', $left, true),
          $gone . ' ' . json_encode($left));
    check('… one that ran out ten days ago is kept, as is an active one', $left === ['expired 10 days ago', 'still active'], json_encode($left));
    check('… in every tracker mode: whitelistJanitor() no longer holds it (it ran in whitelist mode, one request in fifty)',
          !str_contains((string)file_get_contents($root . '/includes/whitelist.php'), 'DELETE FROM api_bans'));
    $db->exec("DELETE FROM api_bans WHERE reason = 'retention_test'");

    $db->exec("DELETE FROM auth_handoffs WHERE created_ip = '192.0.2.99'");
    $tk = $db->prepare("INSERT INTO auth_handoffs (token_hash, user_id, client_id, direction, expires_at, used_at, created_ip)
                        VALUES (?, 0, 0, 'in', FROM_UNIXTIME(?), FROM_UNIXTIME(?), '192.0.2.99')");
    $tk->execute([hash('sha256', 'rt-expired'), $NOW - 7200, null]);
    $tk->execute([hash('sha256', 'rt-spent'), $NOW + 60, $NOW - 7200]);
    $tk->execute([hash('sha256', 'rt-live'), $NOW + 60, null]);
    $rt = retentionTick($db, $cfg, $NOW);
    $live = $db->query("SELECT token_hash FROM auth_handoffs WHERE created_ip = '192.0.2.99'")->fetchAll(PDO::FETCH_COLUMN);
    check('the bridge\'s tickets: expired and spent ones go through the janitor\'s step', $live === [hash('sha256', 'rt-live')], json_encode($live));
    check('… which reports each step', isset($rt['api_bans'], $rt['bridge_tickets'], $rt['login_attempts'], $rt['rate_limits'])
          && $rt['bridge_tickets'] >= 2 && $rt['errors'] === [], json_encode($rt));
    $db->exec("DELETE FROM auth_handoffs WHERE created_ip = '192.0.2.99'");

    $ids = [];
    foreach (['rt_ann', 'rt_bob', 'rt_eve'] as $n) $ids[$n] = (int)(userCreate($db, $cfg, $n, '', 'Retention-9x!', '127.0.0.1')['user']['id'] ?? 0);
    [$ann, $bob, $eve] = array_values($ids);
    $talk = function (int $x, int $y, array $words) use ($db): array {
        $db->prepare("INSERT INTO message_threads (u_low, u_high, last_message_at) VALUES (?, ?, NOW())")->execute([min($x, $y), max($x, $y)]);
        $thread = (int)$db->lastInsertId();
        $made = [];
        foreach ($words as $w) {
            $db->prepare("INSERT INTO user_messages (thread_id, sender_id, body, created_at) VALUES (?, ?, ?, NOW())")->execute([$thread, $x, $w]);
            $made[] = (int)$db->lastInsertId();
        }
        return [$thread, $made];
    };
    $cleared = fn(int $thread, int $low, int $high) => $db->prepare("UPDATE message_threads SET u_low_cleared_id = ?, u_high_cleared_id = ? WHERE id = ?")->execute([$low, $high, $thread]);
    $left = fn(int $thread) => array_map('intval', $db->query("SELECT id FROM user_messages WHERE thread_id = $thread ORDER BY id")->fetchAll(PDO::FETCH_COLUMN));
    $report = function (int $message, ?int $context, int $thread, string $status, ?string $handled) use ($db, $ann, $bob): void {
        $db->prepare("INSERT INTO message_reports (message_id, context_id, thread_id, reporter_id, reported_user_id, reason, status, handled_at, created_at) VALUES (?, ?, ?, ?, ?, 'x', ?, ?, NOW())")
           ->execute([$message, $context, $thread, $bob, $ann, $status, $handled]);
        $db->exec("UPDATE user_messages SET reported = 1 WHERE id = $message");
    };
    $ago = fn(int $days) => date('Y-m-d H:i:s', $NOW - $days * 86400);
    [$one, $m1] = $talk($ann, $eve, ['a', 'b', 'c']);
    [$two, $m2] = $talk($ann, $bob, ['a', 'b', 'c', 'd', 'e', 'f']);
    $cleared($one, $m1[2], 0);
    $report($m2[1], $m2[0], $two, 'open', null);
    $report($m2[3], $m2[2], $two, 'closed', $ago(200));
    $report($m2[5], $m2[4], $two, 'closed', $ago(100));
    $cfgPm = ['pm_report_keep_days' => '0'] + $cfg;
    $rt = retentionTick($db, $cfgPm, $NOW);
    check('messages: a conversation one side has deleted stays for the other', $left($one) === $m1 && $rt['errors'] === [], json_encode([$left($one), $rt]));
    check('… and closed reports stay for good when the setting says so', (int)$db->query("SELECT COUNT(*) FROM message_reports WHERE thread_id = $two")->fetchColumn() === 3);
    $cleared($one, $m1[2], $m1[1]);
    $cleared($two, $m2[5], $m2[5]);
    $rt = retentionTick($db, $cfg, $NOW);
    check('… once both have, what both deleted goes and a later message stays', $left($one) === [$m1[2]], json_encode($left($one)));
    check('… a report closed longer ago than the setting goes, its messages with it; one open or closed later keeps the message and the one before',
          $left($two) === [$m2[0], $m2[1], $m2[4], $m2[5]] && (int)$db->query("SELECT COUNT(*) FROM message_reports WHERE thread_id = $two")->fetchColumn() === 2, json_encode([$left($two), $m2, $rt]));
    $db->exec("UPDATE message_reports SET status = 'closed', handled_at = '" . $ago(200) . "' WHERE thread_id = $two");
    $cleared($one, $m1[2], $m1[2]);
    retentionTick($db, $cfg, $NOW);
    check('… and in the end nothing is left of either', $left($one) === [] && $left($two) === [], json_encode([$left($one), $left($two)]));

    $db->exec("DELETE FROM wl_content_edits");
    $edit = function (string $status, ?string $note, int $days) use ($db, $ago): int {
        $db->prepare("INSERT INTO wl_content_edits (info_hash, description, status, note, ip, reviewed_at, created_at) VALUES (?, 'x', ?, ?, '192.0.2.50', ?, NOW())")
           ->execute([str_repeat('e', 40), $status, $note, $status === 'pending' ? null : $ago($days)]);
        return (int)$db->lastInsertId();
    };
    $edits = ['pending' => $edit('pending', null, 0), 'fresh' => $edit('applied', null, 20), 'month' => $edit('applied', null, 40), 'old' => $edit('applied', null, 200),
              'forum' => $edit('rejected', FORUM_DESC_SUPERSEDED, 200), 'declined' => $edit('rejected', 'no', 200), 'archive' => $edit('rejected', CONTENT_ARCHIVE_NOTE, 200)];
    retentionTick($db, $cfg, $NOW);
    $ips = $db->query("SELECT id, ip FROM wl_content_edits")->fetchAll(PDO::FETCH_KEY_PAIR);
    check('proposals: the address goes 30 days after the decision, not before it', $ips[$edits['pending']] !== '' && $ips[$edits['fresh']] !== '' && $ips[$edits['month']] === '' && $ips[$edits['declined']] === '', json_encode($ips));
    check('… after 180 days those that became the description or gave way to the forum\'s go, and what somebody still reads stays',
          !isset($ips[$edits['old']]) && !isset($ips[$edits['forum']]) && isset($ips[$edits['declined']], $ips[$edits['archive']], $ips[$edits['month']]), json_encode([$edits, $ips]));
    $db->exec("DELETE FROM wl_content_edits");
    foreach ($ids as $id) userDeleteCascade($db, $id, $cfg);

    $jan = (string)file_get_contents($root . '/tools/janitor.php');
    check('tools/janitor.php loads the step and runs it', str_contains($jan, '$rt = retentionTick($db, $cfg);'));
    check('… outside any tracker-mode condition', !preg_match('/if\s*\(\s*trackerMode[^\n]*\n[^\n]*retentionTick/', $jan));
    $db->beginTransaction();
    try {
        $ins->execute(['192.0.2.20', '192.0.2.20', 'bound 1', $NOW - 200 * 86400, $NOW - 150 * 86400]);
        $ins->execute(['192.0.2.21', '192.0.2.21', 'bound 2', $NOW - 200 * 86400, $NOW - 150 * 86400]);
        $ins->execute(['192.0.2.22', '192.0.2.22', 'bound 3', $NOW - 200 * 86400, $NOW - 150 * 86400]);
        $bansOne = apiBansPrune($db, $NOW, 1);
        foreach (['rt-b1', 'rt-b2', 'rt-b3'] as $t) $tk->execute([hash('sha256', $t), $NOW - 7200, null]);
        $ticketsOne = authHandoffPrune($db, $NOW, 1);
    } finally {
        $db->rollBack();
    }
    check('the table prunes are bounded: a limit of one takes one row of the three it would take (bans, tickets)',
          $bansOne === 1 && $ticketsOne === 1, json_encode([$bansOne, $ticketsOne]));
    check('the files are rewritten under their own locks',
          (bool)preg_match('/function rateLimitPrune.*?flock\(\$lockH, LOCK_EX\)/s', (string)file_get_contents($root . '/includes/ratelimit.php'))
          && (bool)preg_match('/function loginAttemptsPrune.*?loginAttemptsUpdate\(/s', (string)file_get_contents($root . '/includes/auth.php')));
} finally {
    $restore();
    $db->exec("DELETE FROM api_bans WHERE reason = 'retention_test'");
    $db->exec("DELETE FROM auth_handoffs WHERE created_ip = '192.0.2.99'");
}
$same = true;
foreach ($saved as $f => $body) $same = $same && ($body === null ? !is_file($f) : file_get_contents($f) === $body);
check('the two config files are back exactly as they were', $same);

finish();
