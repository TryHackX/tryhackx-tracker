<?php
require_once __DIR__ . '/_lib.php';
require_once dirname(__DIR__) . '/includes/schema/steps.php';
$root = dirname(__DIR__);

function setDiff(array $want, array $have): string {
    sort($want); sort($have);
    return 'missing: ' . (implode(',', array_diff($want, $have)) ?: '—')
         . ' | extra: ' . (implode(',', array_diff($have, $want)) ?: '—');
}
function idsIn(string $src): array {
    preg_match_all('/[\'"\\\\]([a-z][a-z_]*\.[a-z_.]+)[\'"\\\\]/', $src, $m);
    $known = userPermissionList();
    return array_values(array_unique(array_filter($m[1] ?? [], fn($k) => isset($known[$k]))));
}

$GUEST = ['whitelist.view', 'stats.view', 'stats.timeline', 'home.stats',
          'rating.vote', 'content.submit', 'content.propose'];
$MEMBER = array_merge($GUEST, [
    'index.view', 'index.files', 'index.files_all', 'index.magnet', 'whitelist.add',
    'content.view', 'status.hash_check', 'sounds.use',
    'favourites.use', 'favourites.public', 'favourites.view_others', 'uploads.public',
    'lists.use', 'lists.public',
    'pm.send', 'pm.report', 'friends.use', 'directory.view',
    'shout.view', 'shout.post', 'shout.delete_own',
    'shout.edit_own',
    'profile.avatar',
    'profile.bio',
    'rating.public',
    'content.delete_own', 'content.public',
    'comment.view', 'comment.post', 'comment.edit_own', 'comment.delete_own',
    'content.report',
    'comment.reply',
    'content.images', 'comment.images',
    'info.resize',
    'images.public',
    'tags.add', 'tags.create', 'tags.favourite',
    'images.upload', 'images.link',
    'tags.categorize', 'whitelist.request',
]);
$VERIFIED = array_merge($MEMBER, ['index.browse', 'index.search']);
$REGISTERED = array_merge($GUEST, ['index.view']);
$PREMIUM = ['profile.cover', 'shout.upload_emote'];
$MODERATOR = ['panel.access', 'panel.reports.view', 'panel.reports.status', 'panel.reports.block',
              'panel.reports.email', 'panel.reports.archive', 'panel.appeals.resolve',
              'panel.whitelist.view', 'panel.whitelist.add', 'panel.whitelist.ban',
              'panel.whitelist.meta', 'panel.whitelist.content',
              'panel.users.view', 'panel.users.notify',
              'index.view', 'index.browse', 'index.search', 'index.files', 'index.magnet',
              'whitelist.view', 'whitelist.add', 'stats.view', 'stats.timeline', 'home.stats',
              'rating.vote', 'content.submit', 'content.propose', 'content.view',
              'shout.view', 'shout.post', 'shout.delete_own', 'shout.moderate',
              'shout.edit_any',
              'content.delete_any',
              'comment.view', 'comment.post', 'comment.moderate',
              'panel.reports.comments.view', 'panel.reports.comments.handle',
              'panel.reports.descriptions.view', 'panel.reports.descriptions.handle',
              'panel.reports.shouts.view', 'panel.reports.shouts.handle',
              'panel.reports.images.view', 'panel.reports.images.handle',
              'comment.reply',
              'panel.moderation.view', 'panel.moderation.handle',
              'panel.images.view', 'panel.images.manage',
              'tags.add', 'tags.create', 'tags.moderate', 'panel.tags.view', 'tags.favourite',
              'images.upload', 'images.link', 'tags.categorize', 'whitelist.request',
              'panel.reports.torrents.view', 'panel.reports.torrents.handle'];

$known = userPermissionList();
$ghosts = [];
foreach (userGroupPresets() as $slug => $preset) {
    foreach ($preset['perms'] as $p) if (!isset($known[$p])) $ghosts[] = "$slug:$p";
}
check('every id named by a preset is a registered permission', $ghosts === [], implode(' ', $ghosts));
check('… and every preset has a label, an about line and at least one id',
      count(array_filter(userGroupPresets(), fn($p) => ($p['label'] ?? '') !== '' && ($p['about'] ?? '') !== '' && count($p['perms'] ?? []) > 0))
      === count(userGroupPresets()));

$presets = userGroupPresets();
check('the verified preset is the verified row of the matrix',
      array_values(array_diff($VERIFIED, $presets['verified']['perms'])) === []
      && array_values(array_diff($presets['verified']['perms'], $VERIFIED)) === [],
      setDiff($VERIFIED, $presets['verified']['perms']));
check('the member preset is the guest preset and the search page to look at',
      $presets['member']['perms'] === ['stats.view', 'stats.timeline', 'home.stats', 'index.view'],
      implode(',', $presets['member']['perms']));
check('the premium preset is exactly the two paid extras',
      array_values(array_diff($PREMIUM, $presets['premium']['perms'])) === []
      && array_values(array_diff($presets['premium']['perms'], $PREMIUM)) === [],
      setDiff($PREMIUM, $presets['premium']['perms']));
check('the moderator preset is the moderator row of the matrix',
      array_values(array_diff($MODERATOR, $presets['moderator']['perms'])) === []
      && array_values(array_diff($presets['moderator']['perms'], $MODERATOR)) === [],
      setDiff($MODERATOR, $presets['moderator']['perms']));
check('no panel id is anywhere near the premium preset',
      array_filter($presets['premium']['perms'], 'userIsPanelPermission') === []);
check('and neither the member nor the verified preset keeps a paid extra',
      !array_intersect(['profile.cover', 'shout.upload_emote'], $presets['member']['perms'])
      && !array_intersect(['profile.cover', 'shout.upload_emote'], $presets['verified']['perms']));

