<?php
require_once __DIR__ . '/_lib.php';
require_once dirname(__DIR__) . '/includes/schema/steps.php';
[$db, $cfg] = testStart();

$pre = userGroupPresets();
$rights = ['index.view', 'index.browse', 'index.search'];
$of = static fn(string $slug): array => array_values(array_intersect($rights, $pre[$slug]['perms']));
check('a member may look at the search page, one with a confirmed address uses it, and so does a moderator',
      [$of('member'), $of('verified'), $of('moderator')] === [['index.view'], $rights, $rights] && in_array('comment.post', $pre['verified']['perms'], true) && !in_array('comment.post', $pre['member']['perms'], true));
check('… it is all a guest has, and the page', array_values(array_diff($pre['member']['perms'], $pre['guest']['perms'])) === ['index.view'], implode(', ', $pre['member']['perms']));
check('the group of confirmed addresses has a recommended set', in_array('verified', USER_RECOMMENDED_SLUGS, true) && userGroupRecommended('verified') !== null);

$cfgGate = array_merge($cfg, ['users_enabled' => '1', 'users_require_email_verify' => '1']);
$vg = userGroupBySlug($db, 'verified');
check('the upgrade made Member verified', $vg !== null && (int)$vg['is_system'] === 1 && (int)$vg['priority'] === 2);
$r = userCreate($db, $cfgGate, 'vg_ann', 'vg_ann@example.org', 'Kwiat-Lampa-7!');
$uid = (int)($r['user']['id'] ?? 0);
$member = userGroupPermissions(userGroupBySlug($db, 'member')['permissions'] ?? null);
$p0 = userEffectivePermissions($db, $uid, $cfgGate);
ksort($p0); ksort($member);
check('an account that has not confirmed its address holds exactly the member group', $p0 === $member, json_encode($p0));
$tok = userVerifyCreate($db, $uid);
userVerifyConsume($db, $tok);
$slugs = array_column(userGroups($db, $uid), 'granted_by', 'slug');
check('confirming the address puts it in Member verified', ($slugs['verified'] ?? '') === 'system', json_encode($slugs));
$p1 = userEffectivePermissions($db, $uid, $cfgGate);
$want = $member + userGroupPermissions($vg['permissions']);
check('… and it then holds the member and the verified group', array_diff_key($want, $p1) === [], json_encode(array_keys(array_diff_key($want, $p1))));
$db->prepare("UPDATE users SET email_verified = 0 WHERE id = ?")->execute([$uid]);
userSyncVerifiedGroup($db, $uid);
check('an address that is no longer confirmed takes it out again', !in_array('verified', array_column(userGroups($db, $uid), 'slug'), true));
$db->prepare("UPDATE users SET email_verified = 1 WHERE id = ?")->execute([$uid]);
userSyncVerifiedGroup($db, $uid);
userRevokeGroup($db, $uid, (int)$vg['id'], false);
userPermissionsForget($uid);
$p2 = userEffectivePermissions($db, $uid, $cfgGate);
ksort($p2);
check('an admin who takes Member verified from a confirmed account takes its features with it', $p2 === $member, json_encode($p2));
$db->prepare("UPDATE users SET email_verified = 0 WHERE id = ?")->execute([$uid]);
$db->prepare("INSERT INTO user_group_members (user_id, group_id, granted_by, note) VALUES (?, ?, 'admin', 'by hand')")->execute([$uid, (int)$vg['id']]);
userPermissionsForget($uid);
$p3 = userEffectivePermissions($db, $uid, $cfgGate);
ksort($p3);
check('a hand grant to an address that is not confirmed waits for the confirmation', $p3 === $member, json_encode($p3));
userSyncVerifiedGroup($db, $uid);
check('… and the e-mail sync leaves a hand grant alone', in_array('verified', array_column(userGroups($db, $uid), 'slug'), true));

$cfgOpen = array_merge($cfg, ['users_enabled' => '1', 'users_require_email_verify' => '0']);
$r2 = userCreate($db, $cfgOpen, 'vg_bob', 'vg_bob@example.org', 'Kwiat-Lampa-7!');
$uid2 = (int)($r2['user']['id'] ?? 0);
$notes = array_column(userGroups($db, $uid2), 'note', 'slug');
check('with the e-mail check off a new account is in Member verified at once', ($notes['verified'] ?? '') === 'e-mail check off', json_encode($notes));
userSyncVerifiedGroupAll($db, $cfgGate);
check('switching the check on takes the accounts without a confirmed address out', !in_array('verified', array_column(userGroups($db, $uid2), 'slug'), true));
userSyncVerifiedGroupAll($db, $cfgOpen);
check('… and switching it off puts them back', in_array('verified', array_column(userGroups($db, $uid2), 'slug'), true));
userSyncVerifiedGroupAll($db, $cfgGate);

setSettings($db, ['users_enabled' => '1', 'users_require_email_verify' => '1']);
$held = static fn(int $who): bool => (bool)$db->query("SELECT COUNT(*) FROM user_group_members m JOIN user_groups g ON g.id = m.group_id WHERE g.slug = 'verified' AND m.user_id = $who")->fetchColumn();
foreach (['0' => true, '1' => false] as $must => $in) {
    $r = testRoute('admin/save_settings', ['panel' => true, 'body' => ['users_require_email_verify' => (string)$must]]);
    check($must ? '… and takes it out when it is switched on again' : 'saved in Settings, the check switched off puts the account in', $r['code'] === 200 && $held($uid2) === $in, $r['text']);
}

$perm = fn(string $slug): array => json_decode((string)$db->query("SELECT permissions FROM user_groups WHERE slug = " . $db->quote($slug))->fetchColumn(), true) ?: [];
$db->exec("UPDATE user_groups SET permissions = '{\"index.view\":true,\"stats.view\":true}' WHERE slug = 'guest'");
$db->exec("UPDATE user_groups SET permissions = '{\"index.view\":true,\"comment.post\":true}' WHERE slug = 'member'");
schemaVerifiedGroup($db, $cfgGate);
check('the upgrade where guests may search: guests keep searching, so does Member, and its features go to Member verified',
      !empty($perm('guest')['index.search']) && !empty($perm('member')['index.search']) && empty($perm('member')['comment.post']),
      json_encode([$perm('guest'), $perm('member')]));

finish();
