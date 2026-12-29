<?php
require_once __DIR__ . '/_lib.php';
require_once dirname(__DIR__) . '/includes/schema/steps.php';
$root = dirname(__DIR__);

$db = getDb();
$cfg = getSettings($db, true);
ensureSchema($db, $cfg);
$GLOBALS['db'] = $db;
$GLOBALS['cfg'] = $cfg;

$db->exec("DELETE FROM audit_log WHERE actor_name = 'audit-test'");
$actor = ['type' => 'system', 'id' => null, 'name' => 'audit-test'];

$secretish = ['hmac_secret', 'recaptcha_secret', 'admin_password', 'api_key', 'turnstile_secret',
              'backup_gpg_key', 'mail_password', 'session_salt', 'private_token'];
foreach ($secretish as $k) {
    check("$k is treated as a credential", auditIsSecretKey($k));
}
$plain = ['site_name', 'announce_url', 'rep_mode', 'audit_keep_days', 'index_max_rows'];
foreach ($plain as $k) {
    check("$k is not", !auditIsSecretKey($k));
}

$diff = auditSettingsDiff(
    ['site_name' => 'Old', 'hmac_secret' => 'letmein', 'rep_mode' => 'thumbs'],
    ['site_name' => 'New', 'hmac_secret' => 'hunter2', 'rep_mode' => 'thumbs']);
check('a diff records only what moved', array_keys($diff) === ['site_name', 'hmac_secret'], json_encode($diff));
check('the ordinary value is recorded both ways',
      ($diff['site_name']['from'] ?? '') === 'Old' && ($diff['site_name']['to'] ?? '') === 'New');
check('the credential is recorded as changed and NOTHING else',
      !empty($diff['hmac_secret']['changed'])
      && strpos(json_encode($diff), 'letmein') === false
      && strpos(json_encode($diff), 'hunter2') === false, json_encode($diff['hmac_secret']));

$before = (int)$db->query("SELECT COUNT(*) FROM audit_log")->fetchColumn();
auditLog(null, 'settings.save', ['actor' => $actor]);
auditLog($db, '', ['actor' => $actor]);
$after = (int)$db->query("SELECT COUNT(*) FROM audit_log")->fetchColumn();
check('a call with nothing usable writes nothing and throws nothing', $after === $before);

auditLog($db, 'settings.save', ['actor' => $actor, 'summary' => 'big',
                                'detail' => ['blob' => str_repeat('x', AUDIT_MAX_DETAIL * 2)]]);
$row = $db->query("SELECT detail FROM audit_log WHERE actor_name = 'audit-test' ORDER BY id DESC LIMIT 1")->fetchColumn();
$decoded = json_decode((string)$row, true);
check('an oversized detail is replaced by a note, and stays valid JSON',
      is_array($decoded) && !empty($decoded['truncated']), (string)$row);

auditLog($db, 'whitelist.ban', ['actor' => $actor, 'target_type' => 'hash',
                                'target_id' => str_repeat('ab', 20), 'summary' => 'banned by test']);
auditLog($db, 'login.fail', ['actor' => $actor, 'ok' => false, 'summary' => 'wrong password']);

$r = auditFetch($db, ['actor' => 'audit-test', 'per_page' => 50]);
check('entries come back newest first', $r['rows'][0]['action'] === 'login.fail', $r['rows'][0]['action'] ?? '?');
check('a failure is marked as one', $r['rows'][0]['ok'] === false);
check('the group is derived from the action',
      $r['rows'][0]['action_group'] === 'auth'
      && $r['rows'][1]['action_group'] === 'hashes', json_encode(array_column($r['rows'], 'action_group')));
check('an unknown action still lands in a group rather than nowhere', auditGroupOf('something.new') === 'other');

$onlyFailed = auditFetch($db, ['actor' => 'audit-test', 'failed_only' => true]);
check('the failure filter returns only failures',
      count($onlyFailed['rows']) === 1 && $onlyFailed['rows'][0]['action'] === 'login.fail');

$searched = auditFetch($db, ['actor' => 'audit-test', 'search' => 'banned by']);
check('search reaches the summary', count($searched['rows']) === 1
      && $searched['rows'][0]['action'] === 'whitelist.ban');
$byHash = auditFetch($db, ['actor' => 'audit-test', 'search' => substr(str_repeat('ab', 20), 0, 12)]);
check('and the target', count($byHash['rows']) === 1);

