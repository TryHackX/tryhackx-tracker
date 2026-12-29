<?php
require_once __DIR__ . '/_lib.php';

function sendEmail(string $to, string $subject, string $plainText, string $htmlBody, array $cfg, string $unsubscribeUrl = ''): bool {
    $GLOBALS['SST_SENT'][] = $to;
    $GLOBALS['SST_LAST'] = [$plainText, $htmlBody];
    $f = $GLOBALS['SST_SEND'] ?? null;
    return is_callable($f) ? (bool)$f($to) : true;
}
function buildEmailHtml(array $o, array $cfg): string { return (string)$o['body']; }
function buildEmailHtmlBare(string $subject, string $inner, array $cfg, string $unsubUrl, ?string $lang = null): string { return $inner; }
function mailFooterText(array $cfg, ?string $lang, string $unsubUrl): string { return ''; }

$J = fn($v) => json_encode($v, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

$db = getDb(); $cfg = getSettings($db); ensureSchema($db, $cfg); $cfg = getSettings($db, true);
$GLOBALS['db'] = $db; $GLOBALS['cfg'] = $cfg;
langInit([], 'en');

$stateFiles = [netlimitStateFile(), whitelistStateFile(), blacklistChangesFile()];
$saved = [];
foreach ($stateFiles as $f) $saved[$f] = is_file($f) ? (string)file_get_contents($f) : null;
$tmpDir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'sst_' . getmypid() . '_' . bin2hex(random_bytes(3));
@mkdir($tmpDir, 0777, true);
$putBack = function () use ($saved, $tmpDir, $db): void {
    if ($db->inTransaction()) $db->rollBack();
    foreach ($saved as $f => $body) { if ($body === null) @unlink($f); else file_put_contents($f, $body); }
    foreach ((array)glob($tmpDir . DIRECTORY_SEPARATOR . '*') as $x) @unlink($x);
    @rmdir($tmpDir);
};
register_shutdown_function($putBack);
$row = function (string $sql, array $args = []) use ($db): ?array {
    $st = $db->prepare($sql);
    $st->execute($args);
    $r = $st->fetch(PDO::FETCH_ASSOC);
    return $r ?: null;
};

$db->beginTransaction();
try {
    $db->exec("UPDATE mail_queue SET next_attempt_at = NOW() + INTERVAL 1 DAY WHERE status = 'queued'");
    $batch = 'sst' . bin2hex(random_bytes(6));
    $member = function (string $to) use ($db): int {
        $db->prepare("INSERT INTO users (username, email, email_verified, pass_hash) VALUES (?, ?, 1, '')")->execute([strstr($to, '@', true) . '_sst', $to]);
        return (int)$db->lastInsertId();
    };
    $ins = $db->prepare("INSERT INTO mail_queue (batch_id, user_id, email, subject, body, format, status, next_attempt_at)
                         VALUES (?, ?, ?, 'SST subject', 'SST body', 'plain', ?, NOW() + INTERVAL ? SECOND)");
    foreach ([['a@sst.example', 'queued', -60], ['b@sst.example', 'queued', -50], ['c@sst.example', 'queued', -40],
              ['later@sst.example', 'queued', 3600], ['claimed@sst.example', 'sending', -70]] as [$to, $status, $at]) {
        $ins->execute([$batch, $member($to), $to, $status, $at]);
    }
    $state = function (string $to) use ($row, $batch): array {
        return $row("SELECT status, attempts, last_error, TIMESTAMPDIFF(SECOND, NOW(), next_attempt_at) AS wait FROM mail_queue WHERE batch_id = ? AND email = ?", [$batch, $to]) ?? [];
    };
    $cfgB = array_merge($cfg, ['bulk_mail_enabled' => '1', 'bulk_mail_per_minute' => '2', 'bulk_mail_max_attempts' => '2', 'hmac_secret' => 'sst-secret']);
    $GLOBALS['SST_SENT'] = [];
    $r0 = bulkTick($db, array_merge($cfgB, ['bulk_mail_enabled' => '0']));
    check('bulk mail switched off: the tick sends nothing', $r0['sent'] === 0 && $GLOBALS['SST_SENT'] === [], $J($r0));
    $GLOBALS['SST_SENT'] = [];
    $r1 = bulkTick($db, $cfgB);
    check('on, two per tick: the first two due rows go, in the order they were queued', $r1['sent'] === 2 && $GLOBALS['SST_SENT'] === ['a@sst.example', 'b@sst.example'],
          $J([$r1, $GLOBALS['SST_SENT']]));
    check('… and are marked sent', ($state('a@sst.example')['status'] ?? '') === 'sent' && ($state('b@sst.example')['status'] ?? '') === 'sent');
    check('… the third waits for the next tick, a row not due yet is not touched', ($state('c@sst.example')['status'] ?? '') === 'queued'
          && ($state('later@sst.example')['status'] ?? '') === 'queued' && (int)($state('later@sst.example')['attempts'] ?? -1) === 0);
    check('… and a row another janitor has already claimed is never sent twice', !in_array('claimed@sst.example', $GLOBALS['SST_SENT'], true)
          && ($state('claimed@sst.example')['status'] ?? '') === 'sending');
    $GLOBALS['SST_SEND'] = fn($to) => false;
    $GLOBALS['SST_SENT'] = [];
    $r2 = bulkTick($db, $cfgB);
    $c = $state('c@sst.example');
    check('a mail the mailer refuses is tried again later, not at once: queued, one attempt, a wait of two minutes, the reason kept',
          $r2['failed'] === 0 && ($c['status'] ?? '') === 'queued' && (int)($c['attempts'] ?? 0) === 1 && (int)($c['wait'] ?? 0) > 100
          && ($c['last_error'] ?? '') !== '', $J([$r2, $c]));
    $db->prepare("UPDATE mail_queue SET next_attempt_at = NOW() - INTERVAL 1 SECOND WHERE batch_id = ? AND email = 'c@sst.example'")->execute([$batch]);
    $r3 = bulkTick($db, $cfgB);
    $c = $state('c@sst.example');
    check('… and at the most attempts it is given up — failed, with its reason — not retried for ever',
          $r3['failed'] === 1 && ($c['status'] ?? '') === 'failed' && (int)($c['attempts'] ?? 0) === 2 && ($c['last_error'] ?? '') !== '', $J([$r3, $c]));
    unset($GLOBALS['SST_SEND']);

    foreach ([['d@sst.example', 'queued', -30], ['e@sst.example', 'queued', -20]] as [$to, $status, $at]) $ins->execute([$batch, $member($to), $to, $status, $at]);
    $sentToday = (int)$db->query("SELECT COUNT(*) FROM mail_queue WHERE status = 'sent' AND sent_at >= CURDATE()")->fetchColumn();
    $cfgCap = array_merge($cfgB, ['bulk_mail_per_minute' => '5', 'bulk_mail_daily_cap' => (string)($sentToday + 1)]);
    $GLOBALS['SST_SENT'] = [];
    $rc1 = bulkTick($db, $cfgCap);
    check('a daily cap with one place left: the tick sends ONE, though five are allowed a minute and two are due', $rc1['sent'] === 1 && count($GLOBALS['SST_SENT']) === 1 && empty($rc1['capped']), $J([$rc1, $GLOBALS['SST_SENT']]));
    $GLOBALS['SST_SENT'] = [];
    $rc2 = bulkTick($db, $cfgCap);
    check('… at the cap it sends nothing, says so, and what waits still counts as left', $rc2['sent'] === 0 && $GLOBALS['SST_SENT'] === [] && !empty($rc2['capped']) && $rc2['left'] >= 1, $J($rc2));
    $GLOBALS['SST_SENT'] = [];
    $rc3 = bulkTick($db, array_merge($cfgCap, ['bulk_mail_daily_cap' => '0']));
    check('… 0 is no cap: the next tick sends what is due', $rc3['sent'] >= 1 && empty($rc3['capped']), $J($rc3));
    $db->exec("UPDATE mail_queue SET status = 'sent' WHERE batch_id = '$batch' AND status = 'queued'");
    $db->prepare("INSERT INTO mail_queue (batch_id, user_id, email, subject, body, format, frame, status, next_attempt_at)
                  VALUES (?, ?, 'html@sst.example', 'SST html', ?, 'html', 'none', 'queued', NOW() - INTERVAL 5 SECOND)")
       ->execute([$batch, $member('html@sst.example'), '<p>Hello <a href="https://x.example/y">there</a></p><script>alert(1)</script>']);
    $GLOBALS['SST_SENT'] = [];
    $rh = bulkTick($db, $cfgB);
    check('an HTML row is sent with a text half made from its cleaned HTML and an HTML half without the script', $rh['sent'] === 1 && $GLOBALS['SST_SENT'] === ['html@sst.example']
          && str_contains((string)($GLOBALS['SST_LAST'][0] ?? ''), 'Hello there (https://x.example/y)') && !str_contains((string)($GLOBALS['SST_LAST'][0] ?? ''), '<')
          && !str_contains((string)($GLOBALS['SST_LAST'][1] ?? ''), 'script') && str_contains((string)($GLOBALS['SST_LAST'][1] ?? ''), '<a href="https://x.example/y"'), $J([$rh, $GLOBALS['SST_LAST'] ?? null]));
} finally {
    if ($db->inTransaction()) $db->rollBack();
}
check('… and the queue is as it was (the run was a transaction)', !$row("SELECT id FROM mail_queue WHERE batch_id = ?", [$batch]));

$stub = $tmpDir . DIRECTORY_SEPARATOR . 'mode_stub.php';
file_put_contents($stub, '<?php
$d = __DIR__;
file_put_contents($d . "/calls.log", ($argv[1] ?? "") . "\n", FILE_APPEND);
$c = is_file($d . "/ctl.json") ? (json_decode((string)file_get_contents($d . "/ctl.json"), true) ?: []) : [];
echo isset($c["out"]) ? $c["out"] : ($argv[1] ?? ""), "\n";
exit((int)($c["rc"] ?? 0));
');
$stubPath = str_replace('\\', '/', (string)realpath($stub));
$stubPath = preg_replace('#^[A-Za-z]:#', '', $stubPath);
$cmd = 'php ' . $stubPath;
$probeOut = []; $probeRc = null;
@exec('php -r "echo 1;" 2>&1', $probeOut, $probeRc);
if (!rootHelperCommandOk($cmd) || !trackerExecAvailable() || $probeRc !== 0) {
    skip('scheduleSwitchTo() against a stub helper', 'the stub\'s command is not one the switch accepts here, or exec()/php is unavailable: ' . $cmd);
} else {
    $ctl = fn(?array $c) => $c === null ? @unlink($tmpDir . '/ctl.json') : file_put_contents($tmpDir . '/ctl.json', json_encode($c));
    $calls = fn(): array => array_values(array_filter(explode("\n", (string)@file_get_contents($tmpDir . '/calls.log'))));
    $bl = $tmpDir . DIRECTORY_SEPARATOR . 'blacklist';
    file_put_contents($bl, '');
    $mode = fn(): string => (string)($row("SELECT `value` FROM settings WHERE `key` = 'tracker_mode'")['value'] ?? '');
    $fresh = fn() => ['ok' => true, 'changed' => false, 'from' => null, 'to' => null, 'error' => null, 'output' => '', 'notes' => [], 'skipped' => null];
    $modeBefore = $mode();
    $cfgModeBefore = $cfg['tracker_mode'] ?? null;
    $db->beginTransaction();
    try {
        setSetting($db, 'tracker_mode', 'blacklist');
        $db->exec("INSERT INTO whitelist (info_hash, source, ip, ip_bucket) VALUES ('" . str_repeat('cd', 20) . "', 'admin', '', '')");
        $cfgS = array_merge($cfg, ['tracker_mode' => 'blacklist', 'tracker_mode_switch_cmd' => $cmd, 'whitelist_path' => $tmpDir . DIRECTORY_SEPARATOR . 'whitelist',
                                   'blacklist_path' => $bl, 'opentracker_service_name' => '', 'opentracker_auto_reload' => '0']);
        $ctl(null);
        $out = $fresh();
        $ok = scheduleSwitchTo($db, $cfgS, 'whitelist', $out);
        check('to the whitelist: the helper is asked for "white", the setting flips, the caller\'s $cfg too',
              $ok === true && $out['changed'] === true && $calls() === ['white'] && $mode() === 'whitelist' && $cfgS['tracker_mode'] === 'whitelist', $J([$out, $calls()]));
        check('… and the file the restarted tracker will load was written first', is_file($cfgS['whitelist_path']));
        $ctl(['rc' => 3, 'out' => 'boom: the unit did not start']);
        $out = $fresh();
        $ok = scheduleSwitchTo($db, $cfgS, 'blacklist', $out);
        check('a helper that fails (exit 3): false, the reason with its code and its words, and the mode stays as it was',
              $ok === false && $out['ok'] === false && str_contains((string)$out['error'], '3') && str_contains((string)$out['error'], 'boom')
              && $mode() === 'whitelist' && $cfgS['tracker_mode'] === 'whitelist', $J($out));
        $ctl(['rc' => 0, 'out' => 'white']);
        $out = $fresh();
        $ok = scheduleSwitchTo($db, $cfgS, 'blacklist', $out);
        check('a helper that answers the other mode: false, said, and the mode stays — the setting never claims what is not running',
              $ok === false && str_contains((string)$out['error'], 'white') && $mode() === 'whitelist', $J($out));
        $ban = substr(hash('sha1', 'state-switch-test-ban'), 0, 40);
        $db->prepare("INSERT INTO banned_hashes (info_hash, reason, source) VALUES (?, 'state_switch_test', 'admin')")->execute([$ban]);
        $ctl(null);
        $out = $fresh();
        $ok = scheduleSwitchTo($db, $cfgS, 'blacklist', $out);
        check('to the blacklist: the bans are written into the blacklist file before the switch, and the mode flips',
              $ok === true && str_contains((string)@file_get_contents($bl), $ban) && $mode() === 'blacklist', $J([$out, $calls()]));
        $asked = $calls();
        check('… having asked the helper for "black"', ($asked[count($asked) - 1] ?? '') === 'black', $J($asked));
        check('… and the running process\'s own settings follow the switch too ($GLOBALS[\'cfg\'])', ($GLOBALS['cfg']['tracker_mode'] ?? null) === 'blacklist');

        $try = static function (string $to, array $with) use ($db, $cfgS, $fresh, $calls): array {
            $c = array_merge($cfgS, ['tracker_mode' => $to === 'whitelist' ? 'blacklist' : 'whitelist'], $with);
            setSetting($db, 'tracker_mode', $c['tracker_mode']);
            $before = count($calls());
            $out = $fresh();
            $ok = scheduleSwitchTo($db, $c, $to, $out);
            return [$ok, count($calls()) - $before, $c['tracker_mode'], (string)$out['error'], whitelistStateRead()['schedule_last_result'] ?? null];
        };
        $nowhere = $tmpDir . DIRECTORY_SEPARATOR . 'no-such-folder' . DIRECTORY_SEPARATOR . 'list';
        [$ok, $asked, $is, $why, $card] = $try('blacklist', ['blacklist_path' => $nowhere]);
        check('bans that cannot be written to the blacklist file keep the tracker in whitelist mode, and the card says why',
              $ok === false && $asked === 0 && $is === 'whitelist' && $mode() === 'whitelist' && $card === 'failed' && str_contains($why, 'no-such-folder'), $J([$ok, $asked, $is, $why, $card]));
        [$ok] = $try('blacklist', ['blacklist_path' => '']);
        check('… so does a path that nobody has set', $ok === false && $mode() === 'whitelist');
        $db->exec('DELETE FROM banned_hashes');
        [$ok, $asked] = $try('blacklist', ['blacklist_path' => $nowhere]);
        check('… with nothing banned there is nothing to lose, and it switches', $ok === true && $asked === 1 && $mode() === 'blacklist');
        [$ok, $asked, , $why] = $try('whitelist', ['blacklist_path' => $tmpDir]);
        check('a blacklist file that cannot be read keeps the tracker in open mode', $ok === false && $asked === 0 && $mode() === 'blacklist' && str_contains($why, 'cannot be read'), $why);
        [$ok, $asked] = $try('whitelist', ['whitelist_path' => $nowhere]);
        check('… and so does a whitelist that was never written', $ok === false && $asked === 0 && $mode() === 'blacklist');
        $wlOld = $tmpDir . DIRECTORY_SEPARATOR . 'old-list';
        file_put_contents($wlOld, str_repeat('ab', 20) . "\n");
        @mkdir($wlOld . '.tmp.' . getmypid());
        [$ok, , , $why] = $try('whitelist', ['whitelist_path' => $wlOld]);
        check('one written before will do when it cannot be written anew', $ok === true && $mode() === 'whitelist', $why);
        $db->exec("INSERT INTO whitelist (info_hash, banned) VALUES ('" . str_repeat('ab', 20) . "', 1)");
        $db->exec("INSERT INTO banned_hashes (info_hash, source, created_at) VALUES ('" . str_repeat('ab', 20) . "', 'admin', NOW() + INTERVAL 1 MINUTE)");
        [$ok, $asked] = $try('whitelist', ['whitelist_path' => $wlOld]);
        check('… unless something on it was blocked since', $ok === false && $asked === 0 && $mode() === 'blacklist');
        @rmdir($wlOld . '.tmp.' . getmypid());

        $open = $tmpDir . DIRECTORY_SEPARATOR . 'open-list';
        [$a, $b, $c] = [str_repeat('1a', 20), str_repeat('2b', 20), str_repeat('3c', 20)];
        file_put_contents($open, $a);
        $db->exec('DELETE FROM banned_hashes');
        $db->exec("INSERT INTO banned_hashes (info_hash) VALUES ('$b'), ('$c')");
        $sync = scheduleSyncBansToBlacklist($db, ['blacklist_path' => $open]);
        check('a hash is never glued to the line before it', $sync['ok'] && $sync['added'] === 2 && file($open, FILE_IGNORE_NEW_LINES) === [$a, $b, $c], $J([$sync, file_get_contents($open)]));
        @unlink($open);
        check('… and a new file does not begin with an empty line', appendHashLines($open, [$a]) && file_get_contents($open) === "$a\n");
        check('… a file that cannot be opened says so', !appendHashLines($nowhere, [$a]));
    } finally {
        if ($db->inTransaction()) $db->rollBack();
        if ($cfgModeBefore === null) unset($cfg['tracker_mode']); else $cfg['tracker_mode'] = $cfgModeBefore;
    }
    check('… and the mode is back where it was (the run was a transaction)', $mode() === $modeBefore, $mode() . ' / ' . $modeBefore);
}

$putBack();
$same = true;
foreach ($saved as $f => $body) $same = $same && ($body === null ? !is_file($f) : (string)file_get_contents($f) === $body);
check('the state files are back exactly as they were', $same);

finish();
