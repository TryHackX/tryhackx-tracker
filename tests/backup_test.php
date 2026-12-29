<?php
require_once __DIR__ . '/_lib.php';

check('backups off by default', !backupEnabled([]));
check('enabled reads exactly "1"', backupEnabled(['backup_enabled' => '1']) && !backupEnabled(['backup_enabled' => 'yes']));
check('default directory', backupDir([]) === BACKUP_DEFAULT_DIR);
check('directory is trimmed and stripped of control characters', backupDir(['backup_dir' => "  /var/backups/x\n"]) === '/var/backups/x');
check('trailing slash removed', backupDir(['backup_dir' => '/var/backups/x/']) === '/var/backups/x');
check('root alone is not a directory we accept', backupDir(['backup_dir' => '/']) === '/');
check('default profile', backupProfile([]) === 'tracker-lekki');
check('unknown profile falls back', backupProfile(['backup_profile' => 'nope']) === 'tracker-lekki');
check('known profiles kept', backupProfile(['backup_profile' => 'tracker-pelny']) === 'tracker-pelny'
    && backupProfile(['backup_profile' => 'custom']) === 'custom');
check('keep clamped', backupKeep(['backup_keep' => '0']) === 0 && backupKeep(['backup_keep' => '99999']) === BACKUP_KEEP_MAX);
check('keep default', backupKeep([]) === 7);
check('full ones are counted apart', backupKeepFull([]) === 2 && backupKeepFull(['backup_keep_full' => '99999']) === BACKUP_KEEP_MAX);
check('keep days default + clamp', backupKeepDays([]) === 30 && backupKeepDays(['backup_keep_days' => '99999']) === BACKUP_DAYS_MAX);
check('max size default + clamp', backupMaxGb([]) === 20 && backupMaxGb(['backup_max_size_gb' => '99999']) === BACKUP_GB_MAX);
check('nice default + clamp', backupNice([]) === 15 && backupNice(['backup_nice' => '-5']) === 0 && backupNice(['backup_nice' => '99']) === 19);
check('verify-after defaults on', backupVerifyAfter([]) === true);
check('database name default', backupDbName([]) === 'tracker');
check('database name rejects junk', backupDbName(['backup_db_name' => 'drop; db']) === 'tracker');
check('database name accepts a real one', backupDbName(['backup_db_name' => 'tracker_2']) === 'tracker_2');

$items = backupProfileItems('tracker-lekki', []);
check('light profile skips the huge index tables', str_contains($items, 'tracker-db-lekka') && !str_contains($items, 'tracker-db,'), $items);
check('full profile takes the whole database', str_contains(backupProfileItems('tracker-pelny', []), 'tracker-db'));
check('both profiles include the config', str_contains($items, 'tracker-config'));
check('custom profile uses the configured items', backupProfileItems('custom', ['backup_items' => 'tracker-db,tracker-config']) === 'tracker-db,tracker-config');
check('custom profile with nothing configured falls back to the light profile',
      backupProfileItems('custom', []) === backupProfileItems('tracker-lekki', []));
check('a list of parts takes every name the backup program may know, not only the ones of the tracker', backupSanitizeItems('tracker-db, Nginx-Config;my-own-part2') === 'tracker-db,nginx-config,my-own-part2',
      backupSanitizeItems('tracker-db, Nginx-Config;my-own-part2'));
check('… and nothing that is not a name', backupSanitizeItems("tracker-db ../etc -rf / \$(id) `id` a a_b 9lives x|y --items tracker-config\n" . str_repeat('a', 41)) === 'tracker-db,tracker-config',
      backupSanitizeItems("tracker-db ../etc -rf / \$(id) `id` a a_b 9lives x|y --items tracker-config\n" . str_repeat('a', 41)));
check('empty item list stays empty', backupSanitizeItems('') === '');
check('duplicates collapse', backupSanitizeItems('tracker-db,tracker-db') === 'tracker-db');
check('the parts of the tracker are ten names, each one a name', count(backupTrackerItems()) === 10 && backupSanitizeItems(implode(',', backupTrackerItems())) === implode(',', backupTrackerItems()));

check('empty path refused', backupValidateDir('')['ok'] === false);
check('relative path refused', backupValidateDir('relative/dir')['ok'] === false);
check('path with .. refused', backupValidateDir('/var/backups/../etc')['ok'] === false);
check('web root refused', backupValidateDir('/var/www/html/backups')['ok'] === false);
foreach (['/etc', '/usr/bin', '/etc/ssl', '/var/lib/mysql', '/tmp/x', '//var/www/html', '/./var/www/html', '/var/www//html', '/home', '/var/backups', "/var/backups/tracker\n/etc"] as $d) {
    check('refused: ' . json_encode($d, JSON_UNESCAPED_SLASHES), backupValidateDir($d)['ok'] === false);
}
check('places of their own accepted', backupValidateDir('/srv/copies')['ok'] && backupValidateDir('/home/somebody/copies')['ok'] && backupValidateDir('/mnt/disk')['ok']);
check('root refused', backupValidateDir('/')['ok'] === false);
check('a directory of its own accepted', backupValidateDir('/var/backups/tracker')['ok'] === true, backupValidateDir('/var/backups/tracker')['error'] ?? '');
$inside = dirname(__DIR__) . '/config/backups';
check('inside the application directory refused', backupValidateDir($inside)['ok'] === false, $inside);