check('a known endpoint maps to a readable action', auditEndpointAction('admin/save_settings') === 'settings.save');
check('an unknown one is not in the map', auditEndpointAction('admin/something_new') === null);
check('polls and tests are recognised as noise',
      auditIsNoise('admin/net_test') && auditIsNoise('admin/whitelist_status') && auditIsNoise('admin/backup_status'));
check('a real action is not', !auditIsNoise('admin/whitelist_ban') && !auditIsNoise('admin/save_settings'));

check('the operation a request asked for names its action, when there is one of that name',
      auditEndpointAction('admin/backup_action', 'restore-db') === 'backup.restore_db' && auditEndpointAction('admin/backup_action', 'nonsense') === 'backup' && auditEndpointAction('admin/tag_action', 'merge') === 'tags.merge');

$routes = [];
foreach (API_ENDPOINTS as $e => $at) if (str_contains($e, '/')) $routes[$e] = (string)file_get_contents($root . '/' . apiFile($e));
$writes = fn(string $e, string $body): bool => (API_ENDPOINTS[$e]['method'] ?? '') === 'POST' || str_contains($body, 'requirePost(') || str_contains($body, "'POST'") || str_contains($body, "!== 'GET'");
$unnamed = array_keys(array_filter($routes, fn($body, $e) => $writes($e, $body) && !auditIsNoise($e) && !isset(API_ENDPOINTS[$e]['log']), ARRAY_FILTER_USE_BOTH));
check('every endpoint that writes has a name for the log', count($routes) > 100 && $unnamed === [], implode(', ', $unnamed));
$names = array_filter(array_column(API_ENDPOINTS, 'log'), fn($n) => !str_ends_with($n, '*'));
foreach (['includes', 'api', 'tools'] as $dir) {
    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root . '/' . $dir, FilesystemIterator::SKIP_DOTS)) as $f) {
        if ($f->getExtension() !== 'php') continue;
        $code = (string)file_get_contents($f->getPathname());
        preg_match_all("/auditLog\(\$db, '([a-z_.0-9]+)'\s*,/", $code, $m1);
        preg_match_all("/auditNote\(\['action' => (?:[^,\]]*\? )?'([a-z_.0-9]+)'(?: : '([a-z_.0-9]+)')?\s*,/", $code, $m2);
        $names = array_merge($names, $m1[1], $m2[1], array_filter($m2[2]));
    }
}
$names = array_unique($names);
$pl = include $root . '/lang/pl.php';
$en = include $root . '/lang/en.php';
$bad = array_filter($names, fn($n) => auditGroupOf($n) === 'other' || !isset($pl['js.audit.act.' . $n], $en['js.audit.act.' . $n]));
check('every action the code names has an area and words in both languages', count($names) > 80 && $bad === [], implode(', ', $bad) . ' of ' . count($names));
$filed = array_filter(preg_filter('/^js\.audit\.act\./', '', array_keys($pl)), fn($n) => auditGroupOf($n) === 'other');
check('… and every action that has words has an area', $filed === [], implode(', ', $filed));
check('every area has its name on the page', array_filter([...array_keys(AUDIT_GROUPS), 'other'], fn($g) => !isset($pl['js.audit.group_' . $g])) === []);

$adminRun = static fn(string $endpoint, array $post, array $cfgExtra = []): array => testFields(testRoute("admin/$endpoint", ['panel' => true, 'body' => $post, 'cfg' => $cfgExtra]));
$bulkRun = fn(array $post, array $cfgExtra = []): array => $adminRun('bulk_send', $post, $cfgExtra);
$bulkLines = function (int $floor) use ($db): array {
    return array_map(fn($r) => [(string)$r[0], (int)$r[1]],
        $db->query("SELECT action, ok FROM audit_log WHERE id > " . $floor . " AND action LIKE 'bulk.%' ORDER BY id")->fetchAll(PDO::FETCH_NUM));
};
$floor = (int)$db->query("SELECT COALESCE(MAX(id), 0) FROM audit_log")->fetchColumn();
$reads = [];
foreach ([['op' => 'preview', 'audience' => ['kind' => 'all']], ['op' => 'batches'], ['op' => 'render', 'body' => 'hi', 'format' => 'plain']] as $post) {
    $reads[$post['op']] = $bulkRun($post);
}
check('the bulk-mail tab\'s three reads answer (preview, batches, render)',
      !empty($reads['preview']['success']) && !empty($reads['batches']['success']) && isset($reads['render']['html']),
      json_encode(array_map(fn($r) => array_slice($r, 0, 3), $reads)));
