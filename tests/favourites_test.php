<?php
require_once __DIR__ . '/_lib.php';
$root = dirname(__DIR__);

$db = getDb();
$cfg = getSettings($db);
ensureSchema($db, $cfg);
$cfg = getSettings($db, true);

$tables = $db->query("SHOW TABLES LIKE 'user_favourites'")->fetchAll();
check('user_favourites exists', count($tables) === 1);
$idx = array_column($db->query("SHOW INDEX FROM user_favourites")->fetchAll(PDO::FETCH_ASSOC), 'Key_name');
foreach (['uq_fav_once', 'idx_fav_user', 'idx_fav_hash'] as $k) {
    check("index $k exists", in_array($k, $idx, true), implode(',', array_unique($idx)));
}
$stmts = implode("\n", trackerSchemaStatements($db));
check('the table is in the statement list, not only in the migration', str_contains($stmts, 'CREATE TABLE IF NOT EXISTS `user_favourites`'));
check('users.fav_public is in the CREATE too', str_contains($stmts, '`fav_public`'));
check('users.fav_listed is in the CREATE too', str_contains($stmts, '`fav_listed`'));
check('whitelist.submitter_id is in the CREATE too', str_contains($stmts, '`submitter_id`'));
$schemaSrc = schemaSource();
check('… and in the guarded ALTER list as well', substr_count($schemaSrc, "'users', 'fav_public'") === 1
    && substr_count($schemaSrc, "'whitelist', 'submitter_id'") === 1);

$db->exec("DELETE FROM user_favourites WHERE user_id > 900000");
$UID = 900001;
$H1 = str_repeat('11', 20);
$H2 = str_repeat('22', 20);
$favCfg = array_merge($cfg, ['fav_max_per_user' => '10']);
$favLimit = favMaxPerUser($favCfg);

check('nothing there to begin with', !favHas($db, $UID, $H1));
$r = favToggle($db, $favCfg, $UID, $H1);
check('a toggle adds it', $r['on'] === true && $r['changed'] === true && favHas($db, $UID, $H1));
$r = favToggle($db, $favCfg, $UID, $H1, true);
check('adding it again is a no-op, not an error', $r['on'] === true && $r['changed'] === false);
check('… and there is still exactly one row', favCountOf($db, $UID) === 1, (string)favCountOf($db, $UID));
$db->prepare("INSERT IGNORE INTO user_favourites (user_id, info_hash) VALUES (?, ?)")->execute([$UID, $H1]);
check('uq_fav_once refuses the duplicate at the database level', favCountOf($db, $UID) === 1, (string)favCountOf($db, $UID));

$r = favToggle($db, $favCfg, $UID, $H1);
check('a second toggle removes it', $r['on'] === false && !favHas($db, $UID, $H1));
$r = favToggle($db, $favCfg, $UID, $H1, false);
check('removing what is not there is a no-op, not an error', $r['on'] === false && $r['changed'] === false);

check('the limit under test is the clamped one', $favLimit === 10, (string)$favLimit);
for ($i = 0; $i < $favLimit; $i++) favToggle($db, $favCfg, $UID, str_pad(dechex($i + 1), 40, 'a'), true);
check('the limit fits exactly', favCountOf($db, $UID) === $favLimit, (string)favCountOf($db, $UID));
$r = favToggle($db, $favCfg, $UID, $H2, true);
check('the one after it is refused with a reason, not a 500',
    ($r['error'] ?? '') === 'fav_limit' && (int)($r['limit'] ?? 0) === $favLimit, json_encode($r));
check('… and nothing was written', favCountOf($db, $UID) === $favLimit && !favHas($db, $UID, $H2));
check('the clamp holds either end', favMaxPerUser(['fav_max_per_user' => '1']) === 10
    && favMaxPerUser(['fav_max_per_user' => '999999']) === 5000
    && favMaxPerUser([]) === 500);

$kept = str_pad(dechex(1), 40, 'a');
$mark = favMarkFor($db, $UID, [$kept, $H2, 'nonsense']);
check('favMarkFor answers for the whole page', isset($mark[$kept]) && !isset($mark[$H2]), json_encode(array_keys($mark)));
check('… and ignores anything that is not a hash', count($mark) === 1, json_encode($mark));

