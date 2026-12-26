<?php
require_once __DIR__ . '/_lib.php';
$root = dirname(__DIR__);

$src = fn(string $f): string => (string)@file_get_contents($root . '/' . $f);

$db = getDb(); $cfg = getSettings($db); ensureSchema($db, $cfg); $cfg = getSettings($db, true);
$GLOBALS['db'] = $db;
langInit([], 'en');
$cfgOn = array_merge($cfg, [
    'users_enabled' => '1', 'users_require_email_verify' => '1', 'profiles_enabled' => '1',
    'index_enabled' => '1', 'index_search_enabled' => '1', 'index_search_include_whitelist' => '1', 'torrent_reports_enabled' => '1',
    'comments_enabled' => '1', 'comment_rate_per_hour' => '1000', 'comment_links' => '1',
    'wl_allow_description' => '1', 'wl_allow_source_url' => '1',
    'shout_enabled' => '1', 'shout_format' => 'bbcode', 'pm_enabled' => '1',
    'recaptcha_enabled' => '0', 'default_language' => 'en',
    'antispam_enabled' => '0',
]);
$GLOBALS['cfg'] = $cfgOn;

const CR_USERS = ['crtest_alice', 'crtest_bob', 'crtest_carol', 'crtest_dave', 'crtest_erin', 'crtest_mod', 'crtest_rate', 'crtest_plain', 'crtest_http',
                  'crtest_mod2', 'crtest_msgmod', 'crtest_pm_a', 'crtest_pm_b'];
const CR_H1 = 'c7c1c7c1c7c1c7c1c7c1c7c1c7c1c7c1c7c1c7c1';
const CR_H2 = 'c7c2c7c2c7c2c7c2c7c2c7c2c7c2c7c2c7c2c7c2';
const CR_H3 = 'c7c3c7c3c7c3c7c3c7c3c7c3c7c3c7c3c7c3c7c3';
$auditFloor = (int)$db->query("SELECT COALESCE(MAX(id), 0) FROM audit_log")->fetchColumn();
$cleanRate = function (): void {
    $file = dirname(__DIR__) . '/config/rate_limits.json';
    if (!is_file($file)) return;
    $lock = @fopen($file . '.lock', 'c');
    if ($lock) @flock($lock, LOCK_EX);
    $raw = @file_get_contents($file);
    $data = $raw ? (json_decode($raw, true) ?: []) : [];
    foreach (array_keys($data) as $k) if (str_starts_with($k, 'creport|') || str_starts_with($k, 'comment|')) unset($data[$k]);
    rateLimitWrite($file, $data);
    if ($lock) { @flock($lock, LOCK_UN); @fclose($lock); }
};
register_shutdown_function(function () use ($db, $auditFloor, $cleanRate) {
    foreach (CR_USERS as $name) {
        $st = $db->prepare("SELECT id FROM users WHERE username = ?");
        $st->execute([$name]);
        $id = (int)$st->fetchColumn();
        if ($id > 0) userDeleteCascade($db, $id);
    }
    foreach ([CR_H1, CR_H2, CR_H3] as $h) {
        $db->prepare("DELETE FROM content_reports WHERE info_hash = ?")->execute([$h]);
        $db->prepare("DELETE FROM hash_comments WHERE info_hash = ?")->execute([$h]);
        $db->prepare("DELETE FROM hash_content WHERE info_hash = ?")->execute([$h]);
        $db->prepare("DELETE FROM index_hashes WHERE info_hash = ?")->execute([$h]);
    }
    $db->exec("DELETE FROM shouts WHERE body LIKE 'crtest %'");
    $db->exec("DELETE m FROM user_group_members m JOIN user_groups g ON g.id = m.group_id WHERE g.slug LIKE 'crtest\\_%'");
    $db->exec("DELETE FROM user_groups WHERE slug LIKE 'crtest\\_%'");
    $db->prepare("DELETE FROM audit_log WHERE id > ?")->execute([$auditFloor]);
    $cleanRate();
    foreach (['content_reports', 'user_warnings', 'hash_comments'] as $t) {
        if (!(int)$db->query("SELECT COUNT(*) FROM `$t`")->fetchColumn()) {
            try { $db->exec("ALTER TABLE `$t` AUTO_INCREMENT = 1"); } catch (\Throwable $e) {}
        }
    }
    if (session_status() === PHP_SESSION_ACTIVE) session_destroy();
});
$cleanRate();

function crUser(PDO $db, array $cfg, string $name, string $lang = 'en'): int {
    $st = $db->prepare("SELECT id FROM users WHERE username = ?");
    $st->execute([$name]);
    if ($id = (int)$st->fetchColumn()) userDeleteCascade($db, $id);
    $r = userCreate($db, $cfg, $name, $name . '@example.org', 'Kwiat-Lampa-7!', '127.0.0.1');
    $id = (int)($r['user']['id'] ?? 0);
    if ($id > 0) $db->prepare("UPDATE users SET email_verified = 1, language = ? WHERE id = ?")->execute([$lang, $id]);
    if ($id > 0) userSyncVerifiedGroup($db, $id);
    userPermissionsForget($id);
    return $id;
}
$u = function (int $id) use ($db): array { return userFindById($db, $id) ?? []; };
$notes = function (int $uid, int $floor = 0) use ($db): array {
    $st = $db->prepare("SELECT type, title, body, link FROM user_notifications WHERE user_id = ? AND id > ? ORDER BY id");
    $st->execute([$uid, $floor]);
    return $st->fetchAll(PDO::FETCH_ASSOC);
};
$noteFloor = fn(): int => (int)$db->query("SELECT COALESCE(MAX(id), 0) FROM user_notifications")->fetchColumn();
$reports = function (string $kind, int $target, string $hash) use ($db): array {
    $st = $db->prepare("SELECT * FROM content_reports WHERE kind = ? AND target_id = ? AND info_hash = ? ORDER BY id");
    $st->execute([$kind, $target, $hash]);
    return $st->fetchAll(PDO::FETCH_ASSOC);
};
$lastOf = fn(array $a) => $a ? $a[count($a) - 1] : null;
$auditSince = function (string $action) use ($db, $auditFloor): array {
    $st = $db->prepare("SELECT action, action_group, summary, detail FROM audit_log WHERE id > ? AND action = ? ORDER BY id");
    $st->execute([$auditFloor, $action]);
    return $st->fetchAll(PDO::FETCH_ASSOC);
};

session_id('crtest' . bin2hex(random_bytes(8)));
session_start();
$_SESSION['csrf_token'] = 'cr-test-token';
$T = 'cr-test-token';
$asOwner = function (): void { $_SESSION['loggedin'] = true; $_SESSION['admin_via_user'] = 0; };
$asPanelUser = function (int $uid): void { $_SESSION['loggedin'] = true; $_SESSION['admin_via_user'] = $uid; userPermissionsForget($uid); };
$asNobody = function (): void { unset($_SESSION['loggedin'], $_SESSION['admin_via_user']); };

$create = ['content_reports' => '', 'user_warnings' => ''];
foreach (trackerSchemaStatements() as $sql) foreach ($create as $t => $_) if (str_contains($sql, "CREATE TABLE IF NOT EXISTS `$t`")) $create[$t] = $sql;
check('a fresh install creates content_reports: kind, target, torrent, author, reporter, the words as reported, open_slot and its key',
      str_contains($create['content_reports'], "`kind` ENUM('comment','description','shout','image','torrent') NOT NULL")
      && str_contains($create['content_reports'], '`snapshot` TEXT NOT NULL') && str_contains($create['content_reports'], '`open_slot` TINYINT UNSIGNED DEFAULT 1')
      && str_contains($create['content_reports'], 'UNIQUE KEY `uq_crep_open` (`kind`, `target_id`, `info_hash`, `reporter_id`, `open_slot`)')
      && str_contains($create['content_reports'], 'KEY `idx_crep_queue` (`kind`, `status`, `created_at`)'));
check('… and user_warnings: the member, the reason, what it was about, what came with it, who gave it',
      str_contains($create['user_warnings'], '`source_kind` VARCHAR(16)') && str_contains($create['user_warnings'], '`action` VARCHAR(16) NOT NULL DEFAULT \'warn\'')
      && str_contains($create['user_warnings'], '`by_id` INT UNSIGNED DEFAULT NULL') && str_contains($create['user_warnings'], 'KEY `idx_warn_user` (`user_id`, `created_at`)'));
check('this database has both tables', schemaTableExists($db, 'content_reports') && schemaTableExists($db, 'user_warnings'));
$sdb = testScratch();
check('fresh: both tables and their keys', schemaTableExists($sdb, 'content_reports') && schemaTableExists($sdb, 'user_warnings')
      && schemaIndexExists($sdb, 'content_reports', 'uq_crep_open') && schemaIndexExists($sdb, 'user_warnings', 'idx_warn_user'));
$sdb->exec("DROP TABLE content_reports");
$sdb->exec("DROP TABLE user_warnings");
foreach (trackerSchemaStatements() as $sql) $sdb->exec($sql);
$guarded = trackerSchemaGuardedStatements($sdb);
$errs = [];
foreach ($guarded as $s) {
    $last = null;
    foreach ((is_array($s) ? $s : [$s]) as $t) { try { $sdb->exec($t); $last = null; break; } catch (\Throwable $e) { $last = $e; } }
    if ($last) $errs[] = $last->getMessage();
}
check('upgrade (a v83 database) brings both back, without an error',
      !$errs && schemaTableExists($sdb, 'content_reports') && schemaTableExists($sdb, 'user_warnings'), implode(' | ', $errs));
