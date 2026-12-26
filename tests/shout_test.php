<?php
require_once __DIR__ . '/_lib.php';
$root = dirname(__DIR__);
require_once $root . '/includes/settings_catalog.php';

$db = getDb();
$cfg = getSettings($db);
ensureSchema($db, $cfg);
$cfg = getSettings($db, true);

check('the shouts table exists', (bool)$db->query("SHOW TABLES LIKE 'shouts'")->fetchColumn());
check('the shout_mentions table exists', (bool)$db->query("SHOW TABLES LIKE 'shout_mentions'")->fetchColumn());
check('users.shout_seen_id exists', schemaColumnExists($db, 'users', 'shout_seen_id'));
foreach (['is_system', 'pinned_at', 'pinned_by'] as $col) {
    check("shouts.$col exists", schemaColumnExists($db, 'shouts', $col));
}
check('shouts.user_id is nullable, because an announcement has nobody behind it',
      schemaColumnNullable($db, 'shouts', 'user_id'));
check('the pinned lookup has an index to answer from', schemaIndexExists($db, 'shouts', 'idx_shouts_pinned'));
$defaults = settingsFresh();
foreach (['shout_enabled' => '0', 'shout_placement' => 'home', 'shout_widget_rows' => '25', 'shout_page_rows' => '100',
          'shout_max_chars' => '500', 'shout_flood_seconds' => '5', 'shout_live_seconds' => '10',
          'shout_keep_rows' => '2000', 'shout_keep_days' => '30', 'shout_format' => 'bbcode', 'shout_rules' => '',
          'shout_nav' => '0', 'shout_live_seconds_guest' => '30', 'shout_system_lines' => '0'] as $k => $v) {
    check("the default for $k ships as '$v'", ($defaults[$k] ?? null) === $v, var_export($defaults[$k] ?? null, true));
}
foreach (['shout.view', 'shout.post', 'shout.delete_own', 'shout.moderate'] as $p) {
    check("$p is in the registry", isset(userPermissionList()[$p]));
}
check('the Member verified preset carries the three reading/writing ids, never shout.moderate',
      in_array('shout.view', userGroupPresets()['verified']['perms'], true)
      && in_array('shout.post', userGroupPresets()['verified']['perms'], true)
      && in_array('shout.delete_own', userGroupPresets()['verified']['perms'], true)
      && !in_array('shout.moderate', userGroupPresets()['verified']['perms'], true));
check('the moderator preset carries shout.moderate', in_array('shout.moderate', userGroupPresets()['moderator']['perms'], true));
$db->exec("DELETE FROM settings WHERE `key` = 'schema_grant_v63_shout'");
trackerSchemaDataMigrations($db, getSettings($db, true));
$cfg = getSettings($db, true);
check('the migration records its grant', isset($cfg['schema_grant_v63_shout']));
$mp = json_decode((string)$db->query("SELECT permissions FROM user_groups WHERE slug = 'member'")->fetchColumn(), true) ?: [];
check('… the member group reads, writes and removes its own', ($mp['shout.view'] ?? null) === true && ($mp['shout.post'] ?? null) === true
      && ($mp['shout.delete_own'] ?? null) === true && empty($mp['shout.moderate']), json_encode($mp));
$gp = json_decode((string)$db->query("SELECT permissions FROM user_groups WHERE slug = 'guest'")->fetchColumn(), true) ?: [];
check('… and a guest reads nothing until the operator says otherwise', empty($gp['shout.view']));
$modp = json_decode((string)$db->query("SELECT permissions FROM user_groups WHERE slug = 'moderator'")->fetchColumn(), true) ?: [];
check('… and the seeded moderator group may moderate a room it can also see',
      ($modp['shout.moderate'] ?? null) === true && ($modp['shout.view'] ?? null) === true, json_encode(array_keys($modp)));
check('with accounts off the legacy fallback closes the whole feature',
      !userLegacyDefault('shout.view') && !userLegacyDefault('shout.post') && !userLegacyDefault('shout.moderate'));

foreach (['edited_at', 'edited_by'] as $col) check("shouts.$col exists", schemaColumnExists($db, 'shouts', $col));
check('shout_mentions.late exists (a mention an edit added still counts)', schemaColumnExists($db, 'shout_mentions', 'late'));
foreach (['shout.edit_own', 'shout.edit_any'] as $p) check("$p is in the registry", isset(userPermissionList()[$p]));
$presets = userGroupPresets();
check('the Member verified preset corrects its own lines and never edits anybody else\'s',
      in_array('shout.edit_own', $presets['verified']['perms'], true) && !in_array('shout.edit_any', $presets['verified']['perms'], true));
check('the moderator preset edits anybody\'s', in_array('shout.edit_any', $presets['moderator']['perms'], true));
$gperms = function (string $slug) use ($db): array {
    $st = $db->prepare("SELECT permissions FROM user_groups WHERE slug = ?");
    $st->execute([$slug]);
    $j = json_decode((string)$st->fetchColumn(), true);
    return is_array($j) ? $j : [];
};
foreach (['member', 'moderator', 'guest'] as $slug) {
    $p = $gperms($slug);
    unset($p['shout.edit_own'], $p['shout.edit_any']);
    $db->prepare("UPDATE user_groups SET permissions = ? WHERE slug = ?")->execute([json_encode($p, JSON_UNESCAPED_SLASHES), $slug]);
}
$db->exec("DELETE FROM settings WHERE `key` = 'schema_grant_v72_shout_edit'");
trackerSchemaDataMigrations($db, getSettings($db, true));
$mp = $gperms('member');
$modp = $gperms('moderator');
$gp = $gperms('guest');
check('the v72 grant gives members shout.edit_own and nothing more',
      ($mp['shout.edit_own'] ?? null) === true && empty($mp['shout.edit_any']), json_encode(array_keys($mp)));
check('… and shout.edit_any to the moderator group ONLY', ($modp['shout.edit_any'] ?? null) === true, json_encode(array_keys($modp)));
check('… and a guest neither', empty($gp['shout.edit_own']) && empty($gp['shout.edit_any']));
check('… and it records its marker, so an operator who takes one away is not overruled next release',
      isset(getSettings($db, true)['schema_grant_v72_shout_edit']));
check('shout.edit_any never rides along with shout.moderate — they are two grants in the source',
      str_contains(schemaSource(), "'moderator' => ['shout.edit_any']"));

check('the room ships in chat order again', ($defaults['shout_order'] ?? null) === 'bottom', var_export($defaults['shout_order'] ?? null, true));
check('shoutOrder() reads anything but "top" as the chat order',
      shoutOrder([]) === 'bottom' && shoutOrder(['shout_order' => 'top']) === 'top'
      && shoutOrder(['shout_order' => 'bottom']) === 'bottom' && shoutOrder(['shout_order' => 'sideways']) === 'bottom');
$orderWas = $db->query("SELECT `value` FROM settings WHERE `key` = 'shout_order'")->fetchColumn();
setSetting($db, 'shout_order', 'top');
$db->exec("DELETE FROM settings WHERE `key` = 'schema_once_v72_shout_order_bottom'");
trackerSchemaDataMigrations($db, getSettings($db, true));
check('a stored "top" is moved back to "bottom" by the one-time v72 step',
      (string)$db->query("SELECT `value` FROM settings WHERE `key` = 'shout_order'")->fetchColumn() === 'bottom');
setSetting($db, 'shout_order', 'top');
trackerSchemaDataMigrations($db, getSettings($db, true));
check('… once: "top" chosen again afterwards is the operator\'s, and stays',
      (string)$db->query("SELECT `value` FROM settings WHERE `key` = 'shout_order'")->fetchColumn() === 'top');
if ($orderWas === false) $db->exec("DELETE FROM settings WHERE `key` = 'shout_order'");
else setSetting($db, 'shout_order', (string)$orderWas);

check('the edit window ships at ten minutes, 0 meaning no window at all, and a day at most',
      ($defaults['shout_edit_minutes'] ?? null) === '10' && shoutEditMinutes([]) === 10
      && shoutEditMinutes(['shout_edit_minutes' => '0']) === 0 && shoutEditMinutes(['shout_edit_minutes' => '-5']) === 0
      && shoutEditMinutes(['shout_edit_minutes' => '99999']) === 1440 && shoutEditMinutes(['shout_edit_minutes' => 'x']) === 0);
check('the delete-your-own window ships at ten minutes, 0 meaning no limit, and a day at most',
      ($defaults['shout_delete_own_minutes'] ?? null) === '10' && shoutDeleteOwnMinutes([]) === 10
      && shoutDeleteOwnMinutes(['shout_delete_own_minutes' => '0']) === 0
      && shoutDeleteOwnMinutes(['shout_delete_own_minutes' => '5000']) === 1440);

$dowPl = ['pon', 'wt', 'śr', 'czw', 'pt', 'sob', 'niedz'];
$dowEn = ['Mon', 'Tue', 'Wed', 'Thu', 'Fri', 'Sat', 'Sun'];
$dowOk = true;
for ($d = 1; $d <= 7; $d++) {
    $dowOk = $dowOk && langFor('pl', 'common.dow_' . $d) === $dowPl[$d - 1] && langFor('en', 'common.dow_' . $d) === $dowEn[$d - 1]
          && langFor('pl', 'js.common.dow_' . $d) === $dowPl[$d - 1] && langFor('en', 'js.common.dow_' . $d) === $dowEn[$d - 1];
}
check('seven short day names per language, in the server\'s dictionary and the browser\'s alike', $dowOk);
$lateThu = (new DateTimeImmutable('2026-01-15 23:30:00', new DateTimeZone('UTC')))->getTimestamp();
check('the day of the week is taken in the reader\'s zone (Thursday in UTC, Friday in Warsaw)',
      userDisplayDow($lateThu, new DateTimeZone('UTC')) === 4 && userDisplayDow($lateThu, new DateTimeZone('Europe/Warsaw')) === 5
      && userDisplayWeekday($lateThu, new DateTimeZone('UTC')) === __('common.dow_4')
      && userDisplayWeekday($lateThu, new DateTimeZone('Europe/Warsaw')) === __('common.dow_5'));