check('… and write no line in the log', $bulkLines($floor) === [], json_encode($bulkLines($floor)));
$q = $bulkRun(['op' => 'queue', 'password' => 'not-it', 'audience' => ['kind' => 'all'], 'subject' => 's', 'body' => 'b', 'email' => true], ['bulk_mail_enabled' => '1']);
$c = $bulkRun(['op' => 'cancel', 'password' => 'not-it', 'batch_id' => 'abc123'], ['bulk_mail_enabled' => '1']);
$tc = $bulkRun(['op' => 'test', 'subject' => 's', 'body' => 'b'], ['bulk_mail_enabled' => '0']);
$lines = $bulkLines($floor);
check('a queue, a cancel and a test copy each write one line, under their own names, refused (nothing was sent)',
      isset($q['attempts_left'], $c['attempts_left']) && !empty($tc['error'])
      && $lines === [['bulk.queue', 0], ['bulk.cancel', 0], ['bulk.test', 0]], json_encode([$lines, $q, $c, $tc]));
check('… all three in the mail group', auditGroupOf('bulk.queue') === 'mail' && auditGroupOf('bulk.cancel') === 'mail' && auditGroupOf('bulk.test') === 'mail');
$db->exec("DELETE FROM audit_log WHERE id > " . $floor . " AND action LIKE 'bulk.%'");

$lines = function (int $floor) use ($db): array {
    return array_map(fn($r) => [(string)$r[0], (int)$r[1]],
        $db->query("SELECT action, ok FROM audit_log WHERE id > " . $floor . " AND actor_name <> 'audit-test' ORDER BY id")->fetchAll(PDO::FETCH_NUM));
};
$floor2 = (int)$db->query("SELECT COALESCE(MAX(id), 0) FROM audit_log")->fetchColumn();
$reads = [
    'twofa status'           => $adminRun('twofa', ['op' => 'status']),
    'fed_review counts'      => $adminRun('fed_review', ['op' => 'counts']),
    'fed_review list'        => $adminRun('fed_review', ['op' => 'list']),
    'wl_content list'        => $adminRun('wl_content', ['op' => 'list']),
    'wl_content edits'       => $adminRun('wl_content', ['op' => 'edits']),
    'tracker_mode status'    => $adminRun('tracker_mode', ['op' => 'status']),
    'livesync_apply status'  => $adminRun('livesync_apply', ['op' => 'status']),
    'livesync_apply plan'    => $adminRun('livesync_apply', ['op' => 'plan']),
    'net_apply preview'      => $adminRun('net_apply', ['op' => 'preview']),
    'sysctl_apply preview'   => $adminRun('sysctl_apply', ['op' => 'preview']),
    'ot_apply preview'       => $adminRun('ot_apply', ['op' => 'preview']),
    'ot_cluster_apply plan'  => $adminRun('ot_cluster_apply', ['op' => 'plan', 'name' => 'edge-a']),
];
check('the reads the panel\'s pages make by POST answer as before (2FA status, the federation and content queues)',
      isset($reads['twofa status']['enabled']) && !empty($reads['fed_review counts']['success']) && !empty($reads['fed_review list']['success'])
      && !empty($reads['wl_content list']['success']) && isset($reads['wl_content edits']['success']),
      json_encode(array_map(fn($r) => array_slice($r, 0, 3), array_slice($reads, 0, 5, true))));
check('… and none of the twelve reads — answered or refused — writes a line', $lines($floor2) === [], json_encode($lines($floor2)));
$d1 = $adminRun('twofa', ['op' => 'begin', 'password' => 'not-it']);
$d2 = $adminRun('fed_review', ['op' => 'accept']);
$d3 = $adminRun('wl_content', ['op' => 'approve', 'id' => 0, 'kind' => 'wl']);
$d4 = $adminRun('tracker_mode', ['op' => 'switch', 'mode' => 'whitelist', 'password' => 'not-it']);
$ask = $adminRun('tracker_mode', ['op' => 'switch', 'mode' => 'whitelist', 'password' => '']);
$dl = $lines($floor2);
check('… while a decision still writes one: 2FA set up, a federation accept, a description approved, a tracker switch (all refused here)',
      !empty($d1['error']) && !empty($d2['error']) && !empty($d3['error']) && !empty($d4['error'])
      && $dl === [['twofa.begin', 0], ['fed.review_accept', 0], ['content.approve', 0], ['tracker.mode', 0]], json_encode([$dl, $d1, $d2, $d3, $d4]));