$ins = $sdb->prepare("INSERT INTO content_reports (kind, target_id, info_hash, reporter_id, reason, snapshot) VALUES (?, ?, ?, ?, 'r', 's')");
$ins->execute(['comment', 7, CR_H1, 5]);
$dup = false;
try { $ins->execute(['comment', 7, CR_H1, 5]); } catch (\PDOException $e) { $dup = $e->getCode() === '23000'; }
$sdb->exec("UPDATE content_reports SET status = 'closed', open_slot = NULL");
$again = true;
try { $ins->execute(['comment', 7, CR_H1, 5]); } catch (\PDOException $e) { $again = false; }
check('the key: a second OPEN report by one member on one target is refused, and after the first is closed it is not', $dup && $again);
$sdb->exec("INSERT IGNORE INTO user_groups (slug, name, description, priority, is_default, is_system, permissions) VALUES ('moderator', 'Moderator', 'm', 500, 0, 1, '{}')");
$sdb->exec("UPDATE user_groups SET permissions = '{\"index.view\":true}' WHERE slug IN ('member','guest')");
$sdb->exec("DELETE FROM settings WHERE `key` = 'schema_grant_v84_reports'");
trackerSchemaDataMigrations($sdb, ['admin_username' => '']);
$pm = [];
foreach ($sdb->query("SELECT permissions FROM user_groups WHERE slug IN ('member', 'verified')")->fetchAll(PDO::FETCH_COLUMN) as $pj) $pm += json_decode((string)$pj, true) ?: [];
$pd = json_decode((string)$sdb->query("SELECT permissions FROM user_groups WHERE slug = 'moderator'")->fetchColumn(), true) ?: [];
$pg = json_decode((string)$sdb->query("SELECT permissions FROM user_groups WHERE slug = 'guest'")->fetchColumn(), true) ?: [];
$six = ['panel.reports.comments.view', 'panel.reports.comments.handle', 'panel.reports.descriptions.view',
        'panel.reports.descriptions.handle', 'panel.reports.shouts.view', 'panel.reports.shouts.handle'];
check('the grant: members report; moderators read and work the three queues; never the message queue; guests nothing',
      !empty($pm['content.report']) && !array_filter($six, fn($p) => !empty($pm[$p]))
      && !array_filter($six, fn($p) => empty($pd[$p])) && empty($pd['panel.messages.view']) && empty($pd['panel.messages.handle'])
      && empty($pg['content.report']) && !array_filter(array_keys($pg), fn($k) => str_starts_with($k, 'panel.')), json_encode([$pm, $pd]));
$sdb->exec("UPDATE user_groups SET permissions = JSON_REMOVE(permissions, '$.\"content.report\"') WHERE slug IN ('member', 'verified')");
trackerSchemaDataMigrations($sdb, ['admin_username' => '']);
$pm = [];
foreach ($sdb->query("SELECT permissions FROM user_groups WHERE slug IN ('member', 'verified')")->fetchAll(PDO::FETCH_COLUMN) as $pj) $pm += json_decode((string)$pj, true) ?: [];
check('… ONCE: taken away afterwards, it is not given back by the next migration', empty($pm['content.report']));

$perms = userPermissionList();
$six = ['panel.reports.comments.view', 'panel.reports.comments.handle', 'panel.reports.descriptions.view',
        'panel.reports.descriptions.handle', 'panel.reports.shouts.view', 'panel.reports.shouts.handle'];
check('content.report and the six queue permissions are registered', isset($perms['content.report']) && !array_filter($six, fn($p) => !isset($perms[$p])));
$presets = userGroupPresets();
check('the Member verified preset reports; the moderator preset works the three queues and never the message queue',
      in_array('content.report', $presets['verified']['perms'], true) && !array_diff($six, $presets['moderator']['perms'])
      && !in_array('panel.messages.view', $presets['moderator']['perms'], true) && !in_array('panel.messages.handle', $presets['moderator']['perms'], true));
check('accounts off: nobody reports (the legacy default says no)', userLegacyDefault('content.report') === false && userLegacyDefault('panel.reports.comments.view') === false);
$guestP = json_decode((string)$db->query("SELECT permissions FROM user_groups WHERE slug = 'guest'")->fetchColumn(), true) ?: [];
check('this database\'s guest group holds none of it', empty($guestP['content.report']) && !array_filter($six, fn($p) => !empty($guestP[$p])));
$repItem = null;
foreach (adminNavItems() as $i) if ($i['action'] === 'admin') $repItem = $i;
check('the Reports page opens for ANY of its queues: the torrent reports, the messages, the three new kinds',
      $repItem && $repItem['perm'] === 'panel.reports.view'
      && !array_diff(['panel.messages.view', 'panel.reports.comments.view', 'panel.reports.descriptions.view', 'panel.reports.shouts.view'], (array)($repItem['any'] ?? [])));
check('the queue endpoints map to panel.access and ask the kind\'s own permission themselves',
      adminEndpointPermission('admin/content_reports') === 'panel.access' && adminEndpointPermission('admin/content_report_action') === 'panel.access'
      && str_contains($src('api/admin/content_reports.php'), 'contentReportPanelKinds($db, $cfg)')
      && str_contains($src('includes/reports_panel.php'), "if (!panelCan(\$db, \$cfg, contentReportPerm(\$kind, 'handle'))) return contentReportPanelFail(403, 'no_permission');"));

$alice = crUser($db, $cfgOn, 'crtest_alice', 'pl');
$bob   = crUser($db, $cfgOn, 'crtest_bob', 'en');
$carol = crUser($db, $cfgOn, 'crtest_carol', 'en');
$dave  = crUser($db, $cfgOn, 'crtest_dave', 'pl');
$erin  = crUser($db, $cfgOn, 'crtest_erin', 'en');
$modId = crUser($db, $cfgOn, 'crtest_mod', 'en');
$rate  = crUser($db, $cfgOn, 'crtest_rate', 'en');
$modGid = (int)$db->query("SELECT id FROM user_groups WHERE slug = 'moderator'")->fetchColumn();
userGrantGroup($db, $modId, $modGid, null, 'test', 'content_reports_test', false);
$db->prepare("INSERT INTO user_groups (slug, name, description, priority, is_default, is_system, permissions) VALUES ('crtest_noreport', 'crtest no report', 'content_reports_test', 2, 0, 0, ?)")
   ->execute([json_encode(['index.view' => true, 'index.browse' => true, 'content.view' => true, 'comment.view' => true, 'shout.view' => true])]);
$noRepGid = (int)$db->lastInsertId();
$db->prepare("DELETE FROM user_group_members WHERE user_id = ?")->execute([$erin]);
userGrantGroup($db, $erin, $noRepGid, null, 'test', 'content_reports_test', false);
foreach ([$alice, $bob, $carol, $dave, $erin, $modId, $rate] as $x) userPermissionsForget($x);

$db->prepare("INSERT INTO index_hashes (info_hash, name, meta_status) VALUES (?, 'Reports test torrent', 'done')")->execute([CR_H1]);
$db->prepare("INSERT INTO index_hashes (info_hash, name, meta_status) VALUES (?, 'Second test torrent', 'done')")->execute([CR_H3]);
$db->prepare("INSERT INTO hash_content (info_hash, description, description_format, content_status, content_user_id, content_credits) VALUES (?, ?, 'bbcode', 'approved', ?, ?)")
   ->execute([CR_H1, 'crtest [b]a description[/b] <script>x</script>', $carol, contentCreditsStart($carol)]);
$db->prepare("INSERT INTO hash_content (info_hash, description, description_format, content_status, content_user_id, content_credits) VALUES (?, ?, 'bbcode', 'approved', ?, ?)")
   ->execute([CR_H3, 'crtest the second description', $dave, contentCreditsStart($dave)]);
$cIns = $db->prepare("INSERT INTO hash_comments (info_hash, user_id, guest_tag, body, status) VALUES (?, ?, ?, ?, ?)");
$cIns->execute([CR_H1, $carol, null, 'crtest [b]rude[/b] words <img src=x onerror=alert(1)>', 'visible']); $c1 = (int)$db->lastInsertId();
$cIns->execute([CR_H1, $dave, null, 'crtest another rude one', 'visible']); $c2 = (int)$db->lastInsertId();
$cIns->execute([CR_H1, null, 'ab12', 'crtest a guest said this', 'visible']); $cGuest = (int)$db->lastInsertId();
$cIns->execute([CR_H1, $carol, null, 'crtest gone already', 'deleted']); $cGone = (int)$db->lastInsertId();
$cIns->execute([CR_H1, $modId, null, 'crtest a moderator\'s own words', 'visible']); $cMod = (int)$db->lastInsertId();
$cIns->execute([CR_H2, $carol, null, 'crtest on a hash nobody may see', 'visible']); $cHidden = (int)$db->lastInsertId();
$sIns = $db->prepare("INSERT INTO shouts (user_id, body, body_format, is_system) VALUES (?, ?, 'bbcode', ?)");
$sIns->execute([$carol, 'crtest a shout by carol', 0]); $s1 = (int)$db->lastInsertId();
$sIns->execute([null, 'crtest the site said this', 1]); $sSys = (int)$db->lastInsertId();

$me = fn(int $id): array => $u($id);
$rq = fn(int $who, array $in) => contentReportRequest($db, $cfgOn, $who > 0 ? $me($who) : null, $in + ['csrf_token' => $T], '127.0.0.1');
$r = contentReportRequest($db, $cfgOn, $me($alice), ['kind' => 'comment', 'id' => $c1, 'reason' => 'x'], '127.0.0.1');
check('no token: 403 csrf, before anything else', $r['status'] === 403 && $r['body']['code'] === 'csrf');
check('a kind that is not one: 400 bad_kind', ($rq($alice, ['kind' => 'message', 'id' => 1, 'reason' => 'x'])['body']['error'] ?? '') === 'bad_kind');
check('signed out: 401 login', ($r = $rq(0, ['kind' => 'comment', 'id' => $c1, 'reason' => 'x']))['status'] === 401 && $r['body']['error'] === 'login');
$r = contentReportRequest($db, array_merge($cfgOn, ['comments_enabled' => '0']), $me($alice), ['csrf_token' => $T, 'kind' => 'comment', 'id' => $c1, 'reason' => 'x'], '');
check('the feature off: 404 disabled', $r['status'] === 404 && $r['body']['error'] === 'disabled');
check('an account without content.report: 403 no_permission', ($r = $rq($erin, ['kind' => 'comment', 'id' => $c1, 'reason' => 'x']))['status'] === 403 && $r['body']['error'] === 'no_permission');
$nf = fn(array $in) => ($r = $rq($alice, $in + ['reason' => 'x']))['status'] === 404 && $r['body']['error'] === 'not_found';
check('nothing to report — 404 not_found: a comment on a hash the reader may not open, one already removed, an id that is none',
      $nf(['kind' => 'comment', 'id' => $cHidden]) && $nf(['kind' => 'comment', 'id' => $cGone]) && $nf(['kind' => 'comment', 'id' => 999999999]));
