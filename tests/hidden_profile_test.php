<?php
require_once __DIR__ . '/_lib.php';

$db = getDb(); $cfg = getSettings($db); ensureSchema($db, $cfg); $cfg = getSettings($db, true);
$cfgOn = array_merge($cfg, ['users_enabled' => '1', 'users_require_email_verify' => '0', 'profiles_enabled' => '1', 'pm_enabled' => '1',
                            'friends_enabled' => '1', 'pm_who' => 'all', 'pm_live_seconds' => '5', 'pm_typing_enabled' => '1',
                            'antispam_enabled' => '0']);
$GLOBALS['db'] = $db; $GLOBALS['cfg'] = $cfgOn;
langInit([], 'en');

$clean = function () use ($db): void {
    foreach ($db->query("SELECT id FROM users WHERE username LIKE 'hpt\\_%'")->fetchAll(PDO::FETCH_COLUMN) as $id) userDeleteCascade($db, (int)$id);
    $db->exec("DELETE FROM user_groups WHERE slug LIKE 'hpt\\_%'");
};
$clean();
register_shutdown_function(function () use ($clean) { $clean(); });

$db->prepare("INSERT INTO user_groups (slug, name, description, color, priority, is_default, is_system, permissions) VALUES ('hpt_member', 'hpt_member', '', '', 2, 0, 0, ?)")
   ->execute([json_encode(array_fill_keys(['pm.send', 'friends.use', 'favourites.view_others', 'index.view', 'index.browse'], true))]);
$gid = (int)$db->lastInsertId();
$account = function (string $name) use ($db, $cfgOn, $gid): int {
    $r = userCreate($db, $cfgOn, $name, '', 'Kwiat-Lampa-7!', '127.0.0.1');
    $id = (int)($r['user']['id'] ?? 0);
    $db->prepare("UPDATE users SET status = 'active' WHERE id = ?")->execute([$id]);
    $db->prepare("DELETE FROM user_group_members WHERE user_id = ?")->execute([$id]);
    userGrantGroup($db, $id, $gid, null, 'test', 'hidden_profile_test', false, '2000-01-01 00:00:00');
    return $id;
};
$X = $account('hpt_reader');
$Hd = $account('hpt_hider');
$Y = $account('hpt_other');
check('fixtures: three accounts', $X > 0 && $Hd > 0 && $Y > 0);
$say = function (int $from, int $to, string $body) use ($db): void {
    $t = pmThreadFor($db, $from, $to);
    $db->prepare("INSERT INTO user_messages (thread_id, sender_id, body, body_format) VALUES (?, ?, ?, 'bbcode')")->execute([(int)$t['id'], $from, $body]);
    $db->prepare("UPDATE message_threads SET last_message_at = NOW() WHERE id = ?")->execute([(int)$t['id']]);
};
$say($X, $Hd, 'HPT hello from X');
$say($Hd, $X, 'HPT reply from H, my plans for Friday');
$say($Y, $X, 'HPT a line from Y, Friday too');
foreach ([$Hd, $Y] as $f) $db->prepare("INSERT INTO user_friends (user_id, friend_id, status, accepted_at) VALUES (?, ?, 'accepted', NOW())")->execute([$X, $f]);
$db->prepare("UPDATE message_threads SET last_message_at = NOW() + INTERVAL 1 HOUR WHERE id = ?")->execute([(int)pmThreadFor($db, $X, $Hd)['id']]);
$threadsOf = fn(string $view = 'inbox'): array => array_map(fn($r) => (int)$r['other_id'], pmListThreads($db, $X, $view));

check('before any block: both conversations in X\'s inbox, both unread lines counted, both friends\' lines',
      count($threadsOf()) === 2 && pmUnreadCount($db, $X) === 2 && pmUnreadCountFriends($db, $X) === 2 && count(pmDeepSearchIds($db, $X, 'inbox', 'Friday')) === 2);
$db->prepare("INSERT INTO user_blocks (user_id, blocked_id, hide_profile) VALUES (?, ?, 0)")->execute([$Hd, $X]);
check('a block WITHOUT hide_profile hides nothing: the conversation is still X\'s', in_array($Hd, $threadsOf(), true) && pmUnreadCount($db, $X) === 2);
$stampBefore = pmInboxStamp($db, $X);
$db->prepare("UPDATE user_blocks SET hide_profile = 1 WHERE user_id = ? AND blocked_id = ?")->execute([$Hd, $X]);
$db->prepare("DELETE FROM user_friends WHERE (user_id = ? AND friend_id = ?) OR (user_id = ? AND friend_id = ?)")->execute([$X, $Hd, $Hd, $X]);
$db->prepare("INSERT INTO user_friends (user_id, friend_id, status, accepted_at) VALUES (?, ?, 'accepted', NOW())")->execute([$X, $Hd]);

check('hidden a moment ago: what H wrote is still X\'s to read', in_array($Hd, $threadsOf(), true) && pmUnreadCount($db, $X) === 2);
$db->prepare("UPDATE user_messages SET read_at = NOW() - INTERVAL 31 DAY WHERE sender_id = ?")->execute([$Hd]);
check('hidden: the conversation is not in X\'s inbox; the other one is', $threadsOf() === [$Y], json_encode($threadsOf()));
check('… nor in its search ("Friday" is in both)', count($ids = pmDeepSearchIds($db, $X, 'inbox', 'Friday')) === 1
      && $ids === [(int)pmThreadFor($db, $X, $Y)['id']], json_encode($ids));