$schemaSrc = schemaSource();
preg_match_all('/INSERT IGNORE INTO `user_groups`.*?VALUES(.*?)"\s*[,)]/s', $schemaSrc, $seedM);
$seedFor = [];
foreach ($seedM[1] ?? [] as $stmt) {
    foreach (['guest', 'member', 'admin', 'moderator', 'premium'] as $slug) {
        if (str_contains($stmt, "('" . $slug . "'")) $seedFor[$slug] = array_merge($seedFor[$slug] ?? [], idsIn($stmt));
    }
}
check('the seed statements were found at all', isset($seedFor['moderator'], $seedFor['premium'], $seedFor['member']),
      implode(',', array_keys($seedFor)));
check('the premium SEED carries exactly the paid extras',
      array_values(array_diff($PREMIUM, $seedFor['premium'] ?? [])) === []
      && array_values(array_diff($seedFor['premium'] ?? [], $PREMIUM)) === [],
      setDiff($PREMIUM, $seedFor['premium'] ?? []));
$modSeedPlus = array_unique(array_merge($seedFor['moderator'] ?? [],
                                        ['shout.view', 'shout.post', 'shout.delete_own', 'shout.moderate'],
                                        ['content.view'],
                                        ['shout.edit_any'],
                                        ['content.delete_any'],
                                        ['comment.view', 'comment.post', 'comment.moderate'],
                                        ['panel.reports.comments.view', 'panel.reports.comments.handle',
                                         'panel.reports.descriptions.view', 'panel.reports.descriptions.handle',
                                         'panel.reports.shouts.view', 'panel.reports.shouts.handle'],
                                        ['panel.reports.images.view', 'panel.reports.images.handle'],
                                        ['comment.reply'],
                                        ['panel.moderation.view', 'panel.moderation.handle'],
                                        ['panel.images.view', 'panel.images.manage'],
                                        ['tags.add', 'tags.create', 'tags.moderate', 'panel.tags.view'],
                                        ['tags.favourite'],
                                        ['images.upload', 'images.link'],
                                        ['tags.categorize', 'whitelist.request'],
                                        ['panel.reports.torrents.view', 'panel.reports.torrents.handle']));
check('the moderator preset and the moderator seed agree',
      array_values(array_diff($modSeedPlus, $presets['moderator']['perms'])) === []
      && array_values(array_diff($presets['moderator']['perms'], $modSeedPlus)) === [],
      setDiff($modSeedPlus, $presets['moderator']['perms']));

$perms = function (PDO $db, string $slug): array {
    $j = json_decode((string)$db->query("SELECT permissions FROM user_groups WHERE slug = " . $db->quote($slug))->fetchColumn(), true);
    $k = array_keys(array_filter(is_array($j) ? $j : []));
    sort($k);
    return $k;
};
$sdb = testScratch();
$sdb->exec("INSERT INTO settings (`key`,`value`) VALUES ('schema_version','0')");
$scfg = [];
foreach ($sdb->query("SELECT `key`,`value` FROM settings")->fetchAll() as $r) $scfg[$r['key']] = $r['value'];
ensureSchema($sdb, $scfg);

foreach (['guest' => $GUEST, 'member' => $REGISTERED, 'verified' => $VERIFIED, 'premium' => $PREMIUM, 'moderator' => $MODERATOR] as $slug => $want) {
    $have = $perms($sdb, $slug);
    check("a new install's `$slug` group is the matrix row, exactly",
          array_values(array_diff($want, $have)) === [] && array_values(array_diff($have, $want)) === [],
          setDiff($want, $have));
}
$caps = userCapabilityPermissions();
sort($caps);
$freshAdmin = $perms($sdb, 'admin');
check("a new install's admin group stores every capability and no consent id",
      $freshAdmin === $caps, setDiff($caps, $freshAdmin));
$freshHas = [];
foreach (USER_RECOMMENDED_SLUGS as $slug) $freshHas[$slug] = $perms($sdb, $slug);
$prem = $sdb->query("SELECT * FROM user_groups WHERE slug = 'premium'")->fetch(PDO::FETCH_ASSOC);
check('premium is a system group, is never the default, and sits between member and moderator',
      $prem && (int)$prem['is_system'] === 1 && (int)$prem['is_default'] === 0
      && (int)$prem['priority'] > 1 && (int)$prem['priority'] < 500, json_encode($prem ? array_diff_key($prem, ['permissions' => 1]) : null));
check('… has a colour of its own and says that uploads still wait for a moderator',
      $prem && trim((string)$prem['color']) !== '' && $prem['color'] !== ($sdb->query("SELECT color FROM user_groups WHERE slug='moderator'")->fetchColumn())
      && stripos((string)$prem['description'], 'moderator') !== false, (string)($prem['description'] ?? ''));
check('… and the default group for a new account is still `member`',
      (string)($scfg['users_default_group'] ?? '') === 'member'
      && (int)$sdb->query("SELECT is_default FROM user_groups WHERE slug = 'member'")->fetchColumn() === 1);
check('the order book exists on a fresh install, with the key that makes a retry harmless',
      schemaTableExists($sdb, 'user_group_orders')
      && schemaIndexExists($sdb, 'user_group_orders', 'uq_ugo_client_order'));

