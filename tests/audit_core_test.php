<?php
require_once __DIR__ . '/_lib.php';
ini_set('session.use_cookies', '0');
ini_set('session.cache_limiter', '');
@session_start();

$root = dirname(__DIR__);

function quietly(callable $fn) {
    set_error_handler(static function (int $no, string $msg) {
        return str_contains($msg, 'headers already sent') || str_contains($msg, 'Cannot modify header information');
    }, E_WARNING);
    try { return $fn(); } finally { restore_error_handler(); }
}

function forgetCurrentUser(): void {
    $GLOBALS['__current_user_loaded'] = false;
    $GLOBALS['__current_user_cache'] = null;
}

function clearSession(): void {
    $_SESSION = [];
}

$db = getDb(); $cfg = getSettings($db); ensureSchema($db, $cfg);
$cfg = getSettings($db, true);
$GLOBALS['cfg'] = $cfg;

check('schema knows when the other sessions stopped counting', schemaColumnExists($db, 'users', 'sessions_valid_from'));
check('… and when a timed ban runs out', schemaColumnExists($db, 'users', 'banned_until'));

$yesterday = date('Y-m-d H:i:s', time() - 86400);
$tomorrow  = date('Y-m-d H:i:s', time() + 86400);

check('an active account is active', userIsActive(['status' => 'active', 'banned_until' => null]));
check('… and stays active even with a stale date beside it — status decides first',
    userIsActive(['status' => 'active', 'banned_until' => $tomorrow]));
check('a ban with NO date is a ban, not an expired one',
    !userIsActive(['status' => 'banned', 'banned_until' => null]));
check('… and an empty string is not a date either',
    !userIsActive(['status' => 'banned', 'banned_until' => '']));
check('a ban whose date has passed is over, without waiting for the janitor',
    userIsActive(['status' => 'banned', 'banned_until' => $yesterday]));
check('a ban whose date is still ahead holds',
    !userIsActive(['status' => 'banned', 'banned_until' => $tomorrow]));
check('anything that is neither active nor banned is not active',
    !userIsActive(['status' => 'pending']) && !userIsActive(['status' => 'deleted', 'banned_until' => $yesterday])
    && !userIsActive([]));

$names = ['audadmin', 'audsess', 'audmod', 'audalice', 'audbob'];
$in = "'" . implode("','", $names) . "'";
$db->exec("DELETE FROM user_twofa WHERE user_id IN (SELECT id FROM users WHERE username IN ($in))");
$db->exec("DELETE FROM user_tokens WHERE user_id IN (SELECT id FROM users WHERE username IN ($in))");
$db->exec("DELETE FROM users WHERE username IN ($in)");
$db->exec("DELETE FROM user_groups WHERE slug = 'audpanel'");

$twofaFile   = $root . '/config/admin_2fa.json';
$twofaBackup = is_file($twofaFile) ? (string)file_get_contents($twofaFile) : null;

$ids = [];
foreach ($names as $u) {
    $r = userCreate($db, $cfg, $u, $u . '@example.org', 'SmokePass123!', '127.0.0.1');
    $ids[$u] = isset($r['user']) ? (int)$r['user']['id'] : 0;
}
check('five accounts to test with', count(array_filter($ids)) === 5, json_encode($ids));
$db->exec("UPDATE users SET email_verified = 1 WHERE username IN ('audadmin','audsess','audalice','audbob')");

