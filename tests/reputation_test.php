<?php
require_once __DIR__ . '/_lib.php';
$root = dirname(__DIR__);

langInit([], 'en');

check('ratings are off by default', !repEnabled([]));
check('the default is signed-in accounts only, not anonymous',
      repWhoCanVote([]) === 'users');
check('an unknown value falls back to the safe one', repWhoCanVote(['rep_who_can_vote' => 'x']) === 'users');
check('an anonymous vote is worth less than an account by default',
      repAnonWeight([]) < 100 && repAnonWeight([]) > 0, (string)repAnonWeight([]));
check('a score is not shown from a single vote', repMinVotes([]) > 1, (string)repMinVotes([]));

$wl = (string)file_get_contents($root . '/includes/accesslist.php');
check('the accesslist skips rows that failed to prove themselves, and serves the ones still proving',
      str_contains($wl, "probe_status IN ('none','probing','passed')"));
check("… and 'none' is in that list, so switching the check on never unpublishes anything",
      str_contains($wl, "'none','probing','passed'"));

$pr = (string)file_get_contents($root . '/includes/wlprobe.php');
check('the probe reuses the metadata queue rather than adding a second one',
      str_contains($pr, 'meta_priority = 10') && !str_contains($pr, 'CREATE TABLE'));
check('the probe tick refuses to run outside the CLI',
      preg_match('/function wlProbeTick.*?PHP_SAPI !== .cli.*?return \$out;/s', $pr) === 1);

$mt = (string)file_get_contents($root . '/includes/wlmaint.php');
check('marking is the default, not deleting', wlMaintDeadAction([]) === 'mark');
check('the dead rule is off until a number of days is set', wlMaintDeadDays([]) === 0);
check('refreshing is off until an interval is set', wlMaintRefreshHours([]) === 0);
check('the panel can say how many rows a rule would match before it is switched on',
      str_contains($mt, 'function wlMaintDeadCount'));
check('both passes refuse to run outside the CLI',
      substr_count($mt, "PHP_SAPI !== 'cli'") >= 3);

check('the probe batch defaults to the worker concurrency',
      wlProbeMaxPerSubmit(['meta_worker_concurrency' => '12']) === 12);
check('… and never exceeds it, however the setting is written',
      wlProbeMaxPerSubmit(['meta_worker_concurrency' => '4', 'wl_probe_max_batch' => '64']) === 4);
require_once $root . '/includes/settings_registry.php';
$workerSrc = (string)file_get_contents($root . '/worker/worker.py');
$panelMax  = settingLimits('meta_worker_concurrency')[1];
$workerMax = preg_match('/^CONCURRENCY_MAX\s*=\s*(\d+)/m', $workerSrc, $wm) ? (int)$wm[1] : 0;
check('the worker states one too, as a named constant', $workerMax > 0, 'found ' . $workerMax);
check('and the two agree — a panel offering more than the worker accepts is how 32 became 4',
      $panelMax === $workerMax, "panel=$panelMax worker=$workerMax");