check('… a line the SITE said, and a description that is not there (or not published)',
      $nf(['kind' => 'shout', 'id' => $sSys]) && $nf(['kind' => 'description', 'hash' => CR_H2]) && $nf(['kind' => 'description', 'hash' => 'zz']));
check('your own words: 400 own', ($r = $rq($carol, ['kind' => 'comment', 'id' => $c1, 'reason' => 'x']))['status'] === 400 && $r['body']['error'] === 'own'
      && ($rq($carol, ['kind' => 'description', 'hash' => CR_H1, 'reason' => 'x'])['body']['error'] ?? '') === 'own'
      && ($rq($carol, ['kind' => 'shout', 'id' => $s1, 'reason' => 'x'])['body']['error'] ?? '') === 'own');
check('no reason: 400 reason_required (and spaces or control characters are none)',
      ($rq($alice, ['kind' => 'comment', 'id' => $c1, 'reason' => "  \t\n "])['body']['error'] ?? '') === 'reason_required'
      && ($rq($alice, ['kind' => 'comment', 'id' => $c1])['body']['error'] ?? '') === 'reason_required');
check('a reason past the limit: 400 reason_too_long', ($rq($alice, ['kind' => 'comment', 'id' => $c1, 'reason' => str_repeat('a', CONTENT_REPORT_REASON_MAX + 1)])['body']['error'] ?? '') === 'reason_too_long');
$r = $rq($alice, ['kind' => 'comment', 'id' => $c1, 'reason' => 'Insults in the thread']);
$rows = $reports('comment', $c1, CR_H1);
check('a report: taken, answered in the reader\'s language', $r['status'] === 200 && $r['body']['success'] && !$r['body']['already'] && count($rows) === 1, json_encode($r));
check('… with the words AS REPORTED, their format, the author found, the reporter and the reason kept',
      $rows && $rows[0]['snapshot'] === 'crtest [b]rude[/b] words <img src=x onerror=alert(1)>' && $rows[0]['snapshot_format'] === 'bbcode'
      && (int)$rows[0]['author_id'] === $carol && (int)$rows[0]['reporter_id'] === $alice && $rows[0]['reason'] === 'Insults in the thread'
      && $rows[0]['status'] === 'open' && (int)$rows[0]['open_slot'] === 1);
$r = $rq($alice, ['kind' => 'comment', 'id' => $c1, 'reason' => 'again']);
check('reported again while open: "already" — no second row', $r['status'] === 200 && $r['body']['already'] === true && count($reports('comment', $c1, CR_H1)) === 1);
check('a second member reports it too: a second report of the same target', $rq($bob, ['kind' => 'comment', 'id' => $c1, 'reason' => 'Rude'])['body']['success'] && count($reports('comment', $c1, CR_H1)) === 2);
check('a description (the words published now) and a shout are reported the same way',
      $rq($alice, ['kind' => 'description', 'hash' => CR_H1, 'reason' => 'Spam links'])['body']['success']
      && $rq($bob, ['kind' => 'shout', 'id' => $s1, 'reason' => 'Shouting'])['body']['success']
      && ($reports('description', 0, CR_H1)[0]['snapshot'] ?? '') === 'crtest [b]a description[/b] <script>x</script>'
      && ($reports('shout', $s1, '')[0]['snapshot'] ?? '') === 'crtest a shout by carol');
$okGuest = $rq($bob, ['kind' => 'comment', 'id' => $cGuest, 'reason' => 'Guest spam'])['body']['success'];
$gRows = $reports('comment', $cGuest, CR_H1);
check('… and a guest\'s comment (no account behind it)', $okGuest && count($gRows) === 1 && $gRows[0]['author_id'] === null);
check('the member\'s report is audited, in the Reports group of the log, with nothing but the facts',
      count($a = $auditSince('creport.file')) >= 5 && ($a[0]['action_group'] ?? '') === 'reports' && !str_contains($a[0]['summary'], 'crtest_') && isset(json_decode($a[0]['detail'], true)['reporter']));
for ($i = 0; $i < CONTENT_REPORT_RATE_PER_HOUR; $i++) rateLimitAllow('creport', 'u' . $rate, CONTENT_REPORT_RATE_PER_HOUR, 3600);
$r = $rq($rate, ['kind' => 'comment', 'id' => $c2, 'reason' => 'x']);
check('at the hourly limit: 429 rate_limit (contentReportFloodCheck, the one call part F replaces)', $r['status'] === 429 && $r['body']['error'] === 'rate_limit', json_encode($r));
$cleanRate();
$rq($rate, ['kind' => 'comment', 'id' => $c2, 'reason' => 'first']);
$before = rateLimitPeek('creport', 'u' . $rate, 2, 3600);
$rq($rate, ['kind' => 'comment', 'id' => $c2, 'reason' => 'already']);
check('… and "already reported" spends nothing (asked before the limit)', $before === rateLimitPeek('creport', 'u' . $rate, 2, 3600) && $before === true);
$shape = commentShape($db, $cfgOn, $me($alice), [commentRow($db, $c1), commentRow($db, $c2)]);
$shapeOwn = commentShape($db, $cfgOn, $me($carol), [commentRow($db, $c1)]);
check('a comment\'s row: can_report for somebody else\'s, reported once this reader did, nothing on your own',
      $shape[0]['can_report'] && $shape[0]['reported'] && $shape[1]['can_report'] && !$shape[1]['reported'] && !$shapeOwn[0]['can_report'] && !$shapeOwn[0]['reported']);
check('… nothing for a member who may not report', !commentShape($db, $cfgOn, $me($erin), [commentRow($db, $c1)])[0]['can_report']);
$sRows = function (int $who) use ($db, $cfgOn, $me, $s1, $sSys): array {
    $st = $db->prepare(SHOUT_ROW_SELECT . " WHERE s.id IN (?, ?) ORDER BY s.id");
    $st->execute([$s1, $sSys]);
    return shoutShape($db, $cfgOn, $who > 0 ? $me($who) : [], $st->fetchAll(PDO::FETCH_ASSOC));
};
$sb = $sRows($bob);
check('a shout\'s row: somebody else\'s line flagged and reported; never the site\'s line; nothing for a guest',
      $sb[0]['can_report'] && $sb[0]['reported'] && !$sb[1]['can_report'] && !$sRows($carol)[0]['can_report'] && !$sRows(0)[0]['can_report']);
$recH1 = contentRecordFor($db, CR_H1);
check('the description: can + reported for its reporter, can for another reader, nothing for its author',
      contentReportDescFlags($db, $cfgOn, $me($alice), CR_H1, $recH1) === ['can' => true, 'reported' => true]
      && contentReportDescFlags($db, $cfgOn, $me($bob), CR_H1, $recH1) === ['can' => true, 'reported' => false]
      && contentReportDescFlags($db, $cfgOn, $me($carol), CR_H1, $recH1)['can'] === false);
check('the Info panel\'s answer carries the description\'s two flags', str_contains($src('api/index_info.php'), "'can_content_report'  => (bool)\$reportFlags['can'],")
      && str_contains($src('api/index_info.php'), "'content_reported'    => (bool)\$reportFlags['reported'],"));

$asOwner();
$kinds = contentReportPanelKinds($db, $cfgOn);
check('the owner\'s session sees and works all five kinds', array_keys($kinds) === ['comment', 'description', 'shout', 'image', 'torrent'] && !array_filter($kinds, fn($k) => !$k['handle'] || !$k['on']));
$asPanelUser($modId);
$kinds = contentReportPanelKinds($db, $cfgOn);
check('a moderator sees and works the five kinds — and not the message queue',
      count($kinds) === 5 && !array_filter($kinds, fn($k) => !$k['handle']) && !panelCan($db, $cfgOn, 'panel.messages.view'));
$db->prepare("INSERT INTO user_groups (slug, name, description, priority, is_default, is_system, permissions) VALUES ('crtest_readonly', 'crtest read only', 'content_reports_test', 3, 0, 0, ?)")
   ->execute([json_encode(['panel.access' => true, 'panel.reports.comments.view' => true])]);
$roGid = (int)$db->lastInsertId();
$ro = crUser($db, $cfgOn, 'crtest_plain', 'en');
userGrantGroup($db, $ro, $roGid, null, 'test', 'content_reports_test', false);
$asPanelUser($ro);
$kinds = contentReportPanelKinds($db, $cfgOn);
check('a session holding only the comments\' view: that one tab, not handled; the page opens for it; the torrent tabs do not',
      array_keys($kinds) === ['comment'] && $kinds['comment']['handle'] === false && adminPageAllowed($db, $cfgOn, 'admin') && !panelCan($db, $cfgOn, 'panel.reports.view'));
$r = contentReportActionRequest($db, $cfgOn, ['kind' => 'comment', 'target_id' => $c1, 'hash' => CR_H1, 'action' => 'close']);
check('… and acting there is refused: 403 no_permission', $r['status'] === 403 && $r['body']['error'] === 'no_permission');
$w = queueMenu($db, $cfgOn)['admin'] ?? [];
check('the header\'s Reports number, for the comments-only session: the comments\' open targets and nothing of the torrent, message or other queues',
      $w === ['comment' => 3 + commentPendingCount($db)], json_encode($w));
$asNobody();
check('no panel session: no tab at all, and the page closed', contentReportPanelKinds($db, $cfgOn) === [] && !adminPageAllowed($db, $cfgOn, 'admin'));
check('… and nothing waits for it either (the header number is 0)', queueMenu($db, $cfgOn) === []);
$asOwner();
check('the badges count open TARGETS (comment 1 reported twice is one)', contentReportOpenCounts($db, ['comment', 'description', 'shout']) === ['comment' => 3, 'description' => 1, 'shout' => 1],
      json_encode(contentReportOpenCounts($db, ['comment', 'description', 'shout'])));