$orphan = str_repeat('cd', 20);
$db->prepare("INSERT IGNORE INTO user_favourites (user_id, info_hash) VALUES (?, ?)")->execute([$UID, $orphan]);
$rows = favRowsFor($db, [$orphan]);
check('a favourite whose catalogue row is gone still lists', count($rows) === 1 && $rows[0]['name'] === null, json_encode($rows));
check('… and it keeps the hash, which is all a magnet needs', $rows[0]['info_hash'] === $orphan);

$db->exec("DELETE FROM users WHERE username = 'favtest'");
$db->prepare("INSERT INTO users (username, email, pass_hash, status, email_verified) VALUES ('favtest', 'favtest@example.org', 'x', 'active', 1)")->execute();
$victim = (int)$db->lastInsertId();
$db->prepare("INSERT IGNORE INTO user_favourites (user_id, info_hash) VALUES (?, ?)")->execute([$victim, $H1]);
$db->prepare("INSERT INTO hash_votes (info_hash, voter_type, voter_key, vote) VALUES (?, 'user', ?, 1)")->execute([$H1, (string)$victim]);
$db->prepare("INSERT IGNORE INTO whitelist (info_hash, name, source, created_at, submitter_id, submitter_public) VALUES (?, 'favtest row', 'web', NOW(), ?, 1)")
   ->execute([$H2, $victim]);
userDeleteCascade($db, $victim);
$left = static function (string $sql, array $a) use ($db): int {
    $st = $db->prepare($sql); $st->execute($a); return (int)$st->fetchColumn();
};
check('the account is gone', $left("SELECT COUNT(*) FROM users WHERE id = ?", [$victim]) === 0);
check('its favourites are gone', $left("SELECT COUNT(*) FROM user_favourites WHERE user_id = ?", [$victim]) === 0);
check('its VOTES are gone — the bug this test exists for',
    $left("SELECT COUNT(*) FROM hash_votes WHERE voter_type = 'user' AND voter_key = ?", [(string)$victim]) === 0);
check('its submissions survive but stop being attributed',
    $left("SELECT COUNT(*) FROM whitelist WHERE info_hash = ?", [$H2]) === 1
    && $left("SELECT COUNT(*) FROM whitelist WHERE info_hash = ? AND submitter_id IS NULL AND submitter_public = 0", [$H2]) === 1);
$db->prepare("DELETE FROM whitelist WHERE info_hash = ?")->execute([$H2]);

$on = ['users_enabled' => '1', 'fav_enabled' => '1', 'fav_public_enabled' => '1', 'fav_who_enabled' => '1', 'profiles_enabled' => '1'];
check('favEnabled needs the user system', !favEnabled(['fav_enabled' => '1']));
check('a public list needs favourites first', !favPublicEnabled(['users_enabled' => '1', 'fav_public_enabled' => '1']));
check('"who has this" needs public lists first', !favWhoEnabled(array_merge($on, ['fav_public_enabled' => '0'])));
check('all three on means all three on', favEnabled($on) && favPublicEnabled($on) && favWhoEnabled($on));
check('profiles are their own switch', profilesEnabled($on) && !profilesEnabled(['users_enabled' => '1']));
check('uploads need an open submission path', uploadsPossible(['tracker_mode' => 'whitelist']));
check('… which the schedule also opens', uploadsPossible(['tracker_mode' => 'blacklist', 'tracker_schedule_enabled' => '1']));
check('… and blacklist with no schedule closes', !uploadsPossible(['tracker_mode' => 'blacklist']));

$adminGrp = userGroupBySlug($db, 'admin');
check('the admin group exists', is_array($adminGrp));
$adminId = (int)($adminGrp['id'] ?? 0);
$savedPerms = (string)($adminGrp['permissions'] ?? '{}');
$setPerms = function (array $perms) use ($db, $adminId) {
    $db->prepare("UPDATE user_groups SET permissions = ? WHERE id = ?")->execute([json_encode($perms), $adminId]);
    userPermissionsForget();
};