$sdb->exec("UPDATE user_groups SET permissions = " . $sdb->quote(json_encode([
    'whitelist.view' => true, 'stats.view' => true, 'stats.timeline' => true, 'home.stats' => true,
    'rating.vote' => true, 'content.submit' => true, 'content.propose' => true, 'content.view' => true,
    'index.files_all' => true, 'status.hash_check' => true, 'sounds.use' => true,
    'favourites.use' => true, 'favourites.public' => true, 'favourites.view_others' => true, 'uploads.public' => true,
    'lists.use' => true, 'lists.public' => true,
    'pm.send' => true, 'pm.report' => true, 'friends.use' => true, 'directory.view' => true,
    'shout.view' => true, 'shout.post' => true, 'shout.delete_own' => true,
    'profile.avatar' => true, 'profile.cover' => true,
    'shout.moderate' => true,
])) . " WHERE slug = 'member'");
$sdb->exec("DELETE FROM user_groups WHERE slug = 'premium'");
$sdb->exec("DELETE FROM settings WHERE `key` IN ('schema_once_v71_group_matrix', 'schema_grant_v72_shout_edit', 'schema_grant_v74_profile_bio', 'schema_grant_v75_rating_public', 'schema_grant_v81_content', 'schema_grant_v83_comments', 'schema_grant_v84_reports', 'schema_grant_v88_replies', 'schema_grant_v94_moderation', 'schema_grant_v96_images', 'schema_grant_v99_info_resize', 'schema_grant_v100_images_public', 'schema_grant_v107_tags', 'schema_grant_v110_tag_favourites', 'schema_grant_v112_image_places', 'schema_grant_v114_tag_categorize', 'schema_grant_v114_wl_request', 'schema_grant_v115_torrent_reports')");
$prodAdminLacks = ['content.delete_own', 'content.delete_any', 'content.public', 'comment.view', 'comment.post',
                   'comment.edit_own', 'comment.delete_own', 'comment.moderate', 'content.report',
                   'panel.reports.comments.view', 'panel.reports.comments.handle', 'panel.reports.descriptions.view',
                   'panel.reports.descriptions.handle', 'panel.reports.shouts.view', 'panel.reports.shouts.handle', 'comment.reply',
                   'panel.moderation.view', 'panel.moderation.handle', 'panel.moderation.rules', 'panel.moderation.clean', 'images.public'];
$prodAdmin = array_values(array_diff(array_keys(userPermissionList()), $prodAdminLacks));
$sdb->exec("UPDATE user_groups SET permissions = " . $sdb->quote(json_encode(array_fill_keys($prodAdmin, true))) . " WHERE slug = 'admin'");
trackerSchemaDataMigrations($sdb, $scfg);
$after = $perms($sdb, 'member');
check('the migration puts the missing matrix ids on an existing member group',
      array_values(array_diff($MEMBER, $after)) === [], setDiff($MEMBER, $after));
check('… removes profile.cover, which is the ONE thing it removes',
      !in_array('profile.cover', $after, true));
check('… and leaves what the operator added by hand exactly where it was',
      in_array('shout.moderate', $after, true), implode(',', $after));
check('… creating the premium group if it is not there', $perms($sdb, 'premium') === ['profile.cover', 'shout.upload_emote'],
      implode(',', $perms($sdb, 'premium')));
$adminAfter = $perms($sdb, 'admin');
$prodConsent = array_values(array_intersect($prodAdmin, userConsentPermissions()));
$wantAdmin = array_values(array_unique(array_merge(userCapabilityPermissions(), $prodConsent)));
sort($wantAdmin);
check('the migration gives the owner\'s admin group every capability it lacked (the matrix\'s empty boxes), and keeps what it had',
      $adminAfter === $wantAdmin, setDiff($wantAdmin, $adminAfter));
check('… but NOT the consent it never gave (content.public): what others may see of an administrator is a grant somebody gives',
      !in_array('content.public', $adminAfter, true) && count($prodConsent) === 4);
$sdb->exec("DELETE FROM settings WHERE `key` = 'schema_once_v71_group_matrix'");
trackerSchemaDataMigrations($sdb, $scfg);
check('running it a second time changes nothing', $perms($sdb, 'member') === $after, setDiff($after, $perms($sdb, 'member')));
$sdb->exec("UPDATE user_groups SET permissions = JSON_REMOVE(permissions, '$.\"index.magnet\"') WHERE slug = 'member'");
trackerSchemaDataMigrations($sdb, $scfg);
check('a permission the operator removes afterwards is not resurrected',
      !in_array('index.magnet', $perms($sdb, 'member'), true));
$sdb->exec("UPDATE user_groups SET permissions = JSON_REMOVE(permissions, '$.\"panel.audit.view\"', '$.\"shout.emote_auto\"', '$.\"favourites.public\"') WHERE slug = 'admin'");
trackerSchemaDataMigrations($sdb, $scfg);
$again = $perms($sdb, 'admin');
check('a capability missing from the admin group\'s stored list comes back at the next pass (an id granted to nobody included)',
      in_array('panel.audit.view', $again, true) && in_array('shout.emote_auto', $again, true), implode(',', $again));
check('… and a consent id taken off it is not given back', !in_array('favourites.public', $again, true));
$sdb->exec("UPDATE user_groups SET permissions = '{}' WHERE slug = 'admin'");
$sdb->exec("UPDATE user_groups SET permissions = '{}' WHERE slug = 'premium'");
$named = schemaGrantOnce($sdb, 'gm_admin_copy_probe', ['premium' => ['shout.emote_auto', 'lists.public']]);
check('a grant gives the admin group the capability it grants, never the consent id beside it, and counts only the group it names',
      $named === 1 && $perms($sdb, 'admin') === ['shout.emote_auto'] && $perms($sdb, 'premium') === ['lists.public', 'shout.emote_auto'],
      $named . ' | admin ' . implode(',', $perms($sdb, 'admin')) . ' | premium ' . implode(',', $perms($sdb, 'premium')));

$db = getDb();
$cfg = getSettings($db);
ensureSchema($db, $cfg);
$GLOBALS['db'] = $db;
$cfgOn = array_merge($cfg, ['users_enabled' => '1', 'users_require_email_verify' => '1',
                            'avatars_enabled' => '1', 'covers_enabled' => '1',
                            'avatar_default' => 'generated', 'avatar_default_sha' => '', 'cover_default_sha' => '']);