check('empty schedule is never due', backupScheduleDue('', 'UTC', 0, 1800000000) === false);
$plan = json_encode(['days' => ['mon', 'wed', 'fri'], 'time' => '04:00']);
check('valid plan parses', backupParseSchedule($plan) !== null);
check('garbage plan is null', backupParseSchedule('{"days":["nope"]}') === null);
check('bad time is null', backupParseSchedule('{"days":["mon"],"time":"25:00"}') === null);
check('empty string is an empty plan, not an error', backupParseSchedule('') === null);
$normalised = backupParseSchedule($plan);
check('plan normalises to days + minutes', $normalised['minutes'] === 240 && $normalised['days'] === ['mon', 'wed', 'fri'], json_encode($normalised));

$mon0400 = (new DateTimeImmutable('2026-08-31 04:00:30', new DateTimeZone('UTC')))->getTimestamp();
$mon0359 = (new DateTimeImmutable('2026-08-31 03:59:00', new DateTimeZone('UTC')))->getTimestamp();
$tue0400 = (new DateTimeImmutable('2026-09-01 04:00:30', new DateTimeZone('UTC')))->getTimestamp();
$wed0400 = (new DateTimeImmutable('2026-09-02 04:00:30', new DateTimeZone('UTC')))->getTimestamp();
check('due at the configured moment', backupScheduleDue($plan, 'UTC', 0, $mon0400) === true);
check('not due a minute early', backupScheduleDue($plan, 'UTC', 0, $mon0359) === false);
check('not due on a day that is not in the plan', backupScheduleDue($plan, 'UTC', 0, $tue0400) === false);
check('not due again after a run in the same slot', backupScheduleDue($plan, 'UTC', $mon0400, $mon0400 + 60) === false);
check('due again on the next configured day', backupScheduleDue($plan, 'UTC', $mon0400, $wed0400) === true);
check('a missed slot still fires later the same day',
      backupScheduleDue($plan, 'UTC', 0, $mon0400 + 3 * 3600) === true);
check('but not on the following day', backupScheduleDue($plan, 'UTC', 0, $mon0400 + 26 * 3600) === false);
check('timezone is honoured',
      backupScheduleDue($plan, 'Europe/Warsaw', 0, (new DateTimeImmutable('2026-08-31 04:00:30', new DateTimeZone('Europe/Warsaw')))->getTimestamp()) === true);
check('invalid timezone falls back instead of throwing', backupScheduleDue($plan, 'Nowhere/Atall', 0, $mon0400) === true);
$desc = backupScheduleDescribe($plan, 'Europe/Warsaw');
check('schedule describes itself in words', str_contains($desc, 'Mon') && str_contains($desc, '04:00') && str_contains($desc, 'Europe/Warsaw'), $desc);
check('an empty schedule says so', backupScheduleDescribe('', 'UTC') === langFor('en', 'js.settings.no_auto_backups'));
check('the moments behind us, newest first', backupSlotsBefore($plan, 'UTC', $wed0400, 3) === [$wed0400 - 30, $mon0400 - 30, $mon0400 - 30 - 3 * 86400], json_encode(backupSlotsBefore($plan, 'UTC', $wed0400, 3)));
$nights = [];
foreach (['2026-10-24 23:00 UTC' => 'an hour comes twice', '2027-03-27 23:00 UTC' => 'an hour is missing', '2027-01-16 23:00 UTC' => 'nothing changes'] as $from => $what) {
    $sunday = '{"days":["sun"],"time":"02:30"}';
    for ($t = strtotime($from), $last = 0, $runs = 0, $m = 0; $m < 8 * 60; $m++, $t += 60) {
        if (backupScheduleDue($sunday, 'Europe/Warsaw', $last, $t)) { $runs++; $last = $t; }
    }
    $nights[$what] = $runs;
}
check('a copy planned for 2:30 is made once, also in the nights when the clocks change', array_values($nights) === [1, 1, 1], json_encode($nights));
$next = backupScheduleNext($plan, 'UTC', $mon0400);
check('the next run is the next configured day', $next !== null && $next === $wed0400 - 30, (string)$next);