$setPerms(['panel.access' => true]);
check('without the grant the admin group is not in the SQL list',
    !in_array($adminId, array_map('intval', userGroupIdsWithPermission($db, 'favourites.public')), true));

$db->prepare("DELETE FROM users WHERE username = 'favperm'")->execute();
$mk = userCreate($db, $cfg, 'favperm', 'favperm@example.org', 'Kwiat-Lampa-7!', '127.0.0.1');
$favUid = (int)($mk['user']['id'] ?? $mk['id'] ?? 0);
check('a test account was made for this', $favUid > 0, json_encode($mk));
$db->prepare("DELETE FROM user_group_members WHERE user_id = ?")->execute([$favUid]);
$db->prepare("INSERT INTO user_group_members (user_id, group_id, granted_at) VALUES (?, ?, '2000-01-01 00:00:00')")
   ->execute([$favUid, $adminId]);
$db->prepare("UPDATE users SET status = 'active', email_verified = 1, fav_public = 1, fav_listed = 1 WHERE id = ?")
   ->execute([$favUid]);

$cfgU = array_merge($cfg, ['users_enabled' => '1']);
check('the ordinary check says yes to an administrator, as it always has',
    userIdHasPermission($db, $cfgU, $favUid, 'favourites.public'));
check('… and the visibility check says no, because nobody granted it',
    !userIdHasGrantedPermission($db, $cfgU, $favUid, 'favourites.public'));

$setPerms(['panel.access' => true, 'favourites.public' => true]);
check('granting it to the group is what changes the answer',
    userIdHasGrantedPermission($db, $cfgU, $favUid, 'favourites.public'));
check('… and the SQL list agrees, from the same stored JSON',
    in_array($adminId, array_map('intval', userGroupIdsWithPermission($db, 'favourites.public')), true));

$guestGrp = userGroupBySlug($db, 'guest');
$guestPerms = json_decode((string)($guestGrp['permissions'] ?? '[]'), true);
if (is_array($guestPerms) && empty($guestPerms['favourites.public'])) {
    check('a group without the permission is still left out',
        !in_array((int)$guestGrp['id'], array_map('intval', userGroupIdsWithPermission($db, 'favourites.public')), true));
}
$db->prepare("UPDATE user_groups SET permissions = ? WHERE id = ?")->execute([$savedPerms, $adminId]);
userPermissionsForget();
userDeleteCascade($db, $favUid);

check('banned wins over everything', whitelistDisplayStatus(['banned' => 1, 'probe_status' => 'probing'], $cfg) === 'blocked');
check('a failed probe is refused', whitelistDisplayStatus(['banned' => 0, 'probe_status' => 'failed'], $cfg) === 'refused');
check('a running probe is waiting', whitelistDisplayStatus(['banned' => 0, 'probe_status' => 'probing'], $cfg) === 'waiting');
check('everything else is what the tracker serves', whitelistDisplayStatus(['banned' => 0], $cfg) === 'live');

$wlSrc = (string)@file_get_contents($root . '/includes/accesslist.php');
check('what the tracker serves asks neither submitter_public nor submitter_id', str_contains(WL_SERVED_SQL, 'banned = 0') && !str_contains(WL_SERVED_SQL, 'submitter'));
$regen = '';
if (preg_match('/function whitelistRegenerate\(.*?\n\}/s', $wlSrc, $m)) $regen = $m[0];
check('whitelistRegenerate() is findable', $regen !== '');
check('… and nothing in it reads the visibility flag',
    $regen !== '' && !str_contains($regen, 'submitter_public'));

$perms = userPermissionList();
foreach (['favourites.use', 'favourites.public', 'favourites.view_others', 'uploads.public'] as $p) {
    check("$p is registered", isset($perms[$p]));
    check("$p is denied when the user system is off", userLegacyDefault($p) === false);
}
$preset = userGroupPresets()['verified']['perms'] ?? [];
foreach (['favourites.use', 'favourites.public', 'favourites.view_others', 'uploads.public'] as $p) {
    check("the Member verified preset offers $p", in_array($p, $preset, true));
}
$modSeedStmt = preg_match("/\('moderator', 'Moderator'.*?\}'\)\"\);/s", $schemaSrc, $mm) ? $mm[0] : '';
check('the seeded moderator group holds none of them — they come with membership', $modSeedStmt !== ''
    && !str_contains($modSeedStmt, 'favourites.') && !str_contains($modSeedStmt, 'uploads.public')
    && array_intersect(['favourites.use', 'favourites.public', 'favourites.view_others', 'uploads.public'], userGroupRecommended('moderator') ?? ['favourites.use']) === []);