$w = queueMenu($db, $cfgOn)['admin'] ?? [];
$tq = fn(string $t) => (int)$db->query("SELECT COUNT(*) FROM `$t` WHERE checked = 0 AND blocked = 0")->fetchColumn();
check('the header\'s Reports number for the owner is the tabs\' numbers added: the torrent reports nobody has decided, the appeals pending, the open messages, the content kinds',
      $w['comment'] === 3 + commentPendingCount($db) && $w['description'] === 1 && $w['shout'] === 1
      && $w['abuse'] === $tq('reports')
      && $w['appeals'] === (int)$db->query("SELECT COUNT(*) FROM appeals WHERE status = 'pending'")->fetchColumn()
      && ($w['messages'] ?? 0) === (pmEnabled($cfgOn) ? (int)$db->query("SELECT COUNT(*) FROM message_reports WHERE status = 'open'")->fetchColumn() : 0), json_encode($w));
$list = fn(array $f) => contentReportList($db, $cfgOn, 'comment', contentReportFilters($f), 1, 25);
$L = $list(['status' => 'open']);
$g1 = null; foreach ($L['groups'] as $g) if ($g['target_id'] === $c1) $g1 = $g;
check('grouped: comment 1 is ONE card with its two reports, newest first', $L['total'] === 3 && $g1 !== null && count($g1['reports']) === 2
      && $g1['reports'][0]['reporter'] === 'crtest_bob' && $g1['reports'][1]['reporter'] === 'crtest_alice' && $g1['open'] === 2, json_encode(array_map(fn($g) => [$g['target_id'], count($g['reports'])], $L['groups'])));
check('… its words through the comment\'s own renderer — tags it allows drawn, the rest escaped',
      $g1 && str_contains($g1['html'], '<strong>rude</strong>') && !str_contains($g1['html'], '<img') && str_contains($g1['html'], '&lt;img'));
check('… where it lives, its author and what the account is', $g1 && $g1['where'] === '?action=search&hash=' . CR_H1 . '#comment-' . $c1
      && $g1['author'] === 'crtest_carol' && is_array($g1['author_state']) && $g1['author_state']['reports'] >= 4 && $g1['author_state']['staff'] === false);
check('the filters: the reported member (a prefix), the reporter, the text of a reason',
      $list(['status' => 'all', 'author' => 'crtest_car'])['total'] === 1 && $list(['status' => 'all', 'reporter' => 'crtest_alice'])['total'] === 1
      && $list(['status' => 'all', 'reporter' => 'crtest_bob'])['total'] === 2 && $list(['status' => 'all', 'q' => 'Guest spam'])['total'] === 1
      && $list(['status' => 'all', 'q' => 'nothing like this'])['total'] === 0);
$today = $db->query("SELECT DATE(NOW())")->fetchColumn();
$tomorrow = $db->query("SELECT DATE(NOW() + INTERVAL 1 DAY)")->fetchColumn();
check('… the date range (by the database\'s clock, the one the rows were written by)',
      $list(['status' => 'all', 'from' => $today, 'to' => $today])['total'] === 3 && $list(['status' => 'all', 'from' => $tomorrow])['total'] === 0
      && $list(['status' => 'all', 'to' => $db->query("SELECT DATE(NOW() - INTERVAL 1 DAY)")->fetchColumn()])['total'] === 0);
check('… and a filter that is not a date is no filter', contentReportFilters(['from' => '2026-02-31', 'to' => "x' OR 1=1"])['from'] === '' && contentReportFilters(['to' => 'x'])['to'] === '');
$db->prepare("UPDATE hash_comments SET body = 'crtest softened now' WHERE id = ?")->execute([$c1]);
$g1 = null; foreach ($list(['status' => 'open'])['groups'] as $g) if ($g['target_id'] === $c1) $g1 = $g;
check('changed after the report: the card shows the words now, and the words as reported beside them',
      $g1 && $g1['changed'] && str_contains($g1['html'], 'softened now') && str_contains($g1['reported_html'], '<strong>rude</strong>'));
$db->prepare("UPDATE hash_comments SET body = 'crtest [b]rude[/b] words <img src=x onerror=alert(1)>' WHERE id = ?")->execute([$c1]);
$D = contentReportList($db, $cfgOn, 'description', contentReportFilters(['status' => 'open']), 1, 25);
check('a description\'s card: its renderer (a moderator sees hidden parts), escaped, the torrent\'s name, where it lives',
      $D['total'] === 1 && str_contains($D['groups'][0]['html'], '<strong>a description</strong>') && !str_contains($D['groups'][0]['html'], '<script')
      && $D['groups'][0]['name'] === 'Reports test torrent' && $D['groups'][0]['where'] === '?action=search&hash=' . CR_H1);
$S = contentReportList($db, $cfgOn, 'shout', contentReportFilters(['status' => 'open']), 1, 25);
check('a shout\'s card: the room\'s renderer, and where the room is', $S['total'] === 1 && str_contains($S['groups'][0]['where'], '#shout-' . $s1)
      && str_contains($S['groups'][0]['html'], 'a shout by carol'));

$act = fn(array $in) => contentReportActionRequest($db, $cfgOn, $in);
$shaOf = function (int $cid) use ($db): string { $st = $db->prepare("SELECT body FROM hash_comments WHERE id = ?"); $st->execute([$cid]); return sha1((string)$st->fetchColumn()); };
$reporterNames = ['crtest_alice', 'crtest_bob', 'crtest_rate'];
$noReporter = function (array $ns) use ($reporterNames): bool {
    foreach ($ns as $x) foreach ($reporterNames as $rn) if (str_contains($x['title'] . ' ' . $x['body'], $rn)) return false;
    return true;
};
$f = $noteFloor();
$r = $act(['kind' => 'comment', 'target_id' => $c1, 'hash' => CR_H1, 'action' => 'close', 'note' => 'looked, fine', 'reply' => 'We looked at it.']);
$na = $notes($alice, $f); $nb = $notes($bob, $f); $nc = $notes($carol, $f);
check('close: both reports closed, "closed without action"', $r['status'] === 200 && $r['body']['closed'] === 2
      && !array_filter($reports('comment', $c1, CR_H1), fn($x) => $x['status'] !== 'closed' || $x['outcome'] !== 'closed' || $x['open_slot'] !== null || $x['note'] !== 'looked, fine'));
check('… each reporter told once, in THEIR language, with the answer', count($na) === 1 && count($nb) === 1 && $na[0]['type'] === 'report'
      && str_contains($na[0]['title'], 'zostało zamknięte') && str_contains($na[0]['title'], 'Reports test torrent') && str_contains($na[0]['body'], 'We looked at it.')
      && str_contains($nb[0]['title'], 'was closed') && str_contains($nb[0]['body'], 'We looked at it.'), json_encode([$na, $nb], JSON_UNESCAPED_UNICODE));
check('… the author is told nothing about a report closed', $nc === []);
$r = $act(['kind' => 'comment', 'target_id' => $c1, 'hash' => CR_H1, 'action' => 'reopen']);
check('reopen: open again, the notes kept, nobody told', $r['body']['reopened'] === 2 && ($reports('comment', $c1, CR_H1)[0]['note'] ?? '') === 'looked, fine'
      && count($notes($alice, $f)) === 1 && count($notes($carol, $f)) === 0);
check('… after reopening, the same member reporting again is still "already"', $rq($alice, ['kind' => 'comment', 'id' => $c1, 'reason' => 'x'])['body']['already'] === true);
$f = $noteFloor();
$r = $act(['kind' => 'comment', 'target_id' => $c1, 'hash' => CR_H1, 'action' => 'remove', 'mode' => 'silent', 'seen' => $shaOf($c1), 'reply' => 'Removed.']);
$row = commentRow($db, $c1);
check('remove, silently: the comment taken down through commentDelete() — soft, stamped as the owner\'s session, with why',
      $r['status'] === 200 && $row['status'] === 'deleted' && $row['deleted_by'] === null && str_starts_with((string)$row['delete_reason'], 'after a report (#'), json_encode([$r, $row]));
check('… the author told NOTHING — no notice, no warning that counts; the removal is kept in the log as a SILENT row',
      $notes($carol, $f) === [] && !(int)$db->query("SELECT COUNT(*) FROM user_warnings WHERE user_id = $carol AND loud = 1")->fetchColumn()
      && (int)$db->query("SELECT COUNT(*) FROM user_warnings WHERE user_id = $carol AND loud = 0 AND action = 'remove' AND source_kind = 'comment'")->fetchColumn() === 1
      && userWarningsSummary($db, [$carol])[$carol]['count'] === 0);
check('… the reporters told it was removed, in their languages', str_contains($notes($alice, $f)[0]['title'] ?? '', 'został usunięty') && str_contains($notes($bob, $f)[0]['title'] ?? '', 'was removed'));
check('… one line in the log, the report\'s own (creport.remove)',
      $auditSince('comment.delete') === [] && $auditSince('user.warn') === [] && count($auditSince('creport.remove')) === 1 && ($auditSince('creport.remove')[0]['action_group'] ?? '') === 'reports');
$rq($bob, ['kind' => 'comment', 'id' => $c2, 'reason' => 'Rude to people']);
$f = $noteFloor();
$r = $act(['kind' => 'comment', 'target_id' => $c2, 'hash' => CR_H1, 'action' => 'remove', 'mode' => 'loud', 'seen' => $shaOf($c2)]);
check('remove as a warning without a reason: 400 reason_required, and nothing done', $r['status'] === 400 && $r['body']['error'] === 'reason_required'
      && commentRow($db, $c2)['status'] === 'visible');