$GLOBALS['cfg'] = $cfgOn;

$gmUser = function (string $name) use ($db, $cfgOn): int {
    $st = $db->prepare("SELECT id FROM users WHERE username = ?");
    $st->execute([$name]);
    if ($id = (int)$st->fetchColumn()) userDeleteCascade($db, $id);
    $r = userCreate($db, $cfgOn, $name, $name . '@example.org', 'Kwiat-Lampa-7!', '127.0.0.1');
    $id = (int)($r['user']['id'] ?? 0);
    if ($id > 0) $db->prepare("UPDATE users SET email_verified = 1 WHERE id = ?")->execute([$id]);
    return $id;
};
$gmUid = $gmUser('gmtest_cover');
$premGid = (int)$db->query("SELECT id FROM user_groups WHERE slug = 'premium'")->fetchColumn();
$coverSha = str_repeat('ab', 20);
$db->prepare("UPDATE users SET cover_sha = ?, cover_x = 30, cover_y = 70, cover_zoom = 1.5 WHERE id = ?")
   ->execute([$coverSha, $gmUid]);
$row = fn() => $db->query("SELECT * FROM users WHERE id = " . (int)$gmUid)->fetch(PDO::FETCH_ASSOC);

check('the premium group is on this database too', $premGid > 0);
check('a member without profile.cover has their cover LEFT ALONE in the database',
      (string)$row()['cover_sha'] === $coverSha);
check('… and it is not painted', userCoverFor($row(), '/', $cfgOn, $db) === null);
$cfgDef = array_merge($cfgOn, ['cover_default_sha' => str_repeat('cd', 20)]);
$drawnDefault = userCoverFor($row(), '/', $cfgDef, $db);
check('… while the site default cover still paints', is_array($drawnDefault) && $drawnDefault['default'] === true);

userGrantGroup($db, $gmUid, $premGid, null, 'test', 'groups_matrix', false);
$drawn = userCoverFor($row(), '/', $cfgOn, $db);
check('the moment the group arrives the cover is painted again, with its framing intact',
      is_array($drawn) && $drawn['default'] === false && (float)$drawn['x'] === 30.0 && (float)$drawn['zoom'] === 1.5,
      json_encode($drawn));

userRevokeGroup($db, $gmUid, $premGid, false);
check('and when it lapses it goes back to not being painted', userCoverFor($row(), '/', $cfgOn, $db) === null);
check('… with the row still saying exactly what it said before any of this',
      (string)$row()['cover_sha'] === $coverSha && (float)$row()['cover_zoom'] === 1.5);
check('a row with no account id is drawn as before',
      is_array(userCoverFor(['username' => 'x', 'cover_sha' => $coverSha], '/', $cfgOn, $db)));
$gmAdmin = $gmUser('gmtest_admincover');
$adminGid = (int)$db->query("SELECT id FROM user_groups WHERE slug = 'admin'")->fetchColumn();
$db->prepare("DELETE FROM user_group_members WHERE user_id = ?")->execute([$gmAdmin]);
userGrantGroup($db, $gmAdmin, $adminGid, null, 'test', 'groups_matrix', false);
$db->prepare("UPDATE users SET cover_sha = ? WHERE id = ?")->execute([$coverSha, $gmAdmin]);
$adminRow = $db->query("SELECT * FROM users WHERE id = " . (int)$gmAdmin)->fetch(PDO::FETCH_ASSOC);
$adminJsonWas = $db->query("SELECT permissions FROM user_groups WHERE slug = 'admin'")->fetchColumn();
try {
    $db->exec("UPDATE user_groups SET permissions = JSON_REMOVE(permissions, '$.\"profile.cover\"') WHERE slug = 'admin'");
    userPermissionsForget();
    $adminStored = json_decode((string)$db->query("SELECT permissions FROM user_groups WHERE slug = 'admin'")->fetchColumn(), true) ?: [];
    check('an account only in the admin group keeps its cover painted, even while that group stores no profile.cover',
          $adminGid > 0 && empty($adminStored['profile.cover']) && is_array(userCoverFor($adminRow, '/', $cfgOn, $db)));
} finally {
    $db->prepare("UPDATE user_groups SET permissions = ? WHERE slug = 'admin'")->execute([$adminJsonWas]);
    userPermissionsForget();
}
userDeleteCascade($db, $gmAdmin);
$acctSrc = (string)file_get_contents($root . '/templates/partials/account/card_cover.php');
check('a member without profile.cover is told which group gives one, not warned',
      str_contains($acctSrc, "account.media_cover_with") && !str_contains($acctSrc, "'perm' => 'profile.cover'"));

check('the account page tells them the picture is still there',
      str_contains($acctSrc, "account.media_cover_kept")
      && str_contains(__('account.media_cover_kept'), 'not being shown'));

$clientId = 0;
try {
    $db->prepare("INSERT INTO api_clients (label, key_id, secret_hash, secret_hint, scope) VALUES ('groups-matrix-test', ?, ?, 'xxxx', 'shop')")
       ->execute([bin2hex(random_bytes(8)), hash('sha256', 'not-a-real-secret')]);
    $clientId = (int)$db->lastInsertId();
} catch (\Throwable $e) { check('a scratch api client could be made', false, $e->getMessage()); }

$order = 'GM-' . bin2hex(random_bytes(4));
$mkRow = fn(string $id) => ['client_id' => $clientId, 'order_id' => $id, 'user_id' => $gmUid,
                            'group_id' => $premGid, 'action' => 'grant', 'duration' => '1m',
                            'until' => null, 'prev_member' => false, 'prev_expires_at' => null,
                            'new_expires_at' => date('Y-m-d H:i:s', time() + 30 * 86400)];