$db = null;
try { $db = getDb(); } catch (\Throwable $e) { $db = null; }
if ($db === null) {
    skip('the one-vote-per-identity rule, against the real schema', 'no database on this machine');
} else {
    try {
        $cfg = getSettings($db);
        $idx = [];
        foreach ($db->query("SHOW INDEX FROM hash_votes") as $r) {
            $idx[$r['Key_name']][(int)$r['Seq_in_index']] = $r['Column_name'];
            $idx[$r['Key_name']]['unique'] = ((int)$r['Non_unique'] === 0);
        }
        $uq = $idx['uq_vote_once'] ?? null;
        check('there is a UNIQUE key across (hash, voter type, voter key)',
              is_array($uq) && !empty($uq['unique'])
              && ($uq[1] ?? '') === 'info_hash' && ($uq[2] ?? '') === 'voter_type'
              && ($uq[3] ?? '') === 'voter_key', json_encode($uq));

        $hash = str_repeat('e', 40);
        $db->prepare("DELETE FROM hash_votes WHERE info_hash = ?")->execute([$hash]);
        $ins = "INSERT INTO hash_votes (info_hash, voter_type, voter_key, vote, weight)
                     VALUES (?, 'ip', '203.0.113.9', ?, 100)
                ON DUPLICATE KEY UPDATE vote = VALUES(vote)";
        $db->prepare($ins)->execute([$hash, 1]);
        $db->prepare($ins)->execute([$hash, -1]);
        $st = $db->prepare("SELECT COUNT(*) c, MIN(vote) v FROM hash_votes WHERE info_hash = ?");
        $st->execute([$hash]);
        $r = $st->fetch();
        check('voting twice leaves one row, and it is the later opinion',
              (int)$r['c'] === 1 && (int)$r['v'] === -1, json_encode($r));

        $db->prepare("INSERT INTO hash_votes (info_hash, voter_type, voter_key, vote, weight)
                      VALUES (?, 'user', '7', 1, 100)")->execute([$hash]);
        $st->execute([$hash]);
        check('a different identity does get its own vote', (int)$st->fetch()['c'] === 2);

        $off = repCastVote($db, ['rep_enabled' => '0'] + $cfg, $hash, 1);
        $st->execute([$hash]);
        check('while ratings are off a vote is refused and goes nowhere', ($off['error'] ?? '') === __('api.rep.disabled') && (int)$st->fetch()['c'] === 2, json_encode($off));

        repRecount($db, $hash);
        $rep = repFor($db, ['rep_min_votes' => '1'], $hash);
        check('the totals come back as up/down counts', $rep['up'] === 1 && $rep['down'] === 1, json_encode($rep));
        check('… and a score is computed from them', $rep['percent'] !== null, json_encode($rep));

        $repLow = repFor($db, ['rep_min_votes' => '10'], $hash);
        check('below the threshold there is no percentage at all, rather than a misleading one',
              $repLow['percent'] === null && $repLow['total'] === 2, json_encode($repLow));

        $starHash = str_repeat('f', 40);
        $db->prepare("DELETE FROM hash_votes WHERE info_hash = ?")->execute([$starHash]);
        $ins = $db->prepare("INSERT INTO hash_votes (info_hash, voter_type, voter_key, vote, scale, weight)
                             VALUES (?, 'user', ?, ?, 'stars', ?)");
        foreach ([[1, 10], [2, 8], [3, 7]] as [$who, $v]) $ins->execute([$starHash, (string)$who, $v, 100]);
        $starCfg = ['rep_enabled' => '1', 'rep_mode' => 'stars', 'rep_min_votes' => '1'];
        $r = repFor($db, $starCfg, $starHash);
        check('stars: the average is a half-star value, not rounded to a whole one',
              $r['mode'] === 'stars' && $r['stars'] !== null && abs($r['stars'] - 4.2) < 0.06, json_encode($r));
        check('stars: the count is reported alongside it', $r['total'] === 3, json_encode($r));
        check('stars: below the threshold there is no average at all',
              repFor($db, ['rep_mode' => 'stars', 'rep_min_votes' => '10'], $starHash)['stars'] === null);

        $db->prepare("INSERT INTO whitelist (info_hash, name, source) VALUES (?, 'Rated in stars', 'admin')")->execute([$starHash]);
        repRecount($db, $starHash, $starCfg);
        $row = $db->prepare("SELECT votes_count, score_x100 FROM whitelist WHERE info_hash = ?");
        $row->execute([$starHash]);
        $stored = $row->fetch();
        check('stars: the row keeps the count and the average in hundredths', (int)$stored['votes_count'] === 3 && abs((int)$stored['score_x100'] - 420) <= 6, json_encode($stored));
        $db->prepare("DELETE FROM whitelist WHERE info_hash = ?")->execute([$starHash]);

        $mixHash = str_repeat('a', 39) . 'b';
        $db->prepare("DELETE FROM hash_votes WHERE info_hash = ?")->execute([$mixHash]);
        $db->prepare("INSERT INTO hash_votes (info_hash, voter_type, voter_key, vote, scale, weight) VALUES (?, 'user', '11', -1, 'thumbs', 100), (?, 'user', '12', 1, 'thumbs', 100)")
           ->execute([$mixHash, $mixHash]);
        $thumbs = repFor($db, ['rep_enabled' => '1', 'rep_mode' => 'thumbs', 'rep_min_votes' => '1'], $mixHash);
        check('thumbs: a down-vote no longer overflows the weighted sum',
              $thumbs['percent'] === 50 && $thumbs['total'] === 2, json_encode($thumbs));
        $db->prepare("DELETE FROM hash_votes WHERE info_hash IN (?, ?)")->execute([$starHash, $mixHash]);

        $two = sha1('two scales');
        $db->prepare("INSERT INTO whitelist (info_hash, name, source) VALUES (?, 'Two scales', 'admin')")->execute([$two]);
        $put = $db->prepare("INSERT INTO hash_votes (info_hash, voter_type, voter_key, vote, scale, weight) VALUES (?, 'user', ?, ?, ?, 100)");
        foreach ([['21', 1, 'thumbs'], ['22', -1, 'thumbs'], ['23', 10, 'stars']] as $vote) $put->execute([$two, ...$vote]);
        setSettings($db, ['rep_mode' => 'thumbs']);
        $tallies = [];
        foreach (['stars', 'thumbs'] as $mode) {
            testRoute('admin/save_settings', ['panel' => true, 'body' => ['rep_mode' => $mode]]);
            $tallies[$mode] = array_map('intval', $db->query("SELECT votes_count, score_x100 FROM whitelist WHERE info_hash = '$two'")->fetch(PDO::FETCH_NUM));
        }
        check('after a change of the mode every torrent is counted again, each vote only in the scale it was given in', $tallies['stars'][0] === 1 && $tallies['stars'][1] >= 450 && $tallies['thumbs'] === [2, 5000], json_encode($tallies));

        repClear($db, $cfg, $hash);
        $st->execute([$hash]);
        check('clearing a hash removes every vote on it', (int)$st->fetch()['c'] === 0);
    } catch (\Throwable $e) {
        check('the checks on the database went to their end', false, $e->getMessage());
    }
}

$src = (string)file_get_contents($root . '/includes/reputation.php');
$rh = (string)file_get_contents($root . '/api/rate_hash.php');
$ii = (string)file_get_contents($root . '/api/index_info.php');
check('taking a vote back counts again in the site\'s mode', preg_match('/function repRemoveVote.*?repRecount\(\$db, \$hash, \$cfg\);/s', $src) === 1);
$rcParams = (new ReflectionFunction('repClear'))->getParameters();
check('repClear() takes $cfg — required, so it cannot be left out again — and recounts with it (it recounted without)',
      count($rcParams) === 3 && $rcParams[1]->getName() === 'cfg' && (string)$rcParams[1]->getType() === 'array' && !$rcParams[1]->isOptional()
      && preg_match('/function repClear\(PDO \$db, array \$cfg, string \$hash\): int \{.*?repRecount\(\$db, \$hash, \$cfg\);/s', $src) === 1);
check('rate_hash: the operation is named — vote (the default, the old shape) or remove — and anything else is a 400',
      str_contains($rh, "\$op = \$input['op'] ?? 'vote';") && str_contains($rh, "in_array(\$op, ['vote', 'remove'], true)")
      && str_contains($rh, "jsonResponse(['error' => __('api.rep.unknown_op')], 400);"));
check('… a removal meets the CAPTCHA and pays its points exactly as a vote does: both come before the branch',
      preg_match('/antispamCheck\(\$db, \$cfg, .vote.,.*?addCaptchaPoints\(\$cfg, .vote.\);\s*if \(\$op === .remove.\) \{\s*\$r = repRemoveVote\(\$db, \$cfg, \$hash\);/s', $rh) === 1
      && !str_contains($rh, 'isCaptchaRequired($cfg'));
check('the Info panel and a vote\'s answer ask without spending (only the two actions pay for themselves)',
      !str_contains($ii . $rh, 'repVoteRefusal($db, $cfg, true') && substr_count($src, 'repVoteRefusal($db, $cfg, true') === 2);

if ($db === null) {
    skip('taking a vote back against the real schema', 'no database on this machine');
} else {
    $cfg = getSettings($db);
    $GLOBALS['db'] = $db;
    $T = str_repeat('c7c7', 10);
    $S = str_repeat('c6c6', 10);
    $repTestIps = ['198.51.100.71', '198.51.100.72', '198.51.100.73', '198.51.100.74', '2001:db8:71:1::/64', '2001:db8:71:2::/64'];
    $repTestUsers = [];
    $repClean = function () use ($db, $T, $S, $root, $repTestIps, &$repTestUsers): void {
        foreach ($db->query("SELECT id FROM users WHERE username LIKE 'reptest\\_%'")->fetchAll(PDO::FETCH_COLUMN) as $id) {
            $repTestUsers[] = (int)$id;
            userDeleteCascade($db, (int)$id);
        }
        $db->exec("DELETE FROM user_groups WHERE slug LIKE 'reptest\\_%'");
        $db->prepare("DELETE FROM hash_votes WHERE info_hash IN (?, ?)")->execute([$T, $S]);
        $db->prepare("DELETE FROM index_hashes WHERE info_hash IN (?, ?)")->execute([$T, $S]);
        $mine = array_merge(array_map(fn($ip) => 'ip:' . $ip, $repTestIps), array_map(fn($id) => 'user:' . $id, array_unique($repTestUsers)));
        rateLimitForget('repvote', fn(string $s): bool => in_array($s, $mine, true));
    };
    $repClean();
    register_shutdown_function($repClean);
    try {
        $base = array_merge($cfg, ['rep_enabled' => '1', 'rep_who_can_vote' => 'all', 'rep_min_votes' => '1', 'rep_rate_per_hour' => '1000',
                                   'rep_anon_weight' => '25', 'users_enabled' => '1', 'users_require_email_verify' => '0',
                                   'trusted_proxy_ips' => '', 'client_ip_header' => '']);
        $cT = array_merge($base, ['rep_mode' => 'thumbs']);
        $cS = array_merge($base, ['rep_mode' => 'stars']);
        [$aT, $aS] = [$cT, $cS];
        $guestHad = (string)$db->query("SELECT permissions FROM user_groups WHERE slug = 'guest'")->fetchColumn();
        $guestGets = $db->prepare("UPDATE user_groups SET permissions = ? WHERE slug = 'guest'");
        $guestGets->execute([json_encode(['rating.vote' => true, 'index.browse' => true] + (array)json_decode($guestHad, true))]);
        userPermissionsForget();
        register_shutdown_function(static fn() => $guestGets->execute([$guestHad]));
        $GLOBALS['cfg'] = $cT;
        $db->prepare("INSERT INTO index_hashes (info_hash, name, first_seen, last_seen) VALUES (?, 'reptest thumbs', '2026-09-01 00:00:00', '2026-09-01 00:00:00'),
                                                                                         (?, 'reptest stars', '2026-09-01 00:00:00', '2026-09-01 00:00:00')")->execute([$T, $S]);
        $db->prepare("INSERT INTO user_groups (slug, name, description, color, priority, is_default, is_system, permissions) VALUES ('reptest_v', 'reptest_v', '', '', 2, 0, 0, ?)")
           ->execute([json_encode(['rating.vote' => true, 'index.browse' => true])]);
        $gid = (int)$db->lastInsertId();
        $mk = function (string $name) use ($db, $cT, $gid): int {
            $r = userCreate($db, $cT, $name, $name . '@example.org', 'Kwiat-Lampa-7!', '127.0.0.1');
            $id = (int)($r['user']['id'] ?? 0);
            $db->prepare("UPDATE users SET email_verified = 1, status = 'active' WHERE id = ?")->execute([$id]);
            $db->prepare("DELETE FROM user_group_members WHERE user_id = ?")->execute([$id]);
            userGrantGroup($db, $id, $gid, null, 'test', 'reputation_test', false, '2000-01-01 00:00:00');
            userPermissionsForget($id);
            return $id;
        };
        $A = $mk('reptest_a'); $B = $mk('reptest_b');
        $as = function (?int $uid, string $ip) use ($db): void {
            $GLOBALS['__current_user_loaded'] = true;
            $GLOBALS['__current_user_cache'] = $uid ? userFindById($db, $uid) : null;
            $_SERVER['REMOTE_ADDR'] = $ip;
        };
        $rows = function (string $h) use ($db): array {
            $st = $db->prepare("SELECT voter_type, voter_key, vote FROM hash_votes WHERE info_hash = ?");
            $st->execute([$h]);
            $out = array_map(fn($r) => $r['voter_type'] . ':' . $r['voter_key'] . '=' . $r['vote'], $st->fetchAll(PDO::FETCH_ASSOC));
            sort($out, SORT_STRING);
            return $out;
        };
        $srt = function (array $x): array { sort($x, SORT_STRING); return $x; };
        $cat = function (string $h) use ($db): array {
            $st = $db->prepare("SELECT votes_up, votes_down, votes_count, score_x100 FROM index_hashes WHERE info_hash = ?");
            $st->execute([$h]);
            return array_map('intval', $st->fetch(PDO::FETCH_ASSOC) ?: []);
        };
        [$ip1, $ip2, $ip3, $ip4] = ['198.51.100.71', '198.51.100.72', '198.51.100.73', '198.51.100.74'];

        $as($A, $ip1); $r1 = repCastVote($db, $cT, $T, 1);
        $as($B, $ip2); $r2 = repCastVote($db, $cT, $T, -1);
        $as(null, $ip1); $r3 = repCastVote($db, $aT, $T, 1);
        $as(null, '2001:db8:71:1::5'); $r4 = repCastVote($db, $aT, $T, -1);
        check('thumbs: two accounts and two addresses (one of them the first account\'s own) each have a vote',
              !empty($r1['success']) && !empty($r2['success']) && !empty($r3['success']) && !empty($r4['success'])
              && $rows($T) === $srt(['ip:198.51.100.71=1', 'ip:2001:db8:71:1::/64=-1', 'user:' . $A . '=1', 'user:' . $B . '=-1']),
              json_encode([$rows($T), $r1['error'] ?? null, $r3['error'] ?? null]));
        $as(null, $ip1); $x = repRemoveVote($db, $aT, $T);
        check('an address takes back its own vote — and never the vote of an account cast from that same address',
              !empty($x['success']) && $x['removed'] === true
              && $rows($T) === $srt(['ip:2001:db8:71:1::/64=-1', 'user:' . $A . '=1', 'user:' . $B . '=-1']), json_encode([$x, $rows($T)]));
        check('… counted again: 1 up, 2 down, and the weighted score (an account 100, an address 25) 100 / 225',
              $cat($T) === ['votes_up' => 1, 'votes_down' => 2, 'votes_count' => 3, 'score_x100' => 4444], json_encode($cat($T)));
        $as($A, $ip1); $x = repRemoveVote($db, $cT, $T);
        check('an account takes back its own vote: its row goes, every other voter\'s stays',
              !empty($x['success']) && $x['removed'] === true && repMyVote($db, $cT, $T) === 0
              && $rows($T) === $srt(['ip:2001:db8:71:1::/64=-1', 'user:' . $B . '=-1']) && $x['total'] === 2 && $x['up'] === 0 && $x['down'] === 2,
              json_encode([$x, $rows($T)]));
        check('… and the catalogue row says so at once (0 up, 2 down)', $cat($T) === ['votes_up' => 0, 'votes_down' => 2, 'votes_count' => 2, 'score_x100' => 0], json_encode($cat($T)));
        $x = repRemoveVote($db, $cT, $T);
        check('taking back a vote that is not there: success, removed false, nothing else touched (idempotent)',
              !empty($x['success']) && $x['removed'] === false && $rows($T) === $srt(['ip:2001:db8:71:1::/64=-1', 'user:' . $B . '=-1']), json_encode($x));
        $as(null, '2001:db8:71:2::5'); $x = repRemoveVote($db, $aT, $T);
        check('an address in another /64 is another voter: nothing to take back',
              !empty($x['success']) && $x['removed'] === false && count($rows($T)) === 2, json_encode($x));
        $as(null, '2001:db8:71:1::99'); $x = repRemoveVote($db, $aT, $T);
        check('… an address in the SAME /64 is the same voter (one customer, one vote), and takes it back',
              !empty($x['success']) && $x['removed'] === true && $rows($T) === ['user:' . $B . '=-1'], json_encode([$x, $rows($T)]));

        $as($A, $ip1); repCastVote($db, $cT, $T, 1);
        $gates = [
            'ratings off'                          => [repCastVote($db, array_merge($cT, ['rep_enabled' => '0']), $T, -1), __('api.rep.disabled')],
            'read-only (who may vote: nobody)'     => [repCastVote($db, array_merge($cT, ['rep_who_can_vote' => 'off']), $T, -1), __('api.rep.read_only')],
        ];
        $as(null, $ip1);
        $gates['a visitor where only accounts vote'] = [repCastVote($db, array_merge($cT, ['rep_who_can_vote' => 'users']), $T, -1), __('api.rep.sign_in')];
        $db->prepare("UPDATE user_groups SET permissions = ? WHERE id = ?")->execute([json_encode(['index.view' => true]), $gid]);
        userPermissionsForget($A);
        check('a group changed in the same request is what the account may do next: userPermissionsForget() forgets a bare-id memo',
              userEffectivePermissions($db, $A, $cT) === ['index.view' => true] && !userIdHasPermission($db, $cT, $A, 'rating.vote'),
              json_encode(userEffectivePermissions($db, $A, $cT)));
        $as($A, $ip1);
        $gates['an account whose groups do not grant rating.vote'] = [repCastVote($db, $cT, $T, -1), __('api.rep.no_access_account')];
        $own = repRemoveVote($db, array_merge($cT, ['rep_who_can_vote' => 'off']), $T);
        check('one\'s own vote is taken back without the right and while nobody may vote, but not while ratings are off',
              !empty($own['success']) && $own['removed'] === true && !in_array('user:' . $A . '=1', $rows($T), true) && (repRemoveVote($db, array_merge($cT, ['rep_enabled' => '0']), $T)['error'] ?? '') === __('api.rep.disabled'), json_encode($own));
        $db->prepare("UPDATE user_groups SET permissions = ? WHERE id = ?")->execute([json_encode(['rating.vote' => true, 'index.browse' => true]), $gid]);
        userPermissionsForget($A);
        $bad = array_filter($gates, fn($g) => ($g[0]['error'] ?? '') !== $g[1] || !empty($g[0]['success']));
        check('a vote is refused — ' . implode(', ', array_keys($gates)) . ' — each in its own words', !$bad, json_encode(array_map(fn($g) => $g[0], $bad)));

        $as($A, $ip1); repCastVote($db, $cS, $S, 10);
        $as($B, $ip2); repCastVote($db, $cS, $S, 6);
        $as(null, $ip3); repCastVote($db, $aS, $S, 2);
        check('stars: three ratings — 5, 3 and 1 (an address, weight 25) — and the catalogue\'s weighted mean 1650 / 225 / 2',
              $cat($S) === ['votes_up' => 3, 'votes_down' => 0, 'votes_count' => 3, 'score_x100' => 367], json_encode($cat($S)));
        $as($A, $ip1); $x = repRemoveVote($db, $cS, $S);
        check('stars: taking one back recounts in STARS — 650 / 125 / 2 = 2.60 — where a recount without the mode read the rest as thumbs and wrote 0',
              !empty($x['success']) && $x['removed'] === true && $x['mode'] === 'stars' && abs(((float)$x['stars']) - 2.6) < 0.001
              && $cat($S) === ['votes_up' => 2, 'votes_down' => 0, 'votes_count' => 2, 'score_x100' => 260], json_encode([$x, $cat($S)]));
        check('… and it was only that account\'s rating', $rows($S) === $srt(['ip:198.51.100.73=2', 'user:' . $B . '=6']) && repMyVote($db, $cS, $S) === 0, json_encode($rows($S)));
        repRecount($db, $S, $cT);
        $asThumbs = $cat($S);
        repRecount($db, $S, $cS);
        check('(the proof the mode matters: the same rows recounted as thumbs give another score)',
              $asThumbs['score_x100'] !== 260 && $cat($S)['score_x100'] === 260, json_encode($asThumbs));

        $n2 = repClear($db, $cS, $S);
        check('repClear() with $cfg: every vote on the hash gone, the catalogue at zero', $n2 === 2 && $rows($S) === []
              && $cat($S) === ['votes_up' => 0, 'votes_down' => 0, 'votes_count' => 0, 'score_x100' => 0], json_encode([$n2, $cat($S)]));

        $c3 = array_merge($aT, ['rep_rate_per_hour' => '3']);
        $as(null, $ip4);
        $looks = [];
        for ($i = 0; $i < 10; $i++) $looks[] = repVoteRefusal($db, $c3);
        $rl = rateLimitHits('repvote');
        check('ten looks at whether a visitor may vote (the Info panel asks twice an opening) spend nothing',
              $looks === array_fill(0, 10, null) && empty($rl['ip:' . $ip4]), json_encode($rl['ip:' . $ip4] ?? null));
        $acts = [repCastVote($db, $c3, $T, 1), repRemoveVote($db, $c3, $T), repCastVote($db, $c3, $T, -1)];
        $fourth = repRemoveVote($db, $c3, $T);
        check('three actions spend the three an hour allows — a vote, taking it back, a vote — and the fourth is refused',
              !empty($acts[0]['success']) && !empty($acts[1]['success']) && !empty($acts[2]['success'])
              && ($fourth['error'] ?? '') === __('api.rep.rate_limited'), json_encode([$acts, $fourth]));
        check('… the refused removal left the vote where it was, and now the buttons are refused too (a look sees the spent budget)',
              in_array('ip:' . $ip4 . '=-1', $rows($T), true) && repVoteRefusal($db, $c3) === __('api.rep.rate_limited'), json_encode($rows($T)));
    } catch (\Throwable $e) {
        check('taking a vote back against the real schema ran to the end', false, $e->getMessage() . ' @ ' . basename($e->getFile()) . ':' . $e->getLine());
    }
}

if ($db === null) {
    skip('rate_hash as requests', 'no database on this machine');
} else {
    $reqCfg = ['rep_enabled' => '1', 'rep_mode' => 'thumbs', 'rep_who_can_vote' => 'users', 'rep_min_votes' => '1', 'rep_rate_per_hour' => '1000',
               'users_enabled' => '1', 'users_require_email_verify' => '0', 'recaptcha_enabled' => '0', 'captcha_pts_vote' => '3',
               'trusted_proxy_ips' => '', 'client_ip_header' => ''];
    $post = static function (array $body, ?int $uid) use ($reqCfg): array {
        $r = testRoute('rate_hash', ['as' => $uid, 'method' => 'POST', 'body' => $body, 'session' => ['csrf_token' => 'rep-child-token'], 'cfg' => $reqCfg, 'ip' => '198.51.100.71']);
        return testFields($r) + ['__pts' => (int)($r['session']['captcha_points'] ?? 0)];
    };
    try {
        $T = str_repeat('c7c7', 10);
        $A = (int)$db->query("SELECT id FROM users WHERE username = 'reptest_a'")->fetchColumn();
        $B = (int)$db->query("SELECT id FROM users WHERE username = 'reptest_b'")->fetchColumn();
        $votesOf = function (int $uid) use ($db, $T): array {
            $st = $db->prepare("SELECT vote FROM hash_votes WHERE info_hash = ? AND voter_type = 'user' AND voter_key = ?");
            $st->execute([$T, (string)$uid]);
            return array_map('intval', $st->fetchAll(PDO::FETCH_COLUMN));
        };
        if ($A <= 0 || $B <= 0) throw new RuntimeException('the accounts of section 8 are missing');
        $db->prepare("DELETE FROM hash_votes WHERE info_hash = ? AND voter_type = 'user' AND voter_key = ?")->execute([$T, (string)$A]);
        $j = $post(['hash' => $T, 'vote' => 1, 'csrf_token' => 'rep-child-token'], $A);
        check('POST rate_hash {hash, vote} — the old shape, no op — still casts: my_vote 1', !empty($j['success']) && ($j['my_vote'] ?? null) === 1 && $votesOf($A) === [1], json_encode($j));
        $votePts = $j['__pts'];
        $j = $post(['hash' => $T, 'op' => 'remove', 'csrf_token' => 'rep-child-token'], $A);
        check('POST rate_hash {hash, op: remove}: removed, my_vote 0, the rating without it', !empty($j['success']) && ($j['removed'] ?? null) === true
              && ($j['my_vote'] ?? null) === 0 && $votesOf($A) === [] && isset($j['rating']['total']), json_encode($j));
        check('… and it paid the CAPTCHA points a vote pays (captcha_pts_vote 3, both)', $votePts === 3 && $j['__pts'] === 3, json_encode([$votePts, $j['__pts']]));
        $j = $post(['hash' => $T, 'op' => 'remove', 'csrf_token' => 'rep-child-token'], $A);
        check('… asked again: success, removed false — an explicit operation, not a toggle', !empty($j['success']) && ($j['removed'] ?? null) === false && $votesOf($A) === [], json_encode($j));
        $j = $post(['hash' => $T, 'op' => 'vote', 'vote' => -1, 'csrf_token' => 'rep-child-token'], $A);
        check('POST {op: vote, vote: -1} casts', !empty($j['success']) && ($j['my_vote'] ?? null) === -1 && $votesOf($A) === [-1], json_encode($j));
        $j = $post(['hash' => $T, 'op' => 'remove', 'csrf_token' => 'not-the-token'], $A);
        check('never without the session\'s token: 403 in the dictionary\'s words, and the vote stays', ($j['error'] ?? '') === __('api.csrf.invalid') && $votesOf($A) === [-1], json_encode($j));
        $j = $post(['hash' => $T, 'op' => 'remove'], $A);
        check('… nor with no token at all', ($j['error'] ?? '') === __('api.csrf.invalid') && $votesOf($A) === [-1], json_encode($j));
        $j = $post(['hash' => $T, 'op' => 'toggle', 'csrf_token' => 'rep-child-token'], $A);
        check('an operation that is neither: 400, "Unknown operation", nothing changed', ($j['error'] ?? '') === __('api.rep.unknown_op') && $votesOf($A) === [-1], json_encode($j));
        $j = $post(['hash' => $T, 'op' => 'vote', 'vote' => 1, 'csrf_token' => 'rep-child-token'], null);
        check('signed out, where only accounts vote: "Sign in to rate."', ($j['error'] ?? '') === __('api.rep.sign_in') && $votesOf($A) === [-1], json_encode($j));
        $bBefore = $votesOf($B);
        $j = $post(['hash' => $T, 'op' => 'remove', 'csrf_token' => 'rep-child-token'], $A);
        check('an account\'s removal over the wire takes its own vote and leaves the other account\'s',
              !empty($j['success']) && ($j['removed'] ?? null) === true && $votesOf($A) === [] && $votesOf($B) === $bBefore && $bBefore === [-1], json_encode([$j, $bBefore]));
    } catch (\Throwable $e) {
        check('rate_hash as requests ran to the end', false, $e->getMessage());
    }
}

foreach (['facts', 'tags', 'thumbs'] as $f) require_once $root . "/includes/$f.php";
$cfgT = ['rep_enabled' => '1', 'rep_mode' => 'thumbs', 'rep_min_votes' => '3', 'rep_chip' => '1'];
$cfgS = ['rep_mode' => 'stars'] + $cfgT;
check('the rating chip: thumbs as a share, stars as a number, nothing under the threshold or with the switch off',
      repChipFrom($cfgT, 5, 8000) === ['mode' => 'thumbs', 'pct' => 80, 'total' => 5]
      && repChipFrom($cfgS, 4, 420) === ['mode' => 'stars', 'stars' => 4.2, 'total' => 4]
      && repChipFrom($cfgT, 2, 9000) === null && !repChipOn(['rep_chip' => '0'] + $cfgT) && !repChipOn(['rep_enabled' => '0'] + $cfgT));
$rated = sha1('rated');
$db->prepare("INSERT INTO whitelist (info_hash, name, source, created_at, votes_count, score_x100) VALUES (?, 'Rated', 'admin', NOW(), 6, 7500)")->execute([$rated]);
$chips = repChipsFor($db, $cfgT, [$rated, str_repeat('0', 40)]);
check('… read for a page of hashes at once', ($chips[$rated] ?? null) === ['mode' => 'thumbs', 'pct' => 75, 'total' => 6] && count($chips) === 1, json_encode($chips));
$rows = factsListAttach($db, $cfgT + $cfg, [['info_hash' => $rated, 'name' => 'Rated']]);
check('… and put on list rows (favourites, lists, uploads)', ($rows[0]['rep']['pct'] ?? null) === 75, json_encode($rows));

finish();