$r = $act(['kind' => 'comment', 'target_id' => $c2, 'hash' => CR_H1, 'action' => 'remove', 'mode' => 'loud', 'seen' => 'not-what-is-there', 'reason' => 'x']);
check('remove with words that changed under the moderator (seen ≠ now): 409 changed, and nothing done', $r['status'] === 409 && $r['body']['error'] === 'changed' && commentRow($db, $c2)['status'] === 'visible');
$r = $act(['kind' => 'comment', 'target_id' => $c2, 'hash' => CR_H1, 'action' => 'remove', 'mode' => 'loud', 'seen' => $shaOf($c2), 'reason' => 'Nie obrażaj ludzi']);
$nd = $notes($dave, $f);
check('remove, loud: the author gets ONE notification — a WARNING, in THEIR language, with the reason and the count',
      $r['status'] === 200 && count($nd) === 1 && $nd[0]['type'] === 'warning' && str_starts_with($nd[0]['title'], 'Ostrzeżenie: Twój komentarz pod „Reports test torrent”')
      && str_contains($nd[0]['body'], 'Nie obrażaj ludzi') && str_contains($nd[0]['body'], 'numer 1') && $nd[0]['link'] === '?action=search&hash=' . CR_H1, json_encode($nd, JSON_UNESCAPED_UNICODE));
check('… nobody who reported is named to the author', $noReporter($nd));
$w = $db->query("SELECT * FROM user_warnings WHERE user_id = $dave")->fetchAll(PDO::FETCH_ASSOC);
check('… and a warning kept: the reason, what it was about, what came with it, who gave it',
      count($w) === 1 && $w[0]['reason'] === 'Nie obrażaj ludzi' && $w[0]['source_kind'] === 'comment' && (int)$w[0]['source_id'] === $c2
      && $w[0]['info_hash'] === CR_H1 && $w[0]['action'] === 'remove' && $w[0]['by_id'] === null && $w[0]['by_name'] === 'panel');
check('… whose number is in the report\'s line', (int)(json_decode((string)$lastOf($auditSince('creport.remove'))['detail'], true)['warning'] ?? 0) === (int)$w[0]['id']);
$f = $noteFloor();
$r = $act(['kind' => 'description', 'hash' => CR_H1, 'action' => 'warn', 'mode' => 'silent', 'reason' => 'No spam links in descriptions', 'reply' => 'Handled.']);
$ncw = $notes($carol, $f);
check('warn is loud whatever the mode says: the author warned about the description, in English', $r['status'] === 200 && $r['body']['mode'] === 'loud'
      && count($ncw) === 1 && $ncw[0]['type'] === 'warning' && $ncw[0]['title'] === 'Warning about your description of “Reports test torrent”' && str_contains($ncw[0]['body'], 'number 1'), json_encode($ncw));
check('… the description stays; its report closed as "the author warned"; its reporter told it was handled',
      contentOccupied(contentRecordFor($db, CR_H1)) && ($reports('description', 0, CR_H1)[0]['outcome'] ?? '') === 'warned'
      && str_contains($notes($alice, $f)[0]['title'] ?? '', 'rozpatrzone') && str_contains($notes($alice, $f)[0]['body'] ?? '', 'Handled.'));
$r = $act(['kind' => 'description', 'hash' => CR_H1, 'action' => 'warn', 'reason' => 'Second time']);
check('… a closed card takes no second one: 409 handled, with who and what', $r['status'] === 409 && $r['body']['error'] === 'handled' && $r['body']['outcome'] === 'warned' && $r['body']['by'] === 'panel' && count($notes($carol, $f)) === 1, json_encode($r));
$again = fn(string $kind, int $id, string $hash) => $act(['kind' => $kind, 'target_id' => $id, 'hash' => $hash, 'action' => 'reopen']);
$again('description', 0, CR_H1);
$r = $act(['kind' => 'description', 'hash' => CR_H1, 'action' => 'warn', 'reason' => 'Second time']);
check('… opened again it does, and the same words are still one offence', $r['status'] === 200 && str_contains($notes($carol, $f)[1]['body'] ?? '', 'number 1') && userWarningsSummary($db, [$carol])[$carol]['count'] === 1);
$f = $noteFloor();
$r = $act(['kind' => 'shout', 'target_id' => $s1, 'action' => 'mute', 'mode' => 'silent', 'days' => 7]);
$mut = $db->query("SELECT pm_muted_until, TIMESTAMPDIFF(HOUR, NOW(), pm_muted_until) AS h FROM users WHERE id = $carol")->fetch(PDO::FETCH_ASSOC);
check('mute, silently: seven days by the database\'s clock, the author told nothing', $r['status'] === 200 && (int)$mut['h'] >= 167 && (int)$mut['h'] <= 168
      && $notes($carol, $f) === [] && pmMutedUntil($me($carol)) !== null, json_encode([$r, $mut]));
check('… the shout\'s report closed as "the author silenced", its reporter told it was handled — not what was done',
      ($reports('shout', $s1, '')[0]['outcome'] ?? '') === 'muted' && str_contains($notes($bob, $f)[0]['title'] ?? '', 'was handled')
      && !str_contains(strtolower(($notes($bob, $f)[0]['title'] ?? '') . ($notes($bob, $f)[0]['body'] ?? '')), 'silenc'));
$again('shout', $s1, '');
$r = $act(['kind' => 'shout', 'target_id' => $s1, 'action' => 'mute', 'mode' => 'loud', 'days' => 0, 'reason' => 'Calm down']);
$nm = $notes($carol, $f);
check('mute, loud, until lifted: a warning saying so, with what a silence stops', $r['status'] === 200 && count($nm) === 1 && $nm[0]['type'] === 'warning'
      && $nm[0]['title'] === 'Warning: you are silenced until a moderator lifts it' && str_contains($nm[0]['body'], 'Calm down') && str_contains($nm[0]['body'], 'You can still read')
      && str_starts_with((string)$db->query("SELECT pm_muted_until FROM users WHERE id = $carol")->fetchColumn(), '2099-12-31'));
$r = $act(['kind' => 'shout', 'target_id' => $s1, 'action' => 'unmute', 'mode' => 'loud']);
$nu = array_slice($notes($carol, $f), 1);
check('unmute, loud: lifted and said plainly — no warning, none kept', $r['status'] === 200 && count($nu) === 1 && $nu[0]['type'] === 'account'
      && $db->query("SELECT pm_muted_until FROM users WHERE id = $carol")->fetchColumn() === null && userWarningsSummary($db, [$carol])[$carol]['count'] === 2);
$f = $noteFloor();
$again('shout', $s1, '');
$r = $act(['kind' => 'shout', 'target_id' => $s1, 'action' => 'ban', 'mode' => 'loud', 'days' => 7, 'reason' => 'Enough']);
$nbn = $notes($carol, $f);
$ban = $db->query("SELECT status, banned_until FROM users WHERE id = $carol")->fetch(PDO::FETCH_ASSOC);
check('ban, loud, seven days: suspended with a date, a warning with the date in the member\'s zone', $r['status'] === 200 && $ban['status'] === 'banned' && $ban['banned_until'] !== null
      && count($nbn) === 1 && $nbn[0]['type'] === 'warning' && str_starts_with($nbn[0]['title'], 'Warning: your account is banned until 20'), json_encode([$ban, $nbn]));
$r = $act(['kind' => 'shout', 'target_id' => $s1, 'action' => 'unban', 'mode' => 'silent']);
check('unban, silently: active again, nothing said', $r['status'] === 200 && $db->query("SELECT status FROM users WHERE id = $carol")->fetchColumn() === 'active'
      && count($notes($carol, $f)) === 1);
$db->prepare("UPDATE users SET status = 'banned', banned_until = NULL WHERE id = ?")->execute([$carol]);
$again('shout', $s1, '');
$r1 = $act(['kind' => 'shout', 'target_id' => $s1, 'action' => 'ban', 'days' => 7]);
$r2 = $act(['kind' => 'shout', 'target_id' => $s1, 'action' => 'unban']);
check('a ban without a date (the owner\'s, from Users) is neither shortened (409) nor lifted (403) here',
      $r1['status'] === 409 && $r1['body']['error'] === 'ban_is_permanent' && $r2['status'] === 403 && $r2['body']['error'] === 'ban_is_permanent'
      && $db->query("SELECT banned_until FROM users WHERE id = $carol")->fetchColumn() === null);
$db->prepare("UPDATE users SET status = 'active', banned_until = NULL WHERE id = ?")->execute([$carol]);
$rq($alice, ['kind' => 'comment', 'id' => $cMod, 'reason' => 'A moderator was rude']);
$r1 = $act(['kind' => 'comment', 'target_id' => $cMod, 'hash' => CR_H1, 'action' => 'warn', 'reason' => 'x']);
$r2 = $act(['kind' => 'comment', 'target_id' => $cMod, 'hash' => CR_H1, 'action' => 'mute', 'days' => 1]);
$r3 = $act(['kind' => 'comment', 'target_id' => $cMod, 'hash' => CR_H1, 'action' => 'remove', 'mode' => 'loud', 'reason' => 'x', 'seen' => $shaOf($cMod)]);
check('an account that can open the panel: no warning, no silence, no loud removal — 403 target_is_staff, nothing done',
      $r1['status'] === 403 && $r1['body']['error'] === 'target_is_staff' && $r2['body']['error'] === 'target_is_staff' && $r3['body']['error'] === 'target_is_staff'
      && commentRow($db, $cMod)['status'] === 'visible' && pmMutedUntil($me($modId)) === null);
$r4 = $act(['kind' => 'comment', 'target_id' => $cMod, 'hash' => CR_H1, 'action' => 'remove', 'mode' => 'silent', 'seen' => $shaOf($cMod)]);
check('… its words may still be removed silently (the words are the report\'s business, the account is Users\')', $r4['status'] === 200 && commentRow($db, $cMod)['status'] === 'deleted');
$_SESSION['admin_via_user'] = $carol;
check('your own account: refused (reportAccountGuard — the message card\'s rule)', reportAccountGuard($db, $cfgOn, $carol) === 'target_is_you');
$asOwner();
check('… a guest, the site or a deleted account: no account to act on', reportAccountGuard($db, $cfgOn, null) === 'no_author' && reportAccountGuard($db, $cfgOn, 999999999) === 'no_author');
$r1 = $act(['kind' => 'comment', 'target_id' => $cGuest, 'hash' => CR_H1, 'action' => 'warn', 'reason' => 'x']);
$r2 = $act(['kind' => 'comment', 'target_id' => $cGuest, 'hash' => CR_H1, 'action' => 'remove', 'mode' => 'silent', 'seen' => $shaOf($cGuest)]);
check('a guest\'s comment: a warning has nobody to go to (400 no_author); the removal goes ahead', $r1['status'] === 400 && $r1['body']['error'] === 'no_author'
      && $r2['status'] === 200 && commentRow($db, $cGuest)['status'] === 'deleted');