check('… and a request that only asks whether a password is needed writes none', !empty($ask['error']) && count($lines($floor2)) === 4, json_encode($ask));
check('… a content decision under its own name, in the Content group', auditGroupOf('content.approve') === 'content' && auditGroupOf('content.edit_reject') === 'content');
$db->exec("DELETE FROM audit_log WHERE id > " . $floor2 . " AND actor_name <> 'audit-test'");

$floor3 = (int)$db->query("SELECT COALESCE(MAX(id), 0) FROM audit_log")->fetchColumn();
$put = $db->prepare("INSERT INTO audit_log (actor_type, actor_id, actor_name, action, action_group, target_type, target_id, summary, detail, ip) VALUES (?, ?, ?, ?, 'other', ?, ?, ?, ?, '203.0.113.4')");
$put->execute(['user', 7, 'old_bob', 'pm.report', 'user', '9', 'old_bob → message #12', null]);
$put->execute(['user', 7, 'old_bob', 'creport.file', 'comment', '5', 'old_bob → reported a comment on abc', '{"report":3}']);
$put->execute(['owner', null, 'panel', 'pm.report.close', 'user', '9', 'old_bob → old_ala', '{"report":3}']);
$put->execute(['owner', null, 'panel', 'report.delete_all', '', '', 'admin/delete_all', null]);
schemaAuditLines($db);
schemaAuditLines($db);
$old = auditFetch($db, ['per_page' => 200], true)['rows'];
$old = array_values(array_filter($old, fn($r) => $r['id'] > $floor3));
$other = array_values(array_filter(auditFetch($db, ['per_page' => 200])['rows'], fn($r) => $r['id'] > $floor3));
check('older lines are filed under the area of their action', array_column($old, 'action_group') === ['reports', 'reports', 'reports', 'reports'], json_encode(array_column($old, 'action_group')));
check('… and who sent an older report is told to the owner alone', array_column($old, 'actor_name') === ['panel', 'panel', 'old_bob', 'old_bob'] && $old[3]['ip'] === '203.0.113.4'
      && !str_contains(json_encode($other), 'old_bob') && $other[2]['detail'] === ['report' => 3], json_encode($other));
$db->exec("DELETE FROM audit_log WHERE id > " . $floor3);

check('the retention window is clamped to something sane',
      auditKeepDays(['audit_keep_days' => '0']) >= 7
      && auditKeepDays(['audit_keep_days' => '99999']) <= 3650
      && auditKeepDays([]) === AUDIT_KEEP_DAYS_DEFAULT);

$db->prepare("UPDATE audit_log SET at = NOW() - INTERVAL 400 DAY WHERE actor_name = 'audit-test'")->execute();
$db->exec("CREATE TEMPORARY TABLE audit_keep_aside AS SELECT * FROM audit_log
           WHERE at < (NOW() - INTERVAL 30 DAY) AND actor_name <> 'audit-test'");
$aside = (int)$db->query("SELECT COUNT(*) FROM audit_keep_aside")->fetchColumn();
$removed = auditPrune($db, ['audit_keep_days' => '30']);
$db->exec("INSERT INTO audit_log SELECT * FROM audit_keep_aside");
$db->exec("DROP TEMPORARY TABLE audit_keep_aside");
check('pruning removes what is past the window', $removed === min(5000, 3 + $aside), $removed . ' removed, ' . $aside . ' older lines of the checkout set aside');
check('… and the older lines that were not the test\'s are back, every one',
      (int)$db->query("SELECT COUNT(*) FROM audit_log WHERE at < (NOW() - INTERVAL 30 DAY) AND actor_name <> 'audit-test'")->fetchColumn() === $aside);
check('and leaves nothing of the test behind',
      (int)$db->query("SELECT COUNT(*) FROM audit_log WHERE actor_name = 'audit-test'")->fetchColumn() === 0);

finish();