$clockNames = array_map(fn($t) => is_array($t) ? strtolower($t[1]) : '',
                        array_filter(token_get_all((string)file_get_contents($root . '/includes/db_clock.php')),
                                     fn($t) => is_array($t) && $t[0] === T_STRING));
check('… and never from a PHP locale', !array_intersect(['setlocale', 'strftime', 'intldateformatter'], $clockNames));

check('the feature needs accounts AND its own switch',
      !shoutEnabled(['users_enabled' => '0', 'shout_enabled' => '1'])
      && !shoutEnabled(['users_enabled' => '1'])
      && shoutEnabled(['users_enabled' => '1', 'shout_enabled' => '1']));
check('placement falls back to home', shoutPlacement([]) === 'home' && shoutPlacement(['shout_placement' => 'both']) === 'both'
      && shoutPlacement(['shout_placement' => 'nonsense']) === 'home');
check('format falls back to bbcode', shoutFormat([]) === 'bbcode' && shoutFormat(['shout_format' => 'plain']) === 'plain'
      && shoutFormat(['shout_format' => 'rtf']) === 'bbcode');
check('the room\'s default is one the site has on for shouts: a switched-off one gives way to the first that is on, and plain stays plain',
      shoutFormat(['shout_format' => 'flarum', 'rt_formats_shout' => 'bbcode,flarum']) === 'flarum'
      && shoutFormat(['shout_format' => 'flarum', 'rt_formats_shout' => 'markdown']) === 'markdown'
      && shoutFormat(['shout_format' => 'bbcode', 'rt_formats_shout' => 'markdown,flarum']) === 'markdown'
      && shoutFormat(['shout_format' => 'plain', 'rt_formats_shout' => 'markdown']) === 'plain');
check('plain offers no choice of format; the others offer what the site has on for shouts',
      shoutFormatChoices(['shout_format' => 'plain']) === ['plain'] && shoutFormatChoices([]) === ['bbcode', 'markdown']
      && shoutFormatChoices(['shout_format' => 'bbcode', 'rt_formats_shout' => 'markdown,flarum']) === ['markdown', 'flarum']);
check('0 seconds means no polling, 1 and 2 are raised to 3, and 9999 is lowered to 120',
      shoutLiveSeconds(['shout_live_seconds' => '0']) === 0 && shoutLiveSeconds(['shout_live_seconds' => '1']) === 3
      && shoutLiveSeconds(['shout_live_seconds' => '9999']) === 120 && shoutLiveSeconds([]) === 10);
check('the guest cadence is its own number, clamped on its own terms',
      shoutLiveSecondsGuest([]) === 30 && shoutLiveSecondsGuest(['shout_live_seconds_guest' => '0']) === 0
      && shoutLiveSecondsGuest(['shout_live_seconds_guest' => '1']) === 3
      && shoutLiveSecondsGuest(['shout_live_seconds_guest' => '9999']) === 300);
check('… and one function decides which of the two a reader is on',
      shoutLiveSecondsFor(['shout_live_seconds' => '10', 'shout_live_seconds_guest' => '0'], false) === 10
      && shoutLiveSecondsFor(['shout_live_seconds' => '10', 'shout_live_seconds_guest' => '0'], true) === 0
      && shoutLiveSecondsFor(['shout_live_seconds' => '0', 'shout_live_seconds_guest' => '60'], true) === 60);
check('the navigation link and the site\'s own lines both need the room to be on first',
      !shoutNav(['shout_nav' => '1']) && !shoutSystemLines(['shout_system_lines' => '1'])
      && shoutNav(['users_enabled' => '1', 'shout_enabled' => '1', 'shout_nav' => '1'])
      && shoutSystemLines(['users_enabled' => '1', 'shout_enabled' => '1', 'shout_system_lines' => '1']));
check('the nav link goes wherever the box actually is',
      shoutNavUrl(['shout_placement' => 'home'], '/') === '/#shoutbox'
      && shoutNavUrl(['shout_placement' => 'page'], '/') === '/?action=shoutbox'
      && shoutNavUrl(['shout_placement' => 'both'], '/') === '/?action=shoutbox');
check('the room answers on `shoutbox` unless somebody says otherwise',
      shoutPageAction([]) === 'shoutbox' && shoutPageAction(['shout_page_action' => '']) === 'shoutbox'
      && shoutPageAction(['shout_page_action' => 'shoutbox']) === 'shoutbox');
check('… and on whatever legal name the operator chose',
      shoutPageAction(['shout_page_action' => 'chat']) === 'chat'
      && shoutPageAction(['shout_page_action' => 'CZAT']) === 'czat'
      && shoutPageAction(['shout_page_action' => ' talk_2-0 ']) === 'talk_2-0');
check('a name that is already another page\'s is refused, read from siteRoutes() rather than a list here',
      shoutPageAction(['shout_page_action' => 'login']) === 'shoutbox'
      && shoutPageAction(['shout_page_action' => 'account']) === 'shoutbox'
      && shoutPageAction(['shout_page_action' => 'emotes']) === 'shoutbox'
      && shoutPageAction(['shout_page_action' => 'u']) === 'shoutbox');
check('… and so is anything that could not be an action at all',
      shoutPageAction(['shout_page_action' => 'a']) === 'shoutbox'
      && shoutPageAction(['shout_page_action' => str_repeat('x', 33)]) === 'shoutbox'
      && shoutPageAction(['shout_page_action' => 'ch at']) === 'shoutbox'
      && shoutPageAction(['shout_page_action' => 'chat!']) === 'shoutbox'
      && shoutPageAction(['shout_page_action' => 'Chat.Room']) === 'shoutbox');
check('the map the validator asks is the one the router uses',
      isset(siteRoutes()['shoutbox']) && isset(siteRoutes()['login']) && isset(siteRoutes()['home'])
      && !isset(siteRoutes()['chat']));
check('the default ships as the literal it has always been',
      ($defaults['shout_page_action'] ?? null) === 'shoutbox', var_export($defaults['shout_page_action'] ?? null, true));
check('every link is built from the setting, never from the literal',
      shoutNavUrl(['shout_placement' => 'page', 'shout_page_action' => 'chat'], '/') === '/?action=chat'
      && shoutNavUrl(['shout_placement' => 'both', 'shout_page_action' => 'chat'], '/') === '/?action=chat'
      && shoutNavUrl(['shout_placement' => 'home', 'shout_page_action' => 'chat'], '/') === '/#shoutbox');
check('… and an invalid name leaves the address the site has always had',
      shoutNavUrl(['shout_placement' => 'page', 'shout_page_action' => 'login'], '/') === '/?action=shoutbox');

foreach (['shout.upload_emote', 'shout.emote_auto'] as $p) {
    check("$p is in the registry", isset(userPermissionList()[$p]));
}
check('shout.emote_auto is granted to NOBODY by any preset',
      !in_array('shout.emote_auto', userGroupPresets()['verified']['perms'], true)
      && !in_array('shout.emote_auto', userGroupPresets()['moderator']['perms'], true));

check('the row and length limits are clamped on read',
      shoutMaxChars(['shout_max_chars' => '99999']) === 2000 && shoutMaxChars(['shout_max_chars' => '0']) === 500
      && shoutWidgetRows(['shout_widget_rows' => '1']) === 5 && shoutPageRows(['shout_page_rows' => '99999']) === 500
      && shoutKeepRows(['shout_keep_rows' => '1']) === 100 && shoutKeepDays(['shout_keep_days' => '99999']) === 3650
      && shoutFloodSeconds(['shout_flood_seconds' => '-5']) === 0);

$names = ['shtuser', 'shtmod', 'shtmute', 'shtnone', 'shtfriend', 'shtauto'];
$in = implode(',', array_fill(0, count($names), '?'));
$db->prepare("DELETE s FROM antispam_state s JOIN users u ON s.subject = CONCAT('u:', u.id) WHERE u.username IN ($in)")->execute($names);
$db->prepare("DELETE FROM users WHERE username IN ($in)")->execute($names);
$cfgOn = array_merge($cfg, ['users_enabled' => '1', 'shout_enabled' => '1', 'users_require_email_verify' => '0',
                            'shout_max_chars' => '500', 'shout_flood_seconds' => '0', 'shout_format' => 'bbcode',
                            'desc_allow_bbcode' => '1', 'desc_allow_markdown' => '1', 'antispam_enabled' => '0']);
$uid = [];
foreach ($names as $name) {
    userCreate($db, $cfgOn, $name, $name . '@example.org', 'SmokePass123!', '127.0.0.1');
    $st = $db->prepare("SELECT id FROM users WHERE username = ?");
    $st->execute([$name]);
    $uid[$name] = (int)($st->fetchColumn() ?: 0);
}
$db->prepare("UPDATE users SET email_verified = 1 WHERE username IN ($in)")->execute($names);
check('the six test accounts exist', count(array_filter($uid)) === 6, json_encode($uid));

