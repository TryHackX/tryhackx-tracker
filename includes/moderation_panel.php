<?php

const MODERATION_PAGE      = 40;
const MODERATION_RESTRICTED_MAX = 1000;
const MODERATION_RESTRICTED = "((status = 'banned' AND (banned_until IS NULL OR banned_until > NOW())) OR (pm_muted_until IS NOT NULL AND pm_muted_until > NOW()))";

function moderationRowOut(array $cfg, array $w, string $base): array
{
    $fmt = (string)($w['reason_format'] ?? 'plain');
    $kind = (string)$w['source_kind'];
    $auto = $kind === 'auto';
    $reason = (string)($w['reason'] ?? '');
    $o = [
        'id' => (int)$w['id'], 'user_id' => (int)$w['user_id'], 'user' => (string)($w['username'] ?? ''),
        'avatar' => ($w['username'] ?? '') !== '' ? userAvatarField(['username' => $w['username'], 'avatar_sha' => $w['avatar_sha'] ?? null], 20, $base, $cfg) : '',
        'action' => (string)$w['action'], 'loud' => (int)$w['loud'] === 1, 'kind' => $kind, 'source_id' => (int)$w['source_id'],
        'where' => contentReportWhere($cfg, $kind, (int)$w['source_id'], (string)$w['info_hash']),
        'by' => $auto ? '' : (string)$w['by_name'], 'at' => (string)$w['created_at'], 'auto' => $auto,
        'reason' => $auto ? '' : $reason, 'reason_format' => $fmt,
        'reason_html' => (!$auto && $fmt !== 'plain' && $reason !== '') ? reportTextHtml($reason, $fmt, $cfg) : '',
        'revoked' => $w['revoked_at'] !== null, 'revoked_at' => $w['revoked_at'] !== null ? (string)$w['revoked_at'] : null,
        'revoked_by' => (string)($w['revoked_by_name'] ?? ''), 'revoke_note' => (string)($w['revoke_note'] ?? ''),
        'revoke_note_format' => (string)($w['revoke_note_format'] ?? 'plain'),
        'revoke_note_html' => ($w['revoke_note'] ?? '') !== '' && (string)($w['revoke_note_format'] ?? 'plain') !== 'plain'
            ? reportTextHtml((string)$w['revoke_note'], (string)$w['revoke_note_format'], $cfg) : '',
    ];
    if ($auto) {
        [$n, $d] = array_pad(explode('|', $reason, 2), 2, '');
        $o['auto_info'] = ['rule' => (int)$w['source_id'], 'count' => (int)$n, 'window' => (int)$d];
    }
    return $o;
}

function moderationFilters(array $q): array
{
    $time = static fn($v, bool $end = false): string => ($at = timeInput($v, $end)) ? dbDatetime($at) : '';
    $action = strInput($q, 'action');
    $state = strInput($q, 'state');
    return [
        'member' => contentReportClean(strInput($q, 'member'), 64),
        'moderator' => contentReportClean(strInput($q, 'moderator'), 64),
        'action' => in_array($action, ['warn', 'remove', 'mute', 'ban', 'auto'], true) ? $action : '',
        'state' => in_array($state, ['active', 'revoked'], true) ? $state : '',
        'from' => $time($q['from'] ?? ''), 'to' => $time($q['to'] ?? '', true),
        'user' => max(0, (int)($q['user'] ?? 0)),
    ];
}

function moderationWarningsPage(PDO $db, array $cfg, array $f, int $after = 0, int $limit = MODERATION_PAGE): array
{
    $where = ['1 = 1'];
    $args = [];
    if ($f['member'] !== '') { $where[] = 'u.username LIKE ?'; $args[] = contentReportLike($f['member'], true); }
    if ($f['moderator'] !== '') { $where[] = 'w.by_name LIKE ?'; $args[] = contentReportLike($f['moderator'], true); }
    if ($f['action'] === 'auto') { $where[] = "w.source_kind = 'auto'"; }
    elseif ($f['action'] !== '') { $where[] = 'w.action = ?'; $args[] = $f['action']; }
    if ($f['state'] === 'active') $where[] = 'w.revoked_at IS NULL';
    if ($f['state'] === 'revoked') $where[] = 'w.revoked_at IS NOT NULL';
    if ($f['from'] !== '') { $where[] = 'w.created_at >= ?'; $args[] = $f['from']; }
    if ($f['to'] !== '') { $where[] = 'w.created_at <= ?'; $args[] = $f['to']; }
    if ($f['user'] > 0) { $where[] = 'w.user_id = ?'; $args[] = $f['user']; }
    $joinClause = "FROM user_warnings w LEFT JOIN users u ON u.id = w.user_id WHERE " . implode(' AND ', $where);
    $cnt = $db->prepare("SELECT COUNT(*) $joinClause");
    $cnt->execute($args);
    $total = (int)$cnt->fetchColumn();
    $limit = max(1, min(100, $limit));
    $sql = "SELECT w.*, u.username, u.avatar_sha $joinClause" . ($after > 0 ? ' AND w.id < ' . (int)$after : '') . " ORDER BY w.id DESC LIMIT " . ($limit + 1);
    $st = $db->prepare($sql);
    $st->execute($args);
    $rows = $st->fetchAll(PDO::FETCH_ASSOC);
    $more = count($rows) > $limit;
    $rows = array_slice($rows, 0, $limit);
    $base = getBaseUrl();
    $out = array_map(fn($w) => moderationRowOut($cfg, $w, $base), $rows);
    $uids = array_values(array_unique(array_map(fn($o) => (int)$o['user_id'], $out)));
    $held = [];
    if ($uids) {
        $in = implode(',', array_fill(0, count($uids), '?'));
        $q = $db->prepare("SELECT id, status, banned_until, pm_muted_until FROM users WHERE id IN ($in)");
        $q->execute($uids);
        $t = time();
        foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $u) {
            $s = moderationState($u, $t);
            if (!$s['mute'] && !$s['ban']) continue;
            $held[(int)$u['id']] = ['mute' => $s['mute'] ? (string)$u['pm_muted_until'] : null,
                                    'ban' => $s['ban'] ? ($s['dateless'] ? MODERATION_FOREVER : (string)$u['banned_until']) : null, 'dateless' => $s['dateless']];
        }
    }
    foreach ($out as &$o) $o['now'] = $held[$o['user_id']] ?? null;
    unset($o);
    return ['rows' => $out, 'next' => ($more && $out) ? $out[count($out) - 1]['id'] : null, 'total' => $total];
}