$ships = array_intersect_key(settingsFresh(), array_flip(['fav_enabled', 'fav_public_enabled', 'fav_who_enabled', 'profiles_enabled', 'wl_submitter_public']));
check('favourites, profiles and names beside torrents are off until somebody turns them on', count($ships) === 5 && array_unique(array_values($ships)) === ['0'], json_encode($ships));

$fpHashLive = 'f0f0a1' . str_repeat('0', 33) . '1';
$fpHashBan  = 'f0f0b2' . str_repeat('0', 33) . '2';
$fpClean = function () use ($db): void {
    foreach ($db->query("SELECT id FROM users WHERE username LIKE 'favprobe\\_%'")->fetchAll(PDO::FETCH_COLUMN) as $id) userDeleteCascade($db, (int)$id);
    $db->exec("DELETE FROM user_groups WHERE slug LIKE 'favprobe\\_%'");
    $db->exec("DELETE FROM whitelist WHERE info_hash LIKE 'f0f0%'");
};
$fpClean();
register_shutdown_function(function () use ($fpClean) { $fpClean(); });
$fpGroup = function (string $slug, array $perms) use ($db): int {
    $db->prepare("INSERT INTO user_groups (slug, name, description, color, priority, is_default, is_system, permissions) VALUES (?, ?, '', '', 2, 0, 0, ?)")
       ->execute([$slug, $slug, json_encode(array_fill_keys($perms, true), JSON_UNESCAPED_SLASHES)]);
    return (int)$db->lastInsertId();
};
$fpUser = function (string $name, int $gid) use ($db, $cfg): int {
    $r = userCreate($db, array_merge($cfg, ['users_enabled' => '1']), $name, $name . '@example.org', 'Kwiat-Lampa-7!', '127.0.0.1');
    $id = (int)($r['user']['id'] ?? 0);
    $db->prepare("UPDATE users SET email_verified = 1, status = 'active' WHERE id = ?")->execute([$id]);
    $db->prepare("DELETE FROM user_group_members WHERE user_id = ?")->execute([$id]);
    userGrantGroup($db, $id, $gid, null, 'test', 'favourites_test', false, '2000-01-01 00:00:00');
    return $id;
};
$gOwner = $fpGroup('favprobe_owner', ['favourites.use', 'favourites.public', 'uploads.public', 'lists.use', 'lists.public',
                                      'favourites.view_others', 'index.view', 'index.browse', 'whitelist.view']);
$gNoMag = $fpGroup('favprobe_nomag', ['favourites.view_others', 'index.view', 'index.browse', 'index.search', 'whitelist.view']);
$gMag   = $fpGroup('favprobe_mag',   ['favourites.view_others', 'index.view', 'index.browse', 'index.search', 'whitelist.view', 'index.magnet']);
$fpOwner = $fpUser('favprobe_owner', $gOwner);
$fpNoMag = $fpUser('favprobe_nomag', $gNoMag);
$fpMag   = $fpUser('favprobe_mag', $gMag);
check('§12: three accounts, each in one scratch group', $fpOwner > 0 && $fpNoMag > 0 && $fpMag > 0, "$fpOwner/$fpNoMag/$fpMag");
$db->prepare("UPDATE users SET fav_public = 1, lists_public = 1 WHERE id = ?")->execute([$fpOwner]);
$wlIns = $db->prepare("INSERT INTO whitelist (info_hash, name, source, created_at, submitter_id, submitter_public, banned) VALUES (?, ?, 'web', NOW(), ?, 1, ?)");
$wlIns->execute([$fpHashLive, 'favprobe alpha', $fpOwner, 0]);
$wlIns->execute([$fpHashBan, 'favprobe beta', $fpOwner, 1]);
foreach ([$fpHashLive, $fpHashBan] as $h) $db->prepare("INSERT INTO user_favourites (user_id, info_hash) VALUES (?, ?)")->execute([$fpOwner, $h]);
$db->prepare("INSERT INTO user_lists (user_id, name, slug, visibility) VALUES (?, 'probe list', 'probe-list', 'public')")->execute([$fpOwner]);
$fpList = (int)$db->lastInsertId();
foreach ([$fpHashLive, $fpHashBan] as $h) $db->prepare("INSERT INTO user_list_items (list_id, info_hash) VALUES (?, ?)")->execute([$fpList, $h]);

