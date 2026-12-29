<?php
require_once __DIR__ . '/_lib.php';
require_once dirname(__DIR__) . '/includes/schema/steps.php';

$db = getDb(); $cfg = getSettings($db); ensureSchema($db, $cfg);
$cfg = getSettings($db, true);

$NAMES = ['deltest_a', 'deltest_b', 'deltest_c', 'deltest_live'];
$mk = static fn(string $tag) => substr(hash('sha1', 'account-delete-test-' . $tag), 0, 40);
$H1 = $mk('voted'); $H2 = $mk('orphan-voted');
$cleanup = function () use ($db, $cfg, $NAMES, $H1, $H2) {
    $st = $db->prepare("SELECT id FROM users WHERE username = ?");
    foreach ($NAMES as $nm) { $st->execute([$nm]); if ($id = (int)$st->fetchColumn()) userDeleteCascade($db, $id, $cfg); }
    foreach ([$H1, $H2] as $h) {
        $db->prepare("DELETE FROM hash_votes WHERE info_hash = ?")->execute([$h]);
        $db->prepare("DELETE FROM whitelist WHERE info_hash = ?")->execute([$h]);
    }
    $db->exec("DELETE FROM mail_queue WHERE batch_id = 'deltest0000test0'");
    $db->exec("DELETE FROM user_twofa WHERE secret = 'DELTESTDELTESTDE'");
    $db->exec("DELETE FROM message_typing WHERE thread_id = 4294967000");
};
$cleanup();

$KEEP = [
    'audit_log'         => 'a record of what happened',
    'user_group_orders' => 'a partner shop\'s ledger and its replay guard: an order id must never grant twice',
    'shouts.edited_by'  => '"edited by a moderator" on somebody else\'s line, compared by number, for as long as the room keeps a line',
];
$ACCOUNT_COLS = ['user_id', 'sender_id', 'reporter_id', 'reported_user_id', 'author_id', 'author_user_id', 'submitter_id', 'content_user_id',
                 'friend_id', 'blocked_id', 'blocked_by', 'by_id', 'revoked_by_id', 'edited_by', 'approved_by', 'deleted_by', 'pinned_by', 'uploaded_by',
                 'added_by', 'created_by', 'decided_by', 'actor_id', 'u_low', 'u_high', 'voter_key'];
