<?php
require_once __DIR__ . '/_lib.php';

$db = getDb();
$cfg = getSettings($db);
ensureSchema($db, $cfg);
$cfg = getSettings($db, true);

foreach (['message_threads', 'user_messages', 'message_reports', 'user_friends', 'user_blocks'] as $t) {
    check("$t exists", count($db->query("SHOW TABLES LIKE '$t'")->fetchAll()) === 1);
}
$stmts = implode("\n", trackerSchemaStatements($db));
foreach (['message_threads', 'user_messages', 'message_reports', 'user_friends', 'user_blocks'] as $t) {
    check("$t is in the statement list, not only in the migration", str_contains($stmts, "CREATE TABLE IF NOT EXISTS `$t`"));
}
check('users.pm_who and users.profile_listed are in the CREATE too',
    str_contains($stmts, '`pm_who`') && str_contains($stmts, '`profile_listed`'));
$idx = array_column($db->query("SHOW INDEX FROM message_threads")->fetchAll(PDO::FETCH_ASSOC), 'Key_name');
check('two people can only ever have ONE thread', in_array('uq_thread_pair', $idx, true), implode(',', array_unique($idx)));

$drop = static function (PDO $db, array $names): void {
    $st = $db->prepare('SELECT id FROM users WHERE username = ?');
    foreach ($names as $nm) { $st->execute([$nm]); if ($id = (int)$st->fetchColumn()) userDeleteCascade($db, $id); }
};
$drop($db, ['pmalice', 'pmbob']);
$mk = static function (PDO $db, array $cfg, string $name): int {
    $r = userCreate($db, $cfg, $name, $name . '@example.org', 'PmTest123!', '127.0.0.1');
    $id = (int)($r['user']['id'] ?? $r['id'] ?? 0);
    $db->prepare("UPDATE users SET status = 'active', email_verified = 1 WHERE id = ?")->execute([$id]);
    userSyncVerifiedGroup($db, $id);
    return $id;
};
$aId = $mk($db, $cfg, 'pmalice');
$bId = $mk($db, $cfg, 'pmbob');
check('two test accounts exist', $aId > 0 && $bId > 0, "$aId / $bId");