$db->prepare("INSERT INTO user_groups (slug, name, description, color, priority, is_default, is_system, permissions)
              VALUES ('audpanel', 'Audit Panel', 'tests/audit_core_test.php', '', 400, 0, 0, ?)")
   ->execute([json_encode(['panel.access' => true, 'panel.users.edit' => true])]);
$panelGroup = userGroupBySlug($db, 'audpanel');
$adminGroup = userGroupBySlug($db, 'admin');
check('the fixture group and the admin group both exist', $panelGroup !== null && $adminGroup !== null);

try {
    userGrantGroup($db, $ids['audadmin'], (int)$adminGroup['id'], null, 'audit test', '', false);
    userGrantGroup($db, $ids['audmod'], (int)$panelGroup['id'], null, 'audit test', '', false);

    $uidA = $ids['audadmin'];
    $openPanel = static function (int $uid, int $t): void {
        $_SESSION = ['loggedin' => true, 'admin_via_user' => $uid, 'login_time' => $t, 'last_activity' => $t];
    };
    $t0 = time();
    $db->prepare("UPDATE users SET sessions_valid_from = 0 WHERE id = ?")->execute([$uidA]);
    $openPanel($uidA, $t0);
    check('a panel session opened through an admin-group account is valid', adminSessionValid($cfg) === true);
    check('… and is still holding its keys afterwards',
        !empty($_SESSION['loggedin']) && (int)$_SESSION['admin_via_user'] === $uidA);

    $db->prepare("UPDATE users SET sessions_valid_from = ? WHERE id = ?")->execute([$t0, $uidA]);
    $openPanel($uidA, $t0);
    check('a stamp equal to the panel login instant keeps it — that session IS the survivor',
        adminSessionValid($cfg) === true);

    $db->prepare("UPDATE users SET sessions_valid_from = ? WHERE id = ?")->execute([$t0 + 10, $uidA]);
    $openPanel($uidA, $t0);
    check('a stamp NEWER than the panel login closes the panel', adminSessionValid($cfg) === false);
    check('… and the panel keys are gone, not merely reported as invalid',
        !isset($_SESSION['admin_via_user']) && !isset($_SESSION['loggedin'])
        && !isset($_SESSION['login_time']) && !isset($_SESSION['last_activity']),
        json_encode(array_keys($_SESSION)));

    $db->prepare("UPDATE users SET sessions_valid_from = 0, status = 'banned', banned_until = NULL WHERE id = ?")->execute([$uidA]);
    $openPanel($uidA, $t0);
    check('a ban closes it on the next panel request', adminSessionValid($cfg) === false);
    $db->prepare("UPDATE users SET banned_until = NOW() - INTERVAL 1 DAY WHERE id = ?")->execute([$uidA]);
    $openPanel($uidA, $t0);
    check('a ban that ran out does not close it, whatever the column still says',
        adminSessionValid($cfg) === true,
        (string)$db->query("SELECT CONCAT(status, ' / ', IFNULL(banned_until, 'NULL')) FROM users WHERE id = $uidA")->fetchColumn());
    $db->prepare("UPDATE users SET status = 'active', banned_until = NULL WHERE id = ?")->execute([$uidA]);

    $uidS = $ids['audsess'];
    unset($_COOKIE[USER_REMEMBER_COOKIE]);
    $db->prepare("UPDATE users SET sessions_valid_from = ? WHERE id = ?")->execute([$t0 + 10, $uidS]);
    $_SESSION = ['user_id' => $uidS, 'user_login_time' => $t0,
                 'loggedin' => true, 'admin_via_user' => $uidS, 'login_time' => $t0, 'last_activity' => $t0];
    forgetCurrentUser();
    check('a session older than the stamp is over', currentUser($db) === null);
    check('… the account keys are gone',
        !isset($_SESSION['user_id']) && !isset($_SESSION['user_login_time']));
    check('… and so is the panel session that rode in on that very account',
        !isset($_SESSION['admin_via_user']) && !isset($_SESSION['loggedin'])
        && !isset($_SESSION['login_time']) && !isset($_SESSION['last_activity']),
        json_encode(array_keys($_SESSION)));

    $db->prepare("UPDATE users SET sessions_valid_from = 0, status = 'banned', banned_until = NOW() - INTERVAL 1 DAY WHERE id = ?")->execute([$uidS]);
    $_SESSION = ['user_id' => $uidS, 'user_login_time' => $t0];
    forgetCurrentUser();
    $still = currentUser($db);
    check('a member whose ban ran out keeps the session they just opened',
        $still !== null && (int)$still['id'] === $uidS,
        (string)$db->query("SELECT CONCAT(status, ' / ', IFNULL(banned_until, 'NULL')) FROM users WHERE id = $uidS")->fetchColumn());
    $db->prepare("UPDATE users SET status = 'active', banned_until = NULL WHERE id = ?")->execute([$uidS]);

    $db->prepare("UPDATE users SET sessions_valid_from = ? WHERE id = ?")->execute([$t0 + 10, $uidS]);
    $_SESSION = ['user_id' => $uidS, 'user_login_time' => $t0,
                 'loggedin' => true, 'admin_via_user' => $ids['audadmin'], 'login_time' => $t0, 'last_activity' => $t0];
    forgetCurrentUser();
    check('a panel session belonging to another account is left alone',
        currentUser($db) === null && !empty($_SESSION['loggedin'])
        && (int)$_SESSION['admin_via_user'] === $ids['audadmin'], json_encode(array_keys($_SESSION)));

    $db->prepare("UPDATE users SET sessions_valid_from = 0 WHERE id = ?")->execute([$uidS]);
    $db->prepare("DELETE FROM user_tokens WHERE user_id = ?")->execute([$uidS]);
    $mine  = bin2hex(random_bytes(32));
    $keep  = hash('sha256', $mine);
    $db->prepare("INSERT INTO user_tokens (user_id, type, token_hash, expires_at, ip, ua)
                  VALUES (?, 'remember', ?, NOW() + INTERVAL 30 DAY, '203.0.113.9', 'this browser')")
       ->execute([$uidS, $keep]);
    $db->prepare("INSERT INTO user_tokens (user_id, type, token_hash, expires_at, ip, ua)
                  VALUES (?, 'remember', ?, NOW() + INTERVAL 30 DAY, '198.51.100.9', 'the other one')")
       ->execute([$uidS, hash('sha256', bin2hex(random_bytes(32)))]);
    $deadline = (int)$db->query("SELECT UNIX_TIMESTAMP(expires_at) FROM user_tokens WHERE token_hash = '$keep'")->fetchColumn();

    $_COOKIE[USER_REMEMBER_COOKIE] = $uidS . '.' . $mine;
    $_SESSION = ['user_id' => $uidS, 'user_login_time' => $t0 - 600,
                 'loggedin' => true, 'admin_via_user' => $uidS, 'login_time' => $t0 - 600, 'last_activity' => $t0];
    $gone = quietly(static fn() => userSignOutOthers($db, $uidS, true));
    check('the other device is signed out', $gone === 1, (string)$gone);

    $rows = $db->query("SELECT token_hash, used_at, UNIX_TIMESTAMP(expires_at) AS exp
                          FROM user_tokens WHERE user_id = $uidS AND type = 'remember' ORDER BY id")
               ->fetchAll(PDO::FETCH_ASSOC);
    $old  = array_values(array_filter($rows, static fn($r) => $r['token_hash'] === $keep));
    $new  = array_values(array_filter($rows, static fn($r) => $r['token_hash'] !== $keep));
    check('the cookie this browser holds is spent, not left live',
        count($old) === 1 && $old[0]['used_at'] !== null, json_encode($rows));
    check('… and a fresh one was issued in its place', count($new) === 1 && $new[0]['used_at'] === null,
        json_encode(array_column($rows, 'token_hash')));
    check('… carrying the same deadline the original had',
        count($new) === 1 && (int)$new[0]['exp'] === $deadline,
        json_encode([(int)($new[0]['exp'] ?? 0), $deadline]));
    check('this session survives its own sweep',
        (int)$_SESSION['user_login_time'] >= $t0 && abs((int)$_SESSION['user_login_time'] - time()) < 5,
        (string)($_SESSION['user_login_time'] ?? 0));
    check('… and so does the panel session riding on the same account',
        (int)$_SESSION['login_time'] === (int)$_SESSION['user_login_time'],
        json_encode([$_SESSION['login_time'] ?? 0, $_SESSION['user_login_time'] ?? 0]));
    $stamp = (int)$db->query("SELECT sessions_valid_from FROM users WHERE id = $uidS")->fetchColumn();
    check('the account carries that instant too', $stamp === (int)$_SESSION['user_login_time'],
        json_encode([$stamp, $_SESSION['user_login_time'] ?? 0]));

    unset($_COOKIE[USER_REMEMBER_COOKIE]);
    clearSession();

    $uidM = $ids['audmod'];
    $GLOBALS['cfg'] = array_merge($cfg, ['users_enabled' => '1', 'users_require_email_verify' => '1']);
    check('an UNVERIFIED account in a panel group holds no panel access',
        userHasPanelAccess($db, $uidM) === false);
    $db->prepare("UPDATE users SET email_verified = 1 WHERE id = ?")->execute([$uidM]);
    userPermissionsForget($uidM);
    check('… and holds it once the address is confirmed', userHasPanelAccess($db, $uidM) === true);
    $db->prepare("UPDATE users SET email_verified = 0 WHERE id = ?")->execute([$uidM]);
    userPermissionsForget($uidM);
    $GLOBALS['cfg'] = array_merge($cfg, ['users_enabled' => '1', 'users_require_email_verify' => '0']);
    check('… and on a site that does not ask for verification, the group alone is enough',
        userHasPanelAccess($db, $uidM) === true);
    $db->prepare("UPDATE users SET email_verified = 1 WHERE id = ?")->execute([$uidM]);
    userPermissionsForget($uidM);
    $GLOBALS['cfg'] = array_merge($cfg, ['users_enabled' => '1', 'users_require_email_verify' => '1']);

    @unlink($twofaFile);
    $modUser = userFindById($db, $uidM);
    check('the panel has no second factor of its own to begin with', twofaEnabled() === false);

    clearSession();
    $why = userMaybeOpenPanelSession($db, $modUser);
    check('with the panel TOTP off, an account that may open the panel gets a panel session',
        !empty($_SESSION['loggedin']) && (int)($_SESSION['admin_via_user'] ?? 0) === $uidM
        && $why === '', json_encode([$why, array_keys($_SESSION)]));

    file_put_contents($twofaFile, json_encode([
        'enabled' => true, 'secret' => twofaBase32Encode(random_bytes(20)), 'recovery' => [],
        'last_step' => 0, 'confirmed_at' => time(), 'pending' => null,
    ]));
    check('the panel TOTP is on for the next two checks', twofaEnabled() === true);

    clearSession();
    $GLOBALS['cfg']['user_2fa_enabled'] = '1';
    $why = userMaybeOpenPanelSession($db, $modUser);
    check('with it on, an account with no factor of its own is told to arm one — and gets no panel',
        $why === 'twofa' && empty($_SESSION['loggedin'])
        && !isset($_SESSION['admin_via_user']), json_encode([$why, array_keys($_SESSION)]));

    $setup = user2faBeginSetup($db, array_merge($cfg, ['site_name' => 'Test Tracker']), $modUser);
    $armed = user2faConfirmSetup($db, $uidM, twofaCodeAt((string)$setup['secret'], time()));
    check('the account arms a factor of its own', ($armed['ok'] ?? false) === true && user2faEnabled($db, $uidM),
        json_encode($armed['error'] ?? ''));
    clearSession();
    $why = userMaybeOpenPanelSession($db, $modUser);
    check('… and an armed member factor opens the panel with the panel TOTP still on',
        !empty($_SESSION['loggedin']) && (int)($_SESSION['admin_via_user'] ?? 0) === $uidM
        && $why === '', json_encode([$why, array_keys($_SESSION)]));
    user2faDisable($db, $uidM);
    @unlink($twofaFile);
    clearSession();

    $a = $ids['audalice']; $b = $ids['audbob'];
    $thread = pmThreadFor($db, $a, $b);
    check('the two have a thread', $thread !== null);
    $tid = (int)$thread['id'];
    $db->prepare("INSERT INTO user_messages (thread_id, sender_id, body, body_format) VALUES (?, ?, 'one line', 'bbcode')")
       ->execute([$tid, $b]);
    $db->prepare("UPDATE message_threads SET last_message_at = NOW() WHERE id = ?")->execute([$tid]);

    check('a waiting message is counted', pmUnreadCount($db, $a) === 1, (string)pmUnreadCount($db, $a));
    check('… and the inbox has a moment to compare against', pmInboxStamp($db, $a) !== '');
    $db->prepare("UPDATE users SET status = 'banned', banned_until = NULL WHERE id = ?")->execute([$b]);
    check('a banned counterpart stays a number, and a row to clear it with', pmUnreadCount($db, $a) === 1 && pmInboxStamp($db, $a) !== ''
        && array_map(fn($r) => [(int)$r['other_id'], (int)$r['unread'], $r['other_status']], pmListThreads($db, $a, 'inbox')) === [[$b, 1, 'banned']], (string)pmUnreadCount($db, $a));
    $db->prepare("UPDATE users SET status = 'active', banned_until = NULL WHERE id = ?")->execute([$b]);
} finally {
    clearSession();
    unset($_COOKIE[USER_REMEMBER_COOKIE]);
    $idList = implode(',', array_map('intval', array_filter($ids))) ?: '0';
    $db->exec("DELETE FROM user_messages WHERE thread_id IN (SELECT id FROM message_threads WHERE u_low IN ($idList) OR u_high IN ($idList))");
    $db->exec("DELETE FROM message_threads WHERE u_low IN ($idList) OR u_high IN ($idList)");
    $db->exec("DELETE FROM user_twofa WHERE user_id IN ($idList)");
    $db->exec("DELETE FROM user_tokens WHERE user_id IN ($idList)");
    $db->exec("DELETE FROM user_notifications WHERE user_id IN ($idList)");
    $db->exec("DELETE FROM user_group_members WHERE user_id IN ($idList)");
    $db->exec("DELETE FROM users WHERE id IN ($idList)");
    $db->exec("DELETE FROM user_groups WHERE slug = 'audpanel'");
    if ($twofaBackup !== null) file_put_contents($twofaFile, $twofaBackup); else @unlink($twofaFile);
}

quietly(static fn() => session_destroy());

finish();
