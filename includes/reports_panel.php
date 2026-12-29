<?php

const CONTENT_REPORT_TEXT_MAX      = 500;
const CONTENT_REPORT_WARNINGS_SHOWN = 3;
const CONTENT_REPORT_ACTIONS      = ['close', 'reopen', 'remove', 'warn', 'mute', 'unmute', 'ban', 'unban'];

function reportDecision(array $input, array $cfg): array
{
    $d = ['note' => contentReportClean($input['note'] ?? '', CONTENT_REPORT_TEXT_MAX), 'mode' => ($input['action'] ?? '') === 'warn' || ($input['mode'] ?? '') === 'loud' ? 'loud' : 'silent', 'problem' => null];
    foreach (['reply', 'reason'] as $field) {
        $d[$field] = reportTextClean($input[$field] ?? '', REPORT_TEXT_MAX + 1);
        $d[$field . '_format'] = reportTextFormat($input[$field . '_format'] ?? 'plain', $cfg);
        $why = reportTextValidate($d[$field], $d[$field . '_format'], $cfg, REPORT_TEXT_MAX, true);
        if ($why !== null) $d['problem'] ??= ['message' => $why, 'field' => $field];
    }
    return $d;
}

function reportPanelActor(PDO $db): array
{
    $a = auditActor($db);
    return ['id' => (int)($a['id'] ?? 0), 'username' => (string)($a['name'] ?? 'panel')];
}

function reportAccountGuard(PDO $db, array $cfg, ?int $target): string
{
    if ($target === null || $target <= 0 || userFindById($db, $target) === null) return 'no_author';
    if ((int)($_SESSION['admin_via_user'] ?? 0) === $target) return 'target_is_you';
    return moderationIsStaff($db, $target) ? 'target_is_staff' : '';
}

function reportShieldedAuthors(PDO $db, ?array $cfg = null): array
{
    $via = (int)($_SESSION['admin_via_user'] ?? 0);
    if ($via <= 0) return [];
    $u = userFindById($db, $via);
    if ($u !== null && userIsRootAdmin($u, $cfg ?? ($GLOBALS['cfg'] ?? []))) return [];
    $ids = moderationStaffIds($db);
    $ids[] = $via;
    return array_values(array_unique(array_map('intval', $ids)));
}

function reportShieldSql(PDO $db, ?array $cfg, string $table): array
{
    $ids = reportShieldedAuthors($db, $cfg);
    if (!$ids) return ['', []];
    $in = implode(',', array_fill(0, count($ids), '?'));
    if ($table === 'message') return ["r.reported_user_id NOT IN ($in)", $ids];
    return ["NOT EXISTS (SELECT 1 FROM content_reports x WHERE x.kind = r.kind AND x.target_id = r.target_id AND x.info_hash = r.info_hash
                         AND x.author_id IN ($in))", $ids];
}