check('the first claim of an order id wins', userOrderClaim($db, $mkRow($order)) === true);
check('… and the second does not', userOrderClaim($db, $mkRow($order)) === false);
$stored = userOrderFind($db, $clientId, $order);
check('… leaving one row, complete, for the retry to be answered from',
      $stored !== null && (int)$stored['user_id'] === $gmUid && $stored['new_expires_at'] !== null
      && (int)$db->query("SELECT COUNT(*) FROM user_group_orders WHERE order_id = " . $db->quote($order))->fetchColumn() === 1);
check('another key sending the same order id is a different order',
      userOrderFind($db, $clientId + 100000, $order) === null);
check('an order id is printable text, at most 64 characters',
      userValidOrderId('SHOP-2026-000412') && userValidOrderId('a') && !userValidOrderId('')
      && !userValidOrderId(str_repeat('a', 65)) && !userValidOrderId(" leading")
      && !userValidOrderId("new\nline"));

check('`shop` is a scope a key can be given', in_array('shop', apiClientScopes(), true));
check('… and `auth` never was, which the guide used to say it was', !in_array('auth', apiClientScopes(), true));
$src = fn(string $f) => (string)file_get_contents($root . '/' . $f);
foreach (['api/v1/users_lookup.php', 'api/v1/users_grant.php', 'api/v1/users_revoke.php'] as $f) {
    check("$f is open to a shop key", str_contains($src($f), "apiRequireScope(\$client, 'users', 'shop')"));
}
$onlyUsersScope = function (string $f) use ($src): bool {
    $s = $src($f);
    return str_contains($s, "apiRequireScope(\$client, 'users');")
        && !str_contains($s, "apiRequireScope(\$client, 'users', 'shop')");
};
check('v1/users/provision is NOT open to a shop key: it creates accounts',
      $onlyUsersScope('api/v1/users_provision.php'));
foreach (['login', 'logout', 'verify', 'merge', 'status'] as $b) {
    check("v1/auth/$b is NOT open to a shop key either", $onlyUsersScope("api/v1/auth_$b.php"));
}
check('a key with the shop scope may be told to demand no fields', apiScopeFields('shop') === []);
check('the key dialog offers the scope and says what it withholds',
      str_contains($src('templates/admin/whitelist.php'), 'value="shop"')
      && str_contains(testScripts('admin-wl-'), "shop: ['v1/users/lookup', 'v1/users/grant', 'v1/users/revoke']"));
check('the guide has a chapter on selling a group', str_contains($src('templates/pages/apidocs.php'), 'apidocs.h_shop'));
check('the three v1 endpoints write a named audit action, not the fallback',
      auditEndpointAction('v1/users/grant') === 'user.grant'
      && auditEndpointAction('v1/users/revoke') === 'user.revoke'
      && auditEndpointAction('v1/users/provision') === 'user.create');
check('… and those actions are in a group the panel can filter by',
      auditGroupOf('user.grant') === 'users' && auditGroupOf('user.create') === 'users');

$unverUid = (function (PDO $db, array $cfg): int {
    $st = $db->prepare("SELECT id FROM users WHERE username = ?");
    $st->execute(['gmtest_unver']);
    if ($id = (int)$st->fetchColumn()) userDeleteCascade($db, $id);
    $r = userCreate($db, $cfg, 'gmtest_unver', 'gmtest_unver@example.org', 'Kwiat-Lampa-7!', '127.0.0.1');
    return (int)($r['user']['id'] ?? 0);
})($db, $cfgOn);
check('an unverified account is told why its new group does nothing yet',
      userGrantEffective($db, $cfgOn, userFindById($db, $unverUid)) === ['effective' => false, 'reason' => 'email_unverified']);
check('… and a verified one that nothing else is wrong with is simply effective',
      userGrantEffective($db, $cfgOn, userFindById($db, $gmUid)) === ['effective' => true, 'reason' => '']);
$db->prepare("UPDATE users SET status = 'banned', banned_until = NULL WHERE id = ?")->execute([$gmUid]);
check('… a banned one is told that instead',
      (userGrantEffective($db, $cfgOn, userFindById($db, $gmUid))['reason'] ?? '') === 'banned');
$db->prepare("UPDATE users SET status = 'active' WHERE id = ?")->execute([$gmUid]);
check('… and with the verification gate off, an unconfirmed address is not a reason',
      userGrantEffective($db, array_merge($cfgOn, ['users_require_email_verify' => '0']), userFindById($db, $unverUid))['effective'] === true);

$registry = array_keys(userPermissionList());
$sorted = function (array $a): array { $a = array_values(array_unique($a)); sort($a); return $a; };
foreach (USER_RECOMMENDED_SLUGS as $slug) {
    $rec = userGroupRecommended($slug);
    check("`$slug` has a recommended set, and every id in it is registered",
          is_array($rec) && $rec !== [] && array_values(array_diff($rec, $registry)) === [], json_encode($rec));
}
check('the admin group\'s recommended set is every registered id — computed from the registry, in its order',
      userGroupRecommended('admin') === $registry, count(userGroupRecommended('admin') ?? []) . ' of ' . count($registry));
$usersSrc = (string)file_get_contents($root . '/includes/permissions.php');
check('… never typed out (the function asks userPermissionList())',
      (bool)preg_match("/if \(\\\$slug === 'admin'\) return array_keys\(userPermissionList\(\)\);/", $usersSrc));