$modGroup = (int)($db->query("SELECT id FROM user_groups WHERE slug = 'moderator'")->fetchColumn() ?: 0);
userGrantGroup($db, $uid['shtmod'], $modGroup, null, 'shout_test', '', false);
$db->prepare("DELETE FROM user_group_members WHERE user_id = ?")->execute([$uid['shtnone']]);
$db->prepare("UPDATE users SET pm_muted_until = NOW() + INTERVAL 1 DAY WHERE id = ?")->execute([$uid['shtmute']]);
$db->prepare("INSERT INTO user_groups (slug, name, description, priority, is_default, is_system, permissions)
              VALUES ('shtautog', 'Shout auto (test)', '', 50, 0, 0, ?)
              ON DUPLICATE KEY UPDATE permissions = VALUES(permissions)")
   ->execute([json_encode(['shout.view' => true, 'shout.post' => true,
                           'shout.upload_emote' => true, 'shout.emote_auto' => true], JSON_UNESCAPED_SLASHES)]);
$autoGroup = (int)($db->query("SELECT id FROM user_groups WHERE slug = 'shtautog'")->fetchColumn() ?: 0);
if ($autoGroup > 0) userGrantGroup($db, $uid['shtauto'], $autoGroup, null, 'shout_test', '', false);

$row = function (string $name) use ($db): array {
    $st = $db->prepare("SELECT * FROM users WHERE username = ?");
    $st->execute([$name]);
    return $st->fetch(PDO::FETCH_ASSOC) ?: [];
};
$cleanup = function () use ($db, $uid, $in, $names) {
    $ids = array_values($uid);
    $q = implode(',', array_fill(0, count($ids), '?'));
    $db->prepare("DELETE m FROM shout_mentions m JOIN shouts s ON s.id = m.shout_id WHERE s.user_id IN ($q)")->execute($ids);
    $db->prepare("DELETE FROM shouts WHERE user_id IN ($q)")->execute($ids);
    $db->prepare("DELETE FROM user_friends WHERE user_id IN ($q) OR friend_id IN ($q)")->execute(array_merge($ids, $ids));
    $db->prepare("DELETE FROM shout_emotes WHERE uploaded_by IN ($q) OR code LIKE 'zzauto%'")->execute($ids);
    $db->prepare("DELETE FROM antispam_state WHERE subject IN ($q)")->execute(array_map(fn($id) => 'u:' . $id, $ids));
    $db->prepare("DELETE FROM users WHERE username IN ($in)")->execute($names);
    $db->exec("DELETE FROM user_groups WHERE slug = 'shtautog'");
};
$emptyRoom = function () use ($db, $uid): void {
    $db->exec("DELETE FROM shout_mentions");
    $db->exec("DELETE FROM shouts");
    $subs = array_map(fn($id) => 'u:' . $id, array_values($uid));
    $db->prepare("DELETE FROM antispam_state WHERE context = 'shout' AND subject IN (" . implode(',', array_fill(0, count($subs), '?')) . ")")
       ->execute($subs);
};

try {
    $me = $row('shtuser');
    $mod = $row('shtmod');
    $muted = $row('shtmute');
    $none = $row('shtnone');
    $friend = $row('shtfriend');
    $emptyRoom();

    check('a member may write', shoutMayPost($db, $cfgOn, $me)['ok'] === true);
    check('a visitor is told to sign in', shoutMayPost($db, $cfgOn, null) === ['ok' => false, 'reason' => 'login', 'until' => null]);
    check('the feature being off beats everything else',
          shoutMayPost($db, array_merge($cfgOn, ['shout_enabled' => '0']), $me)['reason'] === 'disabled');
    check('a group without shout.post is refused', shoutMayPost($db, $cfgOn, $none)['reason'] === 'no_permission');
    $g = shoutMayPost($db, $cfgOn, $muted);
    check('a silenced account is refused and told until when', $g['reason'] === 'muted' && $g['until'] !== null, json_encode($g));
    check('… and silence is INHERITED from private messages, not a second column',
          pmMutedUntil($muted) !== null && (string)$muted['pm_muted_until'] === (string)$g['until']);
    check('reading is not writing: the silenced account still may view',
          userIdHasPermission($db, $cfgOn, (int)$muted['id'], 'shout.view'));

    $r = shoutPost($db, $cfgOn, $me, '  hello [b]world[/b]  ', 'bbcode', '127.0.0.1');
    check('a shout is written and handed back rendered',
          !empty($r['ok']) && ($r['row']['user'] ?? '') === 'shtuser' && str_contains((string)($r['row']['html'] ?? ''), '<strong>world</strong>')
          && ($r['row']['own'] ?? null) === true && ($r['row']['deletable'] ?? null) === true, json_encode($r));
    $firstId = (int)$r['id'];
    check('… and its body was trimmed on the way in',
          (string)$db->query("SELECT body FROM shouts WHERE id = $firstId")->fetchColumn() === 'hello [b]world[/b]');
    check('an empty shout is refused', (shoutPost($db, $cfgOn, $me, "   \n ", 'bbcode', '')['error'] ?? '') === 'empty');
    $long = shoutPost($db, array_merge($cfgOn, ['shout_max_chars' => '10']), $me, str_repeat('x', 11), 'bbcode', '');
    check('too long is refused, with the limit it was judged against', ($long['error'] ?? '') === 'too_long' && ($long['limit'] ?? 0) === 10, json_encode($long));
    $bad = shoutPost($db, array_merge($cfgOn, ['desc_max_images' => '0']), $me, '[img]https://example.org/a.png[/img]', 'bbcode', '');
    check('the same validator the descriptions use refuses an image when images are off',
          ($bad['error'] ?? '') === 'invalid_body' && ($bad['detail'] ?? '') !== '', json_encode($bad));
    check('a refused shout writes nothing', (int)$db->query("SELECT COUNT(*) FROM shouts WHERE user_id = " . (int)$me['id'])->fetchColumn() === 1);

    $r = shoutPost($db, $cfgOn, $me, '**not markdown here**', 'markdown', '');
    check('markdown may be chosen per shout when the site default is bbcode',
          !empty($r['ok']) && str_contains((string)$r['row']['html'], '<strong>not markdown here</strong>'), json_encode($r['row'] ?? null));
    $r = shoutPost($db, $cfgOn, $me, 'still bbcode', 'rtf', '');
    check('an unknown format falls back to the site default',
          (string)$db->query("SELECT body_format FROM shouts WHERE id = " . (int)$r['id'])->fetchColumn() === 'bbcode');
    $r = shoutPost($db, array_merge($cfgOn, ['shout_format' => 'flarum', 'rt_formats_shout' => 'markdown']), $me, 'only markdown here', 'flarum', '');
    check('a format the site has switched off for shouts is never stored: the line takes the first one that is on',
          !empty($r['ok']) && (string)$db->query("SELECT body_format FROM shouts WHERE id = " . (int)$r['id'])->fetchColumn() === 'markdown', json_encode($r['error'] ?? null));
    $cfgPlain = array_merge($cfgOn, ['shout_format' => 'plain']);
    $r = shoutPost($db, $cfgPlain, $me, "a < b\nand [b]not bold[/b]", 'markdown', '');
    check('with the site on plain, nothing is parsed whatever the writer asked for',
          (string)$db->query("SELECT body_format FROM shouts WHERE id = " . (int)$r['id'])->fetchColumn() === 'plain'
          && str_contains((string)$r['row']['html'], 'a &lt; b') && str_contains((string)$r['row']['html'], '<br>')
          && str_contains((string)$r['row']['html'], '[b]not bold[/b]'), (string)$r['row']['html']);

    $cfgFlood = array_merge($cfgOn, ['shout_flood_seconds' => '60']);
    $f = shoutPost($db, $cfgFlood, $me, 'too soon', 'bbcode', '');
    check('a second shout inside the interval is refused, with how long is left',
          ($f['error'] ?? '') === 'flood' && ($f['retry_after'] ?? 0) > 0 && ($f['retry_after'] ?? 0) <= 60, json_encode($f));
    check('… and the interval is per account, not per room', shoutPost($db, $cfgFlood, $friend, 'mine is the first', 'bbcode', '')['ok'] === true);
    check('0 seconds means no interval at all', shoutPost($db, $cfgOn, $me, 'and again', 'bbcode', '')['ok'] === true);

    $got = shoutParseMentions($db, 'hi @shtfriend and @shtmod', (int)$me['id']);
    $want = [(int)$friend['id'], (int)$mod['id']];
    sort($got); sort($want);
    check('only real names, never the author', $got === $want, json_encode($got));
    check('a name nobody has is not a mention', shoutParseMentions($db, 'hi @nobodyhere', (int)$me['id']) === []);
    check('the author @-ing themselves is not a mention', shoutParseMentions($db, 'note to @shtuser', (int)$me['id']) === []);
    check('an e-mail address is not a mention', shoutParseMentions($db, 'write to bob@shtfriend now', (int)$me['id']) === []);
    check('the same name twice is one mention', count(shoutParseMentions($db, '@shtfriend @shtfriend', (int)$me['id'])) === 1);
    $r = shoutPost($db, $cfgOn, $me, 'oi @shtfriend look at this', 'bbcode', '');
    $mentionId = (int)$r['id'];
    check('a mention is recorded when the shout is written',
          (int)$db->query("SELECT COUNT(*) FROM shout_mentions WHERE shout_id = $mentionId AND user_id = " . (int)$friend['id'])->fetchColumn() === 1);
    check('… and the name is a link in the rendered line',
          str_contains((string)$r['row']['html'], 'class="shout-mention"') && str_contains((string)$r['row']['html'], '?action=u&amp;name=shtfriend'),
          (string)$r['row']['html']);
    $seen = shoutRows($db, $cfgOn, $friend, 50, $mentionId - 1);
    check('… and the person named sees it marked as theirs',
          ($seen[0]['mentions_me'] ?? null) === true && str_contains((string)$seen[0]['html'], 'shout-mention-me'), json_encode($seen[0] ?? null));
    check('… while everyone else sees an ordinary link',
          !str_contains((string)$r['row']['html'], 'shout-mention-me') && ($r['row']['mentions_me'] ?? null) === false);
    $r = shoutPost($db, $cfgOn, $me, '[url=https://example.org/]@shtfriend[/url]', 'bbcode', '');
    check('a mention written as a link label does not become a link inside a link',
          substr_count((string)$r['row']['html'], '<a ') === 1, (string)$r['row']['html']);

    $emptyRoom();
    $mk = function (int $userId, string $body) use ($db): int {
        $db->prepare("INSERT INTO shouts (user_id, body, body_format) VALUES (?, ?, 'plain')")->execute([$userId, $body]);
        return (int)$db->lastInsertId();
    };
    $ids = [];
    foreach (range(1, 6) as $i) $ids[] = $mk((int)$friend['id'], 'line ' . $i);
    $rows = shoutRows($db, $cfgOn, $me, 3);
    check('with no cursor the NEWEST rows come back, oldest first',
          count($rows) === 3 && $rows[0]['id'] === $ids[3] && $rows[2]['id'] === $ids[5], json_encode(array_column($rows, 'id')));
    $rows = shoutRows($db, $cfgOn, $me, 10, $ids[3]);
    check('after: only what is newer', array_column($rows, 'id') === [$ids[4], $ids[5]], json_encode(array_column($rows, 'id')));
    $rows = shoutRows($db, $cfgOn, $me, 2, null, $ids[3]);
    check('before: only what is older, still oldest first', array_column($rows, 'id') === [$ids[1], $ids[2]], json_encode(array_column($rows, 'id')));
    check('somebody else owns those lines, and a plain member may not remove them',
          $rows[0]['own'] === false && $rows[0]['deletable'] === false && $rows[0]['user'] === 'shtfriend');
    check('a moderator may remove any of them', shoutRows($db, $cfgOn, $mod, 1)[0]['deletable'] === true);
    check('a reader with no groups owns nothing and may remove nothing',
          shoutRows($db, $cfgOn, $none, 1)[0]['deletable'] === false);
    check('a guest reading the room is not "own" anything either', shoutRows($db, $cfgOn, [], 1)[0]['own'] === false);

    $db->prepare("UPDATE users SET shout_seen_id = 0 WHERE id = ?")->execute([(int)$me['id']]);
    $me['shout_seen_id'] = 0;
    $c = shoutUnreadCounts($db, $cfgOn, $me);
    check('everything somebody else said is new, and none of it is from a friend yet',
          $c['shout'] === 6 && $c['shout_friend'] === 0 && $c['mention'] === 0, json_encode($c));
    $db->prepare("INSERT INTO user_friends (user_id, friend_id, status, accepted_at) VALUES (?, ?, 'accepted', NOW())")
       ->execute([(int)$me['id'], (int)$friend['id']]);
    $c = shoutUnreadCounts($db, $cfgOn, $me);
    check('… and all of it is from a friend once the friendship is accepted',
          $c['shout'] === 6 && $c['shout_friend'] === 6, json_encode($c));
    $mentionAt = $mk((int)$friend['id'], 'and @shtuser too');
    $db->prepare("INSERT INTO shout_mentions (shout_id, user_id) VALUES (?, ?)")->execute([$mentionAt, (int)$me['id']]);
    $c = shoutUnreadCounts($db, $cfgOn, $me);
    check('a mention is its own number as well as part of the total',
          $c['shout'] === 7 && $c['shout_friend'] === 7 && $c['mention'] === 1, json_encode($c));
    $cfgPals = array_merge($cfgOn, ['friends_enabled' => '1']);
    $palRows = shoutRows($db, $cfgPals, $me, 50, 0);
    $palOne = array_values(array_filter($palRows, fn($r) => ($r['user'] ?? '') === 'shtfriend'));
    check('a row says whether a friend said it',
          $palOne !== [] && ($palOne[0]['friend'] ?? null) === true, json_encode($palOne[0] ?? null));
    check('… a reader who is nobody\'s friend is told so about the same line',
          (shoutRows($db, $cfgPals, $none, 1, 0)[0]['friend'] ?? null) === false);
    $cfgNoPals = array_merge($cfgOn, ['friends_enabled' => '0']);
    check('… and with friends switched off the question is never asked',
          (shoutRows($db, $cfgNoPals, $me, 1, 0)[0]['friend'] ?? null) === false);

    $mine = $mk((int)$me['id'], 'my own line');
    $c = shoutUnreadCounts($db, $cfgOn, $me);
    check('my own line is never new to me', $c['shout'] === 7, json_encode($c));
    shoutSeen($db, (int)$me['id'], $mentionAt);
    $c = shoutUnreadCounts($db, $cfgOn, $row('shtuser'));
    check('reading up to an id clears everything up to it', $c['shout'] === 0 && $c['mention'] === 0, json_encode($c));
    shoutSeen($db, (int)$me['id'], 1);
    check('… and a slow tab cannot move the mark backwards',
          (int)$db->query("SELECT shout_seen_id FROM users WHERE id = " . (int)$me['id'])->fetchColumn() === $mentionAt);
    check('the counts are nothing at all while the feature is off',
          shoutUnreadCounts($db, array_merge($cfgOn, ['shout_enabled' => '0']), $row('shtuser')) === ['shout' => 0, 'shout_friend' => 0, 'mention' => 0]);

    $theirs = $ids[0];
    check('a member may not delete somebody else\'s line', shoutDelete($db, $cfgOn, $me, $theirs)['error'] === 'no_permission');
    check('… and may delete their own', shoutDelete($db, $cfgOn, $me, $mine)['ok'] === true);
    check('a deleted line is gone from every read path',
          !in_array($mine, array_column(shoutRows($db, $cfgOn, $me, 50, 0), 'id'), true));
    check('… but the row is still there, with who removed it and when',
          (int)$db->query("SELECT deleted_by FROM shouts WHERE id = $mine")->fetchColumn() === (int)$me['id']
          && $db->query("SELECT deleted_at FROM shouts WHERE id = $mine")->fetchColumn() !== null);
    check('deleting it twice is not_found', shoutDelete($db, $cfgOn, $me, $mine)['error'] === 'not_found');
    check('an id that never existed is not_found', shoutDelete($db, $cfgOn, $me, 999999999)['error'] === 'not_found');
    $written = static fn(string $action): int => (int)$db->query("SELECT COUNT(*) FROM audit_log WHERE action = '$action'")->fetchColumn();
    $was = $written('shout.delete');
    check('a moderator may delete somebody else\'s', shoutDelete($db, $cfgOn, $mod, $theirs)['ok'] === true);
    check('… and that is written to the audit log', $written('shout.delete') === $was + 1);
    check('a visitor deletes nothing', shoutDelete($db, $cfgOn, [], $ids[1])['error'] === 'no_permission');
    check('a deleted line is not a new line for anybody',
          shoutUnreadCounts($db, $cfgOn, ['id' => (int)$friend['id'], 'shout_seen_id' => 0])['shout']
          === (int)$db->query("SELECT COUNT(*) FROM shouts WHERE deleted_at IS NULL AND user_id <> " . (int)$friend['id'])->fetchColumn());

    $p1 = $ids[2];
    $p2 = $ids[3];
    check('nothing is pinned to begin with', shoutPinned($db, $cfgOn, $me) === null);
    check('a member may not pin', shoutPin($db, $cfgOn, $me, $p1, true)['error'] === 'no_permission');
    check('a visitor may not pin', shoutPin($db, $cfgOn, [], $p1, true)['error'] === 'no_permission');
    check('… and neither of them moved anything',
          (int)$db->query("SELECT COUNT(*) FROM shouts WHERE pinned_at IS NOT NULL")->fetchColumn() === 0);
    $was = $written('shout.pin');
    check('a moderator pins one', shoutPin($db, $cfgOn, $mod, $p1, true)['ok'] === true);
    $pinned = shoutPinned($db, $cfgOn, $me);
    check('… and it comes back shaped exactly like any other row',
          $pinned !== null && (int)$pinned['id'] === $p1 && ($pinned['pinned'] ?? null) === true
          && ($pinned['user'] ?? '') === 'shtfriend' && isset($pinned['html']), json_encode($pinned));
    check('pinning a second one unpins the first — there is only ever one',
          shoutPin($db, $cfgOn, $mod, $p2, true)['ok'] === true
          && (int)$db->query("SELECT COUNT(*) FROM shouts WHERE pinned_at IS NOT NULL")->fetchColumn() === 1
          && (int)shoutPinned($db, $cfgOn, $me)['id'] === $p2);
    check('… and the row remembers who pinned it',
          (int)$db->query("SELECT pinned_by FROM shouts WHERE id = $p2")->fetchColumn() === (int)$mod['id']);
    check('pinning is written to the audit log, each time', $written('shout.pin') === $was + 2, (string)($written('shout.pin') - $was));
    check('a pinned line is still an ordinary line in the list',
          in_array($p2, array_column(shoutRows($db, $cfgOn, $me, 50, 0), 'id'), true));
    check('… and the append path never hands it over a second time',
          !in_array($p2, array_column(shoutRows($db, $cfgOn, $me, 50, $p2), 'id'), true));
    check('an id that is not there cannot be pinned',
          shoutPin($db, $cfgOn, $mod, 999999999, true)['error'] === 'not_found');
    check('unpinning leaves nothing pinned',
          shoutPin($db, $cfgOn, $mod, $p2, false)['ok'] === true && shoutPinned($db, $cfgOn, $me) === null);

    $pinnedCount = fn () => (int)$db->query("SELECT COUNT(*) FROM shouts WHERE pinned_at IS NOT NULL")->fetchColumn();
    $pinAudits = fn () => (int)$db->query("SELECT COUNT(*) FROM audit_log WHERE action = 'shout.pin'")->fetchColumn();
    shoutPin($db, $cfgOn, $mod, $p1, false); shoutPin($db, $cfgOn, $mod, $p2, false);
    $auditsWere = $pinAudits();
    $t1 = shoutPin($db, $cfgOn, $mod, $p2, true);
    check('1.67.0: pinning a line that is not pinned pins it, and says it changed something',
          $t1['ok'] === true && $t1['id'] === $p2 && $t1['changed'] === true
          && (int)(shoutPinned($db, $cfgOn, $me)['id'] ?? 0) === $p2, json_encode($t1));
    check('… and the list says so on that row, and on no other (what the row\'s pin is drawn from)',
          array_column(array_filter(shoutRows($db, $cfgOn, $me, 50, 0), fn ($r) => !empty($r['pinned'])), 'id') === [$p2]);
    $t2 = shoutPin($db, $cfgOn, $mod, $p2, true);
    check('… and pinning the line that IS pinned changes nothing — a stale page cannot undo a colleague\'s pin',
          $t2['ok'] === true && $t2['id'] === $p2 && $t2['changed'] === false
          && (int)(shoutPinned($db, $cfgOn, $me)['id'] ?? 0) === $p2 && $pinnedCount() === 1, json_encode($t2));
    check('… and writes no audit line for a request that changed nothing', $pinAudits() === $auditsWere + 1);
    $t3 = shoutPin($db, $cfgOn, $mod, $p2, false);
    $lastPin = $db->query("SELECT summary FROM audit_log WHERE action = 'shout.pin' ORDER BY id DESC LIMIT 1")->fetch(PDO::FETCH_ASSOC) ?: [];
    check('… while the unpin the pinned line\'s own button sends takes it down, audited',
          $t3['id'] === 0 && $t3['changed'] === true && shoutPinned($db, $cfgOn, $me) === null
          && $pinAudits() === $auditsWere + 2 && (string)($lastPin['summary'] ?? '') === langFor('en', 'audit.say.shout.pin.off', ['id' => $p2]), json_encode($lastPin));
    check('… and a second unpin is a quiet no-op, not a second log line',
          shoutPin($db, $cfgOn, $mod, $p2, false)['changed'] === false && $pinAudits() === $auditsWere + 2);
    shoutPin($db, $cfgOn, $mod, $p1, true);
    $stale = shoutPin($db, $cfgOn, $mod, $p2, false);
    check('… and a stale "Unpin" for a line that is NOT pinned leaves the real announcement up',
          $stale['changed'] === false && $stale['id'] === $p1 && (int)(shoutPinned($db, $cfgOn, $me)['id'] ?? 0) === $p1, json_encode($stale));
    $b = shoutPin($db, $cfgOn, $mod, $p2, true);
    check('… and pinning ANOTHER line still moves the pin — there is only ever one',
          $b['changed'] === true && $b['id'] === $p2
          && (int)(shoutPinned($db, $cfgOn, $me)['id'] ?? 0) === $p2 && $pinnedCount() === 1);
    check('… and a member still cannot pin anything', shoutPin($db, $cfgOn, $me, $p2, true)['error'] === 'no_permission'
          && (int)(shoutPinned($db, $cfgOn, $me)['id'] ?? 0) === $p2);
    shoutPin($db, $cfgOn, $mod, $p2, false);

    shoutPin($db, $cfgOn, $mod, $p1, true);
    shoutDelete($db, $cfgOn, $mod, $p1);
    check('deleting the pinned line takes the strip with it', shoutPinned($db, $cfgOn, $me) === null);

    $emptyRoom();
    $cfgSys = array_merge($cfgOn, ['shout_system_lines' => '1', 'site_name' => 'TestTracker',
                                   'default_language' => 'en', 'shout_flood_seconds' => '0']);
    check('off as shipped, the site says nothing at all',
          shoutSystemPost($db, $cfgOn, 'should not appear', null) === 0
          && (int)$db->query("SELECT COUNT(*) FROM shouts")->fetchColumn() === 0);
    $sysId = shoutSystemPost($db, $cfgSys, 'A new torrent has been registered.', null);
    check('switched on, it writes one', $sysId > 0, (string)$sysId);
    $sysRow = shoutRows($db, $cfgSys, $me, 1, $sysId - 1)[0] ?? [];
    check('… signed with the site, pointing at no profile, owned by nobody',
          ($sysRow['system'] ?? null) === true && ($sysRow['user'] ?? '') === 'TestTracker'
          && ($sysRow['user_id'] ?? null) === 0 && ($sysRow['own'] ?? null) === false, json_encode($sysRow));
    check('… stored as plain text, whatever the room\'s format is',
          (string)$db->query("SELECT body_format FROM shouts WHERE id = $sysId")->fetchColumn() === 'plain'
          && $db->query("SELECT user_id FROM shouts WHERE id = $sysId")->fetchColumn() === null);
    check('… and a member cannot delete it', shoutDelete($db, $cfgSys, $me, $sysId)['error'] === 'no_permission');
    $db->prepare("UPDATE users SET shout_seen_id = 0 WHERE id = ?")->execute([(int)$me['id']]);
    check('a line the site said is nobody\'s unread',
          shoutUnreadCounts($db, $cfgSys, $row('shtuser')) === ['shout' => 0, 'shout_friend' => 0, 'mention' => 0],
          json_encode(shoutUnreadCounts($db, $cfgSys, $row('shtuser'))));
    check('a moderator can still take it down', shoutDelete($db, $cfgSys, $mod, $sysId)['ok'] === true);

    shoutSystemWhitelistAdded($db, $cfgSys, 3, null);
    $anon = shoutRows($db, $cfgSys, $me, 1)[0] ?? [];
    check('a batch nobody is named for is signed by the site and still counts what arrived',
          ($anon['user_id'] ?? null) === 0 && ($anon['system'] ?? null) === true
          && str_contains((string)$anon['html'], '3'), json_encode($anon));
    shoutSystemWhitelistAdded($db, $cfgSys, 1, (int)$friend['id']);
    $named = shoutRows($db, $cfgSys, $me, 1)[0] ?? [];
    check('a public submitter SIGNS the line, and their name is not inside the sentence',
          ($named['user'] ?? '') === 'shtfriend' && ($named['user_id'] ?? 0) === (int)$friend['id']
          && ($named['system'] ?? null) === true && !str_contains((string)$named['html'], 'shtfriend'),
          json_encode($named));
    check('… and it is still nobody\'s own: the person it names cannot delete it either',
          ($named['own'] ?? null) === false
          && shoutDelete($db, $cfgSys, $friend, (int)$named['id'])['error'] === 'no_permission');
    check('… nor does it count as that person having just spoken',
          shoutPost($db, array_merge($cfgSys, ['shout_flood_seconds' => '60']), $friend, 'still allowed', 'bbcode', '')['ok'] === true);
    $sysBefore = (int)$db->query("SELECT COUNT(*) FROM shouts WHERE is_system = 1")->fetchColumn();
    $cfgNoSys = array_merge($cfgOn, ['shout_system_lines' => '0']);
    shoutSystemWhitelistAdded($db, $cfgNoSys, 5, (int)$friend['id']);
    check('with the switch off again nothing is written, whoever it would have been about',
          (int)$db->query("SELECT COUNT(*) FROM shouts WHERE is_system = 1")->fetchColumn() === $sysBefore,
          (string)$sysBefore);

    $svg = fn(string $tag) => '<svg xmlns="http://www.w3.org/2000/svg" width="16" height="16" viewBox="0 0 16 16">'
                            . $tag . '<rect width="16" height="16" fill="#4a9eff"/></svg>';
    $db->exec("DELETE FROM shout_emotes WHERE code LIKE 'zzauto%'");
    $cfgGate = array_merge($cfgOn, ['shout_emote_approval' => '1', 'shout_emote_member_svg' => '1']);
    $held = shoutEmoteStore($db, $cfgGate, 'zzautoheld', 'Zz auto held', $svg('<title>held</title>'), (int)$me['id'], false);
    check('with the gate on, an ordinary member\'s upload still waits',
          !empty($held['ok']) && ($held['pending'] ?? null) === true
          && ($held['row']['enabled'] ?? null) === false
          && array_key_exists('approved_at', $held['row'] ?? []) && $held['row']['approved_at'] === null,
          json_encode($held));
    $free = shoutEmoteStore($db, $cfgGate, 'zzautofree', 'Zz auto free', $svg('<title>free</title>'), $uid['shtauto'], false);
    check('… while somebody holding shout.emote_auto goes straight into the room, stamped',
          !empty($free['ok']) && ($free['pending'] ?? null) === false
          && ($free['row']['enabled'] ?? null) === true && ($free['row']['approved_at'] ?? null) !== null,
          json_encode($free));
    check('… which is what the table itself says',
          (int)$db->query("SELECT enabled FROM shout_emotes WHERE code = 'zzautofree'")->fetchColumn() === 1
          && $db->query("SELECT approved_at FROM shout_emotes WHERE code = 'zzautofree'")->fetchColumn() !== null);
    check('with the gate off the permission changes nothing — everything goes in either way',
          (shoutEmoteStore($db, array_merge($cfgGate, ['shout_emote_approval' => '0']), 'zzautooff', 'Zz auto off',
                           $svg('<title>off</title>'), (int)$me['id'], false)['pending'] ?? null) === false);
    check('… and the panel\'s own upload never waits, with the gate on or off',
          (shoutEmoteStore($db, $cfgGate, 'zzautopanel', 'Zz auto panel', $svg('<title>panel</title>'), null, false)['pending'] ?? null) === false);

    $cfgTz = array_merge($cfgOn, ['site_timezone' => 'Europe/Warsaw', 'tracker_schedule_tz' => 'Europe/Warsaw',
                                  'friends_enabled' => '0', 'shout_emotes_enabled' => '0', 'shout_stickers_enabled' => '0']);
    check('users.timezone exists, and site_timezone ships empty (= follow the schedule, then PHP)',
          schemaColumnExists($db, 'users', 'timezone')
          && array_key_exists('site_timezone', $defaults) && $defaults['site_timezone'] === '',
          var_export($defaults['site_timezone'] ?? null, true));
    check('a zone is an IANA name PHP knows — nothing else passes',
          tzValidName('Europe/Warsaw') && tzValidName('UTC') && tzValidName('America/Argentina/Buenos_Aires')
          && !tzValidName('') && !tzValidName('Mars/Olympus_Mons') && !tzValidName('europe/warsaw')
          && !tzValidName('+02:00') && !tzValidName('Europe/Warsaw ') && !tzValidName('../../etc/passwd'));
    $phpZone = date_default_timezone_get();
    check('the site zone: the operator\'s choice first…',
          siteTimezone(['site_timezone' => 'Asia/Tokyo', 'tracker_schedule_tz' => 'America/New_York']) === 'Asia/Tokyo');
    check('… then, until they choose, the zone the schedule already runs in…',
          siteTimezone(['site_timezone' => '', 'tracker_schedule_tz' => 'America/New_York']) === 'America/New_York'
          && siteTimezone(['site_timezone' => 'Nowhere/Land', 'tracker_schedule_tz' => 'America/New_York']) === 'America/New_York');
    check('… and only when that is missing or broken, PHP\'s own',
          siteTimezone(['site_timezone' => '', 'tracker_schedule_tz' => 'bogus']) === (tzValidName($phpZone) ? $phpZone : 'UTC')
          && siteTimezone([]) === (tzValidName($phpZone) ? $phpZone : 'UTC'), $phpZone);
    check('a reader\'s own zone wins; NULL, a broken name and a guest all read the site\'s',
          userDisplayTimezone(['timezone' => 'Asia/Tokyo'], $cfgTz)->getName() === 'Asia/Tokyo'
          && userDisplayTimezone(['timezone' => null], $cfgTz)->getName() === 'Europe/Warsaw'
          && userDisplayTimezone(['timezone' => 'Bogus/Zone'], $cfgTz)->getName() === 'Europe/Warsaw'
          && userDisplayTimezone(null, $cfgTz)->getName() === 'Europe/Warsaw');
    $tzOf = function (int $id) use ($db) {
        $st = $db->prepare("SELECT timezone FROM users WHERE id = ?");
        $st->execute([$id]);
        return $st->fetchColumn();
    };
    check('an account takes a real zone…', userSetTimezone($db, (int)$me['id'], 'Asia/Tokyo') === true
          && $tzOf((int)$me['id']) === 'Asia/Tokyo');
    check('… refuses one that is not, and writes nothing when it does',
          userSetTimezone($db, (int)$me['id'], 'Mars/Olympus_Mons') === false && $tzOf((int)$me['id']) === 'Asia/Tokyo'
          && userSetTimezone($db, 0, 'Asia/Tokyo') === false);
    check('… and an empty choice hands it back to the site (NULL, not a zone called "")',
          userSetTimezone($db, (int)$mod['id'], '') === true && $tzOf((int)$mod['id']) === null);
    userSetTimezone($db, (int)$mod['id'], 'America/New_York');

    $emptyRoom();
    $noon = (new DateTimeImmutable('-2 days 12:00', new DateTimeZone('UTC')))->getTimestamp();
    $there = fn (string $zone, string $format = 'Y-m-d H:i:s P'): string => (new DateTimeImmutable('@' . $noon))->setTimezone(new DateTimeZone($zone))->format($format);
    $written = dbDatetime($noon);
    $db->prepare("INSERT INTO shouts (user_id, body, body_format, created_at) VALUES (?, 'said at noon UTC', 'plain', ?)")
       ->execute([(int)$friend['id'], $written]);
    $noonId = (int)$db->lastInsertId();
    $tokyo = shoutRows($db, $cfgTz, $row('shtuser'), 5, $noonId - 1)[0] ?? [];
    $york  = shoutRows($db, $cfgTz, $row('shtmod'), 5, $noonId - 1)[0] ?? [];
    $guest = shoutRows($db, $cfgTz, [], 5, $noonId - 1)[0] ?? [];
    $firstPage = shoutRows($db, $cfgTz, $row('shtuser'), 5);
    $bare = shoutRows($db, $cfgTz, ['id' => (int)$me['id']], 5, $noonId - 1)[0] ?? [];
    check('the same row, formatted on the server: 21:00 for a reader in Tokyo…',
          ($tokyo['time'] ?? '') === '21:00' && ($tokyo['at'] ?? '') === $there('Asia/Tokyo')
          && ($tokyo['ts'] ?? 0) === $noon, json_encode($tokyo));
    check('… the morning for a reader in New York, the same instant underneath',
          ($york['time'] ?? '') === $there('America/New_York', 'H:i') && ($york['at'] ?? '') === $there('America/New_York')
          && ($york['ts'] ?? 0) === $noon, json_encode($york));
    check('… and the site\'s zone for a guest (Warsaw)',
          ($guest['time'] ?? '') === $there('Europe/Warsaw', 'H:i') && ($guest['at'] ?? '') === $there('Europe/Warsaw'), json_encode($guest));
    $fp = array_values(array_filter($firstPage, fn($r) => (int)$r['id'] === $noonId))[0] ?? [];
    check('the first page and the poll hand over the same hour for the same line',
          ($fp['time'] ?? '') === ($tokyo['time'] ?? 'x') && ($fp['at'] ?? '') === ($tokyo['at'] ?? 'x'), json_encode($fp));
    check('a reader row without the column loaded still gets its own zone, not a guess',
          ($bare['time'] ?? '') === '21:00', json_encode($bare));
    check('the raw database string does not travel any more', !array_key_exists('created_at', $tokyo)
          && !str_contains(json_encode($tokyo), $written));

    $cfgImg = array_merge($cfgOn, ['desc_max_images' => '5', 'desc_allow_bbcode' => '1', 'desc_allow_markdown' => '1',
                                   'shout_flood_seconds' => '0', 'shout_emotes_enabled' => '1', 'shout_stickers_enabled' => '1']);
    $drawn = static fn(string $body, string $format): string => shoutBodyHtml($body, $format, ['site_url' => 'https://tracker.example/'] + $cfgImg, ['img_title' => 't']);
    $h = $drawn('look [img]https://tracker.example/i/5-10x10.webp[/img]', 'bbcode');
    check('a picture of this site is wrapped in a link to its own address, opening in a new tab',
          (bool)preg_match('#<a class="shout-img-link" href="https://tracker\.example/i/5-10x10\.webp" target="_blank" rel="noopener noreferrer"[^>]*><img class="rt-img"[^>]*src="https://tracker\.example/i/5-10x10\.webp"[^>]*></a>#', $h),
          $h);
    $h = $drawn('![a cat](https://tracker.example/i/6-10x10.webp)', 'markdown');
    check('… and so is the Markdown form, keeping its alt text',
          str_contains($h, '<a class="shout-img-link" href="https://tracker.example/i/6-10x10.webp"') && str_contains($h, 'alt="a cat"'), $h);
    $r = shoutPost($db, $cfgImg, $me, 'look [img]https://pics.example/pic.svg[/img]', 'bbcode', '');
    $h = (string)($r['row']['html'] ?? '');
    check('a picture of another site is a link with its name: nothing is asked of that site by reading the room',
          !empty($r['ok']) && !str_contains($h, '<img') && (bool)preg_match('#<a href="https://pics\.example/pic\.svg"[^>]* class="rt-img-link">.*pics\.example</a>#', $h)
          && !str_contains($drawn('![x](https://pics.example/a.png)', 'markdown') . $drawn('https://pics.example/a.png', 'flarum'), '<img'), $h);
    $h = shoutBodyHtml('[img]https://pics.example/a.png[/img] [img]https://tracker.example/i/5-10x10.webp[/img]', 'bbcode', ['site_url' => 'https://tracker.example/'] + $cfgImg, ['links_text' => true]);
    check('… and only its name while the writer\'s account is new', !str_contains($h, '<a') && substr_count($h, '<img') === 1 && str_contains($h, 'pics.example'), $h);
    $amp = shoutLinkImages(richtextRender('[img]https://example.org/p.png?a=1&b=2[/img]', 'bbcode', $cfgImg, true), 't');
    check('the link carries the address the renderer validated, byte for byte',
          str_contains($amp, 'href="https://example.org/p.png?a=1&amp;b=2"') && str_contains($amp, 'src="https://example.org/p.png?a=1&amp;b=2"'), $amp);
    $inUrl = shoutLinkImages(richtextRender('[url=https://example.org/page][img]https://example.org/pic.png[/img][/url]', 'bbcode', $cfgImg, true), 't');
    check('a picture the author already made a link is left as their link — never a link inside a link',
          substr_count($inUrl, '<a ') === 1 && !str_contains($inUrl, 'shout-img-link'), $inUrl);
    $bad = shoutLinkImages(richtextRender('[img]javascript:alert(1)[/img]', 'bbcode', $cfgImg, true), 't');
    check('an address the renderer refused makes no picture and no link', !str_contains($bad, 'shout-img-link') && !str_contains($bad, '<img'), $bad);
    $fakeEmotes = [
        'zzsmile' => ['id' => 1, 'code' => 'zzsmile', 'name' => 'Smile', 'width' => 16, 'height' => 16, 'is_sticker' => false, 'sha1' => str_repeat('a', 40)],
        'zzstick' => ['id' => 2, 'code' => 'zzstick', 'name' => 'Stick', 'width' => 128, 'height' => 128, 'is_sticker' => true, 'sha1' => str_repeat('b', 40)],
    ];
    $fakeEmotes = array_map(static fn(array $e): array => ['draw' => 'room'] + shoutEmoteForClient($e, '/'), $fakeEmotes);
    $inline = emoteRenderHtml(shoutLinkImages(richtextRender('hi :zzsmile: there [img]https://example.org/x.png[/img]', 'bbcode', $cfgImg, true), 't'), $fakeEmotes, true);
    check('an emote is a word in the sentence and stays one — only the real picture beside it opens',
          str_contains($inline, 'class="shout-emote"') && substr_count($inline, 'shout-img-link') === 1
          && !preg_match('#shout-img-link[^>]*><img class="shout-emote"#', $inline), $inline);
    $stick = emoteRenderHtml(shoutLinkImages(richtextRender(':zzstick:', 'bbcode', $cfgImg, true), 't'), $fakeEmotes, true);
    check('a sticker is already its full size, so it is not a link either',
          str_contains($stick, 'class="shout-sticker"') && !str_contains($stick, 'shout-img-link') && !str_contains($stick, '<a '), $stick);
    $wave = shoutPost($db, $cfgImg, $me, 'hello :wave: there', 'bbcode', '');
    $wh = (string)($wave['row']['html'] ?? '');
    check('… and a shipped emote through shoutPost() is drawn, and not wrapped',
          !empty($wave['ok']) && str_contains($wh, 'class="shout-emote"') && !str_contains($wh, 'shout-img-link'), $wh);

    $emptyRoom();
    $cfgEd = array_merge($cfgOn, ['shout_edit_minutes' => '10', 'shout_delete_own_minutes' => '10',
                                  'shout_flood_seconds' => '0', 'shout_max_chars' => '500', 'shout_format' => 'bbcode',
                                  'desc_allow_bbcode' => '1', 'desc_allow_markdown' => '1', 'desc_max_images' => '3',
                                  'friends_enabled' => '0', 'shout_emotes_enabled' => '0', 'shout_stickers_enabled' => '0',
                                  'site_timezone' => 'Europe/Warsaw', 'tracker_schedule_tz' => 'Europe/Warsaw']);
    $meRow = $row('shtuser'); $modRow = $row('shtmod'); $palRow = $row('shtfriend'); $noneRow = $row('shtnone');
    $shaped = function (array $reader, int $id) use ($db, $cfgEd): array {
        foreach (shoutRows($db, $cfgEd, $reader, 50, 0) as $r) if ((int)$r['id'] === $id) return $r;
        return [];
    };
    $ageBy = function (int $id, int $minutes) use ($db) {
        $db->prepare("UPDATE shouts SET created_at = NOW() - INTERVAL ? MINUTE WHERE id = ?")->execute([$minutes, $id]);
    };
    $w = shoutPost($db, $cfgEd, $meRow, 'a typo in this lnie', 'bbcode', '');
    $eid = (int)($w['id'] ?? 0);
    $mine = $shaped($meRow, $eid);
    check('a fresh line of my own offers me the pencil and the cross, each with the window it has left',
          ($mine['editable'] ?? null) === true && ($mine['edit_left'] ?? 0) > 590 && ($mine['edit_left'] ?? 0) <= 600
          && ($mine['deletable'] ?? null) === true && ($mine['del_left'] ?? 0) > 590 && ($mine['del_left'] ?? 0) <= 600,
          json_encode(array_intersect_key($mine, array_flip(['editable', 'edit_left', 'deletable', 'del_left']))));
    $theirs = $shaped($palRow, $eid);
    check('… another member is offered neither on it', ($theirs['editable'] ?? null) === false && ($theirs['deletable'] ?? null) === false);
    $asMod = $shaped($modRow, $eid);
    check('… a moderator is offered both, with no clock on either',
          ($asMod['editable'] ?? null) === true && ($asMod['edit_left'] ?? null) === 0
          && ($asMod['deletable'] ?? null) === true && ($asMod['del_left'] ?? null) === 0);
    check('… and a guest nothing', ($shaped([], $eid)['editable'] ?? null) === false);
    check('the row carries a weekday beside the hour, from the dictionary, and the hour is unchanged',
          ($mine['day'] ?? '') === __('common.dow_' . (int)($mine['dow'] ?? 0)) && (int)($mine['dow'] ?? 0) >= 1
          && (int)($mine['dow'] ?? 0) <= 7 && preg_match('/^\d\d:\d\d$/', (string)($mine['time'] ?? '')) === 1,
          json_encode(array_intersect_key($mine, array_flip(['day', 'dow', 'time', 'at']))));

    $src = shoutEditSource($db, $cfgEd, $meRow, $eid);
    check('the editor starts from the STORED words and format, and is told how long it has',
          !empty($src['ok']) && ($src['body'] ?? '') === 'a typo in this lnie' && ($src['format'] ?? '') === 'bbcode'
          && ($src['left'] ?? 0) > 590, json_encode($src));
    $auditBefore = (int)$db->query("SELECT COUNT(*) FROM audit_log WHERE action = 'shout.edit'")->fetchColumn();
    $e = shoutEdit($db, $cfgEd, $meRow, $eid, '  a typo in this [b]line[/b]  ');
    check('the author corrects it inside the window: saved trimmed, rendered by the same renderer',
          !empty($e['ok']) && ($e['changed'] ?? null) === true && str_contains((string)($e['row']['html'] ?? ''), '<strong>line</strong>')
          && (string)$db->query("SELECT body FROM shouts WHERE id = $eid")->fetchColumn() === 'a typo in this [b]line[/b]', json_encode($e));
    check('… and the line says so: edited, by its author, with the moment in the reader\'s zone',
          ($e['row']['edited'] ?? null) === true && ($e['row']['edited_mod'] ?? null) === false
          && preg_match('/^\d{4}-\d\d-\d\d \d\d:\d\d:\d\d [+-]\d\d:\d\d$/', (string)($e['row']['edited_at'] ?? '')) === 1
          && (int)$db->query("SELECT edited_by FROM shouts WHERE id = $eid")->fetchColumn() === (int)$meRow['id'],
          json_encode(array_intersect_key($e['row'] ?? [], array_flip(['edited', 'edited_mod', 'edited_at']))));
    check('… the first page and the poll carry the same mark', ($shaped($meRow, $eid)['edited_at'] ?? 'x') === ($e['row']['edited_at'] ?? 'y')
          && (shoutRows($db, $cfgEd, $meRow, 1, $eid - 1)[0]['edited_at'] ?? 'z') === ($e['row']['edited_at'] ?? 'y')
          && (shoutRows($db, $cfgEd, $palRow, 1, $eid - 1)[0]['edited'] ?? null) === true);
    check('… and tidying your own line is not an audited act',
          (int)$db->query("SELECT COUNT(*) FROM audit_log WHERE action = 'shout.edit'")->fetchColumn() === $auditBefore);
    $same = shoutEdit($db, $cfgEd, $meRow, $eid, 'a typo in this [b]line[/b]');
    check('saving the same words changes nothing and says so', !empty($same['ok']) && ($same['changed'] ?? null) === false);

    $bodyNow = fn() => (string)$db->query("SELECT body FROM shouts WHERE id = $eid")->fetchColumn();
    check('an empty correction is refused', (shoutEdit($db, $cfgEd, $meRow, $eid, "  \n ")['error'] ?? '') === 'empty');
    $long = shoutEdit($db, array_merge($cfgEd, ['shout_max_chars' => '10']), $meRow, $eid, str_repeat('y', 11));
    check('an over-long one is refused with the limit it was judged against', ($long['error'] ?? '') === 'too_long' && ($long['limit'] ?? 0) === 10);
    $bad = shoutEdit($db, array_merge($cfgEd, ['desc_max_images' => '0']), $meRow, $eid, 'now [img]https://example.org/a.png[/img]');
    check('the validator a new line meets refuses a correction too (an image while images are off)',
          ($bad['error'] ?? '') === 'invalid_body' && ($bad['detail'] ?? '') !== '' && $bodyNow() === 'a typo in this [b]line[/b]', json_encode($bad));
    check('somebody else\'s line is not a member\'s to correct — whatever the request claims',
          (shoutEdit($db, $cfgEd, $palRow, $eid, 'words put in my mouth')['error'] ?? '') === 'no_permission' && $bodyNow() === 'a typo in this [b]line[/b]');
    check('a guest corrects nothing', (shoutEdit($db, $cfgEd, [], $eid, 'x')['error'] ?? '') === 'login');
    check('an account that may not write here corrects nothing either', (shoutEdit($db, $cfgEd, $noneRow, $eid, 'x')['error'] ?? '') === 'no_permission');
    $mutedRow = $row('shtmute');
    $mutedLine = (function () use ($db, $mutedRow) {
        $db->prepare("INSERT INTO shouts (user_id, body, body_format) VALUES (?, 'said before the mute', 'bbcode')")->execute([(int)$mutedRow['id']]);
        return (int)$db->lastInsertId();
    })();
    check('a silenced account cannot correct its own line — an edit is writing',
          (shoutEdit($db, $cfgEd, $mutedRow, $mutedLine, 'sneaky')['error'] ?? '') === 'muted'
          && ($shaped($mutedRow, $mutedLine)['editable'] ?? null) === false);
    check('a line that is not there is not_found', (shoutEdit($db, $cfgEd, $meRow, 999999999, 'x')['error'] ?? '') === 'not_found');

    $ageBy($eid, 11);
    check('eleven minutes on, the author\'s window has closed: refused, and the pencil is gone',
          (shoutEdit($db, $cfgEd, $meRow, $eid, 'too late now')['error'] ?? '') === 'too_late'
          && (shoutEditSource($db, $cfgEd, $meRow, $eid)['error'] ?? '') === 'too_late'
          && ($shaped($meRow, $eid)['editable'] ?? null) === false && $bodyNow() === 'a typo in this [b]line[/b]');
    check('… and so has the window on taking it back', (shoutDelete($db, $cfgEd, $meRow, $eid)['error'] ?? '') === 'too_late'
          && ($shaped($meRow, $eid)['deletable'] ?? null) === false);
    $cfgNoDelLimit = array_merge($cfgEd, ['shout_delete_own_minutes' => '0']);
    check('delete-your-own at 0 means no limit — the behaviour before 1.66.0',
          ($shaped($meRow, $eid)['deletable'] ?? null) === false
          && (shoutRows($db, $cfgNoDelLimit, $meRow, 50, 0)[0]['deletable'] ?? null) === true
          && (shoutRows($db, $cfgNoDelLimit, $meRow, 50, 0)[0]['del_left'] ?? null) === 0);
    $e = shoutEdit($db, $cfgEd, $modRow, $eid, 'a moderator\'s version of this line');
    check('a moderator holding shout.edit_any edits it at any time',
          !empty($e['ok']) && ($e['changed'] ?? null) === true && ($shaped($modRow, $eid)['editable'] ?? null) === true, json_encode($e));
    $seenBy = $shaped($palRow, $eid);
    check('… and every reader is told a MODERATOR changed these words',
          ($seenBy['edited'] ?? null) === true && ($seenBy['edited_mod'] ?? null) === true, json_encode(array_intersect_key($seenBy, array_flip(['edited', 'edited_mod']))));
    $aud = $db->query("SELECT * FROM audit_log WHERE action = 'shout.edit' ORDER BY id DESC LIMIT 1")->fetch(PDO::FETCH_ASSOC) ?: [];
    $audDetail = json_decode((string)($aud['detail'] ?? ''), true) ?: [];
    check('… which is written to the audit log: the shout as the target, who changed it and when',
          (int)$db->query("SELECT COUNT(*) FROM audit_log WHERE action = 'shout.edit'")->fetchColumn() === $auditBefore + 1
          && ($aud['target_type'] ?? '') === 'shout' && (string)($aud['target_id'] ?? '') === (string)$eid
          && (string)($aud['summary'] ?? '') === langFor('en', 'audit.say.shout.edit', ['id' => $eid, 'name' => 'shtuser'])
          && ($audDetail['edited_at'] ?? '') !== '' && ($audDetail['said_at'] ?? '') !== '', json_encode($aud));
    check('… and a moderator also takes it down at any time', !empty(shoutDelete($db, $cfgEd, $modRow, $eid)['ok']));

    $cfgNoEdit = array_merge($cfgEd, ['shout_edit_minutes' => '0']);
    $z = shoutPost($db, $cfgNoEdit, $meRow, 'fresh, and still not mine to fix', 'bbcode', '');
    $zid = (int)($z['id'] ?? 0);
    check('with the edit window at 0 even a brand-new own line has no pencil, and a save is refused',
          (shoutRows($db, $cfgNoEdit, $meRow, 1, $zid - 1)[0]['editable'] ?? null) === false
          && (shoutEdit($db, $cfgNoEdit, $meRow, $zid, 'fixed')['error'] ?? '') === 'no_permission');
    check('… while shout.edit_any still edits it', !empty(shoutEdit($db, $cfgNoEdit, $modRow, $zid, 'fixed by a moderator')['ok']));

    $sysEd = shoutSystemPost($db, array_merge($cfgEd, ['shout_system_lines' => '1']), 'The site said this.', null);
    check('a line the SITE said is nobody\'s to edit, not even a moderator\'s',
          $sysEd > 0 && (shoutEdit($db, $cfgEd, $modRow, $sysEd, 'rewritten')['error'] ?? '') === 'no_permission'
          && (shoutRows($db, $cfgEd, $modRow, 1, $sysEd - 1)[0]['editable'] ?? null) === false);

    $m = shoutPost($db, $cfgEd, $meRow, 'hello @shtfriend', 'bbcode', '');
    $mid = (int)($m['id'] ?? 0);
    $mentionRows = function () use ($db, $mid): array {
        $st = $db->prepare("SELECT user_id, late FROM shout_mentions WHERE shout_id = ? ORDER BY user_id");
        $st->execute([$mid]);
        $out = [];
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) $out[(int)$r['user_id']] = (int)$r['late'];
        return $out;
    };
    check('the line names one person', $mentionRows() === [(int)$palRow['id'] => 0], json_encode($mentionRows()));
    shoutSeen($db, (int)$palRow['id'], $mid);
    shoutSeen($db, (int)$modRow['id'], $mid);
    check('… and the person it names has read it', shoutUnreadCounts($db, $cfgEd, $row('shtfriend'))['mention'] === 0);
    $e = shoutEdit($db, $cfgEd, $meRow, $mid, 'hello @shtmod');
    check('an edit that swaps the name: the dropped one loses their row, the new one gets one, marked late',
          !empty($e['ok']) && $mentionRows() === [(int)$modRow['id'] => 1], json_encode($mentionRows()));
    check('… and it counts as unread for them though they had read past the line',
          shoutUnreadCounts($db, $cfgEd, $row('shtmod'))['mention'] === 1
          && shoutUnreadCounts($db, $cfgEd, $row('shtmod'))['shout'] === 1, json_encode(shoutUnreadCounts($db, $cfgEd, $row('shtmod'))));
    check('… the person dropped from it is not left counting it', shoutUnreadCounts($db, $cfgEd, $row('shtfriend'))['mention'] === 0);
    check('… and the row shows it is theirs', ($shaped($modRow, $mid)['mentions_me'] ?? null) === true
          && ($shaped($palRow, $mid)['mentions_me'] ?? null) === false);
    shoutSeen($db, (int)$modRow['id'], $mid);
    check('looking at the room clears it', shoutUnreadCounts($db, $cfgEd, $row('shtmod'))['mention'] === 0 && $mentionRows() === [(int)$modRow['id'] => 0]);
    $e = shoutEdit($db, $cfgEd, $meRow, $mid, 'hello @shtmod and @shtfriend');
    $wantRows = [(int)$palRow['id'] => 1, (int)$modRow['id'] => 0];
    ksort($wantRows);
    check('an edit that keeps a name leaves that row alone — nobody already told is told twice',
          !empty($e['ok']) && $mentionRows() === $wantRows, json_encode($mentionRows()));

    $cfgFloodEd = array_merge($cfgEd, ['shout_flood_seconds' => '60']);
    $fl = shoutEdit($db, $cfgFloodEd, $meRow, $mid, 'hello again @shtmod');
    check('a second edit inside the flood interval is refused, with how long is left',
          ($fl['error'] ?? '') === 'flood' && ($fl['retry_after'] ?? 0) > 0 && ($fl['retry_after'] ?? 0) <= 60, json_encode($fl));
    $pp = shoutPost($db, $cfgEd, $palRow, 'just said, with a tpyo', 'bbcode', '');
    check('… while somebody who has only just POSTED may correct it at once',
          !empty(shoutEdit($db, $cfgFloodEd, $palRow, (int)($pp['id'] ?? 0), 'just said, with a typo')['ok']));

    $db->exec("DELETE m FROM shout_mentions m JOIN shouts s ON s.id = m.shout_id");
    $db->exec("DELETE FROM shouts");
    $old = [];
    foreach (range(1, 4) as $i) {
        $db->prepare("INSERT INTO shouts (user_id, body, body_format, created_at) VALUES (?, ?, 'plain', NOW() - INTERVAL 40 DAY)")
           ->execute([(int)$me['id'], 'old ' . $i]);
        $old[] = (int)$db->lastInsertId();
    }
    $db->prepare("INSERT INTO shout_mentions (shout_id, user_id) VALUES (?, ?)")->execute([$old[0], (int)$friend['id']]);
    $fresh = [];
    foreach (range(1, 6) as $i) $fresh[] = $mk((int)$me['id'], 'fresh ' . $i);
    $p = shoutPrune($db, array_merge($cfgOn, ['shout_keep_days' => '30', 'shout_keep_rows' => '100000']));
    check('retention by age removes what is older than shout_keep_days', $p['by_age'] === 4 && $p['by_count'] === 0, json_encode($p));
    check('… and takes the mentions with it',
          (int)$db->query("SELECT COUNT(*) FROM shout_mentions WHERE shout_id = " . $old[0])->fetchColumn() === 0);
    check('… and leaves everything younger alone', (int)$db->query("SELECT COUNT(*) FROM shouts")->fetchColumn() === 6);
    $p = shoutPrune($db, array_merge($cfgOn, ['shout_keep_days' => '3650', 'shout_keep_rows' => '100']));
    check('a room under both ceilings is left alone', $p === ['by_age' => 0, 'by_count' => 0], json_encode($p));
    $many = [];
    foreach (range(1, 100) as $i) $many[] = $mk((int)$me['id'], 'bulk ' . $i);
    $p = shoutPrune($db, ['shout_keep_days' => '3650', 'shout_keep_rows' => '100']);
    check('retention by count keeps the newest rows and removes the oldest', $p['by_count'] === 6 && $p['by_age'] === 0, json_encode($p));
    check('… leaving exactly shout_keep_rows behind', (int)$db->query("SELECT COUNT(*) FROM shouts")->fetchColumn() === 100);
    check('… and the survivors are the NEWEST ones',
          (int)$db->query("SELECT MIN(id) FROM shouts")->fetchColumn() === $many[0]);

    $db->prepare("UPDATE shouts SET created_at = NOW() - INTERVAL 10 DAY WHERE id <= ?")->execute([$many[49]]);
    $gone = shoutPurge($db, $cfgOn, 5);
    check('purge with a number of days removes only what is older', $gone === ['deleted' => 50, 'ok' => true] && (int)$db->query("SELECT COUNT(*) FROM shouts")->fetchColumn() === 50, json_encode($gone));
    $gone = shoutPurge($db, $cfgOn, null);
    check('purge with nothing removes the room', $gone === ['deleted' => 50, 'ok' => true] && (int)$db->query("SELECT COUNT(*) FROM shouts")->fetchColumn() === 0, json_encode($gone));
    check('… and the mentions with it', (int)$db->query("SELECT COUNT(*) FROM shout_mentions")->fetchColumn() === 0);
} finally {
    $cleanup();
}