$fpCfg = ['users_enabled' => '1', 'fav_enabled' => '1', 'fav_public_enabled' => '1', 'profiles_enabled' => '1', 'lists_enabled' => '1',
          'lists_public_enabled' => '1', 'wl_submitter_public' => '1', 'tracker_mode' => 'whitelist', 'index_search_include_whitelist' => '1',
          'users_require_email_verify' => '1'];
$fpGet = static fn(string $file, int $uid, array $get, array $cfg = []): array => testFields(testRoute(substr($file, 4, -4), ['as' => $uid, 'get' => $get + ['files' => '0'], 'cfg' => $cfg + $fpCfg, 'lang' => null]));
$hashes = fn(array $j): array => array_map(fn($r) => $r['info_hash'] ?? null, $j['rows'] ?? []);
$pfxLive = substr($fpHashLive, 0, 8);
$pfxBan  = substr($fpHashBan, 0, 8);

$j = $fpGet('api/user_favourites.php', $fpNoMag, ['user' => 'favprobe_owner', 'search' => $pfxLive]);
check('favourites, a stranger WITHOUT index.magnet, searching a hash prefix: nothing matches — the bug this is for',
      !empty($j['success']) && ($j['total'] ?? -1) === 0, json_encode($j));
$j = $fpGet('api/user_favourites.php', $fpNoMag, ['user' => 'favprobe_owner', 'search' => 'probe alpha']);
check('… the same stranger searching the NAME finds the row, without its hash',
      ($j['total'] ?? -1) === 1 && $hashes($j) === [null], json_encode($j));
$j = $fpGet('api/user_favourites.php', $fpMag, ['user' => 'favprobe_owner', 'search' => $pfxLive]);
check('… a stranger WITH index.magnet finds it by the prefix, hash and all',
      ($j['total'] ?? -1) === 1 && $hashes($j) === [$fpHashLive], json_encode($j));
$j = $fpGet('api/user_favourites.php', $fpOwner, ['search' => $pfxLive]);
check('… and so does the owner on their own list, where the hash is always shown (no index.magnet in their group)',
      ($j['total'] ?? -1) === 1 && $hashes($j) === [$fpHashLive], json_encode($j));

$j = $fpGet('api/user_uploads.php', $fpNoMag, ['user' => 'favprobe_owner', 'search' => $pfxLive]);
check('uploads, a stranger without index.magnet, a hash prefix: nothing matches',
      !empty($j['success']) && ($j['total'] ?? -1) === 0, json_encode($j));
$j = $fpGet('api/user_uploads.php', $fpNoMag, ['user' => 'favprobe_owner', 'search' => 'favprobe']);
check('… by name: the live row only — a stranger is never shown the banned one — and without its hash',
      ($j['total'] ?? -1) === 1 && $hashes($j) === [null] && ($j['rows'][0]['status'] ?? '') === 'live', json_encode($j));
$j = $fpGet('api/user_uploads.php', $fpNoMag, ['user' => 'favprobe_owner', 'search' => 'favprobe', 'status' => 'blocked']);
check('… and asking a stranger\'s list for its blocked rows finds none', !empty($j['success']) && ($j['total'] ?? -1) === 0, json_encode($j));
$j = $fpGet('api/user_uploads.php', $fpOwner, ['search' => 'favprobe']);
check('… while the owner\'s own list still has both', ($j['total'] ?? -1) === 2, json_encode($j));
$j = $fpGet('api/user_uploads.php', $fpMag, ['user' => 'favprobe_owner', 'search' => $pfxLive]);
check('… with index.magnet the prefix finds the live row, hash and all', ($j['total'] ?? -1) === 1 && $hashes($j) === [$fpHashLive], json_encode($j));
$j = $fpGet('api/user_uploads.php', $fpMag, ['user' => 'favprobe_owner', 'search' => $pfxBan]);
check('… but not the BANNED row, whose hash nobody is shown', ($j['total'] ?? -1) === 0, json_encode($j));
$j = $fpGet('api/user_uploads.php', $fpMag, ['user' => 'favprobe_owner', 'search' => '%']);
check('… and a "%" is not a wildcard in the hash half (it matched every row)', ($j['total'] ?? -1) === 0, json_encode($j));

