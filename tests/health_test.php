<?php
require_once __DIR__ . '/_lib.php';
$root = dirname(__DIR__);
require_once $root . '/includes/health.php';

$db = getDb(); $cfg = getSettings($db); ensureSchema($db, $cfg);
$cfg = getSettings($db, true);

$GOOD = 'a-token-long-enough-to-be-one';
check('no token configured means no endpoint', healthToken([]) === '' && healthToken(['health_token' => '']) === '');
check('a token shorter than the floor counts as none — it would be a public endpoint',
    healthToken(['health_token' => 'test']) === '' && healthToken(['health_token' => str_repeat('x', 15)]) === '');
check('a long enough one is the token', healthToken(['health_token' => $GOOD]) === $GOOD);

$on = ['health_token' => $GOOD];
check('the header carries it', healthAuthorised($on, $GOOD, null));
check('so does the query string, for monitors that cannot send a header', healthAuthorised($on, null, $GOOD));
check('a wrong token is not authorised', !healthAuthorised($on, 'nope', null) && !healthAuthorised($on, null, 'nope'));
check('nor is an empty one', !healthAuthorised($on, '', '') && !healthAuthorised($on, null, null));
check('and with the feature off, nothing is — not even an empty token matching an empty setting',
    !healthAuthorised(['health_token' => ''], '', '') && !healthAuthorised([], null, null));
check('a prefix of the token is not the token', !healthAuthorised($on, substr($GOOD, 0, 10), null));

$clean = array_merge($cfg, ['tracker_mode' => 'blacklist', 'tracker_schedule_enabled' => '0']);
$low = disk_free_space($root) < max(disk_total_space($root) / 10, 5 * 1073741824);
if ($low) skip('the words of a healthy tracker', 'less than a tenth of the disk is free on this computer, and the report says so');
$rest = static fn(array $r): array => array_values(preg_grep('/^There is little left\.$| free of /', $r['body']['problems'], PREG_GREP_INVERT));
$r0 = healthReport($db, $clean);
check('a site whose background jobs have never run is told so', $r0['status'] === 'warn' && count($rest($r0)) === 1, json_encode($r0['body']['problems']));
jobsStateSave('tick');
@unlink(rateLimitDir() . '/_health.json');
$r = healthReport($db, $clean);
check('a healthy tracker answers ok, with 200', $rest($r) === [] && ($low || $r['status'] === 'ok') && $r['http'] === 200,
    $r['status'] . ' ' . json_encode($r['body']['problems']));
check('… and says so in the body too', $low || $r['body']['ok'] === true && $r['body']['status'] === 'ok');
check('it reports the version and the schema it expects',
    $r['body']['version'] === TRACKER_VERSION && $r['body']['schema']['expected'] === (int)TRACKER_SCHEMA_VERSION
    && $r['body']['schema']['ok'] === true, json_encode($r['body']['schema']));
check('it carries the queue depths, so one poll answers "is anybody waiting?" too',
    array_key_exists('partners', $r['body']['queues']) && array_key_exists('descriptions', $r['body']['queues'])
    && array_key_exists('meta_pending', $r['body']['queues']), json_encode($r['body']['queues']));
check('and the accesslist facts a monitor would act on',
    array_key_exists('regen_needed', $r['body']['accesslist']) && array_key_exists('fail_count', $r['body']['accesslist']),
    json_encode($r['body']['accesslist']));

$behind = array_merge($clean, ['schema_version' => (string)((int)TRACKER_SCHEMA_VERSION - 1)]);
$r2 = healthReport($db, $behind);
check('a schema behind the code is a failure, not a warning', $r2['status'] === 'fail' && $r2['http'] === 503, $r2['status']);
schemaRetryPause(null, 'the disk is full');
check('… with the reason when the upgrade broke off', (bool)preg_grep('/the disk is full/', healthReport($db, $behind)['body']['problems']));
schemaRetryClear();
check('… and the alert says which versions', (bool)preg_grep('/version ' . $behind['schema_version'] . ' .* needs ' . TRACKER_SCHEMA_VERSION . '/', $r2['body']['problems']),
    json_encode($r2['body']['problems']));
check('a failing report says ok:false, so a monitor reading one field is right',
    $r2['body']['ok'] === false);

$whitelistish = array_merge($cfg, ['tracker_mode' => 'whitelist']);
$r3 = healthReport($db, $whitelistish);
$markup = array_filter($r3['body']['problems'], static fn($p) => str_contains((string)$p, '<'));
check('problems reach the monitor as sentences, not as dashboard markup', $r3['body']['problems'] !== [] && $markup === [], json_encode($r3['body']['problems']));

rateLimitEnsureDir();
$hAct = 'healthtest_' . getmypid();
$hFile = rateLimitFile($hAct);
@mkdir($hFile, 0777, true);
@unlink(rateLimitDir() . '/_health.json');
$r4 = healthReport($db, $clean);
$named = preg_grep('/' . preg_quote(basename($hFile), '/') . '/', $r4['body']['problems']);
check('a limit\'s state that cannot be written is a warning — 200, "warn" — that names the file',
      $r4['status'] === 'warn' && $r4['http'] === 200 && $named, $r4['status'] . ' ' . json_encode($r4['body']['problems']));
@rmdir($hFile);
$hBad = $hFile . '.bad.20260101-000000';
file_put_contents($hBad, '{not a map');
@unlink(rateLimitDir() . '/_health.json');
$r5 = healthReport($db, $clean);
check('… and so is one that was set aside as unreadable, until somebody deletes it',
      $r5['status'] === 'warn' && preg_grep('/' . preg_quote(basename($hBad), '/') . '/', $r5['body']['problems']), json_encode($r5['body']['problems']));
@unlink($hBad);
@unlink(rateLimitDir() . '/_health.json');
$r6 = healthReport($db, $clean);
check('… then the report is ok again', $rest($r6) === [] && ($low || $r6['status'] === 'ok'), json_encode($r6['body']['problems']));
check('a token sent as an array is no token — and no TypeError (PUB-3)', !healthAuthorised($on, [$GOOD], null) && !healthAuthorised($on, null, [$GOOD]));

finish();