$db->prepare("DELETE FROM user_groups WHERE slug = 'pmtest'")->execute();
$db->prepare("INSERT INTO user_groups (slug, name, description, priority, is_default, is_system, permissions)
              VALUES ('pmtest', 'PM test', 'fixture', 5, 0, 0, ?)")
   ->execute([json_encode(['pm.send' => true, 'pm.report' => true, 'friends.use' => true, 'directory.view' => true])]);
$gid = (int)$db->lastInsertId();
foreach ([$aId, $bId] as $u) {
    $db->prepare("DELETE FROM user_group_members WHERE user_id = ?")->execute([$u]);
    $db->prepare("INSERT INTO user_group_members (user_id, group_id, granted_at) VALUES (?, ?, '2000-01-01 00:00:00')")
       ->execute([$u, $gid]);
}
$alice = userFindById($db, $aId);
$bob   = userFindById($db, $bId);
$on = array_merge($cfg, ['users_enabled' => '1', 'pm_enabled' => '1', 'friends_enabled' => '1', 'pm_who' => 'all']);

$reason = static fn(array $r): string => $r['ok'] ? 'ok' : $r['reason'];

check('with messages off, nobody may write', $reason(pmCanWrite($db, array_merge($on, ['pm_enabled' => '0']), $alice, $bob)) === 'disabled');
check('a site default of "all" lets a stranger write', $reason(pmCanWrite($db, $on, $alice, $bob)) === 'ok');
check('a site default of "nobody" stops them',
    $reason(pmCanWrite($db, array_merge($on, ['pm_who' => 'nobody']), $alice, $bob)) === 'nobody');
check('a site default of "friends" stops a stranger',
    $reason(pmCanWrite($db, array_merge($on, ['pm_who' => 'friends']), $alice, $bob)) === 'friends_only');

$db->prepare("UPDATE users SET pm_who = 'nobody' WHERE id = ?")->execute([$bId]);
$bob = userFindById($db, $bId);
check('their own "nobody" beats a site default of "all"', $reason(pmCanWrite($db, $on, $alice, $bob)) === 'nobody');
$db->prepare("UPDATE users SET pm_who = 'all' WHERE id = ?")->execute([$bId]);
$bob = userFindById($db, $bId);
check('and their own "all" beats a site default of "friends"',
    $reason(pmCanWrite($db, array_merge($on, ['pm_who' => 'friends']), $alice, $bob)) === 'ok');
$db->prepare("UPDATE users SET pm_who = NULL WHERE id = ?")->execute([$bId]);
$bob = userFindById($db, $bId);
check('NULL is not a fourth value — it means the site default', pmWhoFor($on, $bob) === 'all');

$db->prepare("UPDATE users SET pm_who = 'friends' WHERE id = ?")->execute([$bId]);
$bob = userFindById($db, $bId);
$db->prepare("INSERT INTO user_friends (user_id, friend_id, status) VALUES (?, ?, 'pending')")->execute([$aId, $bId]);
check('a request that has not been answered is a FOLLOW, not a friendship',
    friendState($db, $aId, $bId) === 'following' && !areFriends($db, $aId, $bId));
check('… and following somebody does not get you into their inbox',
    $reason(pmCanWrite($db, $on, $alice, $bob)) === 'friends_only');
check('… while from their side it reads as somebody who asked', friendState($db, $bId, $aId) === 'follower');
$db->prepare("UPDATE user_friends SET status = 'accepted', accepted_at = NOW() WHERE user_id = ? AND friend_id = ?")
   ->execute([$aId, $bId]);
check('accepting makes them friends, in both directions',
    areFriends($db, $aId, $bId) && friendState($db, $aId, $bId) === 'friends' && friendState($db, $bId, $aId) === 'friends');
check('… and now the message goes through', $reason(pmCanWrite($db, $on, $alice, $bob)) === 'ok');

$db->prepare("INSERT INTO user_blocks (user_id, blocked_id, hide_profile) VALUES (?, ?, 0)")->execute([$bId, $aId]);
check('a block stops the message even between friends', $reason(pmCanWrite($db, $on, $alice, $bob)) === 'blocked');
check('… and the sender is TOLD, which is what "blocked" as a reason is for',
    pmCanWrite($db, $on, $alice, $bob)['reason'] === 'blocked');
check('a block without hide_profile leaves the profile open', !profileHiddenFrom($db, $bId, $aId));
$db->prepare("UPDATE user_blocks SET hide_profile = 1 WHERE user_id = ? AND blocked_id = ?")->execute([$bId, $aId]);
check('… and with it, the profile is closed to that one reader', profileHiddenFrom($db, $bId, $aId));
check('… and to that reader only', !profileHiddenFrom($db, $aId, $bId));
$db->prepare("DELETE FROM user_blocks WHERE user_id = ? AND blocked_id = ?")->execute([$bId, $aId]);
$db->prepare("INSERT INTO user_blocks (user_id, blocked_id, hide_profile) VALUES (?, ?, 0)")->execute([$aId, $bId]);
check('blocking somebody also stops you writing to them', $reason(pmCanWrite($db, $on, $alice, $bob)) === 'you_blocked');
$db->prepare("DELETE FROM user_blocks WHERE user_id = ? AND blocked_id = ?")->execute([$aId, $bId]);

$t1 = pmThreadFor($db, $aId, $bId);
$t2 = pmThreadFor($db, $bId, $aId);
check('the same conversation is found from either side', (int)$t1['id'] === (int)$t2['id'], $t1['id'] . ' vs ' . $t2['id']);
check('both people are in it', pmInThread($t1, $aId) && pmInThread($t1, $bId));
check('and the other person is the other person', pmOtherId($t1, $aId) === $bId && pmOtherId($t1, $bId) === $aId);

$ins = $db->prepare("INSERT INTO user_messages (thread_id, sender_id, body, body_format) VALUES (?, ?, ?, 'bbcode')");
$ins->execute([(int)$t1['id'], $aId, 'first line']);
$m1 = (int)$db->lastInsertId();
$ins->execute([(int)$t1['id'], $bId, 'second line']);
$m2 = (int)$db->lastInsertId();
$ins->execute([(int)$t1['id'], $bId, 'third line, the one complained about']);
$m3 = (int)$db->lastInsertId();
check('unread counts what the other person sent and I have not read', pmUnreadCount($db, $aId) === 2, (string)pmUnreadCount($db, $aId));
check('… and nothing of my own', pmUnreadCount($db, $bId) === 1, (string)pmUnreadCount($db, $bId));

$db->prepare("INSERT INTO message_reports (message_id, context_id, thread_id, reporter_id, reported_user_id, reason) VALUES (?, ?, ?, ?, ?, 'fixture')")
   ->execute([$m3, $m2, (int)$t1['id'], $aId, $bId]);

$gone = userDeleteCascade($db, $bId);
$left = static function (string $sql, array $args) use ($db): int {
    $st = $db->prepare($sql); $st->execute($args); return (int)$st->fetchColumn();
};
check('the account is gone', $left("SELECT COUNT(*) FROM users WHERE id = ?", [$bId]) === 0);
check('their thread is gone', $left("SELECT COUNT(*) FROM message_threads WHERE id = ?", [(int)$t1['id']]) === 0);
check('the messages inside it are gone', $left("SELECT COUNT(*) FROM user_messages WHERE thread_id = ?", [(int)$t1['id']]) === 0);
check('and the report that pointed at one of them', $left("SELECT COUNT(*) FROM message_reports WHERE thread_id = ?", [(int)$t1['id']]) === 0, json_encode($gone));
check('the friendship is gone too', $left("SELECT COUNT(*) FROM user_friends WHERE user_id = ? OR friend_id = ?", [$bId, $bId]) === 0);

$drop($db, ['pmalice']);
$db->prepare("DELETE FROM user_groups WHERE id = ?")->execute([$gid]);

$ships = array_intersect_key(settingsFresh(), array_flip(['pm_enabled', 'pm_who', 'friends_enabled', 'directory_enabled']));
ksort($ships);
check('messages, friends and the list of people are off, and only a friend may write', $ships === ['directory_enabled' => '0', 'friends_enabled' => '0', 'pm_enabled' => '0', 'pm_who' => 'friends'], json_encode($ships));
$perms = userPermissionList();
foreach (['pm.send', 'pm.report', 'friends.use', 'directory.view', 'panel.messages.view', 'panel.messages.handle'] as $perm) {
    check("$perm is a registered permission", isset($perms[$perm]));
}
$mod = userGroupBySlug($db, 'moderator');
$modPerms = $mod ? json_decode((string)$mod['permissions'], true) : [];
check('the seeded moderator group is NOT given the message queue by default',
    empty($modPerms['panel.messages.view']), implode(',', array_keys(array_filter($modPerms ?: []))));

check('live refresh is off unless a number is set',
    pmLiveSeconds([]) === 0 && pmLiveSeconds(['pm_live_seconds' => '0']) === 0);
check('… and any number is clamped to something a server can serve',
    pmLiveSeconds(['pm_live_seconds' => '1']) === 2 && pmLiveSeconds(['pm_live_seconds' => '5']) === 5
    && pmLiveSeconds(['pm_live_seconds' => '9999']) === 60);
check('the typing line needs BOTH switches, because it rides on the refresh',
    !pmTypingEnabled(['pm_typing_enabled' => '1'])
    && !pmTypingEnabled(['pm_live_seconds' => '5'])
    && pmTypingEnabled(['pm_live_seconds' => '5', 'pm_typing_enabled' => '1']));
check('the window outlives one poll interval, so a steady typist never flickers',
    pmTypingWindow(['pm_live_seconds' => '5']) > 5);

$liveCfg = array_merge($cfg, ['pm_enabled' => '1', 'pm_live_seconds' => '5', 'pm_typing_enabled' => '1']);
$offCfg  = array_merge($cfg, ['pm_enabled' => '1', 'pm_live_seconds' => '0', 'pm_typing_enabled' => '1']);
$db->exec("DELETE FROM message_typing WHERE thread_id = 99001");
pmTypingTouch($db, $liveCfg, 99001, (int)$alice['id']);
check('a keystroke says who is writing, in the thread they are writing in',
    pmSomeoneTyping($db, $liveCfg, 99001, (int)$alice['id']) === true);
check('… and says nothing about the other person', pmSomeoneTyping($db, $liveCfg, 99001, (int)$bob['id']) === false);
check('… nor about another conversation', pmSomeoneTyping($db, $liveCfg, 99002, (int)$alice['id']) === false);
check('with the feature off, nothing is written and nothing is read',
    (function (PDO $db, array $offCfg, int $id): bool {
        $db->exec("DELETE FROM message_typing WHERE thread_id = 99003");
        pmTypingTouch($db, $offCfg, 99003, $id);
        return (int)$db->query("SELECT COUNT(*) FROM message_typing WHERE thread_id = 99003")->fetchColumn() === 0
            && pmSomeoneTyping($db, $offCfg, 99003, $id) === false;
    })($db, $offCfg, (int)$alice['id']));

$db->prepare("UPDATE message_typing SET until = NOW() - INTERVAL 1 SECOND WHERE thread_id = 99001")->execute();
check('a moment that has passed is not somebody still writing',
    pmSomeoneTyping($db, $liveCfg, 99001, (int)$alice['id']) === false);
$db->prepare("UPDATE message_typing SET until = NOW() - INTERVAL 5 MINUTE WHERE thread_id = 99001")->execute();
check('and the janitor sweeps it up', pmTypingPrune($db) >= 1
    && (int)$db->query("SELECT COUNT(*) FROM message_typing WHERE thread_id = 99001")->fetchColumn() === 0);
$db->exec("DELETE FROM message_typing WHERE thread_id IN (99001, 99002, 99003)");

$drop($db, ['pmmute', 'pmmate']);
$alice = userFindById($db, $mk($db, $cfg, 'pmmute'));
$bob   = userFindById($db, $mk($db, $cfg, 'pmmate'));
$db->prepare("UPDATE users SET pm_muted_until = NOW() + INTERVAL 1 DAY WHERE id = ?")->execute([(int)$alice['id']]);
$mutedAlice = userFindById($db, (int)$alice['id']);
check('a silenced account is told so rather than having its messages vanish',
    $reason(pmCanWrite($db, $on, $mutedAlice, $bob)) === 'muted');
check('… before anything about the recipient — being silenced is about writing at all',
    $reason(pmCanWrite($db, array_merge($on, ['pm_who' => 'nobody']), $mutedAlice, $bob)) === 'muted');
check('… while the person they were writing to is not silenced by it',
    pmCanWrite($db, $on, $bob, $mutedAlice)['ok'] === true);
check('pmMutedUntil reports the moment while it lasts', pmMutedUntil($mutedAlice) !== null);

$db->prepare("UPDATE users SET pm_muted_until = NOW() - INTERVAL 1 MINUTE WHERE id = ?")->execute([(int)$alice['id']]);
$exAlice = userFindById($db, (int)$alice['id']);
check('a moment that has passed is not a silence — nothing has to run for it to end',
    pmMutedUntil($exAlice) === null && pmCanWrite($db, $on, $exAlice, $bob)['ok'] === true);

$db->prepare("UPDATE users SET status = 'banned', banned_until = NOW() - INTERVAL 1 HOUR WHERE id = ?")->execute([(int)$bob['id']]);
$lift = userLiftExpiredPunishments($db);
check('a timed ban ends by itself', $lift['unbanned'] >= 1
    && (string)$db->query("SELECT status FROM users WHERE id = " . (int)$bob['id'])->fetchColumn() === 'active');
check('… and the stale silence is cleared with it', $lift['unmuted'] >= 1
    && $db->query("SELECT pm_muted_until FROM users WHERE id = " . (int)$alice['id'])->fetchColumn() === null);
$db->prepare("UPDATE users SET status = 'banned', banned_until = NULL WHERE id = ?")->execute([(int)$bob['id']]);
userLiftExpiredPunishments($db);
check('a ban with no end date stays until somebody lifts it',
    (string)$db->query("SELECT status FROM users WHERE id = " . (int)$bob['id'])->fetchColumn() === 'banned');
$db->prepare("UPDATE users SET status = 'active', banned_until = NULL WHERE id = ?")->execute([(int)$bob['id']]);
$drop($db, ['pmmute', 'pmmate']);

$nid = $mk($db, $cfg, 'pmnotif');
$db->prepare("INSERT INTO user_notifications (user_id, type, title) VALUES (?, 'pm', 'old one')")->execute([$nid]);
$db->prepare("INSERT INTO user_notifications (user_id, type, title) VALUES (?, 'friend_request', 'keep me')")->execute([$nid]);
$db->exec("DELETE FROM settings WHERE `key` = 'schema_once_v56_pm_notifications'");
trackerSchemaDataMigrations($db, getSettings($db, true));
check('the upgrade removes the notifications a message left behind',
    (int)$db->query("SELECT COUNT(*) FROM user_notifications WHERE user_id = $nid AND type = 'pm'")->fetchColumn() === 0);
check('… and nothing else — a friend request is still a notification',
    (int)$db->query("SELECT COUNT(*) FROM user_notifications WHERE user_id = $nid")->fetchColumn() === 1);
$src = (string)file_get_contents(__DIR__ . '/../api/user_messages.php');
check('and sending a message does not write one any more', !str_contains($src, 'userNotify('));
check('the inbox has a poll of its own — two facts and no rows',
    str_contains($src, "'inbox' => true") && str_contains($src, "'stamp' =>"));
$mateId = $mk($db, $cfg, 'pmstamp');
check('an inbox with nothing in it has no moment', pmInboxStamp($db, $nid) === '');
$th = pmThreadFor($db, $nid, $mateId);
$db->prepare("UPDATE message_threads SET last_message_at = '2026-01-02 03:04:05' WHERE id = ?")->execute([(int)$th['id']]);
check('… and one with a conversation in it reports that conversation',
    pmInboxStamp($db, $nid) === '2026-01-02 03:04:05');
$db->prepare("UPDATE message_threads SET last_message_at = '2026-01-02 03:04:06' WHERE id = ?")->execute([(int)$th['id']]);
check('… and it moves when the newest line does', pmInboxStamp($db, $nid) === '2026-01-02 03:04:06');
$col = (int)$th['u_low'] === $nid ? 'u_low_hidden' : 'u_high_hidden';
$db->prepare("UPDATE message_threads SET $col = 1 WHERE id = ?")->execute([(int)$th['id']]);
check('… and an archived conversation still moves it — a message there changes the Archive tab', pmInboxStamp($db, $nid) === '2026-01-02 03:04:06');
$db->prepare("DELETE FROM message_threads WHERE id = ?")->execute([(int)$th['id']]);
$db->prepare("DELETE FROM user_notifications WHERE user_id = ?")->execute([$nid]);
$drop($db, ['pmnotif', 'pmstamp']);

$drop($db, ['pmtzwriter', 'pmtzreader']);
$tzW = $mk($db, $cfg, 'pmtzwriter');
$tzR = $mk($db, $cfg, 'pmtzreader');
$tzTh = pmThreadFor($db, $tzW, $tzR);
$INSTANT = 1768519800;
$db->prepare("INSERT INTO user_messages (thread_id, sender_id, body, body_format, created_at) VALUES (?, ?, 'tz test', 'bbcode', FROM_UNIXTIME(?))")
   ->execute([(int)$tzTh['id'], $tzW, $INSTANT]);
$db->prepare("UPDATE message_threads SET last_message_at = FROM_UNIXTIME(?) WHERE id = ?")->execute([$INSTANT, (int)$tzTh['id']]);
$tzRows = pmThreadMessages($db, pmThreadFor($db, $tzR, $tzW, false), $tzR, 'live');
$tzMsg = end($tzRows) ?: [];
check('a message carries its moment', dbInstant($tzMsg['created_at'] ?? null) === $INSTANT, json_encode($tzMsg));
$db->prepare("UPDATE users SET timezone = 'Asia/Tokyo' WHERE id = ?")->execute([$tzR]);
$tzReader = userFindById($db, $tzR);
check('a reader in Tokyo reads it on their own clock: the next morning',
      ($s = userDisplayAt($tzMsg['created_at'] ?? null, $tzReader, $cfg)) === '2026-01-16 08:30', $s);
$db->prepare("UPDATE users SET timezone = NULL WHERE id = ?")->execute([$tzR]);
$cfgWaw = array_merge($cfg, ['site_timezone' => 'Europe/Warsaw']);
check('… one who chose no zone reads the site\'s (Warsaw, in January: half past midnight)',
      ($s = userDisplayAt($tzMsg['created_at'] ?? null, userFindById($db, $tzR), $cfgWaw)) === '2026-01-16 00:30', $s);
check('… and nothing for no moment', userDisplayAt(null, null, $cfg) === '' && userDisplayAt('', null, $cfg) === '');
$tzList = array_values(array_filter(pmListThreads($db, $tzR, 'inbox'), fn($r) => (int)$r['id'] === (int)$tzTh['id']));
check('the inbox row carries its moments as instants (the last message, the conversation\'s last line)',
      dbInstant($tzList[0]['last_at'] ?? null) === $INSTANT && dbInstant($tzList[0]['last_message_at'] ?? null) === $INSTANT, json_encode($tzList[0] ?? null));
$tzSide = (int)$tzTh['u_low'] === $tzR ? 'u_low' : 'u_high';
$tzMax = (int)$db->query("SELECT MAX(id) FROM user_messages WHERE thread_id = " . (int)$tzTh['id'])->fetchColumn();
$db->prepare("UPDATE message_threads SET {$tzSide}_trash_upto = ?, {$tzSide}_trashed_at = FROM_UNIXTIME(?) WHERE id = ?")
   ->execute([$tzMax, $INSTANT, (int)$tzTh['id']]);
$tzState = pmThreadState($db, $cfg, pmThreadFor($db, $tzR, $tzW, false), $tzR);
check('the Trash says when, as an instant, and when it runs out',
      dbInstant($tzState['trashed_at'] ?? null) === $INSTANT && dbInstant($tzState['until'] ?? null) === $INSTANT + pmTrashDays($cfg) * 86400, json_encode($tzState));
$tzTrash = array_values(array_filter(pmListThreads($db, $tzR, 'trash'), fn($r) => (int)$r['id'] === (int)$tzTh['id']));
check('… and so does the Trash\'s list row', dbInstant($tzTrash[0]['trashed_at'] ?? null) === $INSTANT && dbInstant($tzTrash[0]['last_at'] ?? null) === $INSTANT,
      json_encode($tzTrash[0] ?? null));
$db->prepare("DELETE FROM user_messages WHERE thread_id = ?")->execute([(int)$tzTh['id']]);
$db->prepare("DELETE FROM message_threads WHERE id = ?")->execute([(int)$tzTh['id']]);
$drop($db, ['pmtzwriter', 'pmtzreader']);
check('the accounts this file made are gone, and no membership of theirs is left behind',
    (int)$db->query("SELECT COUNT(*) FROM users WHERE username IN ('pmalice','pmbob','pmmute','pmmate','pmnotif','pmstamp')")->fetchColumn() === 0
    && (int)$db->query("SELECT COUNT(*) FROM user_group_members m LEFT JOIN users u ON u.id = m.user_id WHERE u.id IS NULL AND m.user_id IN ("
                       . implode(',', array_map('intval', [$aId, $bId, (int)$alice['id'], (int)$bob['id'], $nid, $mateId])) . ")")->fetchColumn() === 0);

finish();