function moderationRestricted(PDO $db, array $cfg): array
{
    $st = $db->query("SELECT id, username, status, banned_until, pm_muted_until, avatar_sha FROM users
                       WHERE " . MODERATION_RESTRICTED . " ORDER BY id DESC LIMIT " . (MODERATION_RESTRICTED_MAX + 1));
    $users = $st->fetchAll(PDO::FETCH_ASSOC);
    $more = count($users) > MODERATION_RESTRICTED_MAX;
    $users = array_slice($users, 0, MODERATION_RESTRICTED_MAX);
    if (!$users) return ['rows' => [], 'more' => false];
    $ids = array_map(fn($u) => (int)$u['id'], $users);
    $in = implode(',', array_fill(0, count($ids), '?'));
    $last = ['mute' => [], 'ban' => []];
    $q = $db->prepare("SELECT w.* FROM user_warnings w
                         JOIN (SELECT MAX(id) AS mid FROM user_warnings WHERE user_id IN ($in) AND action IN ('mute', 'ban') GROUP BY user_id, action) m ON m.mid = w.id");
    $q->execute($ids);
    foreach ($q->fetchAll(PDO::FETCH_ASSOC) as $w) $last[(string)$w['action']][(int)$w['user_id']] = $w;
    $counts = moderationCounts($db, $ids);
    $staff = array_flip(moderationStaffIds($db));
    $base = getBaseUrl();
    $now = time();
    $rows = [];
    foreach ($users as $u) {
        $uid = (int)$u['id'];
        $state = moderationState($u, $now);
        $one = static function (string $kind, ?string $endStr, bool $dateless) use ($last, $uid, $cfg, $base): array {
            $w = $last[$kind][$uid] ?? null;
            if ($dateless && ($w['source_kind'] ?? '') !== 'users') $w = null;
            return [
                'until' => $endStr, 'forever' => $endStr !== null && moderationIsForever($endStr), 'dateless' => $dateless,
                'warning' => $w === null ? null : moderationRowOut($cfg, $w + ['username' => '', 'avatar_sha' => null], $base),
            ];
        };
        $row = [
            'id' => $uid, 'name' => (string)$u['username'],
            'avatar' => userAvatarField(['username' => $u['username'], 'avatar_sha' => $u['avatar_sha']], 20, $base, $cfg),
            'staff' => isset($staff[$uid]), 'warnings' => (int)($counts[$uid] ?? 0),
            'mute' => $state['mute'] ? $one('mute', (string)$u['pm_muted_until'], false) : null,
            'ban' => $state['ban'] ? $one('ban', $u['banned_until'] !== null ? (string)$u['banned_until'] : null, $state['dateless']) : null,
        ];
        $row['since'] = max(
            (string)($row['mute']['warning']['at'] ?? ''),
            (string)($row['ban']['warning']['at'] ?? ''));
        $rows[] = $row;
    }
    usort($rows, static fn($a, $b) => strcmp($b['since'], $a['since']) ?: ($b['id'] <=> $a['id']));
    return ['rows' => $rows, 'more' => $more];
}

function moderationCounts(PDO $db, array $userIds): array
{
    $ids = array_values(array_unique(array_filter(array_map('intval', $userIds), fn($v) => $v > 0)));
    $out = array_fill_keys($ids, 0);
    if (!$ids) return $out;
    $in = implode(',', array_fill(0, count($ids), '?'));
    $st = $db->prepare("SELECT user_id, " . MODERATION_OFFENCES . " AS n FROM user_warnings WHERE user_id IN ($in) AND " . MODERATION_COUNTED . " GROUP BY user_id");
    $st->execute($ids);
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) $out[(int)$r['user_id']] = (int)$r['n'];
    return $out;
}
