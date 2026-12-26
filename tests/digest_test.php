<?php
require_once __DIR__ . '/_lib.php';

$GLOBALS['sent_mail'] = [];
function sendEmail(string $to, string $subject, string $plainText, string $htmlBody, array $cfg, string $unsubscribeUrl = ''): bool {
    $GLOBALS['sent_mail'][] = ['to' => $to, 'subject' => $subject, 'plain' => $plainText];
    return $GLOBALS['mail_works'] ?? true;
}

$db = getDb(); $cfg = getSettings($db); ensureSchema($db, $cfg);
$cfg = getSettings($db, true);
$on = ['users_enabled' => '1', 'pm_enabled' => '1', 'comments_enabled' => '1', 'tags_enabled' => '1', 'wl_allow_description' => '1'] + $cfg;

check('off unless switched on', !digestEnabled([]) && !digestEnabled(['digest_enabled' => '0'])
    && digestEnabled(['digest_enabled' => '1']));
check('hours clamp to [1, 168], default 24',
    digestHours([]) === 24 && digestHours(['digest_hours' => '0']) === 24
    && digestHours(['digest_hours' => '9999']) === 168 && digestHours(['digest_hours' => '6']) === 6);
check('the threshold clamps but keeps 0 — it means the same as 1 to the tick',
    digestMin([]) === 1 && digestMin(['digest_min' => '0']) === 0
    && digestMin(['digest_min' => '99999']) === 10000);

check('the address is the operator\'s own when they gave one',
    digestAddress(['digest_to' => 'ops@example.org', 'site_email' => 'hello@example.org']) === 'ops@example.org');
check('… the site contact when they did not',
    digestAddress(['digest_to' => '', 'site_email' => 'hello@example.org']) === 'hello@example.org');
check('… and NOTHING when what they typed is not an address',
    digestAddress(['digest_to' => 'ops at example dot org', 'site_email' => 'hello@example.org']) === '');
check('… nor a header injected through it',
    digestAddress(['digest_to' => "ops@example.org\nBcc: somebody@else"]) === '');

$now = 1_800_000_000;
check('due when it has never run', digestDue(['digest_last_at' => '0'], $now));
check('not due an hour after a daily one',
    !digestDue(['digest_last_at' => (string)($now - 3600), 'digest_hours' => '24'], $now));
check('due again once the interval has passed',
    digestDue(['digest_last_at' => (string)($now - 25 * 3600), 'digest_hours' => '24'], $now));