$tok = backupMintToken('backup-tryhackx-20260827-010203', 'secret-hmac', 1800000000);
check('token is opaque and long enough', strlen($tok) >= 32 && !str_contains($tok, 'backup-tryhackx'));
check('token carries an expiry, a nonce and a signature', (bool)preg_match('/^\d+\.[0-9a-f]{32}\.[0-9a-f]{64}$/', $tok), $tok);
check('two tokens for the same archive and moment differ (the nonce)', backupMintToken('backup-tryhackx-20260827-010203', 'secret-hmac', 1800000000) !== $tok);
check('token verifies for its own id', backupVerifyToken($tok, 'backup-tryhackx-20260827-010203', 'secret-hmac', 1800000000 + 10) === true);
check('token refused for another id', backupVerifyToken($tok, 'backup-tryhackx-20260101-000000', 'secret-hmac', 1800000000 + 10) === false);
check('token refused with another secret', backupVerifyToken($tok, 'backup-tryhackx-20260827-010203', 'other', 1800000000 + 10) === false);
check('token expires', backupVerifyToken($tok, 'backup-tryhackx-20260827-010203', 'secret-hmac', 1800000000 + BACKUP_TOKEN_TTL + 5) === false);
check('a mangled token is refused', backupVerifyToken(substr($tok, 0, -2) . 'xx', 'backup-tryhackx-20260827-010203', 'secret-hmac', 1800000000 + 10) === false);
check('an empty token is refused', backupVerifyToken('', 'backup-tryhackx-20260827-010203', 'secret-hmac', 1800000000) === false);
check('… and so is one that is not a string at all (`token[]=x`)', backupVerifyToken(['x'], 'backup-tryhackx-20260827-010203', 'secret-hmac', 1800000000) === false);
$far = 4102444800;
$forgedFar = $far . '.' . str_repeat('ab', 16) . '.' . hash_hmac('sha256', 'backup-tryhackx-20260827-010203|' . $far . '|' . str_repeat('ab', 16), 'secret-hmac');
check('a correctly signed token that expires further away than one lifetime is refused', backupVerifyToken($forgedFar, 'backup-tryhackx-20260827-010203', 'secret-hmac', 1800000000) === false);
$oldShape = (1800000000 + 60) . '.' . hash_hmac('sha256', 'backup-tryhackx-20260827-010203|' . (1800000000 + 60), 'secret-hmac');
check('a token of the old shape (expiry.signature, no nonce) is refused', backupVerifyToken($oldShape, 'backup-tryhackx-20260827-010203', 'secret-hmac', 1800000000) === false);
$bsFile = backupStateFile();
$bsWas = is_file($bsFile) ? (string)file_get_contents($bsFile) : null;
try {
    $bid = 'backup-tryhackx-20260827-010203';
    $now = time();
    $forged = backupMintToken($bid, 'secret-hmac', $now);
    check('a token signed with the secret but never issued passes the signature check…', backupVerifyToken($forged, $bid, 'secret-hmac', $now + 1) === true);
    check('… and is refused at redemption: not issued here (403 at the endpoint)', backupRedeemToken($forged, $bid, $now + 1) === 'unknown');
    $issued = backupIssueToken($bid, 'secret-hmac', $now);
    check('an issued token is recorded by the SHA-256 of its nonce, never the token itself',
          is_string($issued) && isset(backupStateRead()['minted_tokens'][hash('sha256', explode('.', (string)$issued)[1] ?? '')])
          && !str_contains((string)@file_get_contents($bsFile), (string)$issued));
    check('an issued token is redeemed once for its own archive…', backupRedeemToken((string)$issued, 'tracker-db-20260101-000000', $now + 1) === 'unknown'
          && backupRedeemToken((string)$issued, $bid, $now + 2) === 'ok');
    check('… and the second time says "already used" (410 at the endpoint)', backupRedeemToken((string)$issued, $bid, $now + 3) === 'used');
    $late = backupIssueToken($bid, 'secret-hmac', $now - BACKUP_TOKEN_TTL - 10);
    check('an issued token that has run out is no longer on the list', backupRedeemToken((string)$late, $bid, $now) === 'unknown'
          && !isset(backupStateRead()['minted_tokens'][hash('sha256', explode('.', (string)$late)[1] ?? '')]));
} finally {
    if ($bsWas === null) @unlink($bsFile); else file_put_contents($bsFile, $bsWas);
}

check('a real id is accepted', backupValidId('backup-tryhackx-20260827-010203'));
check('the built-in id shape is accepted', backupValidId('tracker-db-20260827-010203'));
check('so is a copy made before a restore', backupValidId('before-restore-tracker_2-20260827-010203'));
foreach (['../etc/passwd', 'backup-tryhackx-1/../x', '', '.', 'random-file', 'backup tryhackx', "backup-tryhackx-1\n"] as $bad) {
    check('id refused: ' . str_replace("\n", '\\n', $bad === '' ? '(empty)' : $bad), !backupValidId($bad));
}

check('bytes render', backupFormatBytes(0) === '0 B' && backupFormatBytes(1536) === '1.5 KB' && backupFormatBytes(2147483648) === '2 GB',
      backupFormatBytes(1536) . ' / ' . backupFormatBytes(2147483648));

finish();