$r = $act(['kind' => 'comment', 'target_id' => $cGuest, 'hash' => CR_H1, 'action' => 'remove']);
check('removing what is already gone: 409 gone', $r['status'] === 409 && $r['body']['error'] === 'gone');
check('an action that is not one, a target that is not one', $act(['kind' => 'comment', 'target_id' => $c1, 'hash' => CR_H1, 'action' => 'explode'])['body']['error'] === 'unknown_action'
      && $act(['kind' => 'comment', 'target_id' => 999999, 'hash' => CR_H1, 'action' => 'close'])['status'] === 404);
$rq($bob, ['kind' => 'description', 'hash' => CR_H3, 'reason' => 'Copied from elsewhere']);
$f = $noteFloor();
$D3 = contentReportList($db, $cfgOn, 'description', contentReportFilters(['status' => 'open']), 1, 25);
$sha3 = ''; foreach ($D3['groups'] as $g) if ($g['hash'] === CR_H3) $sha3 = $g['sha'];
$r = $act(['kind' => 'description', 'hash' => CR_H3, 'action' => 'remove', 'mode' => 'loud', 'reason' => 'Skopiowane', 'seen' => $sha3]);
$ndd = $notes($dave, $f);
check('a description removed as a warning: gone through contentDelete(), its author told ONCE (the warning, not also the plain notice)',
      $r['status'] === 200 && !contentOccupied(contentRecordFor($db, CR_H3) ?? ['description' => null, 'source_url' => null])
      && count($ndd) === 1 && $ndd[0]['type'] === 'warning' && str_starts_with($ndd[0]['title'], 'Ostrzeżenie: Twój opis „Second test torrent”'), json_encode($ndd, JSON_UNESCAPED_UNICODE));
check('… one line in the log, whose description it was', $auditSince('content.delete') === []
      && (string)($lastOf($auditSince('creport.remove'))['summary'] ?? '') === langFor('en', 'audit.say.creport.remove.description', ['name' => 'crtest_dave']),
      (string)($lastOf($auditSince('creport.remove'))['summary'] ?? ''));
$sIns->execute([$dave, 'crtest a shout by dave', 0]); $s2 = (int)$db->lastInsertId();
$rq($alice, ['kind' => 'shout', 'id' => $s2, 'reason' => 'Loud']);
$f = $noteFloor();
$st = $db->prepare("SELECT body FROM shouts WHERE id = ?"); $st->execute([$s2]);
$r = $act(['kind' => 'shout', 'target_id' => $s2, 'action' => 'remove', 'seen' => sha1((string)$st->fetchColumn())]);
$srow = $db->query("SELECT deleted_at, deleted_by FROM shouts WHERE id = $s2")->fetch(PDO::FETCH_ASSOC);
check('a shout removed silently: soft (shoutDelete()), stamped by nobody for the owner\'s session, its author told nothing',
      $r['status'] === 200 && $srow['deleted_at'] !== null && $srow['deleted_by'] === null && $notes($dave, $f) === []);
check('every action went to the audit log under Reports', count($auditSince('creport.close')) >= 1 && count($auditSince('creport.reopen')) === 5
      && count($auditSince('creport.warn')) === 2 && count($auditSince('creport.mute')) === 2 && count($auditSince('creport.ban')) === 1
      && count($auditSince('creport.unmute')) === 1 && count($auditSince('creport.unban')) === 1 && auditGroupOf('creport.mute') === 'reports');
check('nobody who reported is named in anything the authors were sent', $noReporter($notes($carol)) && $noReporter($notes($dave)));
$asOwner();

$ws = userWarningsSummary($db, [$carol, $dave, $bob]);
check('the warnings, counted by what they are about, the latest first, with what came with each', $ws[$carol]['count'] === 2 && $ws[$dave]['count'] === 2 && $ws[$bob]['count'] === 0
      && ($ws[$carol]['latest'][0]['action'] ?? '') === 'ban' && count($ws[$carol]['latest']) === CONTENT_REPORT_WARNINGS_SHOWN, json_encode($ws));
$states = reportAuthorStates($db, $cfgOn, [$carol]);
check('an author\'s card: the warnings and the latest ones, the reports of both queues counted', $states[$carol]['warnings'] === 2 && count($states[$carol]['latest_warnings']) === 3
      && $states[$carol]['reports'] >= 4);
$gw = 0; foreach (contentReportList($db, $cfgOn, 'shout', contentReportFilters(['status' => 'all']), 1, 25)['groups'] as $g) if ($g['author'] === 'crtest_carol') $gw = $g['author_state']['warnings'];
check('… on the queue\'s card as the page gets it (and no picture hash leaks into it)', $gw === 2
      && !str_contains(json_encode(contentReportList($db, $cfgOn, 'shout', contentReportFilters(['status' => 'all']), 1, 25)), 'avatar_sha'));
check('the member\'s warnings are notifications of type "warning" — shown marked on the account page',
      count(array_filter($notes($carol), fn($x) => $x['type'] === 'warning')) === 4
      && str_contains(testScripts('app'), "const warning = n.type === 'warning';") && str_contains($src('assets/css/style.css'), '.acc-notif-warning'));
$pub = [];
foreach (array_merge(glob($root . '/api/*.php'), testCode('templates/pages', 'templates/partials')) as $fp) {
    if (str_contains((string)file_get_contents($fp), 'user_warnings') || str_contains((string)file_get_contents($fp), 'userWarningsSummary')) $pub[] = basename($fp);
}
check('… and nowhere public: no public endpoint or page reads the warnings', $pub === [], implode(',', $pub));
check('Users: each row carries the count and the latest five; the edit window lists them',
      str_contains($src('api/admin/fetch_users.php'), "userWarningsSummary(\$db, \$ids, 5)") && str_contains($src('api/admin/fetch_users.php'), "\$r['latest_warnings'] = \$warned[\$r['id']]['latest'] ?? [];")
      && str_contains($src('templates/admin/users.php'), 'id="ue-warnings"') && str_contains(testScripts('admin-us-'), 'function ueWarnings(u)'));

$rq($dave, ['kind' => 'description', 'hash' => CR_H1, 'reason' => 'dave reports carol\'s words']);
$daveFiled = (int)$db->query("SELECT COUNT(*) FROM content_reports WHERE reporter_id = $dave")->fetchColumn();
$gone = userDeleteCascade($db, $dave);
check('a reporter leaving: their reports go, their warnings go', $daveFiled === 1 && !(int)$db->query("SELECT COUNT(*) FROM content_reports WHERE reporter_id = $dave")->fetchColumn()
      && !(int)$db->query("SELECT COUNT(*) FROM user_warnings WHERE user_id = $dave")->fetchColumn() && ($gone['warnings'] ?? 0) === 3, json_encode($gone));
$descBefore = (int)$db->query("SELECT COUNT(*) FROM content_reports WHERE kind = 'description' AND author_id = $carol")->fetchColumn();
$gone = userDeleteCascade($db, $carol);
check('an author leaving: the reports about their comments and shouts go with them; a description\'s stay, without an author',
      !(int)$db->query("SELECT COUNT(*) FROM content_reports WHERE author_id = $carol")->fetchColumn()
      && $descBefore >= 1 && (int)$db->query("SELECT COUNT(*) FROM content_reports WHERE kind = 'description' AND info_hash = '" . CR_H1 . "' AND author_id IS NULL")->fetchColumn() >= 1, json_encode($gone));
$db->exec("INSERT INTO user_warnings (user_id, reason, by_id, by_name) VALUES ($bob, 'from a moderator who leaves', $modId, 'crtest_mod')");
userDeleteCascade($db, $modId);
check('a moderator leaving: the warnings they gave keep the name and forget the account',
      $db->query("SELECT by_id FROM user_warnings WHERE user_id = $bob")->fetchColumn() === null
      && $db->query("SELECT by_name FROM user_warnings WHERE user_id = $bob")->fetchColumn() === 'crtest_mod');

$run = static fn(string $endpoint, string $method, array $post, array $get, array $session): array => testFields(testRoute($endpoint, ['method' => $method, 'get' => $get, 'session' => $session, 'ip' => '127.0.0.46', 'lang' => null,
    'cfg' => array_intersect_key($cfgOn, array_flip(['users_enabled', 'profiles_enabled', 'index_enabled', 'index_search_enabled', 'comments_enabled', 'wl_allow_description', 'wl_allow_source_url', 'shout_enabled',
                                                     'pm_enabled', 'recaptcha_enabled', 'default_language', 'users_require_email_verify', 'antispam_enabled']))] + ($method === 'POST' ? ['body' => $post] : [])));