foreach (['guest', 'member', 'premium', 'moderator'] as $slug) {
    check("`$slug`'s recommended set IS its preset, so the editor's \"Start from\" and \"Recommended\" cannot say two things",
          $sorted(userGroupRecommended($slug) ?? []) === $sorted($presets[$slug]['perms'] ?? ['?']),
          setDiff($presets[$slug]['perms'] ?? [], userGroupRecommended($slug) ?? []));
}
$enDict = include $root . '/lang/en.php';
$plDict = include $root . '/lang/pl.php';
$labelDrift = [];
foreach (USER_RECOMMENDED_SLUGS as $slug) {
    $l = userGroupRecommendedLabel($slug);
    if (($enDict['a.users.rec_name_' . $slug] ?? null) !== $l['label'] || ($enDict['a.users.rec_about_' . $slug] ?? null) !== $l['about']
        || trim((string)($plDict['a.users.rec_name_' . $slug] ?? '')) === '' || trim((string)($plDict['a.users.rec_about_' . $slug] ?? '')) === '') {
        $labelDrift[] = $slug;
    }
}
check('every recommended set has its name and line in both languages, the English word for word the preset\'s', $labelDrift === [], implode(',', $labelDrift));
$presetDrift = [];
foreach (userGroupPresets() as $slug => $p) {
    if (($enDict['a.users.rec_name_' . $slug] ?? null) !== ($p['label'] ?? '') || ($enDict['a.users.rec_about_' . $slug] ?? null) !== ($p['about'] ?? '')
        || trim((string)($plDict['a.users.rec_name_' . $slug] ?? '')) === '' || trim((string)($plDict['a.users.rec_about_' . $slug] ?? '')) === '') {
        $presetDrift[] = $slug;
    }
}
$fgSrc = (string)file_get_contents($root . '/api/admin/fetch_groups.php');
check('1.73.0: every preset has its name and line in both languages, the English word for word the preset\'s — and the groups endpoint answers them so',
      $presetDrift === [] && count(userGroupPresets()) >= 7 && str_contains($fgSrc, "['label' => 'a.users.rec_name_', 'about' => 'a.users.rec_about_']")
      && str_contains($fgSrc, "'presets' => \$presets"), implode(',', $presetDrift));

$regEn = userPermissionList(true);
$permDrift = []; $permOrphan = [];
foreach ($regEn as $id => $words) {
    if (($enDict['perm.' . $id] ?? null) !== $words || trim((string)($plDict['perm.' . $id] ?? '')) === '' || ($plDict['perm.' . $id] ?? '') === $words) {
        $permDrift[] = $id;
    }
}
foreach (array_keys($enDict) as $k) if (str_starts_with($k, 'perm.') && !isset($regEn[substr($k, 5)])) $permOrphan[] = $k;
check('1.73.0: every registered permission has its words in both languages (perm.<id>), the English the registry\'s own, the Polish its own',
      $permDrift === [] && count($regEn) === count($registry), implode(',', $permDrift));
check('… and no perm.* words for an id the registry does not know', $permOrphan === [], implode(',', $permOrphan));
$plWords = array_map(fn($id) => (string)($plDict['perm.' . $id] ?? ''), array_keys($regEn));
check('… no two permissions read the same in Polish (or in English)', count(array_unique($plWords)) === count($plWords) && count(array_unique($regEn)) === count($regEn));
$GLOBALS['__lang']['current'] = null; langInvalidate(); langInit(['default_language' => 'pl'], null);
$regPl = userPermissionList();
$GLOBALS['__lang']['current'] = null; langInvalidate(); langInit(['default_language' => 'en'], null);
check('… userPermissionList() says them in the reader\'s language — the same ids, in the same order (Polish here), and the English on request',
      array_keys($regPl) === array_keys($regEn) && ($regPl['panel.audit.view'] ?? '') === ($plDict['perm.panel.audit.view'] ?? '?')
      && ($regPl['index.view'] ?? '') === ($plDict['perm.index.view'] ?? '?') && userPermissionList() === $regEn,
      ($regPl['index.view'] ?? '') . ' | ' . (userPermissionList()['index.view'] ?? ''));
$auJs = testScripts('admin-us-');
$asJs = (string)file_get_contents($root . '/assets/js/admin-shout.js');
check('… and the panel says them by the id (t.key(\'perm.\' + id)) — the Users and Settings pages\' bundles carry perm.',
      str_contains($auJs, "const permWords = (id) => (t.has('perm.' + id) ? t.key('perm.' + id) : (state.permList[id] || ''));")
      && substr_count($auJs, 'permWords(') >= 3 && !str_contains($auJs, "' — ' + desc")
      && str_contains($asJs, "t.has('perm.' + key) ? t.key('perm.' + key) : (permList[key] || '')")
      && (bool)preg_match("/langJsBridge\(\\\$baseUrl, \['js\.'[^\]]*'a\.users\.rec_'[^\]]*'perm\.'/", (string)file_get_contents($root . '/templates/admin/users.php'))
      && preg_match('/<script src="[^"]*i18n\.php\?[^"]*[=,]perm\./', urldecode(testSettingsPage())) === 1);
check('a group without a seed has no recommended set (a group the operator made has nothing to go back to)',
      userGroupRecommended('vip') === null && userGroupRecommended('grantprobe') === null && userGroupRecommended('') === null);
check('the guest\'s set is the public statistics and nothing else (whitelist page, search, descriptions, comments, writing: the operator\'s to open)',
      $sorted(userGroupRecommended('guest') ?? []) === $sorted(['stats.view', 'stats.timeline', 'home.stats']),
      implode(',', userGroupRecommended('guest') ?? []));
check('the member\'s is the guest\'s and the search page, the verified\'s the verified row, the premium\'s the two extras, the moderator\'s the moderator every install has',
      $sorted(userGroupRecommended('member') ?? []) === $sorted(['stats.view', 'stats.timeline', 'home.stats', 'index.view'])
      && $sorted(userGroupRecommended('verified') ?? []) === $sorted($VERIFIED) && $sorted(userGroupRecommended('premium') ?? []) === $sorted($PREMIUM)
      && $sorted(userGroupRecommended('moderator') ?? []) === $sorted($MODERATOR),
      setDiff($MODERATOR, userGroupRecommended('moderator') ?? []));
