<?php
require_once __DIR__ . '/_lib.php';
$root = dirname(__DIR__);

$db = getDb();
$cfg = getSettings($db);
ensureSchema($db, $cfg);
$cfg = getSettings($db, true);

$wlCols = array_column($db->query("SHOW COLUMNS FROM whitelist")->fetchAll(PDO::FETCH_ASSOC), 'Type', 'Field');
foreach (['review_status', 'review_note', 'reviewed_at'] as $c) {
    check("whitelist.$c exists", isset($wlCols[$c]), implode(',', array_keys($wlCols)));
}
check("review_status is the four-value enum",
      str_contains((string)($wlCols['review_status'] ?? ''), "'none'")
      && str_contains((string)($wlCols['review_status'] ?? ''), "'pending'")
      && str_contains((string)($wlCols['review_status'] ?? ''), "'approved'")
      && str_contains((string)($wlCols['review_status'] ?? ''), "'rejected'"),
      (string)($wlCols['review_status'] ?? 'missing'));
$def = $db->query("SHOW COLUMNS FROM whitelist LIKE 'review_status'")->fetch(PDO::FETCH_ASSOC);
check("… and defaults to 'none', so nothing already published was retroactively 'approved'",
      ($def['Default'] ?? null) === 'none', var_export($def['Default'] ?? null, true));

$idx = array_column($db->query("SHOW INDEX FROM whitelist")->fetchAll(PDO::FETCH_ASSOC), 'Key_name');
check('idx_wl_review exists, so the queue is a lookup and not a scan', in_array('idx_wl_review', $idx, true));

$acCols = array_column($db->query("SHOW COLUMNS FROM api_clients")->fetchAll(PDO::FETCH_ASSOC), 'Field');
foreach (['auto_approve', 'required_fields'] as $c) {
    check("api_clients.$c exists", in_array($c, $acCols, true), implode(',', $acCols));
}
$acDef = $db->query("SHOW COLUMNS FROM api_clients LIKE 'auto_approve'")->fetch(PDO::FETCH_ASSOC);
check('a key publishes immediately unless somebody says otherwise', (string)($acDef['Default'] ?? '') === '1',
      var_export($acDef['Default'] ?? null, true));

$schemaSrc = schemaSource();
foreach (['review_status', 'review_note', 'reviewed_at', 'idx_wl_review', 'auto_approve', 'required_fields'] as $c) {
    check("$c is in the schema source at least twice (fresh install + upgrade)",
          substr_count($schemaSrc, $c) >= 2, (string)substr_count($schemaSrc, $c));
}

check('the three fields are the whole vocabulary', API_REQUIRED_FIELDS === ['name', 'url', 'source_id']);
check('a comma string is accepted', apiClientCleanFields('name,url') === ['name', 'url']);
check('an array is accepted', apiClientCleanFields(['url', 'source_id']) === ['url', 'source_id']);
check('nonsense is dropped rather than stored', apiClientCleanFields(['name', 'DROP TABLE', '../x']) === ['name']);
check('duplicates collapse', apiClientCleanFields('name,name,name') === ['name']);
check('empty stays empty', apiClientCleanFields('') === [] && apiClientCleanFields(null) === []);
check('case does not matter to a partner typing it', apiClientCleanFields('NAME, Url') === ['name', 'url']);