$httpId = crUser($db, $cfgOn, 'crtest_http', 'en');
$cIns->execute([CR_H1, $bob, null, 'crtest bob wrote this', 'visible']); $cBob = (int)$db->lastInsertId();
$member = ['user_id' => $httpId, 'user_login_time' => time(), 'csrf_token' => 'cr-child-token'];
$j = $run('content_report', 'POST', ['csrf_token' => 'cr-child-token', 'kind' => 'comment', 'id' => $cBob, 'reason' => 'From the endpoint'], [], $member);
check('content_report as a request: signed in by the session, taken', !empty($j['success']) && ($j['already'] ?? null) === false, json_encode($j));
$j = $run('content_report', 'POST', ['csrf_token' => 'another', 'kind' => 'comment', 'id' => $cBob, 'reason' => 'x'], [], $member);
check('… refused without the session\'s token', ($j['code'] ?? '') === 'csrf' && empty($j['success']), json_encode($j));
$panel = ['loggedin' => true, 'admin_via_user' => 0, 'csrf_token' => 'cr-child-token'];
$j = $run('admin/content_reports', 'GET', [], ['counts' => '1'], $panel);
check('admin/content_reports?counts as a request: the three tabs\' open targets', isset($j['kinds']['comment']['open'], $j['kinds']['description'], $j['kinds']['shout']) && $j['kinds']['comment']['open'] >= 1, json_encode($j));
$j = $run('admin/content_reports', 'GET', [], ['kind' => 'comment', 'status' => 'open', 'reporter' => 'crtest_http'], $panel);
check('… and a filtered list: one card, the reporter, may_handle', ($j['total'] ?? 0) === 1 && ($j['groups'][0]['reports'][0]['reporter'] ?? '') === 'crtest_http' && $j['may_handle'] === true, json_encode($j));
$j = $run('admin/content_reports', 'GET', [], ['kind' => 'comment'], ['csrf_token' => 'x']);
check('… with no panel session: refused', ($j['error'] ?? '') === 'no_permission', json_encode($j));
$j = $run('admin/content_report_action', 'POST', ['kind' => 'comment', 'target_id' => $cBob, 'hash' => CR_H1, 'action' => 'close', 'reply' => 'Seen'], [], $panel);
check('admin/content_report_action as a request: closed, its reporter told', !empty($j['success']) && ($j['closed'] ?? 0) === 1 && ($j['told'] ?? 0) === 1, json_encode($j));
$t = pmThreadFor($db, $alice, $bob);
$mIns = $db->prepare("INSERT INTO user_messages (thread_id, sender_id, body, body_format) VALUES (?, ?, ?, 'bbcode')");
$mIns->execute([(int)$t['id'], $bob, 'crtest line one']); $m1 = (int)$db->lastInsertId();
$mIns->execute([(int)$t['id'], $bob, 'crtest line two']); $m2 = (int)$db->lastInsertId();
$mIns->execute([(int)$t['id'], $bob, 'crtest line three']); $m3 = (int)$db->lastInsertId();
$rIns = $db->prepare("INSERT INTO message_reports (message_id, context_id, thread_id, reporter_id, reported_user_id, reason) VALUES (?, NULL, ?, ?, ?, 'rude')");
$rIns->execute([$m1, (int)$t['id'], $alice, $bob]); $mr1 = (int)$db->lastInsertId();
$rIns->execute([$m2, (int)$t['id'], $alice, $bob]); $mr2 = (int)$db->lastInsertId();
$rIns->execute([$m3, (int)$t['id'], $alice, $bob]); $mr3 = (int)$db->lastInsertId();
$f = $noteFloor();
$j = $run('admin/message_report_action', 'POST', ['id' => $mr1, 'action' => 'delete_message', 'mode' => 'silent'], [], $panel);
check('the message card, silently: the line deleted, its author told nothing', !empty($j['success']) && $notes($bob, $f) === []
      && !(int)$db->query("SELECT COUNT(*) FROM user_messages WHERE id = $m1")->fetchColumn(), json_encode($j));
$j = $run('admin/message_report_action', 'POST', ['id' => $mr2, 'action' => 'delete_message', 'mode' => 'loud'], [], $panel);
check('… as a warning without a reason: 400, and the line is still there', ($j['error'] ?? '') === 'reason_required' && (int)$db->query("SELECT COUNT(*) FROM user_messages WHERE id = $m2")->fetchColumn() === 1);
$j = $run('admin/message_report_action', 'POST', ['id' => $mr2, 'action' => 'delete_message', 'mode' => 'loud', 'reason' => 'Mind your words'], [], $panel);
$nbm = $notes($bob, $f);
check('… as a warning: ONE warning in the author\'s language, kept on the account as a message\'s', !empty($j['success']) && count($nbm) === 1 && $nbm[0]['type'] === 'warning'
      && $nbm[0]['title'] === 'Warning: one of your private messages was removed' && str_contains($nbm[0]['body'], 'Mind your words')
      && ($db->query("SELECT source_kind FROM user_warnings WHERE user_id = $bob ORDER BY id DESC LIMIT 1")->fetchColumn()) === 'message', json_encode([$j, $nbm]));
$j = $run('admin/message_report_action', 'POST', ['id' => $mr3, 'action' => 'warn', 'reason' => 'Last warning'], [], $panel);
check('… Warn: a warning, the report closed with it, the reporter told it was handled — in Polish, her language', !empty($j['success']) && ($notes($bob, $f)[1]['type'] ?? '') === 'warning'
      && $db->query("SELECT CONCAT(status, ' ', outcome) FROM message_reports WHERE id = $mr3")->fetchColumn() === 'closed warned'
      && ($lastOf($notes($alice, $f))['title'] ?? '') === langFor('pl', 'notify.report_handled', ['user' => 'crtest_bob']), json_encode([$j, $lastOf($notes($alice, $f))]));
$told = count($notes($bob, $f));
$run('admin/message_report_action', 'POST', ['id' => $mr3, 'action' => 'reopen'], [], $panel);
$j = $run('admin/message_report_action', 'POST', ['id' => $mr3, 'action' => 'mute', 'days' => 1], [], $panel);
check('… and WITHOUT a mode, silently: silenced, and told nothing', !empty($j['success']) && count($notes($bob, $f)) === $told && pmMutedUntil($me($bob)) !== null, json_encode($j));
$db->prepare("DELETE FROM message_reports WHERE thread_id = ?")->execute([(int)$t['id']]);

$lost = [];
foreach (CONTENT_REPORT_KINDS as $kind => $about) foreach (['on', 'target', 'now', 'draw', 'remove'] as $part) if ($about[$part] !== null && !is_callable($about[$part])) $lost[] = "$kind: $part";
check('every function a kind of report names is there', $lost === [], implode(', ', $lost));
$lib = $src('includes/reports.php');
check('the ONE limit call: contentReportFloodCheck() in the member\'s request — the anti-spam layer and then the hour — and rateLimitAllow() nowhere else in the file',
      substr_count($lib, 'contentReportFloodCheck($db, $cfg, $me, $ip, $input, $ticket)') === 1 && substr_count($lib, 'rateLimitAllow(') === 1
      && (bool)preg_match('/function contentReportFloodCheck\(.*?\{.*?antispamCheck\(\$db, \$cfg, \'report\'.*?rateLimitAllow\(\'creport\'/s', $lib));
check('routes: content_report, admin/content_reports, admin/content_report_action — each to its file, each handing the request to its function',
      apiKnows('content_report')
      && str_contains($src('api/content_report.php'), '$r = contentReportRequest($db, $cfg, usersEnabled($cfg) ? currentUser($db) : null, readJsonBody(), getClientIp($cfg));')
      && str_contains($src('api/admin/content_report_action.php'), '$r = contentReportActionRequest($db, $cfg, readJsonBody());'));
$dash = $src('templates/admin/dashboard.php');
check('the Reports page: a tab per kind, only while it is on and viewable, the torrent tabs only with their own permission',
      str_contains($dash, "\$torrentTabs = panelCan(\$db, \$cfg, 'panel.reports.view');") && str_contains($dash, "contentReportPanelKinds(\$db, \$cfg), fn(\$k) => \$k['on']")
      && str_contains($dash, 'data-crep-kind="<?= $k ?>"') && str_contains($dash, 'id="crep-badge-<?= $k ?>"') && str_contains($dash, 'id="crep-view"'));
check('the public script: loaded after the comments for a reader who may report, its strings public',
      inOrder($src('includes/pagescripts.php'), "'comments'  ", "'reports'  ")
      && in_array('js.report.', LANG_JS_PUBLIC, true) && str_contains($src('assets/js/reports.js'), 'window.Comments.onActions('));
check('the author\'s warning is written in THEIR language and names nobody who reported', str_contains($src('includes/moderation.php'), '$lang = recipientLang($cfg, $user);')
      && !preg_match('/userModerate\(\$db, \$cfg, \[[^;]*reporter/', $src('includes/reports_panel.php')));

$cleanRate();
$cIns->execute([CR_H1, $dave, null, 'crtest a thread with a reply', 'visible']); $cTop = (int)$db->lastInsertId();
$db->prepare("INSERT INTO hash_comments (info_hash, parent_id, root_id, depth, user_id, body, status) VALUES (?, ?, ?, 1, ?, ?, 'visible')")
   ->execute([CR_H1, $cTop, $cTop, $erin, 'crtest a rude reply']);
$cReply = (int)$db->lastInsertId();
$r = $rq($alice, ['kind' => 'comment', 'id' => $cReply, 'reason' => 'A rude reply']);
$rRows = $reports('comment', $cReply, CR_H1);
$rShape = commentShape($db, $cfgOn, $me($alice), [commentRow($db, $cReply)]);
check('1.72.0: a reply is a comment — reported the same way (the words as reported, its author), and its row says "reported" to the reporter',
      !empty($r['body']['success']) && count($rRows) === 1 && (int)$rRows[0]['author_id'] === $erin && $rRows[0]['snapshot'] === 'crtest a rude reply'
      && !empty($rShape[0]['reported']) && ($rShape[0]['parent'] ?? 0) === $cTop && ($rShape[0]['depth'] ?? 0) === 1,
      json_encode([$r['body'] ?? null, $rShape[0] ?? null]));