foreach (['whitelist', 'reports', 'message_reports', 'user_messages', 'message_threads'] as $t) {
    try { $db->exec("DELETE FROM `$t` WHERE 1"); } catch (\Throwable $e) {}
}
$db->exec("INSERT INTO whitelist (info_hash, name, review_status) VALUES ('" . str_repeat('a1', 20) . "', 'held', 'pending')");
$db->exec("INSERT INTO whitelist (info_hash, name, review_status) VALUES ('" . str_repeat('a2', 20) . "', 'live', 'approved')");
$db->exec("INSERT INTO whitelist (info_hash, name, content_status) VALUES ('" . str_repeat('b1', 20) . "', 'desc', 'pending')");
$db->exec("INSERT INTO reports (name, representative, company, email, objectTitle, link, infoHash, ip, checked)
           VALUES ('A', 'B', 'C', 'a@example.org', 'T', 'https://x', '" . str_repeat('c1', 20) . "', '127.0.0.1', 0)");
$db->exec("INSERT INTO reports (name, representative, company, email, objectTitle, link, infoHash, ip, checked)
           VALUES ('A', 'B', 'C', 'a@example.org', 'T', 'https://x', '" . str_repeat('c2', 20) . "', '127.0.0.1', 1)");
$db->exec("INSERT INTO message_threads (id, u_low, u_high) VALUES (5001, 1, 2)");
$db->exec("INSERT INTO user_messages (id, thread_id, sender_id, body, body_format) VALUES (7001, 5001, 1, 'x', 'bbcode')");
$db->exec("INSERT INTO message_reports (message_id, thread_id, reporter_id, reported_user_id, reason, status)
           VALUES (7001, 5001, 2, 1, 'why', 'open')");

$counts = queueCounts($db, $on);
check('it counts partner submissions that are waiting, and not the ones that are not',
    $counts['partners'] === 1, json_encode($counts));
check('… descriptions waiting to be read', $counts['descriptions'] === 1, json_encode($counts));
check('… abuse reports nobody has opened, and not the opened one', $counts['abuse'] === 1, json_encode($counts));
check('… and reported messages that are still open', $counts['messages'] === 1, json_encode($counts));

$lines = digestLines(['partners' => 2, 'descriptions' => 0, 'abuse' => 0, 'messages' => 3]);
check('the mail names only the queues that have something in them',
    array_keys($lines) === ['partners', 'messages'], json_encode(array_keys($lines)));

$base = ['site_name' => 'Test Tracker', 'site_email' => 'ops@example.org', 'digest_last_at' => '0'] + $on;
$GLOBALS['sent_mail'] = [];

$r = digestTick($db, ['digest_enabled' => '0'] + $base, $now);
check('switched off, it does nothing at all', !$r['enabled'] && !$r['sent'] && $GLOBALS['sent_mail'] === []);

setSettings($db, ['digest_last_at' => '0']);
$r = digestTick($db, ['digest_enabled' => '1', 'digest_min' => '99'] + $base, $now);
check('under the threshold, nothing is sent', $r['skipped'] === 'below_threshold' && !$r['sent'], json_encode($r));
check('… and the clock is NOT stamped, so the next thing to arrive is reported at once',
    (string)(getSettings($db, true)['digest_last_at'] ?? '') === '0');

$r = digestTick($db, ['digest_enabled' => '1', 'digest_to' => 'not an address'] + $base, $now);
check('a destination that is not an address stops it, and says so', $r['skipped'] === 'no_address' && !$r['sent'], json_encode($r));

$GLOBALS['mail_works'] = false;
$r = digestTick($db, ['digest_enabled' => '1'] + $base, $now);
check('a mail that could not be sent is reported as such', $r['skipped'] === 'send_failed' && !$r['sent'], json_encode($r));
check('… and it does not stamp the clock either, so the next tick tries again',
    (string)(getSettings($db, true)['digest_last_at'] ?? '') === '0');

$GLOBALS['mail_works'] = true;
$GLOBALS['sent_mail'] = [];
$before = (int)$db->query("SELECT COUNT(*) FROM sent_emails")->fetchColumn();
$r = digestTick($db, ['digest_enabled' => '1'] + $base, $now);
check('with something waiting and somewhere to send it, it sends', $r['sent'] && $r['total'] === 4, json_encode($r));
check('… to the address that was configured', ($GLOBALS['sent_mail'][0]['to'] ?? '') === 'ops@example.org');
check('… with the site and the number in the subject',
    str_contains($GLOBALS['sent_mail'][0]['subject'] ?? '', 'Test Tracker')
    && str_contains($GLOBALS['sent_mail'][0]['subject'] ?? '', '4'), $GLOBALS['sent_mail'][0]['subject'] ?? '');
$plain = $GLOBALS['sent_mail'][0]['plain'] ?? '';
check('… and every waiting queue named in the body', substr_count($plain, '  * ') === 4, $plain);
check('it is logged where every other mail this site sends is logged',
    (int)$db->query("SELECT COUNT(*) FROM sent_emails")->fetchColumn() === $before + 1);
check('and the clock is stamped by the mail that actually went out',
    (int)(getSettings($db, true)['digest_last_at'] ?? 0) === $now);

$cfgNow = getSettings($db, true);
$r = digestTick($db, array_merge($cfgNow, $base, ['digest_enabled' => '1', 'digest_last_at' => $cfgNow['digest_last_at']]), $now + 60);
check('a minute later it is not due, and costs no counting', $r['skipped'] === 'not_due' && $r['counts'] === [], json_encode($r));
$r = digestTick($db, array_merge($cfgNow, $base, ['digest_enabled' => '1', 'digest_last_at' => $cfgNow['digest_last_at']]), $now + 25 * 3600);
check('a day later it is due again', $r['sent'], json_encode($r));

setSettings($db, ['digest_last_at' => '0']);
$db->exec("DELETE FROM sent_emails WHERE report_id = 0");
foreach (['whitelist', 'reports', 'message_reports', 'user_messages', 'message_threads'] as $t) {
    try { $db->exec("DELETE FROM `$t` WHERE 1"); } catch (\Throwable $e) {}
}

finish();