$u = apiClientDocsUrl('whitelist', false, ['name', 'url']);
check('the guide address names the page', str_contains($u, 'action=apidocs'));
check('… the scope', str_contains($u, 'scope=whitelist'));
check('… the approval mode', str_contains($u, 'approve=review'));
check('… and the required fields', str_contains($u, 'fields=name%2Curl') || str_contains($u, 'fields=name,url'));
check('auto is the other value, not the absence of one', str_contains(apiClientDocsUrl('whitelist', true, []), 'approve=auto'));
check('no fields means no parameter at all', !str_contains(apiClientDocsUrl('whitelist', true, []), 'fields='));
$ab = apiClientDocsUrl('abuse', true, ['reporter'], false);
check('an abuse key\'s guide says what happens to a REPORT: block=, its own answer', str_contains($ab, 'block=review'), $ab);
check('… and nothing about registrations it cannot make', !str_contains($ab, 'approve='), $ab);
check('… block=auto when the key blocks on arrival', str_contains(apiClientDocsUrl('abuse', false, [], true), 'block=auto'));
$al = apiClientDocsUrl('all', true, ['name', 'reporter'], false);
check('an `all` key\'s guide carries both answers, each its own', str_contains($al, 'approve=auto') && str_contains($al, 'block=review'), $al);
check('a key that sends nothing gets neither (users, shop, federation)',
      !preg_match('/approve=|block=|fields=/', apiClientDocsUrl('users', true, ['name']) . apiClientDocsUrl('shop', true, [])
                                              . apiClientDocsUrl('federation', false, [], true)));
$createSrc = (string)@file_get_contents($root . '/api/admin/api_client_create.php');
$fetchSrc = (string)@file_get_contents($root . '/api/admin/fetch_api_clients.php');
check('the new key\'s guide link gets the key\'s own blocking answer',
      str_contains($createSrc, 'apiClientDocsUrl((string)$c[\'scope\'], $autoApprove === 1, $fields, $autoBlock === 1, $describe)'));
check('… and so does every row of the key list',
      str_contains($fetchSrc, "apiClientDocsUrl((string)\$c['scope'], \$c['auto_approve'], \$c['required_fields'], \$c['abuse_auto_block'], \$c['describe_mode'])"));
$wlJs = testScripts('admin-wl-');
check('the panel\'s live preview builds the same two answers',
      str_contains($wlJs, "if (submits) u.searchParams.set('approve'") && str_contains($wlJs, "if (reports) u.searchParams.set('block'")
      && str_contains($wlJs, 'docsUrlFor(v.scope, v.auto_approve !== 0, v.required_fields || [], v.abuse_auto_block === 1, v.describe_mode)'));
foreach (['key_id', 'secret', 'bearer', 'token'] as $word) {
    check("the address says nothing about the $word", !str_contains(strtolower($u), $word));
}