$exceed = [];
foreach (USER_RECOMMENDED_SLUGS as $slug) {
    $want = $slug === 'admin' ? userCapabilityPermissions() : (userGroupRecommended($slug) ?? []);
    $over = array_values(array_diff($want, $freshHas[$slug] ?? []));
    if ($over) $exceed[] = $slug . ': ' . implode(',', $over);
}
check('every recommended set is contained in what a new install ships ("add" changes nothing there)', isset($freshHas) && $exceed === [],
      implode(' | ', $exceed));

$consentIds = userConsentPermissions();
check('the consent ids are content.public, favourites.public, images.public, lists.public, rating.public and uploads.public',
      $sorted($consentIds) === ['content.public', 'favourites.public', 'images.public', 'lists.public', 'rating.public', 'uploads.public'], implode(',', $consentIds));
check('… every one registered, and consent + capabilities = the registry, with nothing in both',
      array_values(array_diff($consentIds, $registry)) === [] && array_intersect($consentIds, userCapabilityPermissions()) === []
      && $sorted(array_merge($consentIds, userCapabilityPermissions())) === $sorted($registry));
$codeFiles = [...testCode('includes', 'api', 'templates', 'tools'), $root . '/index.php', $root . '/api.php'];
$noComments = function (string $src): string {
    $o = '';
    foreach (token_get_all($src) as $tk) {
        if (is_array($tk) && in_array($tk[0], [T_COMMENT, T_DOC_COMMENT], true)) continue;
        $o .= is_array($tk) ? $tk[1] : $tk;
    }
    return $o;
};
$grantReads = []; $groupReads = []; $powerReads = []; $readFiles = [];
foreach ($codeFiles as $path) {
    $s = $noComments((string)file_get_contents($path));
    $rel = str_replace('\\', '/', substr($path, strlen($root) + 1));
    if (preg_match_all("/userIdHasGrantedPermission\s*\([^;]*?'([a-z_]+\.[a-z_.]+)'/", $s, $m)) {
        foreach ($m[1] as $id) { $grantReads[$id][] = $rel; $readFiles[$rel] = true; }
    }
    if (preg_match_all("/userGroupIdsWithPermission\s*\(\s*\\\$db\s*,\s*'([a-z_]+\.[a-z_.]+)'/", $s, $m)) {
        foreach ($m[1] as $id) { $groupReads[$id][] = $rel; $readFiles[$rel] = true; }
    }
    if (preg_match_all("/whoPermittedSql\s*\(\s*\\\$db\s*,\s*'([a-z_]+\.[a-z_.]+)'/", $s, $m)) {
        foreach ($m[1] as $id) $powerReads[$id][] = $rel;
    }
}
$whoSrc = $noComments((string)file_get_contents($root . '/includes/who.php'));
$whoMap = preg_match("/\\\$perm\s*=\s*\[\s*'fav'\s*=>\s*'([a-z_.]+)'\s*,\s*'votes'\s*=>\s*'([a-z_.]+)'\s*,\s*'lists'\s*=>\s*'([a-z_.]+)'\s*\]/", $whoSrc, $wm)
    && str_contains($whoSrc, 'userGroupIdsWithPermission($db, $perm)') ? [$wm[1], $wm[2], $wm[3]] : [];
foreach ($whoMap as $id) $groupReads[$id][] = 'includes/who.php (the sections\' map)';
check('the consent reads were found at all (not an empty haystack)', count($readFiles) >= 6 && count($whoMap) === 3,
      count($readFiles) . ' files; who.php map ' . json_encode($whoMap));
check('every id the code reads through userIdHasGrantedPermission() is a consent id, and every consent id is read that way',
      $sorted(array_keys($grantReads)) === $sorted($consentIds),
      'read: ' . implode(',', array_keys($grantReads)) . ' | list: ' . implode(',', $consentIds));
$acctSrc = (string)file_get_contents($root . '/templates/partials/account/card_media.php');
$otherGroupReads = array_values(array_diff(array_keys($groupReads), $consentIds));
check('every other id turned into SQL from the stored grants is profile.cover alone — "which groups give a cover", not consent',
      $otherGroupReads === ['profile.cover'] && ($groupReads['profile.cover'] ?? []) === ['templates/partials/account/card_media.php']
      && str_contains($acctSrc, "!in_array((string)\$accG['slug'], ['admin', 'guest'], true)"),
      json_encode($groupReads));
check('… and the who-has-this sections ask a consent grant each (favourites.public, rating.public, lists.public)',
      array_values(array_diff($whoMap, $consentIds)) === [] && $sorted($whoMap) === ['favourites.public', 'lists.public', 'rating.public'],
      implode(',', $whoMap));
check('the one power read that also counts the admin group (whoPermittedSql()) is never asked a consent id',
      $powerReads !== [] && array_intersect(array_keys($powerReads), $consentIds) === [], json_encode($powerReads));

$row = fn(string $slug, array $ids, array $extra = []) => ['id' => 0, 'slug' => $slug, 'permissions' => json_encode(array_fill_keys($ids, true) + $extra)];
$pm = userGroupRecommendedPlan($row('verified', array_merge(array_diff($VERIFIED, ['comment.reply', 'content.report']), ['shout.moderate']), ['no.such.id' => true, 'index.view' => false]));
check('a verified group two ids short with one extra: add = the two, a reset would remove the extra — an unregistered key is nobody\'s and is left alone',
      $pm['add'] === userPermissionsOrdered(['comment.reply', 'content.report']) && $pm['remove'] === ['shout.moderate'],
      json_encode(['add' => $pm['add'], 'remove' => $pm['remove']]));
