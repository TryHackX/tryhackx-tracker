<?php
require_once __DIR__ . '/_lib.php';
$root = dirname(__DIR__);

function cli(array $args): array {
    global $root;
    $p = proc_open(array_merge([PHP_BINARY, $root . '/tools/groups.php'], $args), [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $root);
    if (!is_resource($p)) return [255, '', 'proc_open failed'];
    $out = (string)stream_get_contents($pipes[1]);
    $err = (string)stream_get_contents($pipes[2]);
    fclose($pipes[1]); fclose($pipes[2]);
    return [proc_close($p), $out, $err];
}

$db = getDb(); $cfg = getSettings($db); ensureSchema($db, $cfg);
$GLOBALS['db'] = $db; $GLOBALS['cfg'] = $cfg;

$groupsWere = $db->query("SELECT id, permissions FROM user_groups ORDER BY id")->fetchAll(PDO::FETCH_KEY_PAIR);
$auditFloor = (int)$db->query("SELECT COALESCE(MAX(id), 0) FROM audit_log")->fetchColumn();
register_shutdown_function(function () use ($db, $groupsWere, $auditFloor) {
    $up = $db->prepare("UPDATE user_groups SET permissions = ? WHERE id = ?");
    foreach ($groupsWere as $id => $json) $up->execute([$json, $id]);
    $db->prepare("DELETE FROM audit_log WHERE id > ? AND (action = 'group.recommend' OR target_type = 'group')")->execute([$auditFloor]);
    foreach ($db->query("SELECT id FROM users WHERE username LIKE 'gclitest\\_%'")->fetchAll(PDO::FETCH_COLUMN) as $uid) userDeleteCascade($db, (int)$uid);
    userPermissionsForget();
});

$gid = fn(string $slug) => (int)$db->query("SELECT id FROM user_groups WHERE slug = " . $db->quote($slug))->fetchColumn();
$json = fn(string $slug) => (string)$db->query("SELECT permissions FROM user_groups WHERE slug = " . $db->quote($slug))->fetchColumn();
$held = function (string $slug) use ($json): array { $k = array_keys(userGroupPermissions($json($slug))); sort($k); return $k; };
$setIds = function (string $slug, array $ids) use ($db) {
    $db->prepare("UPDATE user_groups SET permissions = ? WHERE slug = ?")->execute([json_encode(array_fill_keys(array_values($ids), true), JSON_UNESCAPED_SLASHES), $slug]);
};
$audits = function () use ($db, $auditFloor): array {
    $st = $db->prepare("SELECT * FROM audit_log WHERE id > ? AND action = 'group.recommend' ORDER BY id");
    $st->execute([$auditFloor]);
    return $st->fetchAll(PDO::FETCH_ASSOC);
};
$sorted = function (array $a): array { $a = array_values(array_unique($a)); sort($a); return $a; };
$verifiedRec = userGroupRecommended('verified');
$caps = userCapabilityPermissions();
$consent = userConsentPermissions();
foreach (['member', 'verified', 'admin', 'guest', 'moderator', 'premium'] as $s) if ($gid($s) <= 0) { check("the seeded group $s exists", false); exit(1); }

[$c, $o] = cli(['list']);
check('list: exit 0, the registry counted, every group on a line, and whether the admin group stores every id',
      $c === 0 && str_contains($o, 'registered permissions: ' . count(userPermissionList()) . ' (' . count($caps) . ' capabilities, ' . count($consent) . ' consent')
      && preg_match('/^  member\s+Member\s/m', $o) && preg_match('/^  vip\s.*none \(a group of the operator\'s own\)$/m', $o) === (int)($gid('vip') > 0)
      && preg_match('/^admin stores every registered id: (yes|no)/m', $o) === 1, $o);
foreach ([
    [[], 2, 'no command'],
    [['frobnicate'], 2, 'an unknown command'],
    [['apply', '--mode=add'], 2, 'apply without --group or --all'],
    [['apply', '--all', '--group=member', '--mode=add'], 2, 'apply with both'],
    [['apply', '--all', '--mode=sideways'], 2, 'a mode that is neither add nor reset'],
    [['apply', '--all', '--mode=add', '--consent=yes'], 2, 'a value given to a flag'],
    [['diff', '--bogus'], 2, 'an unknown option'],
    [['apply', '--group=guest', '--mode=reset', '--dry_run'], 2, '--dry_run instead of --dry-run'],
    [['apply', '--group=guest', '--mode=reset', '--DRY-RUN'], 2, '--DRY-RUN'],
    [['apply', '--group=guest', '--mode=reset', '-dry-run'], 2, 'one dash too few'],
    [['apply', '--group=guest', '--mode=reset', 'dry-run'], 2, 'no dash at all'],
    [['diff', '--group=no-such-group'], 1, 'a group that does not exist'],
] as [$args, $want, $what]) {
    [$c, $o, $e] = cli($args);
    check("usage: $what answers $want, and writes nothing", $c === $want && $audits() === [], $c . ' ' . $e);
}
if ($gid('vip') > 0) {
    [$c, , $e] = cli(['apply', '--group=vip', '--mode=add']);
    check('a group of the operator\'s own has no recommended set: refused (1), untouched', $c === 1 && str_contains($e, 'no recommended set'), $e);
}

$setIds('verified', array_merge(array_diff($verifiedRec, ['comment.reply', 'content.report']), ['shout.moderate']));
$before = $json('verified');
[$c, $o] = cli(['apply', '--group=verified', '--mode=reset', '--dry-run']);
check('a dry run says what it would do — the two to add, the one a reset takes — and exits 0',
      $c === 0 && str_contains($o, 'verified: would add 2 (comment.reply content.report), would remove 1 (shout.moderate)')
      && str_contains($o, '(dry run: nothing written)'), $o);
check('… and changes nothing: the group byte for byte, no audit line', $json('verified') === $before && $audits() === []);

[$c, $o] = cli(['apply', '--group=verified', '--mode=add']);
$afterAdd = $held('verified');
check('add: exit 0, prints exactly what it added', $c === 0 && str_contains($o, 'verified: added 2 (comment.reply content.report)')
      && str_contains($o, 'done: 1 group changed, 0 unchanged'), $o);
check('… the two are there, and the operator\'s own id is still there: add never removes',
      in_array('comment.reply', $afterAdd, true) && in_array('content.report', $afterAdd, true) && in_array('shout.moderate', $afterAdd, true)
      && $afterAdd === $sorted(array_merge($verifiedRec, ['shout.moderate'])), implode(',', $afterAdd));
$a = $audits();
$d = $a ? json_decode((string)$a[0]['detail'], true) : [];
check('… one audit line: group.recommend under Users, the group as its target, attributed to the shell',
      count($a) === 1 && $a[0]['action_group'] === 'users' && $a[0]['target_type'] === 'group' && $a[0]['target_id'] === 'verified'
      && $a[0]['actor_type'] === 'system' && str_starts_with((string)$a[0]['actor_name'], 'cli:') && (int)$a[0]['ok'] === 1
      && str_ends_with((string)$a[0]['summary'], langFor('en', 'audit.say.from_shell')), json_encode($a));
check('… saying what was added and nothing removed — the very detail the panel writes (userGroupRecommendedAudit())',
      array_diff_key($d, ['_say' => 1]) === userGroupRecommendedAudit(['id' => $gid('verified'), 'slug' => 'verified'], 'add', false, ['comment.reply', 'content.report'], [])['detail'],
      json_encode($d));

$before = $json('verified');
[$c, $o] = cli(['apply', '--group=verified', '--mode=add']);
check('add again: nothing to change, exit 0 — idempotent', $c === 0 && str_contains($o, 'verified: nothing to change')
      && str_contains($o, 'done: 0 groups changed, 1 unchanged'), $o);
check('… not a byte written and no second audit line', $json('verified') === $before && count($audits()) === 1);

[$c, $o] = cli(['apply', '--group=verified', '--mode=reset']);
check('reset: removes exactly the extra, adds nothing (nothing is missing), exit 0',
      $c === 0 && str_contains($o, 'verified: added 0 (nothing), removed 1 (shout.moderate)'), $o);
check('… the group is now the recommended set, exactly', $held('verified') === $sorted($verifiedRec), implode(',', $held('verified')));
$a = $audits();
$d = $a ? json_decode((string)end($a)['detail'], true) : [];
check('… one more audit line, a reset\'s', count($a) === 2 && ($d['mode'] ?? '') === 'reset' && ($d['removed'] ?? null) === ['shout.moderate']
      && ($d['added'] ?? null) === [], json_encode($d));
[$c, $o] = cli(['apply', '--group=verified', '--mode=reset']);
check('reset again: nothing to change, no line', $c === 0 && str_contains($o, 'verified: nothing to change') && count($audits()) === 2, $o);

$adminLacks = ['panel.audit.view', 'comment.moderate'];
$setIds('admin', array_merge(array_diff($caps, $adminLacks), ['favourites.public']));
[$c, $o] = cli(['diff', '--group=admin']);
check('diff on the admin group: the capabilities it lacks to add, its missing consent listed apart, a reset removes nothing',
      $c === 0 && str_contains($o, '   add: ' . implode(' ', userPermissionsOrdered($adminLacks)))
      && str_contains($o, '   consent, with --consent: ' . implode(' ', userPermissionsOrdered(array_diff($consent, ['favourites.public']))))
      && str_contains($o, '   a reset would also remove: nothing'), $o);
[$c, $o] = cli(['apply', '--group=admin', '--mode=reset']);
$adm = $held('admin');
check('reset on the admin group: every capability back, the consent it had kept, none it did not have given',
      $c === 0 && array_values(array_diff($caps, $adm)) === [] && in_array('favourites.public', $adm, true)
      && array_values(array_intersect($adm, $consent)) === ['favourites.public'], $o . ' | ' . implode(',', $adm));
check('… and the lines it printed name what it added and that it removed nothing',
      str_contains($o, 'admin: added 2 (' . implode(' ', userPermissionsOrdered($adminLacks)) . '), removed 0 (nothing)'), $o);
[$c, $o] = cli(['apply', '--group=admin', '--mode=reset']);
check('a second reset: nothing to change — the consent it holds stays', $c === 0 && str_contains($o, 'admin: nothing to change')
      && in_array('favourites.public', $held('admin'), true), $o);
[$c, $o] = cli(['apply', '--group=admin', '--mode=add', '--consent', '--dry-run']);
check('--consent in a dry run: the five consent ids it lacks, nothing written',
      $c === 0 && str_contains($o, 'admin: would add 5 (' . implode(' ', userPermissionsOrdered(array_diff($consent, ['favourites.public']))) . ')')
      && array_values(array_intersect($held('admin'), $consent)) === ['favourites.public'], $o);
[$c, $o] = cli(['apply', '--group=admin', '--mode=add', '--consent']);
$d = ($a = $audits()) ? json_decode((string)end($a)['detail'], true) : [];
check('--consent: the Admin group gives every consent too — every registered id is stored',
      $c === 0 && $held('admin') === $sorted(array_keys(userPermissionList())) && ($d['consent'] ?? null) === true
      && ($d['added'] ?? null) === userPermissionsOrdered(array_diff($consent, ['favourites.public'])), $o . ' | ' . json_encode($d));
[$c, $o] = cli(['list']);
check('… and list says so: "admin stores every registered id: yes"', $c === 0 && str_contains($o, 'admin stores every registered id: yes (' . count(userPermissionList()) . ')'), $o);

[$c, $o] = cli(['apply', '--all', '--mode=add', '--dry-run']);
$lines = array_values(array_filter(explode("\n", trim($o)), fn($l) => preg_match('/^[a-z0-9_-]+: /', $l) && !str_starts_with($l, 'done: ')));
$slugsSeen = array_map(fn($l) => explode(':', $l)[0], $lines);
sort($slugsSeen);
$want = USER_RECOMMENDED_SLUGS;
sort($want);
check('--all: every seeded group, and only those (a group of the operator\'s own is not one)', $c === 0 && $slugsSeen === $want, $o);

$mk = userCreate($db, array_merge($cfg, ['users_enabled' => '1']), 'gclitest_memo', 'gclitest_memo@example.org', 'Kwiat-Lampa-7!', '127.0.0.1');
$uid = (int)($mk['user']['id'] ?? 0);
check('an account for the memo check', $uid > 0, json_encode($mk));
userGrantGroup($db, $uid, $gid('verified'), null, 'groups_cli_test', '', false);
$db->prepare("UPDATE user_groups SET permissions = JSON_REMOVE(permissions, '$.\"comment.reply\"') WHERE slug = 'verified'")->execute();
userPermissionsForget();
$p0 = userEffectivePermissions($db, $uid);
$r = userGroupApplyRecommended($db, $gid('verified'), 'add');
$p1 = userEffectivePermissions($db, $uid);
check('apply forgets the permission memo (an integer key too): the same process sees the group\'s new set at once',
      empty($p0['comment.reply']) && ($r['changed'] ?? false) === true && ($r['added'] ?? null) === ['comment.reply'] && !empty($p1['comment.reply']),
      json_encode(['before' => isset($p0['comment.reply']), 'r' => $r['added'] ?? $r, 'after' => isset($p1['comment.reply'])]));
$db->prepare("UPDATE user_groups SET permissions = JSON_REMOVE(permissions, '$.\"comment.reply\"', '$.\"content.report\"') WHERE slug = 'verified'")->execute();
$before = $json('verified');
$r = userGroupApplyRecommended($db, $gid('verified'), 'add', false, ['add' => ['comment.reply']]);
check('a stale preview (one id, where two are missing now) is refused as "changed", with the plan as it is now — nothing written',
      ($r['error'] ?? '') === 'changed' && ($r['plan']['add'] ?? null) === userPermissionsOrdered(['comment.reply', 'content.report']) && $json('verified') === $before,
      json_encode($r));
$r = userGroupApplyRecommended($db, $gid('verified'), 'add', false, ['add' => ['content.report', 'comment.reply']]);
check('… and the preview as it is now goes through (order does not matter)', ($r['changed'] ?? false) === true && $held('verified') === $sorted($verifiedRec),
      json_encode($r['added'] ?? $r));
$setIds('verified', array_merge($verifiedRec, ['shout.moderate']));
$before = $json('verified');
$r = userGroupApplyRecommended($db, $gid('verified'), 'reset', false, ['add' => []]);
check('a reset whose preview did not show the extra it would remove is refused ("changed"), nothing written',
      ($r['error'] ?? '') === 'changed' && ($r['plan']['remove'] ?? null) === ['shout.moderate'] && $json('verified') === $before, json_encode($r));
$r = userGroupApplyRecommended($db, $gid('verified'), 'reset', false, ['add' => [], 'remove' => ['shout.moderate']]);
check('… and with it shown, it removes exactly that', ($r['removed'] ?? null) === ['shout.moderate'] && $held('verified') === $sorted($verifiedRec),
      json_encode($r['removed'] ?? $r));
check('an unknown mode and a group without a set are refused',
      (userGroupApplyRecommended($db, $gid('verified'), 'sideways')['error'] ?? '') === 'bad_mode'
      && ($gid('vip') <= 0 || (userGroupApplyRecommended($db, $gid('vip'), 'add')['error'] ?? '') === 'no_recommended')
      && (userGroupApplyRecommended($db, 987654321, 'add')['error'] ?? '') === 'not_found');
$setIds('admin', $caps);
$r = userGroupApplyRecommended($db, $gid('admin'), 'reset');
check('a reset of an admin group holding exactly its capabilities changes nothing (consent is never an extra)',
      ($r['changed'] ?? null) === false && $held('admin') === $sorted($caps), json_encode($r['removed'] ?? $r));

$src = (string)file_get_contents($root . '/tools/groups.php');
check('the tool refuses to run anywhere but the command line (the first statement)',
      (bool)preg_match("/\\A<\\?php\\s*(?:\\/\\*\\*.*?\\*\\/\\s*)?if \\(PHP_SAPI !== 'cli'\\) \\{ http_response_code\\(404\\); exit; \\}/s", $src));
check('… loads what the pages that read groups load (users.php, favourites.php) and writes through the shared function',
      str_contains($src, "siteLoad();") && siteLoads('users', 'favourites')
      && str_contains($src, 'userGroupApplyRecommended(') && !preg_match('/UPDATE\s+user_groups/i', $src));
$toolsHt = (string)@file_get_contents($root . '/tools/.htaccess');
check('tools/.htaccess denies the whole directory to the web (Apache 2.4 and 2.2 syntax)',
      (bool)preg_match('/<IfModule mod_authz_core\.c>\s*Require all denied\s*<\/IfModule>/', $toolsHt)
      && (bool)preg_match('/<IfModule !mod_authz_core\.c>\s*Order deny,allow\s*Deny from all\s*<\/IfModule>/', $toolsHt));
$ctx = stream_context_create(['http' => ['timeout' => 5, 'ignore_errors' => true]]);
$body = @file_get_contents(testSite() . 'tools/groups.php?cmd=list', false, $ctx);
if ($body === false) {
    skip('the web half of the guard', 'the site does not answer');
} else {
    $status = (int)preg_replace('/^HTTP\/\S+\s+(\d+).*$/', '$1', (string)($http_response_header[0] ?? ''));
    check('over the web the file answers 403 (tools/.htaccess) or 404 (its own guard) and says nothing',
          in_array($status, [403, 404], true) && !str_contains($body, 'registered permissions'),
          ($http_response_header[0] ?? '?') . ' ' . substr($body, 0, 120));
}

finish();