$db->prepare("INSERT INTO shouts (user_id, body, body_format) VALUES (?, 'stays', 'bbcode')")->execute([1]);
$r = testRoute('admin/shout_purge', ['panel' => true, 'body' => ['days' => '']]);
check('the room is not emptied without the owner\'s password', $r['code'] === 403 && isset($r['json']['attempts_left']) && (int)$db->query('SELECT COUNT(*) FROM shouts')->fetchColumn() === 1, json_encode($r));
$db->exec('DELETE FROM shouts');

$tzShort = tzChoices(null, true);
check('a zone is written without the region it is already filed under, and without underscores',
      ($tzShort['America']['America/Argentina/Buenos_Aires'] ?? '') === 'Argentina / Buenos Aires (UTC-03:00)'
      && str_starts_with(($tzShort['Europe']['Europe/Warsaw'] ?? ''), 'Warsaw (UTC')
      && str_starts_with((tzChoices()['Europe']['Europe/Warsaw'] ?? ''), 'Europe/Warsaw (UTC'));
$tzList = tzOptions('Europe/Warsaw');
check('… and one of them is chosen', substr_count($tzList, ' selected') === 1 && str_contains($tzList, '<option value="Europe/Warsaw" selected>Warsaw (UTC'));

$ctxT = shoutRenderContext($db, $cfgOn, [], ['hi [b]there[/b]']);
check('shoutBodyHtml() draws a body exactly as a posted line is drawn',
      shoutBodyHtml('hi [b]there[/b]', 'bbcode', $cfgOn, $ctxT) === richtextRender('hi [b]there[/b]', 'bbcode', $cfgOn, true)
      && shoutBodyHtml('hi', 'bbcode', $cfgOn, ['raw' => '<p>drawn before</p>'] + $ctxT) === '<p>drawn before</p>'
      && shoutBodyProblem($cfgOn, str_repeat('x', 10), 'bbcode') === null && shoutBodyProblem($cfgOn, 'anything', 'plain') === null);

finish();