check('… nor in the unread count, nor the friends\' count', pmUnreadCount($db, $X) === 1 && pmUnreadCountFriends($db, $X) === 1,
      json_encode([pmUnreadCount($db, $X), pmUnreadCountFriends($db, $X)]));
$box = pmBoxCounts($db, $X);
check('… nor in the tabs\' numbers (inbox 1, its unread 1 — the badge, explained)', $box['inbox'] === 1 && $box['unread_inbox'] === 1, json_encode($box));
check('… and its newest line is no reason to redraw the list (the stamp is the other conversation\'s)', pmInboxStamp($db, $X) < $stampBefore,
      pmInboxStamp($db, $X) . ' vs ' . $stampBefore);
check('… while H, who hid, still has the conversation', in_array($X, array_map(fn($r) => (int)$r['other_id'], pmListThreads($db, $Hd, 'inbox')), true));
$db->prepare("DELETE FROM user_friends WHERE user_id = ? AND friend_id = ?")->execute([$X, $Hd]);

$ask = static function (string $method, string $endpoint, array $get = [], array $post = [], string $page = '') use ($cfgOn, $X): array {
    $r = testRoute($endpoint, ['method' => $method, 'get' => $get + ($page === '' ? [] : ['action' => 'u']), 'page' => $page, 'session' => ['user_id' => $X, 'user_login_time' => time(), 'csrf_token' => 'hpt-token'], 'ip' => '127.0.0.74',
        'cfg' => array_intersect_key($cfgOn, array_flip(['users_enabled', 'users_require_email_verify', 'profiles_enabled', 'pm_enabled', 'friends_enabled', 'pm_who', 'pm_live_seconds', 'pm_typing_enabled', 'antispam_enabled']))]
        + ($method === 'POST' ? ['body' => $post] : []));
    return ['status' => $r['code'], 'json' => $r['json'], 'raw' => $r['text'], 'err' => (string)$r['fatal']];
};
$three = function (callable $askOne): array {
    return ['hidden' => $askOne('hpt_hider'), 'nobody' => $askOne('hpt_nobody_here'), 'other' => $askOne('hpt_other')];
};
$r = $three(fn($w) => $ask('GET', 'user_messages', ['with' => $w]));
check('`with=`: 404 for the hidden profile and for a name nobody has, 200 for the other (as since 1.45.0)',
      $r['hidden']['status'] === 404 && $r['nobody']['status'] === 404 && $r['other']['status'] === 200, json_encode(array_map(fn($x) => $x['status'], $r)));
$r = $three(fn($w) => $ask('GET', 'user_messages', ['poll' => '1', 'with' => $w, 'after' => '0']));
check('the poll: 404 not_found for the hidden profile — not the old conversation — exactly as for a name nobody has',
      $r['hidden']['status'] === 404 && ($r['hidden']['json']['error'] ?? '') === 'not_found' && !str_contains($r['hidden']['raw'], 'Friday')
      && $r['nobody']['status'] === 404 && $r['other']['status'] === 200, json_encode(array_map(fn($x) => [$x['status'], substr($x['raw'], 0, 80)], $r)));
$r = $three(fn($w) => $ask('POST', 'user_messages', [], ['csrf_token' => 'hpt-token', 'op' => 'typing', 'with' => $w]));
check('typing: 404 not_found for both (it was 403 for the hidden one), 200 for the other',
      $r['hidden']['status'] === 404 && ($r['hidden']['json']['error'] ?? '') === 'not_found' && $r['nobody']['status'] === 404 && $r['other']['status'] === 200,
      json_encode(array_map(fn($x) => [$x['status'], $x['json']], $r)));
$r = $three(fn($w) => $ask('POST', 'user_people', [], ['csrf_token' => 'hpt-token', 'op' => 'follow', 'user' => $w]));
check('follow: 404 not_found for both (it said "blocked" for the hidden one), 200 for the other',
      $r['hidden']['status'] === 404 && ($r['hidden']['json']['error'] ?? '') === 'not_found' && $r['nobody']['status'] === 404 && $r['other']['status'] === 200,
      json_encode(array_map(fn($x) => [$x['status'], $x['json']], $r)));
check('… and no request reached the one who hid', !(int)$db->query("SELECT COUNT(*) FROM user_notifications WHERE user_id = $Hd AND type = 'friend_request'")->fetchColumn());

$pHidden = $ask('GET', '', ['action' => 'u', 'name' => 'hpt_hider'], [], 'templates/pages/profile.php');
$pNobody = $ask('GET', '', ['action' => 'u', 'name' => 'hpt_nobody_here'], [], 'templates/pages/profile.php');
$pOther = $ask('GET', '', ['action' => 'u', 'name' => 'hpt_other'], [], 'templates/pages/profile.php');
check('the profile hidden from X and the profile of a name nobody has: the SAME bytes', $pHidden['raw'] !== '' && $pHidden['raw'] === $pNobody['raw'],
      json_encode([substr($pHidden['raw'], 0, 160), substr($pNobody['raw'], 0, 160)]));
check('… and a profile that hides nothing is shown', str_contains($pOther['raw'], 'class="profile-name"'), substr($pOther['raw'], 0, 160));

finish();