$in = implode(',', array_fill(0, count($ACCOUNT_COLS), '?'));
$cols = $db->prepare("SELECT TABLE_NAME, COLUMN_NAME FROM information_schema.COLUMNS
                       WHERE TABLE_SCHEMA = DATABASE() AND COLUMN_NAME IN ($in) AND TABLE_NAME NOT LIKE 'audit_scratch%'
                       ORDER BY TABLE_NAME, COLUMN_NAME");
$cols->execute($ACCOUNT_COLS);
$accountCols = $cols->fetchAll(PDO::FETCH_NUM);
$orphansBefore = [];
foreach ($accountCols as [$table, $col]) {
    if (isset($KEEP[$table]) || isset($KEEP["$table.$col"])) continue;
    $q = $col === 'voter_key'
        ? "SELECT voter_key, COUNT(*) FROM `$table` WHERE voter_type = 'user' AND CAST(voter_key AS UNSIGNED) NOT IN (SELECT id FROM users) GROUP BY voter_key"
        : "SELECT `$col`, COUNT(*) FROM `$table` WHERE `$col` IS NOT NULL AND `$col` NOT IN (SELECT id FROM users) GROUP BY `$col`";
    foreach ($db->query($q)->fetchAll(PDO::FETCH_NUM) as [$v, $c]) $orphansBefore["$table.$col"][(string)$v] = (int)$c;
}

$mkUser = function (string $name) use ($db, $cfg): int {
    $r = userCreate($db, $cfg, $name, $name . '@example.org', 'DelPass123!', '127.0.0.1');
    return (int)($r['user']['id'] ?? 0);
};
$A = $mkUser('deltest_a'); $B = $mkUser('deltest_b'); $C = $mkUser('deltest_c');
check('three fresh accounts', $A > 0 && $B > 0 && $C > 0, "$A $B $C");
$heldBefore = [];
foreach ($orphansBefore as $k => $byId) if (!empty($byId[(string)$A])) $heldBefore[$k] = $byId[(string)$A];

$db->prepare("INSERT INTO user_twofa (user_id, secret, enabled, recovery) VALUES (?, 'DELTESTDELTESTDE', 1, '[]')")->execute([$A]);
$db->prepare("INSERT INTO message_threads (u_low, u_high) VALUES (?, ?)")->execute([min($A, $B), max($A, $B)]);
$thread = (int)$db->lastInsertId();
$db->prepare("INSERT INTO message_typing (thread_id, user_id, until) VALUES (?, ?, NOW() + INTERVAL 1 MINUTE), (?, ?, NOW() + INTERVAL 1 MINUTE)")
   ->execute([$thread, $A, $thread, $B]);
$db->prepare("INSERT INTO mail_queue (batch_id, user_id, email, subject, body) VALUES ('deltest0000test0', ?, 'deltest_a@example.org', 's', 'b')")
   ->execute([$A]);
$mailId = (int)$db->lastInsertId();
$db->prepare("INSERT INTO whitelist (info_hash, name, source, banned) VALUES (?, 'Delete test', 'admin', 0)")->execute([$H1]);
$vote = $db->prepare("INSERT INTO hash_votes (info_hash, voter_type, voter_key, vote, weight) VALUES (?, 'user', ?, ?, 100)");
$vote->execute([$H1, (string)$A, 1]);
$vote->execute([$H1, (string)$C, -1]);
repRecount($db, $H1, $cfg);
$tot = fn(string $h) => $db->query("SELECT votes_up, votes_down, votes_count FROM whitelist WHERE info_hash = " . $db->quote($h))->fetch(PDO::FETCH_ASSOC);
check('before: the stored totals count both votes', ($tot($H1)['votes_count'] ?? null) == 2, json_encode($tot($H1)));

$gone = userDeleteCascade($db, $A, $cfg);
$one = function (string $sql, array $args) use ($db) { $st = $db->prepare($sql); $st->execute($args); return $st->fetchColumn(); };
check('the account is gone', $one("SELECT COUNT(*) FROM users WHERE id = ?", [$A]) == 0);
check('its second factor is gone (the TOTP secret, the recovery hashes)', $one("SELECT COUNT(*) FROM user_twofa WHERE user_id = ?", [$A]) == 0,
      json_encode($gone));
check('… and the cascade says so', ($gone['second_factor'] ?? 0) === 1, json_encode($gone));
check('the "…is typing" rows of its conversation are gone, both sides', $one("SELECT COUNT(*) FROM message_typing WHERE thread_id = ?", [$thread]) == 0);
check('the conversation itself is gone (as before)', $one("SELECT COUNT(*) FROM message_threads WHERE id = ?", [$thread]) == 0);
$mq = $db->query("SELECT status, last_error FROM mail_queue WHERE id = $mailId")->fetch(PDO::FETCH_ASSOC);
check('a bulk mail still queued for it is skipped, never sent', ($mq['status'] ?? '') === 'skipped' && ($mq['last_error'] ?? '') === 'account deleted',
      json_encode($mq));
check('its vote is gone', $one("SELECT COUNT(*) FROM hash_votes WHERE voter_type = 'user' AND voter_key = ?", [(string)$A]) == 0);
$t = $tot($H1);
check('… and the stored totals are counted again: only the other vote is left', (int)($t['votes_count'] ?? -1) === 1
      && (int)$t['votes_up'] === 0 && (int)$t['votes_down'] === 1, json_encode($t));
check('the other side of the conversation is untouched', $one("SELECT COUNT(*) FROM users WHERE id = ?", [$B]) == 1);

$ELSEWHERE = ['user_messages.sender_id', 'message_reports.reporter_id', 'message_reports.reported_user_id', 'hash_comments.user_id', 'hash_comments.edited_by', 'hash_comments.deleted_by', 'hash_comments.approved_by',
              'whitelist.content_user_id', 'hash_content.content_user_id'];
$listed = [];
foreach (ACCOUNT_DATA as [$from, , $where]) {
    preg_match_all('/(\w+) ([a-z])(?= |$)/', $from, $m, PREG_SET_ORDER);
    $tables = array_column($m, 1, 2);
    preg_match_all('/([a-z])\.(\w+) = \'?:id/', $where, $m, PREG_SET_ORDER);
    foreach ($m as [, $alias, $col]) $listed[$tables[$alias] . '.' . $col] = true;
}
check('the schema has account columns to check', count($accountCols) > 25, (string)count($accountCols));
$unknown = [];
foreach ($accountCols as [$table, $col]) {
    if (!isset($KEEP[$table]) && !isset($KEEP["$table.$col"]) && !isset($listed["$table.$col"]) && !in_array("$table.$col", $ELSEWHERE, true)) $unknown[] = "$table.$col";
}
check('every column that names an account is on the list or kept on purpose', $unknown === [], implode(', ', $unknown));

$left = [];
foreach ($accountCols as [$table, $col]) {
    if (isset($KEEP[$table]) || isset($KEEP["$table.$col"])) continue;
    if ($col === 'voter_key') {
        $c = $one("SELECT COUNT(*) FROM `$table` WHERE voter_type = 'user' AND voter_key = ?", [(string)$A]);
    } else {
        $c = $one("SELECT COUNT(*) FROM `$table` WHERE `$col` = ?", [$A]);
    }
    $c = (int)$c - ($heldBefore["$table.$col"] ?? 0);
    if ($c > 0) $left[] = "$table.$col=$c";
}
check('no table holds the deleted account\'s id any more (but the kept ones)', $left === [], implode(', ', $left));
if ($heldBefore) {
    echo '     (left out: rows under id ' . $A . ' from before it was given to deltest_a — '
       . implode(', ', array_map(static fn($k, $n) => "$k=$n", array_keys($heldBefore), $heldBefore)) . ")\n";
}
check('the anti-spam layer\'s row (keyed "u:<id>") is gone too', $one("SELECT COUNT(*) FROM antispam_state WHERE subject = ?", ['u:' . $A]) == 0);

$NAME = 'deltest_unikat'; $MAIL = 'deltest_unikat@example.org'; $IP = '203.0.113.187'; $ID = 987654301;
$db->exec('ALTER TABLE users AUTO_INCREMENT = ' . $ID);
$W = $mkUser($NAME);
$db->prepare("UPDATE users SET created_ip = ?, last_login_ip = ? WHERE id = ?")->execute([$IP, $IP, $W]);
check('an account with a number nothing else has', $W === $ID, (string)$W);
$schema = [];
foreach ($db->query("SELECT TABLE_NAME AS t, COLUMN_NAME AS c, DATA_TYPE AS y, COLUMN_TYPE AS full, CHARACTER_MAXIMUM_LENGTH AS len, IS_NULLABLE AS nul, COLUMN_DEFAULT AS def, EXTRA AS extra
                       FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE() ORDER BY TABLE_NAME, ORDINAL_POSITION") as $c) $schema[$c['t']][$c['c']] = $c;
$parents = ['user_lists' => 'list_id', 'message_threads' => 'thread_id', 'shouts' => 'shout_id', 'wl_requests' => 'request_id'];
$made = [];
$fill = function (string $table, string $who) use ($db, $schema, $ACCOUNT_COLS, $NAME, $MAIL, $IP, $W, $B, &$made): void {
    static $n = 0;
    $row = [];
    foreach ($schema[$table] as $col => $c) {
        if (str_contains($c['extra'], 'auto_increment') || str_contains($c['extra'], 'GENERATED')) continue;
        $n++;
        if ($col === $who) $v = $W;
        elseif (in_array($col, ['u_low', 'u_high', 'user_id', 'friend_id', 'blocked_id', 'author_id', 'reporter_id', 'sender_id'], true)) $v = $B;
        elseif (isset($made[$col])) $v = $made[$col];
        elseif ($col === 'voter_type') $v = 'user';
        elseif ($col === 'subject' && $table === 'antispam_state') $v = 'u:' . $W;
        elseif (in_array($col, ['author_name', 'external_name'], true) || ($col === 'note' && $table === 'wl_requests' && $who === 'user_id')) $v = $NAME;
        elseif (in_array($col, ['email', 'external_email'], true)) $v = $MAIL;
        elseif (in_array($col, ['ip', 'ip_bucket', 'created_ip'], true) && in_array($who, ['user_id', 'submitter_id'], true)) $v = $IP;
        elseif ($c['nul'] === 'YES' || $c['def'] !== null) continue;
        elseif ($c['y'] === 'enum') $v = explode("'", $c['full'])[1];
        elseif (str_contains($c['y'], 'date') || $c['y'] === 'timestamp') $v = '2026-01-01 00:00:00';
        elseif (preg_match('/int|decimal|float|double/', $c['y'])) $v = $n % 100 + 1;
        else $v = str_pad(dechex($n), min(40, (int)$c['len']), 'a', STR_PAD_LEFT);
        $row[$col] = is_string($v) && $c['len'] ? mb_substr($v, 0, (int)$c['len']) : $v;
    }
    $db->prepare("INSERT INTO `$table` (`" . implode('`, `', array_keys($row)) . '`) VALUES (' . implode(', ', array_fill(0, count($row), '?')) . ')')->execute(array_values($row));
};
$rows = 0;
$order = array_merge(array_keys($parents), array_diff(array_unique(array_column($accountCols, 0)), array_keys($parents)));
foreach ($order as $table) {
    foreach ($accountCols as [$t, $col]) {
        if ($t !== $table || isset($KEEP[$table]) || isset($KEEP["$table.$col"])) continue;
        $fill($table, $col);
        if (isset($parents[$table])) $made[$parents[$table]] ??= (int)$db->lastInsertId();
        $rows++;
    }
}
foreach (['user_list_items', 'antispam_state'] as $table) { $fill($table, ''); $rows++; }
$db->prepare("UPDATE whitelist SET source = 'web', source_ref = ?, ip = ?, ip_bucket = ? WHERE submitter_id = ?")->execute([json_encode(['user' => $NAME, 'id' => $W]), $IP, $IP, $W]);
$search = function () use ($db, $schema, $NAME, $MAIL, $IP, $ID): array {
    $found = [];
    foreach ($schema as $table => $cols) {
        foreach ($cols as $col => $c) {
            if (preg_match('/blob|binary/', $c['y'])) continue;
            $q = preg_match('/char|text|enum/', $c['y'])
                ? "`$col` LIKE '%$NAME%' OR `$col` LIKE '%$MAIL%' OR `$col` LIKE '%$IP%' OR `$col` LIKE '%$ID%'"
                : (preg_match('/int/', $c['y']) ? "`$col` = $ID" : '');
            if ($q !== '' && $db->query("SELECT 1 FROM `$table` WHERE $q LIMIT 1")->fetchColumn()) $found[] = "$table.$col";
        }
    }
    return $found;
};
$there = $search();
check("before: the account is in $rows places it can be in", count($there) > 60, count($there) . ': ' . implode(', ', $there));
$counts = accountDataCounts($db, $W);
$words = array_filter(array_keys($counts), fn($k) => langHas('js.users.gone_' . $k) || langHas('js.users.kept_' . $k));
check('the window before the deletion can say how much of what there is', array_diff(['messages', 'shouts', 'comments', 'favourites', 'lists', 'votes', 'pictures', 'friends', 'warnings', 'torrents', 'descriptions', 'images'], $words) === [],
      json_encode($counts));

$db->exec("CREATE TRIGGER deltest_refuse BEFORE DELETE ON user_warnings FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'refused'");
$said = '';
try { userDeleteCascade($db, $W, $cfg); } catch (PDOException $e) { $said = $e->getMessage(); }
$db->exec('DROP TRIGGER deltest_refuse');
check('a step the database refuses stops the deletion, says so, and leaves everything as it was',
      str_contains($said, 'refused') && !$db->inTransaction() && $search() === $there, $said . ' | ' . implode(', ', array_diff($there, $search())));

$gone = userDeleteCascade($db, $W, $cfg);
$left = $search();
check('… and the next try leaves its name, number and address nowhere', $left === [] && $gone['user'] === 1, implode(', ', $left));

$gone118 = $ID + 5;
$wl = $db->prepare("INSERT INTO whitelist (info_hash, name, source, source_ref, submitter_id, ip, ip_bucket) VALUES (?, 'x', ?, ?, ?, ?, ?)");
$wl->execute([$mk('old-gone'), 'web', json_encode(['user' => 'somebody', 'id' => $gone118]), null, $IP, $IP]);
$wl->execute([$mk('old-live'), 'web', json_encode(['user' => 'deltest_b', 'id' => $B]), null, $IP, $IP]);
$wl->execute([$mk('old-number'), 'web', json_encode(['user' => 'somebody', 'id' => $B]), null, $IP, $IP]);
$wl->execute([$mk('old-forum'), 'forum', json_encode(['post_id' => 5]), null, $IP, $IP]);
$db->prepare("INSERT INTO audit_log (action, summary, detail) VALUES ('user.create', 'x', ?)")->execute([json_encode(['username' => 'x', 'email' => $MAIL])]);
$auditId = (int)$db->lastInsertId();
$P = (int)(userCreate($db, $cfg, 'deltest_panel', '', 'DelPass123!', $IP, 'admin')['user']['id'] ?? 0);
schemaAccountTraces($db);
$row = fn(string $tag) => $db->query("SELECT source_ref, ip, submitter_id FROM whitelist WHERE info_hash = '" . $mk($tag) . "'")->fetch(PDO::FETCH_NUM);
check('the upgrade clears the name and the address of an account that is gone', $row('old-gone') === [null, '', null], json_encode($row('old-gone')));
check('… a living one keeps the torrent it registered before the column existed', $row('old-live') === [null, $IP, $B], json_encode($row('old-live')));
check('… but not one of an earlier account with the same number', $row('old-number') === [null, '', null], json_encode($row('old-number')));
check('… and nothing of a torrent the forum sent', $row('old-forum') === ['{"post_id":5}', $IP, null], json_encode($row('old-forum')));
check('… the addresses in the log are shortened', !str_contains((string)$one("SELECT detail FROM audit_log WHERE id = ?", [$auditId]), $MAIL));
check('… and an account made in the panel loses the address of whoever made it', $one("SELECT created_ip FROM users WHERE id = ?", [$P]) === null);
$db->exec("DELETE FROM audit_log WHERE id = $auditId");
$db->exec("DELETE FROM whitelist WHERE info_hash IN ('" . $mk('old-gone') . "', '" . $mk('old-live') . "', '" . $mk('old-number') . "', '" . $mk('old-forum') . "')");
userDeleteCascade($db, $P, $cfg);

$X = (int)$db->query("SELECT COALESCE(MAX(id), 0) + 100000 FROM users")->fetchColumn();
$LIVE = $mkUser('deltest_live');
$db->prepare("INSERT INTO user_twofa (user_id, secret, enabled, recovery) VALUES (?, 'DELTESTDELTESTDE', 1, '[]'), (?, 'DELTESTDELTESTDE', 1, '[]')")
   ->execute([$X, $LIVE]);
$db->prepare("INSERT INTO message_typing (thread_id, user_id, until) VALUES (4294967000, ?, NOW() + INTERVAL 1 MINUTE), (4294967000, ?, NOW() + INTERVAL 1 MINUTE)")
   ->execute([$X, $LIVE]);
$db->prepare("INSERT INTO mail_queue (batch_id, user_id, email, subject, body) VALUES ('deltest0000test0', ?, 'x@example.org', 's', 'b'), ('deltest0000test0', ?, 'live@example.org', 's', 'b')")
   ->execute([$X, $LIVE]);
$db->prepare("INSERT INTO whitelist (info_hash, name, source, banned) VALUES (?, 'Orphan vote test', 'admin', 0)")->execute([$H2]);
$vote->execute([$H2, (string)$X, 1]);
$vote->execute([$H2, (string)$LIVE, 1]);
repRecount($db, $H2, $cfg);
check('before: the orphan vote counts in the stored totals', (int)($tot($H2)['votes_count'] ?? 0) === 2, json_encode($tot($H2)));
$r = schemaAccountOrphans($db, $cfg);
check('the orphan second factor is gone', $one("SELECT COUNT(*) FROM user_twofa WHERE user_id = ?", [$X]) == 0, json_encode($r));
check('… and a live account\'s is kept', $one("SELECT COUNT(*) FROM user_twofa WHERE user_id = ?", [$LIVE]) == 1);
check('the orphan "…is typing" row is gone, a live one kept',
      $one("SELECT COUNT(*) FROM message_typing WHERE thread_id = 4294967000 AND user_id = ?", [$X]) == 0
      && $one("SELECT COUNT(*) FROM message_typing WHERE thread_id = 4294967000 AND user_id = ?", [$LIVE]) == 1);
check('a mail queued for a gone account is skipped, a live one\'s still queued',
      $one("SELECT status FROM mail_queue WHERE batch_id = 'deltest0000test0' AND user_id = ?", [$X]) === 'skipped'
      && $one("SELECT status FROM mail_queue WHERE batch_id = 'deltest0000test0' AND user_id = ?", [$LIVE]) === 'queued');
check('the orphan vote is gone and the live one kept',
      $one("SELECT COUNT(*) FROM hash_votes WHERE info_hash = ? AND voter_key = ?", [$H2, (string)$X]) == 0
      && $one("SELECT COUNT(*) FROM hash_votes WHERE info_hash = ? AND voter_key = ?", [$H2, (string)$LIVE]) == 1);
check('… and the stored totals counted again', (int)($tot($H2)['votes_count'] ?? 0) === 1, json_encode($tot($H2)));
check('the step reports what it did', ($r['user_twofa'] ?? 0) >= 1 && ($r['hash_votes'] ?? 0) >= 1 && ($r['recounted'] ?? 0) >= 1, json_encode($r));
$r2 = schemaAccountOrphans($db, $cfg);
check('met twice, it finds nothing more to do', ($r2['user_twofa'] + $r2['message_typing'] + $r2['mail_queue'] + $r2['hash_votes']) === 0, json_encode($r2));
$schemaSrc = schemaSource();
check('the migration runs it once, under its marker', str_contains($schemaSrc, "schemaOnce(\$db, 'v91_account_orphans')")
      && str_contains($schemaSrc, 'schemaAccountOrphans($db, $cfg);'));

$cleanup();
$st = $db->prepare("SELECT COUNT(*) FROM users WHERE username = ?");
$leftUsers = 0;
foreach ($NAMES as $nm) { $st->execute([$nm]); $leftUsers += (int)$st->fetchColumn(); }
check('the test accounts are gone again', $leftUsers === 0);

finish();