function userWarningsSummary(PDO $db, array $userIds, int $latest = CONTENT_REPORT_WARNINGS_SHOWN): array
{
    $ids = array_values(array_unique(array_filter(array_map('intval', $userIds), fn($v) => $v > 0)));
    $out = [];
    foreach ($ids as $id) $out[$id] = ['count' => 0, 'latest' => []];
    if (!$ids) return $out;
    $counts = moderationCounts($db, $ids);
    $in = implode(',', array_fill(0, count($ids), '?'));
    $any = $db->prepare("SELECT DISTINCT user_id FROM user_warnings WHERE user_id IN ($in)");
    $any->execute($ids);
    $lim = max(1, min(20, $latest));
    $one = $db->prepare("SELECT created_at, reason, reason_format, source_kind, action, by_name, loud, revoked_at FROM user_warnings
                          WHERE user_id = ? ORDER BY id DESC LIMIT $lim");
    $cfgNow = $GLOBALS['cfg'] ?? [];
    foreach ($any->fetchAll(PDO::FETCH_COLUMN) as $uidRaw) {
        $uid = (int)$uidRaw;
        $out[$uid]['count'] = (int)($counts[$uid] ?? 0);
        $one->execute([$uid]);
        foreach ($one->fetchAll(PDO::FETCH_ASSOC) as $w) {
            $f = (string)$w['reason_format'];
            $auto = (string)$w['source_kind'] === 'auto';
            $out[$uid]['latest'][] = ['at' => (string)$w['created_at'], 'reason' => $auto ? '' : (string)$w['reason'], 'kind' => (string)$w['source_kind'],
                                      'action' => (string)$w['action'], 'by' => (string)$w['by_name'], 'reason_format' => $f,
                                      'reason_html' => (!$auto && $f !== 'plain') ? reportTextHtml((string)$w['reason'], $f, $cfgNow) : '',
                                      'loud' => (int)$w['loud'] === 1, 'revoked' => $w['revoked_at'] !== null, 'auto' => $auto,
                                      'auto_info' => $auto ? array_combine(['count', 'window'], array_map('intval', array_pad(explode('|', (string)$w['reason'], 2), 2, '0'))) : null];
        }
    }
    return $out;
}

function reportAuthorStates(PDO $db, array $cfg, array $userIds): array
{
    $ids = array_values(array_unique(array_filter(array_map('intval', $userIds), fn($v) => $v > 0)));
    if (!$ids) return [];
    $in = implode(',', array_fill(0, count($ids), '?'));
    $st = $db->prepare("SELECT id, username, status, pm_muted_until, banned_until, avatar_sha FROM users WHERE id IN ($in)");
    $st->execute($ids);
    $counts = array_fill_keys($ids, 0);
    foreach (["SELECT reported_user_id AS u, COUNT(*) AS n FROM message_reports WHERE reported_user_id IN ($in) GROUP BY reported_user_id",
              "SELECT author_id AS u, COUNT(*) AS n FROM content_reports WHERE author_id IN ($in) GROUP BY author_id"] as $sql) {
        $c = $db->prepare($sql);
        $c->execute($ids);
        foreach ($c->fetchAll(PDO::FETCH_ASSOC) as $r) $counts[(int)$r['u']] = ($counts[(int)$r['u']] ?? 0) + (int)$r['n'];
    }
    $warn = userWarningsSummary($db, $ids);
    $staff = array_flip(moderationStaffIds($db));
    $me = (int)($_SESSION['admin_via_user'] ?? 0);
    $out = [];
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $u) {
        $id = (int)$u['id'];
        $out[$id] = [
            'name'         => (string)$u['username'],
            'avatar_sha'   => $u['avatar_sha'] ?? null,
            'banned'       => (string)$u['status'] === 'banned',
            'banned_until' => $u['banned_until'] ? (string)$u['banned_until'] : null,
            'muted_until'  => ($u['pm_muted_until'] !== null && strtotime((string)$u['pm_muted_until']) > time()) ? (string)$u['pm_muted_until'] : null,
            'staff'        => isset($staff[$id]),
            'you'          => $me > 0 && $me === $id,
            'reports'      => (int)($counts[$id] ?? 0),
            'warnings'     => (int)($warn[$id]['count'] ?? 0),
            'latest_warnings' => $warn[$id]['latest'] ?? [],
        ];
    }
    return $out;
}

function contentReportPanelKinds(PDO $db, array $cfg): array
{
    $out = [];
    foreach (array_keys(CONTENT_REPORT_KINDS) as $k) {
        if (!panelCan($db, $cfg, contentReportPerm($k, 'view'))) continue;
        $out[$k] = ['handle' => panelCan($db, $cfg, contentReportPerm($k, 'handle')), 'on' => contentReportKindOn($cfg, $k)];
    }
    return $out;
}

const CONTENT_REPORT_WHOSE = "IF(r.kind = 'description', COALESCE(r.author_id, 0), 0)";

function contentReportWhose(array $report): int
{
    return $report['kind'] === 'description' ? (int)$report['author_id'] : 0;
}

function contentReportOpenCounts(PDO $db, array $kinds, ?array $cfg = null): array
{
    $out = array_fill_keys($kinds, 0);
    if (!$kinds) return $out;
    $in = implode(',', array_fill(0, count($kinds), '?'));
    [$clause, $shieldArgs] = reportShieldSql($db, $cfg, 'content');
    $clause = $clause !== '' ? ' AND ' . $clause : '';
    $st = $db->prepare("SELECT kind, COUNT(*) AS n FROM (SELECT r.kind, r.target_id, r.info_hash, " . CONTENT_REPORT_WHOSE . " AS whose FROM content_reports r
                         WHERE r.status = 'open' AND r.kind IN ($in)$clause GROUP BY r.kind, r.target_id, r.info_hash, whose) g GROUP BY kind");
    $st->execute(array_merge(array_values($kinds), $shieldArgs));
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) $out[(string)$r['kind']] = (int)$r['n'];
    return $out;
}

function contentReportFilters(array $q): array
{
    $status = strInput($q, 'status', 'open');
    $time = static fn($v, bool $end = false): string => ($at = timeInput($v, $end)) ? dbDatetime($at) : '';
    return [
        'status'   => in_array($status, ['open', 'closed', 'all'], true) ? $status : 'open',
        'author'   => contentReportClean(strInput($q, 'author'), 64),
        'reporter' => contentReportClean(strInput($q, 'reporter'), 64),
        'from'     => $time($q['from'] ?? ''),
        'to'       => $time($q['to'] ?? '', true),
        'q'        => contentReportClean(strInput($q, 'q'), 100),
    ];
}

function contentReportLike(string $s, bool $prefixOnly = false): string
{
    return ($prefixOnly ? '' : '%') . likeEscape($s) . '%';
}

