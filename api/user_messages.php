<?php
if (!pmEnabled($cfg)) jsonResponse(['error' => 'pm_disabled'], 404);

$me = currentUser($db);
if (!$me) jsonResponse(['error' => 'login_required'], 401);
$uid = (int)$me['id'];

$at = static fn(mixed $datetime): string => userDisplayAt($datetime, $me, $cfg);
$stateTimes = static fn(array $s): array => $s + ['trashed_time' => $at($s['trashed_at']), 'until_time' => $at($s['until'])];
$drawRows = function (array $messages) use ($db, $cfg, $me, $at): array {
    $ids = array_map(static fn($m) => (int)$m['id'], $messages);
    $mine = [];
    if ($ids) {
        $in = implode(',', array_fill(0, count($ids), '?'));
        $st = $db->prepare("SELECT message_id FROM message_reports WHERE reporter_id = ? AND status = 'open' AND message_id IN ($in)");
        $st->execute([(int)$me['id'], ...$ids]);
        $mine = array_flip($st->fetchAll(PDO::FETCH_COLUMN));
    }
    return array_map(static fn($m) => [
        'id'       => (int)$m['id'],
        'mine'     => (int)$m['sender_id'] === (int)$me['id'],
        'html'     => pmRenderBody((string)$m['body'], (string)$m['body_format'], $cfg, true, $db),
        'created'  => (string)$m['created_at'],
        'time'     => $at($m['created_at']),
        'read'     => $m['read_at'] !== null,
        'reported' => isset($mine[(int)$m['id']]),
    ], array_values($messages));
};

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $input = readJsonBody();
    requireCsrf($input['csrf_token'] ?? null);
    $op = (string)($input['op'] ?? 'send');

    if ($op === 'send') {
        if (!userCan($db, $cfg, 'pm.send')) jsonResponse(['error' => 'no_permission'], 403);
        if (!rateLimitAllow('pmsend', ipBucket(getClientIp($cfg)), pmRatePerHour($cfg), 3600)) {
            jsonResponse(['error' => 'rate_limit', 'retry_after' => 3600], 429);
        }
        $body = trim((string)($input['body'] ?? ''));
        if ($body === '') jsonResponse(['error' => 'empty'], 400);
        $max = pmMaxChars($cfg);
        if (mb_strlen($body) > $max) jsonResponse(['error' => 'too_long', 'limit' => $max], 400);

        $name = trim((string)($input['to'] ?? ''));
        $them = userValidUsername($name) ? userFindByLogin($db, $name) : null;
        $gate = pmCanWrite($db, $cfg, $me, $them);
        if ($gate['reason'] === 'muted') jsonResponse(mutedRefusal($me, $cfg), 403);
        if (!$gate['ok']) jsonResponse(['error' => $gate['reason']], $gate['reason'] === 'not_found' ? 404 : 403);

        $format = (string)($input['format'] ?? 'bbcode');
        if (!in_array($format, richtextRichFormats(), true)) $format = 'bbcode';
        $lost = (object)['n' => 0];
        $bad = richtextValidate($body, $format, ['rt_lost' => $lost, 'desc_max_chars' => (string)$max] + $cfg, 'message');
        if ($bad !== null) jsonResponse(['error' => 'invalid_body', 'detail' => $bad], 400);
        if (($pic = imagesPlaceCheck($db, $cfg, 'pm', $body, $format, $me)) !== null) {
            jsonResponse(['error' => $pic], 400);
        }
        $subject = antispamSubject($me, getClientIp($cfg));
        $captcha = antispamCaptchaAhead($db, $cfg, 'message', $subject, $input);

        $perDay = pmMaxPerDay($cfg);
        $db->exec("SET TRANSACTION ISOLATION LEVEL READ COMMITTED");
        $db->beginTransaction();
        $db->prepare("SELECT id FROM users WHERE id = ? FOR UPDATE")->execute([$uid]);
        if (pmSentToday($db, $uid) >= $perDay) { $db->rollBack(); jsonResponse(['error' => 'day_limit', 'limit' => $perDay], 429); }

        $tid = (int)$them['id'];
        $thread0 = pmThreadFor($db, $uid, $tid, false);
        $newConversation = true;
        if ($thread0) {
            $has = $db->prepare("SELECT 1 FROM user_messages WHERE thread_id = ? LIMIT 1");
            $has->execute([(int)$thread0['id']]);
            $newConversation = !$has->fetchColumn();
        }
        $as = antispamCheck($db, $cfg, 'message', $subject, $body,
                            ['target' => 'u:' . $tid, 'new' => $newConversation, 'captcha' => $captcha]);
        if (!$as['ok']) {
            if ($db->inTransaction()) $db->commit();
            jsonResponse($as['body'], (int)$as['status']);
        }

        $thread = pmThreadFor($db, $uid, $tid);
        if (!$thread) jsonResponse(['error' => 'not_found'], 404);
        $theyHadVisible = pmHasVisible($db, $thread, $tid);
        $db->prepare("INSERT INTO user_messages (thread_id, sender_id, body, body_format) VALUES (?, ?, ?, ?)")
           ->execute([(int)$thread['id'], $uid, $body, $format]);
        $pmId = (int)$db->lastInsertId();
        if (str_contains($body, '/i/')) imagesRefsTouch($db, $cfg, 'pm', (string)$pmId);
        pmAfterMessage($db, $cfg, $thread, $uid, $theyHadVisible);
        $db->commit();
        jsonResponse(['success' => true, 'thread' => (int)$thread['id'], 'note' => richtextLostNote($lost)]);
    }

    if (in_array($op, ['archive', 'unarchive', 'trash', 'restore', 'purge'], true)) {
        $name = trim((string)($input['with'] ?? ''));
        $them = userValidUsername($name) ? userFindByLogin($db, $name) : null;
        if (!$them) jsonResponse(['error' => 'not_found'], 404);
        $thread = pmThreadFor($db, $uid, (int)$them['id'], false);
        if (!$thread || !pmInThread($thread, $uid)) jsonResponse(['error' => 'not_found'], 404);
        $num = static fn(string $k): ?int => (isset($input[$k]) && is_numeric($input[$k])) ? max(0, (int)$input[$k]) : null;
        $out = ['success' => true, 'op' => $op, 'with' => (string)$them['username']];
        if ($op === 'archive' || $op === 'unarchive') {
            $out['changed'] = pmSetArchived($db, $thread, $uid, $op === 'archive');
        } elseif ($op === 'trash') {
            $out += pmTrash($db, $cfg, $thread, $uid, $num('upto'));
        } elseif ($op === 'restore') {
            $out += pmRestore($db, $thread, $uid, $num('to'), $num('from'));
        } else {
            $out['changed'] = pmPurge($db, $thread, $uid);
            $out['final'] = true;
        }
        $now = pmThreadFor($db, $uid, (int)$them['id'], false) ?: $thread;
        $out['state'] = $stateTimes(pmThreadState($db, $cfg, $now, $uid));
        $out['counts'] = pmBoxCounts($db, $uid);
        $out['unread'] = pmUnreadCount($db, $uid);
        $out['trash_days'] = pmTrashDays($cfg);
        jsonResponse($out);
    }

    if ($op === 'empty_trash') {
        $n = pmEmptyTrash($db, $uid);
        jsonResponse(['success' => true, 'op' => $op, 'changed' => $n > 0, 'purged' => $n, 'final' => true,
                      'counts' => pmBoxCounts($db, $uid), 'unread' => pmUnreadCount($db, $uid)]);
    }

    if ($op === 'report') {
        if (!userCan($db, $cfg, 'pm.report')) jsonResponse(['error' => 'no_permission'], 403);
        $mid = (int)($input['message'] ?? 0);
        $st = $db->prepare("SELECT m.*, t.u_low, t.u_high, t.u_low_cleared_id, t.u_high_cleared_id FROM user_messages m
                             JOIN message_threads t ON t.id = m.thread_id WHERE m.id = ? LIMIT 1");
        $st->execute([$mid]);
        $msg = $st->fetch(PDO::FETCH_ASSOC);
        if (!$msg || !pmInThread($msg, $uid) || $mid <= pmClearedId($msg, $uid)) jsonResponse(['error' => 'not_found'], 404);
        if ((int)$msg['sender_id'] === $uid) jsonResponse(['error' => 'own_message'], 400);
        $reason = contentReportClean($input['reason'] ?? '', CONTENT_REPORT_TEXT_MAX);
        if ($reason === '') jsonResponse(['error' => 'reason_required', 'message' => __('api.creport.reason_required')], 400);
        $rticket = null;
        $flood = contentReportFloodCheck($db, $cfg, $me, getClientIp($cfg), $input, $rticket);
        if ($flood !== null) {
            if (isset($flood['body'])) jsonResponse($flood['body'], (int)$flood['status']);
            jsonResponse(['error' => 'rate_limit', 'retry_after' => (int)($flood['retry_after'] ?? 3600)], 429);
        }
        $ctx = $db->prepare("SELECT id FROM user_messages WHERE thread_id = ? AND id < ? AND id > ? ORDER BY id DESC LIMIT 1");
        $ctx->execute([(int)$msg['thread_id'], $mid, pmClearedId($msg, $uid)]);
        $ctxId = $ctx->fetchColumn();
        $db->prepare("INSERT INTO message_reports (message_id, context_id, thread_id, reporter_id, reported_user_id, reason, snapshot, snapshot_format)
                      VALUES (?, ?, ?, ?, ?, ?, ?, ?)
                      ON DUPLICATE KEY UPDATE created_at = IF(status = 'closed', NOW(), created_at), status = 'open', outcome = '', reason = VALUES(reason),
                                              snapshot = VALUES(snapshot), snapshot_format = VALUES(snapshot_format)")
           ->execute([$mid, $ctxId ?: null, (int)$msg['thread_id'], $uid, (int)$msg['sender_id'], $reason, contentReportSnapshot((string)$msg['body']), (string)$msg['body_format']]);
        $db->prepare("UPDATE user_messages SET reported = 1 WHERE id = ?")->execute([$mid]);
        auditLog($db, 'pm.report', ['target_type' => 'user', 'target_id' => (int)$msg['sender_id'], 'detail' => ['message' => $mid]]);
        jsonResponse(['success' => true, 'reported' => $mid]);
    }

    if ($op === 'typing') {
        if (!pmTypingEnabled($cfg)) jsonResponse(['success' => true, 'typing' => false]);
        if (!rateLimitAllow('pmtyping', ipBucket(getClientIp($cfg)), 120, 60)) {
            jsonResponse(['success' => true, 'typing' => false]);
        }
        $them = userValidUsername((string)($input['with'] ?? '')) ? userFindByLogin($db, (string)$input['with']) : null;
        if (!$them) jsonResponse(['error' => 'not_found'], 404);
        $gate = pmCanWrite($db, $cfg, $me, $them);
        if (!$gate['ok']) jsonResponse(['error' => $gate['reason']], $gate['reason'] === 'not_found' ? 404 : 403);
        $thread = pmThreadFor($db, $uid, (int)$them['id'], false);
        if ($thread) pmTypingTouch($db, $cfg, (int)$thread['id'], $uid);
        jsonResponse(['success' => true, 'typing' => true]);
    }

    jsonResponse(['error' => 'unknown_op'], 400);
}

if (session_status() === PHP_SESSION_ACTIVE) session_write_close();
header('Cache-Control: private, no-store');

if (strInput($_GET, 'poll') === '1') {
    if (pmLiveSeconds($cfg) < 1) jsonResponse(['success' => true, 'off' => true, 'rows' => []]);
    if (!rateLimitAllow('pmpoll', ipBucket(getClientIp($cfg)), 600, 60)) {
        jsonResponse(['error' => 'rate_limit', 'retry_after' => 60], 429);
    }
    $with = trim(strInput($_GET, 'with'));
    $after = max(0, (int)($_GET['after'] ?? 0));
    if ($with === '') {
        jsonResponse(['success' => true, 'inbox' => true,
                      'stamp' => pmInboxStamp($db, $uid), 'unread' => pmUnreadCount($db, $uid),
                      'unread_friend' => pmUnreadCountFriends($db, $uid)]);
    }
    $them = userValidUsername($with) ? userFindByLogin($db, $with) : null;
    if (!$them) jsonResponse(['error' => 'not_found'], 404);
    $thread = pmThreadFor($db, $uid, (int)$them['id'], false);
    if (pmHiddenUntil($db, $thread, $uid, (int)$them['id']) === 0) jsonResponse(['error' => 'not_found'], 404);
    if (!$thread) jsonResponse(['success' => true, 'rows' => [], 'typing' => false, 'unread' => 0, 'read_upto' => 0]);

    $fresh = pmThreadMessages($db, $thread, $uid, 'live', $after, 50);
    $incoming = array_filter($fresh, static fn($m) => (int)$m['sender_id'] !== $uid);
    if ($incoming) pmMarkRead($db, $thread, $uid, 'live');
    $rd = $db->prepare("SELECT COALESCE(MAX(id), 0) FROM user_messages WHERE thread_id = ? AND sender_id = ? AND read_at IS NOT NULL");
    $rd->execute([(int)$thread['id'], $uid]);

    jsonResponse([
        'success'   => true,
        'counts'    => $incoming ? pmBoxCounts($db, $uid) : null,
        'rows'      => $drawRows($fresh),
        'typing'    => pmSomeoneTyping($db, $cfg, (int)$thread['id'], (int)$them['id']),
        'read_upto' => (int)$rd->fetchColumn(),
        'unread'    => pmUnreadCount($db, $uid),
    ]);
}

$pmFace = static fn(array $u): string => userAvatarField(['username' => (string)($u['username'] ?? ''), 'avatar_sha' => $u['avatar_sha'] ?? null], 32, getBaseUrl(), $cfg);

$with = trim(strInput($_GET, 'with'));
if ($with !== '') {
    $them = userValidUsername($with) ? userFindByLogin($db, $with) : null;
    if (!$them) jsonResponse(['error' => 'not_found'], 404);
    $thread = pmThreadFor($db, $uid, (int)$them['id'], false);
    $hiddenUntil = pmHiddenUntil($db, $thread, $uid, (int)$them['id']);
    if ($hiddenUntil === 0) jsonResponse(['error' => 'not_found'], 404);
    if (!$thread) {
        $gate = pmCanWrite($db, $cfg, $me, $them);
        jsonResponse(['success' => true, 'with' => (string)$them['username'], 'with_avatar' => $pmFace($them), 'rows' => [],
                      'can_write' => $gate['ok'], 'reason' => $gate['reason'], 'unread' => pmUnreadCount($db, $uid),
                      'part' => 'live', 'state' => ['place' => 'none', 'archived' => false, 'live' => false, 'trash' => 0,
                                                     'upto' => 0, 'trashed_at' => null, 'until' => null,
                                                     'trashed_time' => '', 'until_time' => ''],
                      'trash_days' => pmTrashDays($cfg)]);
    }
    $state = $stateTimes(pmThreadState($db, $cfg, $thread, $uid));
    if ($hiddenUntil !== null && $state['place'] === 'none') jsonResponse(['error' => 'not_found'], 404);
    $part = (strInput($_GET, 'part') === 'trash' && $state['trash'] > 0) || (!$state['live'] && $state['trash'] > 0) ? 'trash' : 'live';
    $before = max(0, (int)($_GET['before'] ?? 0));
    if ($before === 0) pmMarkRead($db, $thread, $uid, $part);
    $page = pmThreadMessages($db, $thread, $uid, $part, 0, PM_THREAD_PAGE + 1, $before);
    $more = count($page) > PM_THREAD_PAGE;
    if ($more) array_shift($page);
    $rows = $drawRows($page);
    if ($before > 0) jsonResponse(['success' => true, 'rows' => $rows, 'more' => $more, 'part' => $part]);
    $gate = pmCanWrite($db, $cfg, $me, $them);
    $active = userIsActive($them);
    if ($hiddenUntil !== null) $gate = ['ok' => false, 'reason' => 'hidden'];
    elseif (!$active) $gate = ['ok' => false, 'reason' => 'suspended'];
    jsonResponse(['success' => true, 'with' => (string)$them['username'], 'with_avatar' => $pmFace($hiddenUntil === null ? $them : ['username' => $them['username']]), 'rows' => $rows, 'more' => $more,
                  'can_write' => $gate['ok'], 'reason' => $gate['reason'], 'suspended' => !$active,
                  'profile' => $hiddenUntil === null && $active,
                  'hidden_until' => $hiddenUntil !== null ? userDisplayTime((int)pmHiddenUntil($db, $thread, $uid, (int)$them['id']), userDisplayTimezone($me, $cfg), 'Y-m-d H:i') : null,
                  'may_report' => userCan($db, $cfg, 'pm.report'),
                  'live' => pmLiveSeconds($cfg), 'typing_on' => pmTypingEnabled($cfg),
                  'unread' => pmUnreadCount($db, $uid),
                  'part' => $part, 'state' => $state, 'trash_days' => pmTrashDays($cfg),
                  'counts' => pmBoxCounts($db, $uid)]);
}

$view = strInput($_GET, 'view', 'inbox');
if (!in_array($view, ['inbox', 'archive', 'trash'], true)) $view = 'inbox';
$search = trim(strInput($_GET, 'search'));
$deep   = strInput($_GET, 'deep') === '1' && mb_strlen($search) >= 2;
$deepIds = null;
if ($deep) {
    if (!rateLimitAllow('pmsearch', ipBucket(getClientIp($cfg)), 60, 60)) {
        jsonResponse(['error' => 'rate_limit', 'retry_after' => 60], 429);
    }
    $deepIds = pmDeepSearchIds($db, $uid, $view, $search);
}
$threads = [];
foreach (pmListThreads($db, $uid, $view, $deepIds) as $t) {
    $row = [
        'with'    => (string)$t['other_name'],
        'avatar'  => $pmFace(['username' => $t['other_name'], 'avatar_sha' => $t['other_avatar_sha']]),
        'suspended' => !userIsActive(['status' => $t['other_status'], 'banned_until' => $t['other_until']]),
        'unread'  => (int)($t['unread'] ?? 0),
        'last_at' => (string)($view === 'trash' ? $t['last_at'] : $t['last_message_at']),
        'last_time' => $at($view === 'trash' ? $t['last_at'] : $t['last_message_at']),
        'mine'    => (int)$t['last_sender'] === $uid,
        'preview' => pmPreview((string)$t['last_body'], (string)$t['last_format']),
        'last_id' => (int)$t['last_id'],
    ];
    if ($view === 'trash') {
        $row['n'] = (int)$t['n'];
        $row['trashed_at'] = (string)$t['trashed_at'];
        $row['until'] = pmTrashUntil($cfg, $t['trashed_at']);
        $row['trashed_time'] = $at($row['trashed_at']);
        $row['until_time'] = $at($row['until']);
    }
    $threads[] = $row;
}
jsonResponse(['success' => true, 'view' => $view, 'threads' => $threads, 'live' => pmLiveSeconds($cfg),
              'stamp' => pmInboxStamp($db, $uid), 'unread' => pmUnreadCount($db, $uid),
              'counts' => pmBoxCounts($db, $uid), 'trash_days' => pmTrashDays($cfg)]);