$mid = substr($fpHashLive, 2, 8);
$j = $fpGet('api/user_list_items.php', $fpNoMag, ['list' => (string)$fpList, 'search' => $mid]);
check('a list, a stranger without index.magnet, a piece of the hash: nothing matches',
      !empty($j['success']) && ($j['total'] ?? -1) === 0, json_encode($j));
$j = $fpGet('api/user_list_items.php', $fpNoMag, ['list' => (string)$fpList, 'search' => 'probe alpha']);
check('… by name: the row, without its hash', ($j['total'] ?? -1) === 1 && $hashes($j) === [null], json_encode($j));
$j = $fpGet('api/user_list_items.php', $fpMag, ['list' => (string)$fpList, 'search' => $mid]);
check('… with index.magnet the piece of the hash finds it', ($j['total'] ?? -1) === 1 && $hashes($j) === [$fpHashLive], json_encode($j));
$j = $fpGet('api/user_list_items.php', $fpOwner, ['list' => (string)$fpList, 'search' => substr($fpHashBan, 2, 8)]);
check('… and the owner without index.magnet does not find their own banned row by its (withheld) hash',
      !empty($j['success']) && ($j['total'] ?? -1) === 0, json_encode($j));

$fpSearchCfg = ['users_enabled' => '1', 'index_enabled' => '1', 'index_search_enabled' => '1', 'users_require_email_verify' => '1',
                'index_search_include_whitelist' => '1', 'rate_limit_index_search' => '0'];
$j = $fpGet('api/index_search.php', $fpNoMag, ['search' => substr($fpHashLive, 0, 6)], $fpSearchCfg);
check('the catalogue search, a reader without index.magnet, a hash prefix: searched as a name, nothing matches',
      !empty($j['success']) && ($j['total'] ?? -1) === 0, json_encode($j));
$j = $fpGet('api/index_search.php', $fpMag, ['search' => substr($fpHashLive, 0, 6)], $fpSearchCfg);
check('… with index.magnet the prefix still finds the registered row, hash and all',
      ($j['total'] ?? -1) === 1 && ($j['rows'][0]['info_hash'] ?? '') === $fpHashLive, json_encode($j));

$fpHashOther = 'f0f0c3' . str_repeat('0', 33) . '3';
$gStar      = $fpGroup('favprobe_star', ['favourites.use', 'favourites.view_others', 'index.view', 'index.browse', 'index.magnet', 'whitelist.view', 'content.view']);
$gNoView    = $fpGroup('favprobe_noview', ['favourites.use', 'favourites.view_others', 'index.magnet', 'whitelist.view', 'content.view']);
$gStarNoMag = $fpGroup('favprobe_starnomag', ['favourites.use', 'favourites.view_others', 'index.view', 'index.browse', 'whitelist.view', 'content.view']);
$fpStar      = $fpUser('favprobe_star', $gStar);
$fpNoView    = $fpUser('favprobe_noview', $gNoView);
$fpStarNoMag = $fpUser('favprobe_starnomag', $gStarNoMag);
check('§13: three more accounts — may keep favourites; may, but finds no hash (no index.view); may, but is shown no hash (no index.magnet)',
      $fpStar > 0 && $fpNoView > 0 && $fpStarNoMag > 0, "$fpStar/$fpNoView/$fpStarNoMag");