$pmIdx = userGroupRecommendedPlan($row('verified', array_diff($VERIFIED, ['index.view']), ['index.view' => false]));
check('… a key stored as false is not held, so it is added', $pmIdx['add'] === ['index.view'], json_encode($pmIdx['add']));
$pg = userGroupRecommendedPlan($row('guest', ['stats.view', 'stats.timeline', 'home.stats', 'rating.vote', 'content.submit', 'content.propose']));
check('the owner\'s guest group (the legacy v24 grants): nothing to add; a reset would remove the three writing ids — "add" keeps them',
      $pg['add'] === [] && $sorted($pg['remove']) === $sorted(['rating.vote', 'content.submit', 'content.propose']), json_encode($pg));
$pmod = userGroupRecommendedPlan($row('moderator', $MODERATOR));
$pmodFresh = userGroupRecommendedPlan($row('moderator', array_merge($MODERATOR, ['index.files_all', 'favourites.use', 'favourites.public', 'favourites.view_others', 'uploads.public'])));
check('the moderator every install has: nothing either way; one a pre-1.72.0 NEW install made: "add" leaves its five, a reset would take them',
      $pmod['add'] === [] && $pmod['remove'] === [] && $pmodFresh['add'] === []
      && $sorted($pmodFresh['remove']) === $sorted(['index.files_all', 'favourites.use', 'favourites.public', 'favourites.view_others', 'uploads.public']));
$pa = userGroupRecommendedPlan($row('admin', $prodAdmin ?? []));
$pac = userGroupRecommendedPlan($row('admin', $prodAdmin ?? []), true);
check('the owner\'s admin group: add = the capabilities it lacks — its missing consent listed apart, and added only with $consent',
      $sorted($pa['add']) === $sorted(array_diff($prodAdminLacks ?? ['?'], ['content.public', 'images.public']))
      && $sorted($pa['consent_add']) === ['content.public', 'images.public']
      && $sorted($pac['add']) === $sorted($prodAdminLacks ?? ['?']) && $pac['consent'] === true && $pa['consent'] === false,
      json_encode(['add' => $pa['add'], 'consent_add' => $pa['consent_add']]));
check('… and a reset of the admin group would remove nothing: its set is every id, and never a capability',
      $pa['remove'] === [] && $pac['remove'] === []);
check('a group without a recommended set has no plan', userGroupRecommendedPlan($row('vip', ['index.view'])) === null);

$au = userGroupRecommendedAudit(['id' => 7, 'slug' => 'member'], 'reset', false, ['comment.reply'], ['shout.moderate']);
check('the audit line: group.recommend under Users, the group as its target, what was added and removed',
      $au['action'] === 'group.recommend' && $au['target_type'] === 'group' && $au['target_id'] === 'member'
      && $au['detail'] === ['group' => 'member', 'id' => 7, 'mode' => 'reset', 'consent' => false, 'added' => ['comment.reply'], 'removed' => ['shout.moderate']]
      && auditGroupOf('group.recommend') === 'users' && auditEndpointAction('admin/group_recommended') === 'group.recommend', json_encode($au));

$schemaSrc2 = schemaSource();
check('schemaGrantOnce() gives the admin group the capabilities each grant introduces (schemaAdminGrant())',
      (bool)preg_match('/function schemaGrantOnce\(.*?schemaAdminGrant\(\$db, array_merge\(.*?return \$changed;/s', $schemaSrc2));
check('… and every data-migration pass writes the whole registry\'s capabilities into it (not behind a once-marker)',
      (bool)preg_match("/schemaGrantOnce\(\\\$db, 'v24_content_rating'.*?\n    schemaAdminGrant\(\\\$db\);/s", $schemaSrc2)
      && !preg_match("/schemaOnce\(\\\$db, 'v89/", $schemaSrc2));
$agFrom = (int)strpos($schemaSrc2, 'function schemaAdminGrant(');
$agBody = $agFrom > 0 ? substr($schemaSrc2, $agFrom, max(0, (int)strpos($schemaSrc2, 'function schemaReportTexts(') - $agFrom)) : '';
check('schemaAdminGrant() adds capabilities and only those: never a consent id, never a removal',
      (bool)preg_match('/\$caps = userCapabilityPermissions\(\);.*?if \(empty\(\$cur\[\$p\]\)\) \{ \$cur\[\$p\] = true;/s', $agBody)
      && strlen($agBody) > 300 && !str_contains($agBody, 'unset('));
$saveSrc = (string)file_get_contents($root . '/api/admin/group_save.php');
check('the group editor\'s save keeps every capability on the admin group (its boxes are drawn ticked and disabled)',
      str_contains($saveSrc, "if (\$slug !== 'admin') return \$perms;") && str_contains($saveSrc, 'foreach (userCapabilityPermissions() as $p) $perms[$p] = true;'));
check('the Recommended endpoint is routed and, like group editing, owner-only (absent from the endpoint map)',
      apiKnows('admin/group_recommended') && adminEndpointPermission('admin/group_recommended') === null);

$db->prepare("DELETE o FROM user_group_orders o JOIN api_clients c ON c.id = o.client_id WHERE c.label = 'groups-matrix-test'")->execute();
$db->prepare("DELETE FROM user_group_orders WHERE client_id = ?")->execute([$clientId]);
$db->prepare("DELETE FROM api_clients WHERE label = 'groups-matrix-test'")->execute();
foreach ([$gmUid, $unverUid] as $id) if ($id > 0) userDeleteCascade($db, $id);
check('the scratch rows are gone',
      (int)$db->query("SELECT COUNT(*) FROM users WHERE username LIKE 'gmtest_%'")->fetchColumn() === 0
      && (int)$db->query("SELECT COUNT(*) FROM api_clients WHERE label = 'groups-matrix-test'")->fetchColumn() === 0);

finish();