$docRunner = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'pat_docs_' . getmypid() . '.php';
file_put_contents($docRunner, '<?php
$a = json_decode((string)file_get_contents($argv[1]), true);
chdir($a["root"]);
require_once "includes/bootstrap.php";
foreach (SITE_PARTS as $f) require_once "includes/$f.php";
$cfg = $a["cfg"]; $_GET = $a["get"]; $baseUrl = "/";
langInit($cfg, "en");
ob_start();
require "templates/pages/apidocs.php";
echo json_encode(["html" => ob_get_clean()]);
');
$renderDocs = function (array $get) use ($docRunner, $root): ?string {
    $arg = $docRunner . '.' . bin2hex(random_bytes(3)) . '.json';
    file_put_contents($arg, json_encode(['root' => $root, 'get' => $get, 'cfg' => ['api_enabled' => '1', 'site_url' => 'https://tracker.example.org']]));
    $out = (string)shell_exec(escapeshellarg(PHP_BINARY) . ' -d display_errors=0 ' . escapeshellarg($docRunner) . ' ' . escapeshellarg($arg) . ' 2>&1');
    @unlink($arg);
    $j = json_decode(trim($out), true);
    return is_array($j) ? (string)$j['html'] : null;
};
$bogus = $renderDocs(['scope' => 'no-such-scope', 'approve' => 'review', 'fields' => 'name,DROP TABLE,url']);
check('an unknown scope renders the default chapter (the whitelist\'s) instead of tripping — with no database at all',
      $bogus !== null && str_contains($bogus, 'v1/whitelist/submit'), substr((string)$bogus, 0, 200));
check('… the fields parameter goes through the same cleaner as the stored one: "DROP TABLE" is not on the page, name and url are',
      $bogus !== null && !str_contains($bogus, 'DROP TABLE') && str_contains($bogus, 'name, url'));
$auth = $renderDocs(['scope' => 'auth']);
check('… and an old ?scope=auth link still opens the accounts chapter it always was', $auth !== null && str_contains($auth, 'v1/users/lookup'));
@unlink($docRunner);
check('the page is told not to be indexed', str_contains((string)@file_get_contents($root . '/templates/layout.php'), 'apidocs')
      && str_contains((string)@file_get_contents($root . '/templates/layout.php'), 'noindex'));

$mk = static fn(string $tag) => str_pad(substr(hash('sha1', 'partner-test-' . $tag), 0, 40), 40, '0');
$hPending  = $mk('pending');
$hApproved = $mk('approved');
$hNone     = $mk('none');
$hRejected = $mk('rejected');
$all = [$hPending, $hApproved, $hNone, $hRejected];

$db->prepare("DELETE FROM whitelist WHERE info_hash IN (?,?,?,?)")->execute($all);
$ins = $db->prepare("INSERT INTO whitelist (info_hash, name, source, review_status, banned, probe_status)
                     VALUES (?, ?, 'api', ?, 0, 'none')");
$ins->execute([$hPending,  'partner test pending',  'pending']);
$ins->execute([$hApproved, 'partner test approved', 'approved']);
$ins->execute([$hNone,     'partner test none',     'none']);
$ins->execute([$hRejected, 'partner test rejected', 'rejected']);

$tmpDir = sys_get_temp_dir() . '/thx_partner_' . bin2hex(random_bytes(4));
@mkdir($tmpDir, 0777, true);
$tmpFile = $tmpDir . '/whitelist';
$saved = $cfg['whitelist_path'] ?? null;
$cfgGen = array_merge($cfg, ['whitelist_path' => $tmpFile]);
$res = null;
try {
    $res = whitelistRegenerate($db, $cfgGen);
} catch (\Throwable $e) {
    $res = ['ok' => false, 'error' => $e->getMessage()];
}
$written = is_file($tmpFile) ? (string)file_get_contents($tmpFile) : '';
check('the generator wrote a file', $written !== '', json_encode($res));
check('a WAITING submission is NOT in the file the tracker reads', !str_contains($written, $hPending));
check('a turned-down submission is not in it either', !str_contains($written, $hRejected));
check('an approved submission IS in it', str_contains($written, $hApproved));
check('a row that never went through review is in it, as it always was', str_contains($written, $hNone));

$decide = static fn(string $op, string $hash): array => testRoute('admin/whitelist_review', ['panel' => true, 'body' => ['op' => $op, 'hashes' => [$hash]],
                                                                    'cfg' => ['whitelist_path' => $tmpFile, 'tracker_mode' => 'whitelist', 'opentracker_service_name' => '']]);
$state = static function (string $hash) use ($db): string { $st = $db->prepare('SELECT review_status FROM whitelist WHERE info_hash = ?'); $st->execute([$hash]); return (string)$st->fetchColumn(); };
$hSecond = $mk('pending-second');
$ins->execute([$hSecond, 'partner test pending too', 'pending']);
$r = $decide('approve', $hPending);
$written2 = (string)file_get_contents($tmpFile);
check('an approved submission is in the file the tracker reads', $r['code'] === 200 && $state($hPending) === 'approved' && str_contains($written2, $hPending), json_encode($r));
check('… and still not the one that was turned down', !str_contains($written2, $hRejected));
$r = $decide('reject', $hSecond);
check('one turned down now never gets there', $r['code'] === 200 && $state($hSecond) === 'rejected' && !str_contains((string)file_get_contents($tmpFile), $hSecond), json_encode($r));

$partner = (int)apiClientCreate($db, 'partner-api-test-sender', 'whitelist')['id'];
$hSent = $mk('sent-by-a-partner');
$db->prepare("INSERT INTO whitelist (info_hash, name, source, review_status, api_client_id) VALUES (?, 'partner test sent', 'api', 'pending', ?)")->execute([$hSent, $partner]);
$list = testRoute('admin/fetch_whitelist', ['panel' => true, 'get' => ['review' => 'pending']]);
$waiting = array_column($list['json']['items'] ?? $list['json']['rows'] ?? [], null, 'info_hash');
check('the list of those that wait names the partner', $list['code'] === 200 && ($waiting[$hSent]['api_client_label'] ?? '') === 'partner-api-test-sender' && array_unique(array_column($waiting, 'review_status')) === ['pending'],
      json_encode([$list['code'], array_keys((array)$list['json']), $waiting[$hSent] ?? null]));

$hHeld = $mk('fastpath-held');
$hDirect = $mk('fastpath-direct');
$hProbing = $mk('probe-probing');
$hFailed = $mk('probe-failed');
$fast = [$hHeld, $hDirect, $hProbing, $hFailed];
$db->prepare("DELETE FROM whitelist WHERE info_hash IN (?,?,?,?)")->execute($fast);
$cfgLive = array_merge($cfg, ['whitelist_path' => $tmpFile, 'tracker_mode' => 'whitelist', 'opentracker_service_name' => '']);
file_put_contents($tmpFile, str_repeat('a', 40) . "\n");
$add = function (string $hash, string $review) use ($db, $cfgLive) {
    return whitelistAddHashes($db, $cfgLive, [['input' => $hash, 'hash' => $hash, 'name' => 'fast path test']],
        ['source' => 'api', 'ip' => '127.0.0.1', 'review' => $review]);
};
$r1 = $add($hHeld, 'pending');
$file1 = (string)@file_get_contents($tmpFile);
check('a held registration is stored', ($r1['summary']['added'] ?? 0) === 1, json_encode($r1['summary'] ?? $r1));
check('… and NOT appended to the file the tracker reads', !str_contains($file1, $hHeld), $file1);
$r2 = $add($hDirect, 'none');
$file2 = (string)@file_get_contents($tmpFile);
check('a registration that publishes directly IS appended at once', str_contains($file2, $hDirect), json_encode($r2['file'] ?? null));
check('… and the held one is still not there', !str_contains($file2, $hHeld));

$pi = $db->prepare("INSERT INTO whitelist (info_hash, name, source, banned, probe_status, probe_started_at, meta_status)
                    VALUES (?, 'probe test', 'web', 0, ?, NOW() - INTERVAL 1 MINUTE, ?)");
$pi->execute([$hProbing, 'probing', 'pending']);
$pi->execute([$hFailed, 'failed', 'failed']);
whitelistRegenerate($db, $cfgLive);
$file3 = (string)@file_get_contents($tmpFile);
check('a full regeneration keeps a registration that is still proving itself', str_contains($file3, $hProbing));
check('… and leaves out one that failed', !str_contains($file3, $hFailed));
check('… and still leaves out the held one', !str_contains($file3, $hHeld));
$db->prepare("UPDATE whitelist SET meta_status = 'failed', probe_started_at = NOW() - INTERVAL 1 DAY WHERE info_hash = ?")->execute([$hProbing]);
$cfgProbe = array_merge($cfgLive, ['wl_probe_required' => '1', 'wl_probe_on_fail' => 'keep']);
$tick = wlProbeTick($db, $cfgProbe);
$file4 = (string)@file_get_contents($tmpFile);
$st = $db->prepare("SELECT probe_status FROM whitelist WHERE info_hash = ?");
$st->execute([$hProbing]);
check('the probe gives up on it', $st->fetchColumn() === 'failed', json_encode($tick));
check('… and the file no longer carries it — no waiting for some other regeneration (the tick regenerated on a failure)',
      !str_contains($file4, $hProbing), json_encode($tick));
$db->prepare("DELETE FROM whitelist WHERE info_hash IN (?,?,?,?)")->execute($fast);

$site = testSite();
$probe = @file_get_contents($site . '?action=tos', false, stream_context_create(['http' => ['ignore_errors' => true, 'timeout' => 10]]));
if ($probe === false || !function_exists('curl_init')) {
    echo "SKIP the HTTP half: the local site is not answering at $site\n";
} else {
    $apiWas = $cfg['api_enabled'] ?? null;
    $db->prepare("INSERT INTO settings (`key`, `value`) VALUES ('api_enabled', '1') ON DUPLICATE KEY UPDATE `value` = '1'")->execute();
    $db->prepare("DELETE FROM api_clients WHERE label = 'partner-api-test-all'")->execute();
    $key = apiClientCreate($db, 'partner-api-test-all', 'all');
    $db->prepare("UPDATE api_clients SET auto_approve = 0, abuse_auto_block = 0, required_fields = 'name,reporter' WHERE id = ?")
       ->execute([(int)$key['id']]);
    $hNamed = $mk('http-named'); $hBare = $mk('http-bare');
    $db->prepare("DELETE FROM whitelist WHERE info_hash IN (?, ?)")->execute([$hNamed, $hBare]);
    $c = curl_init($site . 'api.php?endpoint=v1/whitelist/submit');
    curl_setopt_array($c, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 30, CURLOPT_POST => true,
        CURLOPT_HTTPHEADER => ['Content-Type: application/json', 'Authorization: Bearer ' . $key['key_id'] . '.' . $key['secret']],
        CURLOPT_POSTFIELDS => json_encode(['items' => [['hash' => $hNamed, 'name' => 'Named release'], ['hash' => $hBare]]])]);
    $body = (string)curl_exec($c);
    $code = (int)curl_getinfo($c, CURLINFO_RESPONSE_CODE);
    $j = json_decode($body, true) ?: [];
    check('the `all` key\'s submission is answered 200', $code === 200, $code . ' ' . substr($body, 0, 300));
    check('… an item with a name is taken (held for review, as the key says), not refused for a reporter',
          ($j['results'][0]['status'] ?? '') === 'pending', json_encode($j['results'][0] ?? null));
    check('… an item without one is refused for the field it lacks: the name',
          ($j['results'][1]['status'] ?? '') === 'invalid' && ($j['results'][1]['error'] ?? '') === 'missing_name',
          json_encode($j['results'][1] ?? null));
    check('… and the reply names only the fields a registration is asked for', ($j['required_fields'] ?? null) === ['name'],
          json_encode($j['required_fields'] ?? null));
    check('… the reply repeats the key\'s approval answer: held, not published', ($j['auto_approve'] ?? null) === false, json_encode($j['auto_approve'] ?? null));
    $stored = $db->prepare("SELECT review_status, api_client_id FROM whitelist WHERE info_hash = ?");
    $stored->execute([$hNamed]);
    $sr = $stored->fetch(PDO::FETCH_ASSOC) ?: [];
    check('… and the row is stored waiting for a person, under the key that sent it',
          ($sr['review_status'] ?? '') === 'pending' && (int)($sr['api_client_id'] ?? 0) === (int)$key['id'], json_encode($sr));
    $db->prepare("DELETE FROM whitelist WHERE info_hash IN (?, ?)")->execute([$hNamed, $hBare]);
    $db->prepare("DELETE FROM api_clients WHERE id = ?")->execute([(int)$key['id']]);
    if ($apiWas === null) $db->prepare("DELETE FROM settings WHERE `key` = 'api_enabled'")->execute();
    else $db->prepare("UPDATE settings SET `value` = ? WHERE `key` = 'api_enabled'")->execute([$apiWas]);
}

$db->prepare("DELETE FROM whitelist WHERE info_hash IN (?,?,?,?)")->execute($all);
if (is_file($tmpFile)) @unlink($tmpFile);
foreach ((array)@glob($tmpDir . '/*') as $f) @unlink($f);
@rmdir($tmpDir);
if ($saved !== null) { try { whitelistRegenerate($db, $cfg); } catch (\Throwable $e) {} }

finish();