$cleanRate();
$asOwner();
$sorted = function (array $a): array { sort($a); return $a; };
$tIds = fn(array $l): array => array_map(fn($g) => (int)$g['target_id'], $l['groups']);
$mod2 = crUser($db, $cfgOn, 'crtest_mod2', 'en');
userGrantGroup($db, $mod2, $modGid, null, 'test', 'content_reports_test', false);
userPermissionsForget($mod2);
$asPanelSession = function (int $uid): void { $_SESSION['loggedin'] = true; $_SESSION['admin_via_user'] = $uid; $_SESSION['login_time'] = time(); $_SESSION['last_activity'] = time(); userPermissionsForget($uid); };
$cIns->execute([CR_H3, $mod2, null, 'crtest the moderator\'s own words', 'visible']); $sOwn = (int)$db->lastInsertId();
$cIns->execute([CR_H3, $ro, null, 'crtest the words of another member of the staff', 'visible']); $sStaff = (int)$db->lastInsertId();
$cIns->execute([CR_H3, $bob, null, 'crtest a member\'s words', 'visible']); $sMember = (int)$db->lastInsertId();
foreach ([$sOwn, $sStaff, $sMember] as $cid) $rq($alice, ['kind' => 'comment', 'id' => $cid, 'reason' => 'crtest scope']);
$fScope = contentReportFilters(['status' => 'open', 'q' => 'crtest scope']);
$lo = contentReportList($db, $cfgOn, 'comment', $fScope, 1, 25);
$co = (int)contentReportOpenCounts($db, ['comment'], $cfgOn)['comment'];
$asPanelSession($mod2);
$lm = contentReportList($db, $cfgOn, 'comment', $fScope, 1, 25);
$cm = (int)contentReportOpenCounts($db, ['comment'], $cfgOn)['comment'];
$wm = queueMenu($db, $cfgOn)['admin'] ?? [];
check('1.96.1: the owner\'s queue has the three reported comments; a moderator\'s only the member\'s — not their own words, not another staff member\'s',
      $sorted($tIds($lo)) === $sorted([$sOwn, $sStaff, $sMember]) && $tIds($lm) === [$sMember] && $lm['total'] === 1, json_encode([$tIds($lo), $tIds($lm)]));
check('… nor are those two in the moderator\'s tab badge or in the header\'s Reports number', $co - $cm === 2 && (int)$wm['comment'] === $cm,
      json_encode([$co, $cm, $wm]));
$x1 = $act(['kind' => 'comment', 'target_id' => $sOwn, 'hash' => CR_H3, 'action' => 'close']);
$x2 = $act(['kind' => 'comment', 'target_id' => $sStaff, 'hash' => CR_H3, 'action' => 'remove', 'mode' => 'silent', 'seen' => $shaOf($sStaff)]);
$x3 = $act(['kind' => 'comment', 'target_id' => $sStaff, 'hash' => CR_H3, 'action' => 'close']);
check('… and the moderator cannot act on them: Close and a silent Remove answer 404 not_found, the words and the reports stay as they were',
      $x1['status'] === 404 && $x1['body']['error'] === 'not_found' && $x2['status'] === 404 && $x2['body']['error'] === 'not_found' && $x3['status'] === 404
      && commentRow($db, $sStaff)['status'] === 'visible' && $lastOf($reports('comment', $sOwn, CR_H3))['status'] === 'open'
      && $lastOf($reports('comment', $sStaff, CR_H3))['status'] === 'open', json_encode([$x1, $x2, $x3]));
$x4 = $act(['kind' => 'comment', 'target_id' => $sMember, 'hash' => CR_H3, 'action' => 'close']);
check('… while a member\'s is handled as before', $x4['status'] === 200 && !empty($x4['body']['success']), json_encode($x4));
check('the root admin\'s own account is the owner here: nothing is held back from it',
      function_exists('reportShieldedAuthors') && reportShieldedAuthors($db, array_merge($cfgOn, ['owner_user_id' => (string)$mod2])) === [] && !array_diff([$mod2, $ro], reportShieldedAuthors($db, $cfgOn)));
$asOwner();
$x5 = $act(['kind' => 'comment', 'target_id' => $sStaff, 'hash' => CR_H3, 'action' => 'close']);
check('… and the owner\'s own session closes a staff member\'s reports', $x5['status'] === 200 && !empty($x5['body']['success']) && function_exists('reportShieldedAuthors') && reportShieldedAuthors($db, $cfgOn) === [], json_encode($x5));
$db->prepare("INSERT INTO user_groups (slug, name, description, priority, is_default, is_system, permissions) VALUES ('crtest_msgmods', 'crtest message moderators', 'content_reports_test', 4, 0, 0, ?)")
   ->execute([json_encode(['panel.access' => true, 'panel.messages.view' => true, 'panel.messages.handle' => true])]);
$mmGid = (int)$db->lastInsertId();
$msgMod = crUser($db, $cfgOn, 'crtest_msgmod', 'en');
userGrantGroup($db, $msgMod, $mmGid, null, 'test', 'content_reports_test', false);
userPermissionsForget($msgMod);
$tStaff = pmThreadFor($db, $alice, $ro); $tSelf = pmThreadFor($db, $alice, $msgMod); $tBob = pmThreadFor($db, $alice, $bob);
$mIns->execute([(int)$tStaff['id'], $ro, 'crtest a staff member wrote this']); $mStaff = (int)$db->lastInsertId();
$mIns->execute([(int)$tSelf['id'], $msgMod, 'crtest the moderator wrote this']); $mSelf = (int)$db->lastInsertId();
$mIns->execute([(int)$tBob['id'], $bob, 'crtest a member wrote this']); $mMember = (int)$db->lastInsertId();
$srIns = $db->prepare("INSERT INTO message_reports (message_id, context_id, thread_id, reporter_id, reported_user_id, reason) VALUES (?, NULL, ?, ?, ?, 'crtest scope')");
$srIns->execute([$mStaff, (int)$tStaff['id'], $alice, $ro]); $rStaff = (int)$db->lastInsertId();
$srIns->execute([$mSelf, (int)$tSelf['id'], $alice, $msgMod]); $rSelf = (int)$db->lastInsertId();
$srIns->execute([$mMember, (int)$tBob['id'], $alice, $bob]); $rMember = (int)$db->lastInsertId();
$panelMM = ['loggedin' => true, 'admin_via_user' => $msgMod, 'login_time' => time(), 'last_activity' => time(), 'csrf_token' => 'cr-child-token'];
$jm = $run('admin/fetch_message_reports', 'GET', [], ['status' => 'open', 'search' => 'crtest scope'], $panelMM);
$jo = $run('admin/fetch_message_reports', 'GET', [], ['status' => 'open', 'search' => 'crtest scope'], $panel);
$rIds = fn(array $j): array => array_map(fn($x) => (int)$x['id'], $j['reports'] ?? []);
check('the reported messages the same way: the owner sees the three, a moderator only the member\'s',
      $sorted($rIds($jo)) === $sorted([$rStaff, $rSelf, $rMember]) && $rIds($jm) === [$rMember] && ($jm['total'] ?? 0) === 1, json_encode([$rIds($jo), $rIds($jm), $jm['error'] ?? null]));
$asPanelSession($msgMod);
$wmm = queueMenu($db, $cfgOn)['admin'] ?? [];
$asOwner();
check('… the queue\'s open number and the header\'s leave out the same two', ($jo['open'] ?? 0) - ($jm['open'] ?? 0) === 2 && (int)($wmm['messages'] ?? 0) === (int)($jm['open'] ?? -1),
      json_encode([$jo['open'] ?? null, $jm['open'] ?? null, $wmm]));
$y0 = $run('admin/message_report_action', 'POST', ['id' => 999999999, 'action' => 'close'], [], $panelMM);
$y1 = $run('admin/message_report_action', 'POST', ['id' => $rStaff, 'action' => 'close'], [], $panelMM);
$y2 = $run('admin/message_report_action', 'POST', ['id' => $rSelf, 'action' => 'delete_message', 'mode' => 'silent'], [], $panelMM);
$y3 = $run('admin/message_report_action', 'POST', ['id' => $rMember, 'action' => 'close'], [], $panelMM);
check('… and the card answers the moderator a staff member\'s report and their own exactly as one that does not exist, closes and deletes nothing — a member\'s closes',
      isset($y0['error']) && empty($y1['success']) && ($y1['error'] ?? null) === $y0['error'] && empty($y2['success']) && ($y2['error'] ?? null) === $y0['error']
      && $db->query("SELECT status FROM message_reports WHERE id = $rStaff")->fetchColumn() === 'open'
      && (int)$db->query("SELECT COUNT(*) FROM user_messages WHERE id = $mSelf")->fetchColumn() === 1 && !empty($y3['success']), json_encode([$y0, $y1, $y2, $y3]));

$cleanRate();
$pmA = crUser($db, $cfgOn, 'crtest_pm_a', 'en');
$pmB = crUser($db, $cfgOn, 'crtest_pm_b', 'en');
$tab = pmThreadFor($db, $pmA, $pmB);
$mm = [];
for ($i = 1; $i <= 6; $i++) { $mIns->execute([(int)$tab['id'], $pmB, 'crtest line ' . $i]); $mm[$i] = (int)$db->lastInsertId(); }
$sideA = (int)$tab['u_low'] === $pmA ? 'u_low' : 'u_high';
$db->prepare("UPDATE message_threads SET {$sideA}_cleared_id = ?, {$sideA}_trash_upto = ?, {$sideA}_trashed_at = NOW() WHERE id = ?")->execute([$mm[3], $mm[5], (int)$tab['id']]);
$pmAS = ['user_id' => $pmA, 'user_login_time' => time(), 'csrf_token' => 'cr-child-token'];
$repMsg = fn(int $mid): array => $run('user_messages', 'POST', ['csrf_token' => 'cr-child-token', 'op' => 'report', 'message' => $mid, 'reason' => 'crtest gone'], [], $pmAS);
$filed = function (int $mid) use ($db, $pmA): ?array {
    $st = $db->prepare("SELECT context_id FROM message_reports WHERE message_id = ? AND reporter_id = ?");
    $st->execute([$mid, $pmA]);
    $r = $st->fetch(PDO::FETCH_ASSOC);
    return $r === false ? null : $r;
};
$z2 = $repMsg($mm[2]);
check('1.96.1: a message its reporter deleted for good (at or below their watermark) cannot be reported — 404, nothing filed', ($z2['error'] ?? '') === 'not_found' && $filed($mm[2]) === null, json_encode($z2));
$z4 = $repMsg($mm[4]);
check('… one in their Trash can be, and the line before it goes along only while the reporter still has it — here they deleted it, so none',
      !empty($z4['success']) && $filed($mm[4]) !== null && $filed($mm[4])['context_id'] === null, json_encode([$z4, $filed($mm[4])]));
$z6 = $repMsg($mm[6]);
check('… while a line they still have (in their Trash) is the context of the one after it', !empty($z6['success']) && (int)($filed($mm[6])['context_id'] ?? 0) === $mm[5],
      json_encode([$z6, $filed($mm[6])]));

finish();