function contentReportSubject(PDO $db, array $cfg, string $kind, int $targetId, string $hash, array $rows): array
{
    $now = contentReportCurrent($db, $cfg, $kind, $targetId, $hash);
    $same = $now['exists'] && contentReportSnapshot((string)$now['text']) === (string)($rows[0]['snapshot'] ?? '');
    $author = null;
    foreach ($rows as $r) if ($r['author_id'] !== null) { $author = (int)$r['author_id']; break; }
    if ($author === null && ($same || $kind !== 'description')) $author = $now['author_id'] ?? null;
    if ($kind === 'description' && $now['exists'] && !$same && $author !== ($now['author_id'] ?? null)) {
        $now = ['exists' => false, 'state' => 'replaced'] + $now;
    }
    if ($author !== ($now['author_id'] ?? null)) $now['author'] = '';
    return ['author_id' => $author, 'same' => $same] + $now;
}

function contentReportList(PDO $db, array $cfg, string $kind, array $f, int $page, int $perPage): array
{
    $where = ['r.kind = ?'];
    $args = [$kind];
    if ($f['author'] !== '') { $where[] = 'au.username LIKE ?'; $args[] = contentReportLike($f['author'], true); }
    if ($f['reporter'] !== '') { $where[] = 'rep.username LIKE ?'; $args[] = contentReportLike($f['reporter'], true); }
    if ($f['from'] !== '') { $where[] = 'r.created_at >= ?'; $args[] = $f['from']; }
    if ($f['to'] !== '') { $where[] = 'r.created_at <= ?'; $args[] = $f['to']; }
    if ($f['q'] !== '') {
        $where[] = '(r.reason LIKE ? OR r.snapshot LIKE ? OR r.note LIKE ? OR r.reply LIKE ? OR rep.username LIKE ? OR au.username LIKE ?)';
        $like = contentReportLike($f['q']);
        array_push($args, $like, $like, $like, $like, $like, $like);
    }
    [$clause, $shieldArgs] = reportShieldSql($db, $cfg, 'content');
    if ($clause !== '') { $where[] = $clause; array_push($args, ...$shieldArgs); }
    $having = $f['status'] === 'open' ? 'HAVING has_open = 1' : ($f['status'] === 'closed' ? 'HAVING has_open = 0' : '');
    $sql = "SELECT r.target_id, r.info_hash, " . CONTENT_REPORT_WHOSE . " AS whose, MAX(r.status = 'open') AS has_open, COUNT(*) AS n, MAX(r.created_at) AS last_at
              FROM content_reports r LEFT JOIN users rep ON rep.id = r.reporter_id LEFT JOIN users au ON au.id = r.author_id
             WHERE " . implode(' AND ', $where) . " GROUP BY r.target_id, r.info_hash, whose $having";
    $cnt = $db->prepare("SELECT COUNT(*) FROM ($sql) g");
    $cnt->execute($args);
    $total = (int)$cnt->fetchColumn();
    $pages = max(1, (int)ceil($total / max(1, $perPage)));
    $page = max(1, min($page, $pages));
    $offset = ($page - 1) * $perPage;
    $st = $db->prepare("$sql ORDER BY has_open DESC, last_at DESC, r.target_id DESC, r.info_hash DESC, whose DESC LIMIT " . (int)$perPage . " OFFSET " . (int)$offset);
    $st->execute($args);
    $keys = $st->fetchAll(PDO::FETCH_ASSOC);
    if (!$keys) return ['groups' => [], 'total' => $total, 'page' => $page, 'pages' => $pages];

    $pairs = [];
    $rargs = [$kind];
    foreach ($keys as $k) { $pairs[] = '(r.target_id = ? AND r.info_hash = ?)'; $rargs[] = (int)$k['target_id']; $rargs[] = (string)$k['info_hash']; }
    $clause = implode(' OR ', $pairs);
    $rs = $db->prepare("SELECT r.*, rep.username AS reporter_name, rep.avatar_sha AS reporter_avatar_sha
                          FROM content_reports r LEFT JOIN users rep ON rep.id = r.reporter_id
                         WHERE r.kind = ? AND ($clause) ORDER BY r.created_at DESC, r.id DESC");
    $rs->execute($rargs);
    $byKey = [];
    foreach ($rs->fetchAll(PDO::FETCH_ASSOC) as $r) $byKey[(int)$r['target_id'] . '|' . $r['info_hash'] . '|' . contentReportWhose($r)][] = $r;

    $base = getBaseUrl();
    $face = static fn(string $name, $sha): string => $name !== ''
        ? userAvatarField(['username' => $name, 'avatar_sha' => $sha], 20, $base, $cfg) : '';
    $groups = [];
    $authors = [];
    foreach ($keys as $k) {
        $tid = (int)$k['target_id'];
        $hash = (string)$k['info_hash'];
        $rows = $byKey[$tid . '|' . $hash . '|' . (int)$k['whose']] ?? [];
        $now = contentReportSubject($db, $cfg, $kind, $tid, $hash, $rows);
        $authorId = $now['author_id'];
        if ($authorId !== null) $authors[] = $authorId;
        $latest = $rows[0] ?? null;
        $snapText = $latest !== null ? (string)$latest['snapshot'] : '';
        $snapFmt = $latest !== null ? (string)$latest['snapshot_format'] : 'plain';
        $changed = $now['exists'] && $latest !== null && !$now['same'];
        $reports = [];
        $open = 0;
        foreach ($rows as $r) {
            if ($r['status'] === 'open') $open++;
            $reports[] = [
                'id' => (int)$r['id'], 'status' => (string)$r['status'], 'reason' => (string)$r['reason'],
                'reporter' => (string)($r['reporter_name'] ?? ''), 'reporter_avatar' => $face((string)($r['reporter_name'] ?? ''), $r['reporter_avatar_sha'] ?? null),
                'created_at' => (string)$r['created_at'], 'outcome' => (string)$r['outcome'], 'handled_by' => (string)$r['handled_by'],
                'handled_at' => $r['handled_at'] ? (string)$r['handled_at'] : null, 'note' => (string)($r['note'] ?? ''), 'reply' => (string)($r['reply'] ?? ''),
                'reply_format' => (string)($r['reply_format'] ?? 'plain'),
                'reply_html' => (($r['reply_format'] ?? 'plain') !== 'plain' && (string)($r['reply'] ?? '') !== '')
                    ? reportTextHtml((string)$r['reply'], (string)$r['reply_format'], $cfg) : '',
                'snapshot_differs' => (string)$r['snapshot'] !== $snapText,
            ];
        }
        $groups[] = [
            'kind' => $kind, 'target_id' => $tid, 'hash' => $hash, 'name' => (string)($now['name'] ?? ''),
            'where' => contentReportWhere($cfg, $kind, $tid, $hash),
            'state' => (string)$now['state'], 'exists' => (bool)$now['exists'],
            'html' => $now['exists'] ? ($kind === 'image' ? contentReportImageHtml($now) : contentReportRender($db, $cfg, $kind, (string)$now['text'], (string)$now['format'], $authorId, !empty($now['links']))) : '',
            'copy' => !empty($now['copy']), 'blocked' => !empty($now['blocked']), 'places' => $now['places'] ?? [],
            'sha' => $now['exists'] ? sha1((string)$now['text']) : '',
            'reported_html' => ($changed || !$now['exists']) && $snapText !== '' ? contentReportRender($db, $cfg, $kind, $snapText, $snapFmt, $authorId, !empty($now['links'])) : '',
            'changed' => $changed,
            'author_id' => $authorId,
            'author' => (string)($now['author'] ?? ''),
            'guest_tag' => (string)($now['guest_tag'] ?? ''),
            'open' => $open,
            'reports' => $reports,
        ];
    }
    $states = reportAuthorStates($db, $cfg, $authors);
    foreach ($groups as &$g) {
        $s = $g['author_id'] !== null ? ($states[$g['author_id']] ?? null) : null;
        if ($s !== null && $g['author'] === '') $g['author'] = $s['name'];
        $g['author_avatar'] = $s !== null ? $face($s['name'], $s['avatar_sha']) : '';
        if ($s !== null) unset($s['avatar_sha']);
        $g['author_state'] = $s;
        unset($g['author_id']);
    }
    unset($g);
    return ['groups' => $groups, 'total' => $total, 'page' => $page, 'pages' => $pages];
}

function contentReportCloseRows(PDO $db, array $ids, string $outcome, string $note, string $reply, string $by, string $replyFormat = 'plain'): int
{
    $ids = array_values(array_filter(array_map('intval', $ids), fn($v) => $v > 0));
    if (!$ids) return 0;
    $in = implode(',', array_fill(0, count($ids), '?'));
    $replyFormat = in_array($replyFormat, richtextRichFormats(), true) && $reply !== '' ? $replyFormat : 'plain';
    $st = $db->prepare("UPDATE content_reports SET status = 'closed', open_slot = NULL, outcome = ?, note = IF(? = '', note, ?), reply_format = IF(? = '', reply_format, ?),
                               reply = IF(? = '', reply, ?), handled_by = ?, handled_at = NOW() WHERE status = 'open' AND id IN ($in)");
    $st->execute(array_merge([$outcome, $note, $note, $reply, $replyFormat, $reply, $reply, mb_substr($by, 0, 64)], $ids));
    if (str_contains($reply, '/i/')) {
        foreach ($ids as $rid) imagesRefsTouch($db, null, 'crep', (string)$rid);
    }
    return $st->rowCount();
}

function reportTellAnswer(PDO $db, int $uid, string $lang, string $title, string $reply, string $replyFormat): void
{
    if ($reply !== '' && in_array($replyFormat, richtextRichFormats(), true)) {
        userNotify($db, $uid, 'report', $title, langFor($lang, 'notify.report_reply_lead'), null, null, $reply, $replyFormat);
        return;
    }
    userNotify($db, $uid, 'report', $title, $reply !== '' ? langFor($lang, 'notify.report_reply', ['reply' => $reply]) : langFor($lang, 'notify.report_no_reply'));
}

function contentReportTellReporters(PDO $db, array $cfg, array $rows, string $outcome, string $reply, string $kind, string $name, string $author, string $replyFormat = 'plain'): int
{
    $told = [];
    foreach ($rows as $r) {
        $rid = (int)($r['reporter_id'] ?? 0);
        if ($rid <= 0 || isset($told[$rid])) continue;
        $u = userFindById($db, $rid);
        if ($u === null) continue;
        $lang = recipientLang($cfg, $u);
        $vars = ['name' => $name, 'user' => $author !== '' ? $author : langFor($lang, 'notify.creport_someone')];
        if ($outcome === 'removed') {
            $title = langFor($lang, 'notify.creport_removed_' . $kind, $vars);
        } else {
            $what = langFor($lang, 'notify.creport_what_' . $kind, $vars);
            $title = langFor($lang, $outcome === 'closed' ? 'notify.creport_closed' : 'notify.creport_handled', ['what' => $what]);
        }
        reportTellAnswer($db, $rid, $lang, $title, $reply, $replyFormat);
        $told[$rid] = true;
    }
    return count($told);
}

function contentReportPanelFail(int $status, string $code, array $extra = []): array
{
    return ['status' => $status, 'body' => ['success' => false, 'error' => $code] + $extra];
}

function contentReportActionRequest(PDO $db, array $cfg, array $input): array
{
    return dbOneAtATime($db, 'report|' . strInput($input, 'kind') . '|' . strInput($input, 'target_id') . '|' . strInput($input, 'hash'),
                        fn(): array => contentReportAct($db, $cfg, $input));
}

function contentReportAct(PDO $db, array $cfg, array $input): array
{
    $kind = is_string($input['kind'] ?? null) ? (string)$input['kind'] : '';
    if (!isset(CONTENT_REPORT_KINDS[$kind])) return contentReportPanelFail(400, 'bad_kind');
    if (!panelCan($db, $cfg, contentReportPerm($kind, 'handle'))) return contentReportPanelFail(403, 'no_permission');
    if (!contentReportKindOn($cfg, $kind)) return contentReportPanelFail(404, 'disabled');
    $action = is_string($input['action'] ?? null) ? (string)$input['action'] : '';
    if (!in_array($action, CONTENT_REPORT_ACTIONS, true)) return contentReportPanelFail(400, 'unknown_action');
    ['note' => $note, 'mode' => $mode, 'reply' => $reply, 'reply_format' => $replyFormat, 'reason' => $reason, 'reason_format' => $reasonFormat, 'problem' => $problem] = reportDecision($input, $cfg);
    ['id' => $byId, 'hash' => $byHash] = CONTENT_REPORT_KINDS[$kind];
    $targetId = $byId ? max(0, (int)($input['target_id'] ?? 0)) : 0;
    $hash = $byHash ? strtolower(trim((string)($input['hash'] ?? ''))) : '';
    if ($byHash && !preg_match('/^[0-9a-f]{40}$/', $hash)) return contentReportPanelFail(400, 'not_found');
    if ($problem !== null) return contentReportPanelFail(400, 'invalid_text', $problem);

    $st = $db->prepare("SELECT * FROM content_reports WHERE kind = ? AND target_id = ? AND info_hash = ? ORDER BY id DESC");
    $st->execute([$kind, $targetId, $hash]);
    $rows = $st->fetchAll(PDO::FETCH_ASSOC);
    $shown = array_map('intval', array_filter((array)($input['reports'] ?? []), 'is_numeric'));
    $first = array_values(array_filter($rows, fn($r) => !$shown || in_array((int)$r['id'], $shown, true)))[0] ?? null;
    if ($first === null) return contentReportPanelFail(404, 'not_found');
    $rows = array_values(array_filter($rows, fn($r) => contentReportWhose($r) === contentReportWhose($first)));
    $openRows = array_values(array_filter($rows, fn($r) => $r['status'] === 'open'));
    $waiting = array_filter($openRows, fn($r) => !$shown || in_array((int)$r['id'], $shown, true));
    $now = contentReportSubject($db, $cfg, $kind, $targetId, $hash, $rows);
    $authorId = $now['author_id'];
    if ($shield = reportShieldedAuthors($db, $cfg)) {
        foreach ($rows as $r) if ($r['author_id'] !== null && in_array((int)$r['author_id'], $shield, true)) return contentReportPanelFail(404, 'not_found');
        if ($authorId !== null && in_array((int)$authorId, $shield, true)) {
            return contentReportPanelFail(403, (int)$authorId === (int)$_SESSION['admin_via_user'] ? 'target_is_you' : 'target_is_staff');
        }
    }
    if (!$waiting && (in_array($action, ['close', 'warn', 'mute', 'ban'], true) || ($action === 'remove' && (int)($input['open'] ?? 0) > 0))) {
        $last = array_reduce($rows, fn(?array $a, array $r) => $a === null || (string)$r['handled_at'] > (string)$a['handled_at'] ? $r : $a);
        return contentReportPanelFail(409, 'handled', ['by' => (string)$last['handled_by'], 'at' => (string)$last['handled_at'], 'outcome' => (string)$last['outcome']]);
    }
    $author = $authorId !== null ? userFindById($db, (int)$authorId) : null;
    $authorName = $author !== null ? (string)$author['username'] : (string)($now['author'] ?? '');
    $name = (string)($now['name'] ?? '');
    $actor = reportPanelActor($db);
    $by = $actor['username'];

    $touchesAccount = in_array($action, ['warn', 'mute', 'unmute', 'ban', 'unban'], true) || ($action === 'remove' && $mode === 'loud');
    if ($touchesAccount) {
        $why = reportAccountGuard($db, $cfg, $authorId !== null ? (int)$authorId : null);
        if ($why !== '') return contentReportPanelFail($why === 'no_author' ? 400 : 403, $why);
    }
    if ($mode === 'loud' && in_array($action, ['remove', 'warn', 'mute', 'ban'], true) && $reason === '') {
        return contentReportPanelFail(400, 'reason_required');
    }
    $src = ['kind' => $kind, 'id' => $kind === 'description' ? contentReportWordsId((string)$rows[0]['snapshot']) : $targetId, 'hash' => $hash, 'name' => $name, 'log' => false];
    $detail = ['kind' => $kind, 'target' => $targetId, 'hash' => $hash, 'mode' => $mode, 'author_id' => $authorId,
               'reports' => array_map(fn($r) => (int)$r['id'], $openRows), 'note' => reportTextAudit($note),
               'reply' => reportTextAudit($reply), 'reply_format' => $reply !== '' ? $replyFormat : null,
               'reason' => reportTextAudit($reason), 'reason_format' => $reason !== '' ? $reasonFormat : null];
    $out = ['success' => true, 'action' => $action, 'mode' => $mode];
    $what = $byId ? $targetId : $hash;

    if ($action === 'close' || $action === 'reopen') {
        if ($action === 'close') {
            $n = contentReportCloseRows($db, array_map(fn($r) => (int)$r['id'], $openRows), 'closed', $note, $reply, $by, $replyFormat);
            $out['closed'] = $n;
            $out['told'] = $n > 0 ? contentReportTellReporters($db, $cfg, $openRows, 'closed', $reply, $kind, $name, $authorName, $replyFormat) : 0;
        } else {
            $up = $db->prepare("UPDATE IGNORE content_reports SET status = 'open', open_slot = 1 WHERE kind = ? AND target_id = ? AND info_hash = ? AND status = 'closed'");
            $up->execute([$kind, $targetId, $hash]);
            $out['reopened'] = $up->rowCount();
        }
        auditLog($db, 'creport.' . $action, ['target_type' => $kind, 'target_id' => $what, 'with' => ['what' => $what], 'detail' => $detail]);
        return ['status' => 200, 'body' => $out];
    }

    if ($action === 'remove') {
        if (!$now['exists'] || ($kind === 'description' && ($now['state'] ?? '') === 'none')) return contentReportPanelFail(409, 'gone');
        $seen = is_string($input['seen'] ?? null) ? (string)$input['seen'] : '';
        if ($seen !== '' && !hash_equals(sha1((string)$now['text']), $seen)) return contentReportPanelFail(409, 'changed');
        $me = ['id' => $actor['id'], 'username' => $by];
        $done = CONTENT_REPORT_KINDS[$kind]['remove']($db, $cfg, $me, $targetId, $hash, ['report' => (int)$rows[0]['id'], 'reason' => $reason, 'block' => !empty($input['block'])]);
        if (isset($done['status'])) return $done;
        $out += $done['out'] ?? [];
        $detail += $done['detail'] ?? [];
        $n = contentReportCloseRows($db, array_map(fn($r) => (int)$r['id'], $openRows), 'removed', $note, $reply, $by, $replyFormat);
        $out['closed'] = $n;
        $out['told'] = $openRows ? contentReportTellReporters($db, $cfg, $openRows, 'removed', $reply, $kind, $name, $authorName, $replyFormat) : 0;
        if ($authorId !== null) {
            $m = userModerate($db, $cfg, ['user_id' => (int)$authorId, 'action' => 'remove', 'loud' => $mode === 'loud', 'reason' => $reason,
                                          'reason_format' => $reasonFormat, 'src' => $src]);
            if (!empty($m['ok'])) { if ($mode === 'loud') $out['warning'] = $m['warning']; }
            elseif ($mode === 'loud') return contentReportPanelFail((int)$m['status'], (string)$m['error'], array_diff_key($m, ['ok' => 1, 'status' => 1, 'error' => 1]));
        }
        $detail['warning'] = $out['warning'] ?? null;
        auditLog($db, 'creport.remove', ['target_type' => $kind, 'target_id' => $what, 'say' => array_merge(['creport.remove.' . $kind], $mode === 'loud' ? [] : ['silently']),
            'with' => ['name' => $authorName !== '' ? $authorName : '?'], 'detail' => $detail]);
        return ['status' => 200, 'body' => $out];
    }

    $uid = (int)$authorId;
    $m = userModerate($db, $cfg, ['user_id' => $uid, 'action' => $action, 'days' => $input['days'] ?? null, 'shorten' => !empty($input['shorten']), 'loud' => $mode === 'loud', 'reason' => $reason,
                                  'reason_format' => $reasonFormat, 'src' => $src]);
    if (empty($m['ok'])) return contentReportPanelFail((int)$m['status'], (string)$m['error'], array_diff_key($m, ['ok' => 1, 'status' => 1, 'error' => 1]));
    if ($action === 'warn') {
        $out['warning'] = $m['warning'];
    } elseif ($action === 'mute' || $action === 'ban') {
        $out['until'] = $m['until'];
        if ($mode === 'loud') $out['warning'] = $m['warning'];
    }
    if (!empty($m['auto'])) $out['auto'] = ['rule' => $m['auto']['rule'], 'action' => $m['auto']['action']];
    if (in_array($action, ['warn', 'mute', 'ban'], true)) {
        $outcome = ['warn' => 'warned', 'mute' => 'muted', 'ban' => 'banned'][$action];
        $n = contentReportCloseRows($db, array_map(fn($r) => (int)$r['id'], $openRows), $outcome, $note, $reply, $by, $replyFormat);
        $out['closed'] = $n;
        $out['told'] = $openRows ? contentReportTellReporters($db, $cfg, $openRows, 'handled', $reply, $kind, $name, $authorName, $replyFormat) : 0;
    }
    $detail += ['days' => $m['days'], 'until' => $out['until'] ?? null, 'warning' => $out['warning'] ?? null];
    auditLog($db, 'creport.' . $action, ['target_type' => 'user', 'target_id' => $authorName, 'say' => array_merge(['creport.' . $action], $mode === 'loud' ? [] : ['silently']),
        'with' => ['name' => $authorName], 'detail' => $detail]);
    return ['status' => 200, 'body' => $out];
}

function messageReportActionRequest(PDO $db, array $cfg, array $input): array
{
    if (!panelCan($db, $cfg, 'panel.messages.handle')) return contentReportPanelFail(403, 'no_permission');
    return dbOneAtATime($db, 'mrep|' . (int)($input['id'] ?? 0), fn(): array => messageReportAct($db, $cfg, $input));
}

function messageReportAct(PDO $db, array $cfg, array $input): array
{
    $id = (int)($input['id'] ?? 0);
    $action = strInput($input, 'action');
    ['note' => $note, 'mode' => $mode, 'reply' => $reply, 'reply_format' => $replyFormat, 'reason' => $reason, 'reason_format' => $reasonFormat, 'problem' => $problem] = reportDecision($input, $cfg);
    if ($id < 1) return contentReportPanelFail(400, __('api.common.invalid_id'));
    if ($problem !== null) return contentReportPanelFail(400, 'invalid_text', $problem);

    $st = $db->prepare("SELECT r.*, reporter.username AS reporter_name, reported.username AS reported_name
                          FROM message_reports r
                          JOIN users reporter ON reporter.id = r.reporter_id
                          JOIN users reported ON reported.id = r.reported_user_id
                         WHERE r.id = ? LIMIT 1");
    $st->execute([$id]);
    $rep = $st->fetch(PDO::FETCH_ASSOC);
    $target = (int)($rep['reported_user_id'] ?? 0);
    if (!$rep || in_array($target, reportShieldedAuthors($db, $cfg), true)) return contentReportPanelFail(404, __('api.report.not_found'));
    if ($rep['status'] !== 'open' && (in_array($action, ['close', 'warn', 'mute', 'ban'], true) || ($action === 'delete_message' && !empty($input['open'])))) {
        return contentReportPanelFail(409, 'handled', ['by' => (string)$rep['handled_by'], 'at' => (string)$rep['handled_at'], 'outcome' => (string)$rep['outcome']]);
    }

    $said = ['note' => reportTextAudit($note), 'reply' => reportTextAudit($reply)];
    $log = static fn(string $what, array $detail) => auditNote(['action' => $what, 'target_type' => 'user', 'target_id' => $rep['reported_name'], 'with' => ['name' => $rep['reported_name']],
        'detail' => ['report' => $id, 'reporter' => ['id' => (int)$rep['reporter_id'], 'name' => $rep['reporter_name']]] + $detail]);
    $close = function (string $outcome, string $titleKey) use ($db, $cfg, $rep, $id, $note, $reply, $replyFormat): void {
        $db->prepare("UPDATE message_reports SET status = 'closed', outcome = ?, note = IF(? = '', note, ?), reply_format = IF(? = '', reply_format, ?), reply = IF(? = '', reply, ?),
                             handled_by = ?, handled_at = NOW() WHERE id = ?")
           ->execute([$outcome, $note, $note, $reply, $replyFormat, $reply, $reply, mb_substr((string)(auditActor($db)['name'] ?? 'admin'), 0, 64), $id]);
        if (str_contains($reply, '/i/')) imagesRefsTouch($db, $cfg, 'mrep', (string)$id);
        $lang = recipientLangOf($db, $cfg, (int)$rep['reporter_id']);
        reportTellAnswer($db, (int)$rep['reporter_id'], $lang, langFor($lang, $titleKey, ['user' => $rep['reported_name']]), $reply, $replyFormat);
    };

    if ($action === 'close') {
        $close('closed', 'notify.report_closed');
        $log('pm.report.close', $said);
        return ['status' => 200, 'body' => ['success' => true, 'status' => 'closed']];
    }
    if ($action === 'reopen') {
        $db->prepare("UPDATE message_reports SET status = 'open', outcome = '' WHERE id = ?")->execute([$id]);
        $log('pm.report.reopen', $said);
        return ['status' => 200, 'body' => ['success' => true, 'status' => 'open']];
    }
    if (!in_array($action, ['delete_message', 'warn', 'mute', 'unmute', 'ban', 'unban'], true)) return contentReportPanelFail(400, 'unknown_action');

    if ($action === 'warn' || ($action === 'delete_message' && $mode === 'loud')) {
        $why = reportAccountGuard($db, $cfg, $target);
        if ($why !== '') return contentReportPanelFail($why === 'no_author' ? 400 : 403, $why);
        if ($reason === '') return contentReportPanelFail(400, 'reason_required');
    }
    $penalty = ['user_id' => $target, 'action' => $action, 'days' => $input['days'] ?? null, 'shorten' => !empty($input['shorten']), 'loud' => $mode === 'loud', 'reason' => $reason,
                'reason_format' => $reasonFormat, 'src' => ['kind' => 'message', 'id' => (int)$rep['message_id'], 'log' => false]];

    if ($action === 'delete_message') {
        $gone = $db->prepare("DELETE FROM user_messages WHERE id = ?");
        $gone->execute([(int)$rep['message_id']]);
        if ($gone->rowCount() === 0) return contentReportPanelFail(409, 'gone');
        $close('removed', 'notify.report_message_removed');
        $m = userModerate($db, $cfg, ['action' => 'remove'] + $penalty);
        if ($mode === 'loud' && empty($m['ok'])) return contentReportPanelFail((int)$m['status'], (string)$m['error'], array_diff_key($m, ['ok' => 1, 'status' => 1, 'error' => 1]));
        $log('pm.message.delete', ['message' => (int)$rep['message_id']] + $said + ['mode' => $mode, 'reason' => reportTextAudit($reason), 'warning' => $mode === 'loud' ? $m['warning'] : null]);
        return ['status' => 200, 'body' => ['success' => true, 'deleted' => (int)$rep['message_id'], 'status' => 'closed']];
    }

    $m = userModerate($db, $cfg, $penalty);
    if (empty($m['ok'])) return contentReportPanelFail((int)$m['status'], (string)$m['error'], array_diff_key($m, ['ok' => 1, 'status' => 1, 'error' => 1]));
    $outcome = ['warn' => 'warned', 'mute' => 'muted', 'ban' => 'banned'][$action] ?? null;
    if ($outcome !== null) $close($outcome, 'notify.report_handled');
    $log('pm.user.' . $action, ($action === 'warn' ? [] : ['days' => $m['days'], 'until' => $m['until'], 'mode' => $mode]) + $said + ['reason' => reportTextAudit($reason), 'warning' => $m['warning']]);
    return ['status' => 200, 'body' => ['success' => true, 'action' => $action] + ($action === 'warn' ? ['warning' => $m['warning'], 'status' => 'closed'] : ['until' => $m['until']])];
}