$wlIns->execute([$fpHashOther, 'favprobe gamma', $fpOwner, 0]);
$db->prepare("INSERT INTO user_favourites (user_id, info_hash) VALUES (?, ?)")->execute([$fpOwner, $fpHashOther]);
$db->prepare("INSERT INTO user_list_items (list_id, info_hash) VALUES (?, ?)")->execute([$fpList, $fpHashOther]);
$vIns = $db->prepare("INSERT INTO hash_votes (info_hash, voter_type, voter_key, vote, weight, created_at, updated_at) VALUES (?, 'user', ?, ?, 100, '2026-09-01 00:00:00', '2026-09-01 00:00:00')");
foreach ([[$fpHashLive, 1], [$fpHashOther, -1]] as [$vh, $vv]) $vIns->execute([$vh, (string)$fpOwner, $vv]);
$db->prepare("UPDATE whitelist SET description = 'favprobe words', description_format = 'bbcode', content_status = 'approved', content_user_id = ?,
                                   content_reviewed_at = '2026-09-01 00:00:00' WHERE info_hash = ?")->execute([$fpOwner, $fpHashLive]);
$db->prepare("UPDATE users SET votes_public = 1, descriptions_public = 1, content_credit_public = 1 WHERE id = ?")->execute([$fpOwner]);
$db->prepare("UPDATE user_groups SET permissions = JSON_MERGE_PATCH(permissions, ?) WHERE id = ?")
   ->execute([json_encode(['rating.public' => true, 'content.public' => true, 'content.view' => true]), $gOwner]);
$db->prepare("INSERT INTO user_favourites (user_id, info_hash) VALUES (?, ?)")->execute([$fpStar, $fpHashLive]);
$starCfg = ['rep_enabled' => '1', 'rep_mode' => 'thumbs', 'profile_votes_enabled' => '1', 'profile_descriptions_enabled' => '1', 'wl_allow_description' => '1'];
$favOf = fn(array $j): array => array_map(fn($r) => array_key_exists('fav', $r) ? $r['fav'] : 'none', $j['rows'] ?? []);
$favBy = function (array $j): array {
    $out = [];
    foreach ($j['rows'] ?? [] as $r) $out[(string)($r['info_hash'] ?? 'null')][] = array_key_exists('fav', $r) ? $r['fav'] : 'none';
    return $out;
};
$is = fn(array $m, string $k, array $want): bool => ($m[$k] ?? null) === $want;

$j = $fpGet('api/user_favourites.php', $fpStar, ['user' => 'favprobe_owner'], $starCfg);
$m = $favBy($j);
check('§13 favourites, somebody else\'s: each row\'s `fav` is the READER\'s — on for the one they keep, off for the one only the owner keeps (the banned one is not theirs to see)',
      !empty($j['success']) && count($j['rows'] ?? []) === 2 && $is($m, $fpHashLive, [true]) && $is($m, $fpHashOther, [false]), json_encode($j['rows'] ?? $j));
$j = $fpGet('api/user_favourites.php', $fpMag, ['user' => 'favprobe_owner'], $starCfg);
check('… a reader who may not keep favourites (no favourites.use): the hashes, and no `fav` on any row',
      count($j['rows'] ?? []) === 2 && $favOf($j) === ['none', 'none'] && !in_array(null, $hashes($j), true), json_encode($j['rows'] ?? $j));
$j = $fpGet('api/user_favourites.php', $fpNoView, ['user' => 'favprobe_owner'], $starCfg);
check('… nor one who may keep them but may not find a hash (no index.view — the star\'s own POST would refuse)',
      count($j['rows'] ?? []) === 2 && $favOf($j) === ['none', 'none'] && !in_array(null, $hashes($j), true), json_encode($j['rows'] ?? $j));
$j = $fpGet('api/user_favourites.php', $fpStarNoMag, ['user' => 'favprobe_owner'], $starCfg);
check('… nor a row whose hash the reader is not shown (no index.magnet): nothing to name the torrent by',
      count($j['rows'] ?? []) === 2 && $hashes($j) === [null, null] && $favOf($j) === ['none', 'none'], json_encode($j['rows'] ?? $j));
$j = $fpGet('api/user_favourites.php', $fpOwner, [], $starCfg);
check('… and the owner\'s own list carries none: every row of it is on',
      count($j['rows'] ?? []) === 3 && $favOf($j) === ['none', 'none', 'none'], json_encode($j['rows'] ?? $j));

$j = $fpGet('api/user_uploads.php', $fpStar, ['user' => 'favprobe_owner'], $starCfg);
$m = $favBy($j);
check('§13 uploads: the reader\'s own state (on / off), on the two rows a stranger is shown (the banned one is not theirs to see)',
      !empty($j['success']) && count($j['rows'] ?? []) === 2 && $is($m, $fpHashLive, [true]) && $is($m, $fpHashOther, [false]) && !isset($m['null']), json_encode($j['rows'] ?? $j));
$j = $fpGet('api/user_uploads.php', $fpMag, ['user' => 'favprobe_owner'], $starCfg);
check('… and none at all for a reader who may not keep favourites', count($j['rows'] ?? []) === 2 && $favOf($j) === ['none', 'none'], json_encode($j['rows'] ?? $j));

$j = $fpGet('api/user_list_items.php', $fpStar, ['list' => (string)$fpList], $starCfg);
$m = $favBy($j);
check('§13 a list, somebody else\'s: the reader\'s own state on each row (the banned one is not theirs to see)',
      !empty($j['success']) && count($j['rows'] ?? []) === 2 && $is($m, $fpHashLive, [true]) && $is($m, $fpHashOther, [false]), json_encode($j['rows'] ?? $j));
$j = $fpGet('api/user_list_items.php', $fpOwner, ['list' => (string)$fpList], $starCfg);
check('… the owner\'s own list read without index.magnet: no hash on a row, so no `fav` either',
      !empty($j['success']) && count($j['rows'] ?? []) === 3 && $hashes($j) === [null, null, null] && $favOf($j) === ['none', 'none', 'none'], json_encode($j['rows'] ?? $j));

$j = $fpGet('api/user_votes.php', $fpStar, ['user' => 'favprobe_owner'], $starCfg);
$m = $favBy($j);
check('§13 likes: the reader\'s own state on each row — never the owner\'s (they keep both)',
      !empty($j['success']) && count($j['rows'] ?? []) === 2 && $is($m, $fpHashLive, [true]) && $is($m, $fpHashOther, [false]), json_encode($j['rows'] ?? $j));
$j = $fpGet('api/user_votes.php', $fpNoView, ['user' => 'favprobe_owner'], $starCfg);
check('… and none for a reader who may not find a hash', count($j['rows'] ?? []) === 2 && $favOf($j) === ['none', 'none'], json_encode($j['rows'] ?? $j));
$j = $fpGet('api/user_descriptions.php', $fpStar, ['user' => 'favprobe_owner'], $starCfg);
$m = $favBy($j);
check('§13 descriptions: the row carries the reader\'s own state',
      !empty($j['success']) && count($j['rows'] ?? []) === 1 && $is($m, $fpHashLive, [true]), json_encode($j['rows'] ?? $j));
$j = $fpGet('api/user_descriptions.php', $fpNoView, ['user' => 'favprobe_owner'], $starCfg);
check('… and none for a reader who may not find a hash', count($j['rows'] ?? []) === 1 && $favOf($j) === ['none'], json_encode($j['rows'] ?? $j));
$fmSrc = (string)file_get_contents($root . '/includes/favourites.php');
$fmBody = preg_match('/function favMarkRows\(.*?\n\}/s', $fmSrc, $mm) ? $mm[0] : '';
check('… one question for the page: favMarkRows() asks favMarkFor() once, outside any loop',
      $fmBody !== '' && substr_count($fmBody, 'favMarkFor(') === 1 && !preg_match('/foreach\s*\([^)]*\)\s*\{[^}]*favMarkFor\(/s', $fmBody), $fmBody === '' ? 'favMarkRows() not found' : '');
foreach (['api/user_favourites.php', 'api/user_uploads.php', 'api/user_list_items.php', 'api/user_votes.php', 'api/user_descriptions.php'] as $ep) {
    check("… $ep asks it once, for the page it answers with", substr_count((string)file_get_contents($root . '/' . $ep), 'favMarkRows($db, $cfg, ') === 1);
}

$db->exec("DELETE FROM user_favourites WHERE user_id > 900000");
finish();
