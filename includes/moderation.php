<?php
require_once __DIR__ . '/reputation.php';
require_once __DIR__ . '/moderation_panel.php';

const MODERATION_FOREVER   = '2099-12-31 23:59:59';
const MODERATION_MAX_DAYS  = 3650;
const MODERATION_ACTIONS   = ['warn', 'remove', 'mute', 'ban', 'unmute', 'unban'];
const MODERATION_RULES_MAX = 20;
const MODERATION_COUNTED   = "loud = 1 AND revoked_at IS NULL AND source_kind <> 'auto'";
const MODERATION_OFFENCES  = "COUNT(DISTINCT IF(source_id = 0 AND info_hash = '', id, CONCAT(source_kind, ':', source_id, ':', info_hash)))";

function moderationFail(int $status, string $code, array $extra = []): array
{
    return ['ok' => false, 'status' => $status, 'error' => $code] + $extra;
}

function moderationIsStaff(PDO $db, int $userId): bool
{
    return $userId > 0 && in_array($userId, moderationStaffIds($db), true);
}

function moderationStaffIds(PDO $db): array
{
    $groups = [];
    foreach ($db->query("SELECT id, slug, permissions FROM user_groups")->fetchAll(PDO::FETCH_ASSOC) as $g) {
        $p = userGroupPermissions((string)$g['permissions']);
        if ((string)$g['slug'] === 'admin' || !empty($p['panel.access'])) $groups[] = (int)$g['id'];
    }
    if (!$groups) return [];
    $in = implode(',', array_fill(0, count($groups), '?'));
    $st = $db->prepare("SELECT DISTINCT user_id FROM user_group_members
                         WHERE group_id IN ($in) AND granted_at <= NOW() AND (expires_at IS NULL OR expires_at >= NOW())");
    $st->execute($groups);
    return array_map('intval', $st->fetchAll(PDO::FETCH_COLUMN));
}

function moderationTs($v): ?int
{
    if ($v === null || $v === '') return null;
    $t = strtotime((string)$v);
    return $t === false ? null : $t;
}

function moderationIsForever($v): bool
{
    return $v !== null && substr((string)$v, 0, 4) >= '2099';
}

function userRestrict(PDO $db, int $userId, string $kind, ?int $endTs): string
{
    $val = $endTs === null ? MODERATION_FOREVER : date('Y-m-d H:i:s', $endTs);
    if ($kind === 'mute') {
        $db->prepare("UPDATE users SET pm_muted_until = ? WHERE id = ?")->execute([$val, $userId]);
    } else {
        $db->prepare("UPDATE users SET status = 'banned', banned_until = ? WHERE id = ?")->execute([$val, $userId]);
    }
    return $val;
}

function userLift(PDO $db, int $userId, string $kind): void
{
    if ($kind === 'mute') {
        $db->prepare("UPDATE users SET pm_muted_until = NULL WHERE id = ?")->execute([$userId]);
    } else {
        $db->prepare("UPDATE users SET status = 'active', banned_until = NULL WHERE id = ?")->execute([$userId]);
    }
}

function moderationAfterBan(PDO $db, int $userId): void
{
    userSignOutOthers($db, $userId, false);
    userPermissionsForget($userId);
}

function moderationState(array $row, int $now): array
{
    $banned = (string)($row['status'] ?? '') === 'banned';
    $banEnd = moderationTs($row['banned_until'] ?? null);
    $dateless = $banned && $banEnd === null;
    $muteEnd = moderationTs($row['pm_muted_until'] ?? null);
    return [
        'ban' => $banned && ($dateless || $banEnd > $now), 'ban_end' => $banEnd, 'dateless' => $dateless,
        'mute' => $muteEnd !== null && $muteEnd > $now, 'mute_end' => $muteEnd,
    ];
}

function moderationUntilText(?string $until, ?array $user, array $cfg): ?string
{
    $ts = moderationTs($until);
    return $ts === null || moderationIsForever($until) ? null : userDisplayTime($ts, userDisplayTimezone($user, $cfg), 'Y-m-d H:i');
}

function moderationDays(mixed $v): ?int
{
    $n = is_string($v) && preg_match('/^\d{1,6}$/', trim($v)) ? (int)$v : $v;
    return is_int($n) && $n >= 0 && $n <= MODERATION_MAX_DAYS ? $n : null;
}

function moderationSourceKinds(): array
{
    return [...array_keys(CONTENT_REPORT_KINDS), 'message', 'manual', 'users'];
}

function moderationForeverTs(): int
{
    static $t = null;
    return $t ??= (int)strtotime(MODERATION_FOREVER);
}

function userModerate(PDO $db, array $cfg, array $req): array
{
    $userId = (int)($req['user_id'] ?? 0);
    $action = is_string($req['action'] ?? null) ? (string)$req['action'] : '';
    if (!in_array($action, MODERATION_ACTIONS, true)) return moderationFail(400, 'unknown_action');
    $lift = $action === 'unmute' || $action === 'unban';
    $loud = $action === 'warn' || !empty($req['loud']);
    $silentRemove = $action === 'remove' && !$loud;

    if ($silentRemove) {
        if ($userId <= 0 || userFindById($db, $userId) === null) return moderationFail(400, 'no_author');
    } else {
        $why = reportAccountGuard($db, $cfg, $userId);
        if ($lift && $why !== 'no_author' && panelIsOwner($db)) $why = '';
        if ($lift && $why === 'target_is_staff') $why = $action === 'unban' ? 'staff_ban' : '';
        if ($why !== '') return moderationFail($why === 'no_author' ? 400 : 403, $why);
    }
    $user = userFindById($db, $userId);
    if ($user === null) return moderationFail(400, 'no_author');
    $days = $action === 'mute' || $action === 'ban' ? moderationDays($req['days'] ?? null) : 0;
    if ($days === null) return moderationFail(400, 'days_invalid');

    $reason = reportTextClean($req['reason'] ?? '', REPORT_TEXT_MAX + 1);
    $fmt = reportTextFormat($req['reason_format'] ?? 'plain', $cfg);
    if (($msg = reportTextValidate($reason, $fmt, $cfg, REPORT_TEXT_MAX, !$lift)) !== null) return moderationFail(400, 'invalid_text', ['message' => $msg, 'field' => 'reason']);
    if ($reason === '') $fmt = 'plain';
    if (!$lift && $loud && $reason === '') return moderationFail(400, 'reason_required');

    $src = is_array($req['src'] ?? null) ? $req['src'] : [];
    $kind = in_array($src['kind'] ?? '', moderationSourceKinds(), true) ? (string)$src['kind'] : 'manual';
    $hash = preg_match('/^[0-9a-f]{40}$/', (string)($src['hash'] ?? '')) ? (string)$src['hash'] : '';
    $srcId = max(0, (int)($src['id'] ?? 0));
    $name = (string)($src['name'] ?? '');
    $by = is_array($req['by'] ?? null) ? $req['by'] : auditActor($db);
    $mayDateless = !empty($req['may_dateless']);

    $now = time();
    $own = !$db->inTransaction();
    if ($own) $db->beginTransaction();
    $out = ['ok' => true, 'status' => 200, 'action' => $action, 'days' => $days, 'warning' => null, 'count' => null, 'until' => null, 'forever' => false,
            'noop' => false, 'auto' => null];
    $banApplied = false;
    $auto = null;
    $autoWarning = 0;
    try {
        $lk = $db->prepare("SELECT status, banned_until, pm_muted_until FROM users WHERE id = ? FOR UPDATE");
        $lk->execute([$userId]);
        $row = $lk->fetch(PDO::FETCH_ASSOC);
        if (!$row) { if ($own) $db->rollBack(); return moderationFail(400, 'no_author'); }
        $st = moderationState($row, $now);

        if ($action === 'mute' || $action === 'ban') {
            if ($action === 'ban' && $st['dateless']) { if ($own) $db->rollBack(); return moderationFail(409, 'ban_is_permanent'); }
            $end = $days > 0 ? $now + $days * 86400 : null;
            $endTs = $end ?? moderationForeverTs();
            if ($st[$action] && $endTs < $st[$action . '_end'] && empty($req['shorten'])) {
                if ($own) $db->rollBack();
                return moderationFail(409, 'would_shorten', ['what' => $action, 'until' => (string)$row[$action === 'ban' ? 'banned_until' : 'pm_muted_until'], 'new' => date('Y-m-d H:i:s', $endTs)]);
            }
            $out['until'] = userRestrict($db, $userId, $action, $end);
            $out['forever'] = $end === null;
            if ($action === 'mute') { $st['mute'] = true; $st['mute_end'] = $endTs; }
            else { $st['ban'] = true; $st['ban_end'] = $endTs; $st['dateless'] = false; $banApplied = true; }
        } elseif ($lift) {
            if ($action === 'unban') {
                if ($st['dateless'] && !$mayDateless) { if ($own) $db->rollBack(); return moderationFail(403, 'ban_is_permanent'); }
                if ((string)$row['status'] === 'banned') userLift($db, $userId, 'ban'); else $out['noop'] = true;
            } else {
                if ($row['pm_muted_until'] !== null) userLift($db, $userId, 'mute'); else $out['noop'] = true;
            }
        }

        if (!$lift) {
            $had = moderationCount($db, $userId);
            $out['warning'] = userWarningWrite($db, $userId, $action, $loud, ['kind' => $kind, 'id' => $srcId, 'hash' => $hash, 'by' => $by, 'reason' => $reason, 'fmt' => $fmt]);
            if (str_contains($reason, '/i/')) imagesRefsTouch($db, $cfg, 'warn', (string)$out['warning']);
            $out['count'] = moderationCount($db, $userId);
            if ($out['count'] > $had && ($cfg['auto_penalties_enabled'] ?? '0') === '1') {
                $auto = moderationAutoEvaluate($db, $userId, $st, $now);
                if ($auto !== null) {
                    $autoWarning = $auto['warning'];
                    if ($auto['action'] === 'ban') $banApplied = true;
                }
            }
        }
        if ($own) $db->commit();
    } catch (\Throwable $e) {
        if ($own && $db->inTransaction()) $db->rollBack();
        throw $e;
    }

    if ($banApplied) moderationAfterBan($db, $userId);
    elseif ($lift) userPermissionsForget($userId);
    if ($banApplied || $action === 'unban') repRecountUser($db, $cfg, $userId);
    if ($auto !== null) $out['auto'] = $auto;

    $untilTs = ($action === 'mute' || $action === 'ban') ? ($out['forever'] ? null : $now + $days * 86400) : null;
    if ($lift) {
        if (!$out['noop'] && $loud) moderationNoticeLift($db, $cfg, $user, $action === 'unmute' ? 'mute' : 'ban', $reason, $fmt);
        if (($src['log'] ?? true) !== false) {
            auditLog($db, 'user.lift', ['target_type' => 'user', 'target_id' => $user['username'], 'say' => array_merge(['user.lift.' . ($action === 'unmute' ? 'mute' : 'ban')], $loud ? [] : ['silently']),
                'with' => ['name' => $user['username']],
                'detail' => ['noop' => $out['noop'], 'note' => reportTextAudit($reason, 80), 'note_format' => $reason !== '' ? $fmt : null]]);
        }
        return $out;
    }
    if ($loud) {
        moderationNoticeWarning($db, $cfg, $user, ['action' => $action, 'kind' => $kind, 'id' => $srcId, 'hash' => $hash, 'name' => $name,
                                'reason' => $reason, 'fmt' => $fmt, 'until' => $untilTs, 'n' => (int)$out['count']]);
    }
    if (($action === 'ban' && $loud) || ($auto['action'] ?? '') === 'ban') moderationBanMail($db, $cfg, userFindById($db, $userId) ?? $user);
    if (($src['log'] ?? true) !== false) {
        auditLog($db, 'user.warn', ['target_type' => 'user', 'target_id' => $user['username'], 'say' => array_merge(['user.warn.' . $action], $loud ? [] : ['silently']),
            'with' => ['name' => $user['username']],
            'detail' => ['warning' => $out['warning'], 'count' => $out['count'], 'kind' => $kind, 'id' => $srcId, 'hash' => $hash, 'action' => $action,
                         'loud' => $loud, 'days' => $days, 'until' => $untilTs, 'reason_format' => $reason !== '' ? $fmt : null, 'reason' => reportTextAudit($reason, 80)]]);
    }
    if ($auto !== null) {
        $user2 = userFindById($db, $userId) ?? $user;
        moderationNoticeAuto($db, $cfg, $user2, $auto);
        auditLog($db, 'user.autopenalty', ['actor' => ['type' => 'system', 'id' => null, 'name' => 'system'], 'target_type' => 'user', 'target_id' => $user['username'],
            'say' => 'user.autopenalty.' . ($auto['action'] === 'ban' ? 'ban' : 'mute'), 'with' => ['name' => $user['username'], 'n' => $auto['count']],
            'detail' => ['rule' => $auto['rule'], 'warning' => $autoWarning, 'trigger' => $out['warning'], 'count' => $auto['count'], 'window_days' => $auto['window'],
                         'action' => $auto['action'], 'duration_days' => $auto['duration'], 'until' => $auto['until']]]);
    }
    return $out;
}

function userWarningWrite(PDO $db, int $userId, string $action, bool $loud, array $w): int
{
    $db->prepare("INSERT INTO user_warnings (user_id, reason, reason_format, source_kind, source_id, info_hash, action, loud, by_id, by_name)
                  VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)")
       ->execute([$userId, (string)($w['reason'] ?? ''), (string)($w['fmt'] ?? 'plain'), $w['kind'], (int)($w['id'] ?? 0), (string)($w['hash'] ?? ''), $action, $loud ? 1 : 0,
                  !empty($w['by']['id']) ? (int)$w['by']['id'] : null, mb_substr((string)($w['by']['name'] ?? ''), 0, 64)]);
    return (int)$db->lastInsertId();
}

function moderationCount(PDO $db, int $userId): int
{
    $st = $db->prepare("SELECT " . MODERATION_OFFENCES . " FROM user_warnings WHERE user_id = ? AND " . MODERATION_COUNTED);
    $st->execute([$userId]);
    return (int)$st->fetchColumn();
}

function moderationRules(PDO $db, bool $onlyEnabled = false): array
{
    $sql = $onlyEnabled
        ? "SELECT id, warnings, window_days, action, duration_days, enabled, sort FROM auto_penalty_rules WHERE enabled = 1 ORDER BY sort, id"
        : "SELECT id, warnings, window_days, action, duration_days, enabled, sort FROM auto_penalty_rules ORDER BY sort, id";
    $rows = $db->query($sql)->fetchAll(PDO::FETCH_ASSOC);
    foreach ($rows as &$r) {
        foreach (['id', 'warnings', 'window_days', 'duration_days', 'enabled', 'sort'] as $k) $r[$k] = (int)$r[$k];
        $r['action'] = (string)$r['action'];
    }
    unset($r);
    return $rows;
}

function moderationAutoEvaluate(PDO $db, int $userId, array $st, int $now): ?array
{
    $rules = moderationRules($db, true);
    if (!$rules) return null;
    if ($st['dateless']) return null;
    if (moderationIsStaff($db, $userId)) return null;
    $forever = moderationForeverTs();
    $count = $db->prepare("SELECT " . MODERATION_OFFENCES . " FROM user_warnings WHERE user_id = ? AND " . MODERATION_COUNTED . " AND created_at >= ?");
    $best = null;
    foreach ($rules as $r) {
        $count->execute([$userId, date('Y-m-d H:i:s', $now - $r['window_days'] * 86400)]);
        $n = (int)$count->fetchColumn();
        if ($n < $r['warnings']) continue;
        $end = $r['duration_days'] > 0 ? $now + $r['duration_days'] * 86400 : $forever;
        $rank = $r['action'] === 'ban' ? 2 : 1;
        if ($best === null || $rank > $best['rank'] || ($rank === $best['rank'] && $end > $best['end'])) {
            $best = ['rule' => $r, 'rank' => $rank, 'end' => $end, 'count' => $n];
        }
    }
    if ($best === null) return null;
    $rule = $best['rule'];
    if ($rule['action'] === 'mute') {
        if ($st['ban']) return null;
        if ($best['end'] <= ($st['mute'] ? (int)$st['mute_end'] : 0)) return null;
    } else {
        if ($best['end'] <= ($st['ban'] ? (int)$st['ban_end'] : 0)) return null;
    }
    $endTs = $best['end'] >= $forever ? null : $best['end'];
    userRestrict($db, $userId, $rule['action'], $endTs);
    $warning = userWarningWrite($db, $userId, $rule['action'], true, ['kind' => 'auto', 'id' => $rule['id'], 'reason' => $best['count'] . '|' . $rule['window_days']]);
    return ['rule' => $rule['id'], 'action' => $rule['action'], 'count' => $best['count'], 'window' => $rule['window_days'],
            'duration' => $rule['duration_days'], 'until' => $endTs, 'warning' => $warning];
}

function moderationRulesClean($rows): array
{
    if (!is_array($rows)) return ['error' => 'rules_invalid', 'row' => -1];
    $rows = array_values($rows);
    if (count($rows) > MODERATION_RULES_MAX) return ['error' => 'rules_too_many', 'row' => -1];
    $out = [];
    foreach ($rows as $i => $r) {
        if (!is_array($r)) return ['error' => 'rules_invalid', 'row' => $i];
        $int = static fn($v): ?int => (is_int($v) || (is_string($v) && preg_match('/^\d{1,6}$/', trim($v)))) ? (int)$v : null;
        $w = $int($r['warnings'] ?? null); $d = $int($r['window_days'] ?? null); $dur = $int($r['duration_days'] ?? null);
        $action = (string)($r['action'] ?? '');
        if ($w === null || $w < 1 || $w > 100) return ['error' => 'rule_warnings', 'row' => $i];
        if ($d === null || $d < 1 || $d > 365) return ['error' => 'rule_window', 'row' => $i];
        if (!in_array($action, ['mute', 'ban'], true)) return ['error' => 'rule_action', 'row' => $i];
        if ($dur === null || $dur < 0 || $dur > 365) return ['error' => 'rule_duration', 'row' => $i];
        $id = $int($r['id'] ?? null);
        $out[] = ['id' => $id !== null && $id > 0 ? $id : 0, 'warnings' => $w, 'window_days' => $d, 'action' => $action, 'duration_days' => $dur,
                  'enabled' => empty($r['enabled']) || (string)$r['enabled'] === '0' ? 0 : 1];
    }
    return ['rows' => $out];
}

function moderationRulesSave(PDO $db, array $rows, ?bool $enabled): array
{
    $db->beginTransaction();
    try {
        $keep = [];
        $upd = $db->prepare("UPDATE auto_penalty_rules SET warnings = ?, window_days = ?, action = ?, duration_days = ?, enabled = ?, sort = ? WHERE id = ?");
        $ins = $db->prepare("INSERT INTO auto_penalty_rules (warnings, window_days, action, duration_days, enabled, sort) VALUES (?, ?, ?, ?, ?, ?)");
        $existing = array_map('intval', $db->query("SELECT id FROM auto_penalty_rules")->fetchAll(PDO::FETCH_COLUMN));
        foreach ($rows as $i => $r) {
            $sort = ($i + 1) * 10;
            if ($r['id'] > 0 && in_array($r['id'], $existing, true)) {
                $upd->execute([$r['warnings'], $r['window_days'], $r['action'], $r['duration_days'], $r['enabled'], $sort, $r['id']]);
                $keep[] = $r['id'];
            } else {
                $ins->execute([$r['warnings'], $r['window_days'], $r['action'], $r['duration_days'], $r['enabled'], $sort]);
                $keep[] = (int)$db->lastInsertId();
            }
        }
        $gone = array_values(array_diff($existing, $keep));
        if ($gone) {
            $in = implode(',', array_fill(0, count($gone), '?'));
            $db->prepare("DELETE FROM auto_penalty_rules WHERE id IN ($in)")->execute($gone);
        }
        if ($enabled !== null) {
            $db->prepare("INSERT INTO settings (`key`, `value`) VALUES ('auto_penalties_enabled', ?) ON DUPLICATE KEY UPDATE `value` = VALUES(`value`)")
               ->execute([$enabled ? '1' : '0']);
        }
        $db->commit();
    } catch (\Throwable $e) {
        if ($db->inTransaction()) $db->rollBack();
        throw $e;
    }
    getSettings($db, true);
    return ['rules' => moderationRules($db), 'enabled' => $enabled === null ? null : ($enabled ? '1' : '0')];
}

function userWarningRevoke(PDO $db, array $cfg, int $warningId, array $opts = []): array
{
    $note = reportTextClean($opts['note'] ?? '', REPORT_TEXT_MAX + 1);
    $fmt = reportTextFormat($opts['note_format'] ?? 'plain', $cfg);
    if (($msg = reportTextValidate($note, $fmt, $cfg)) !== null) return moderationFail(400, 'invalid_text', ['message' => $msg, 'field' => 'note']);
    if ($note === '') $fmt = 'plain';
    $tell = !empty($opts['tell']);
    $liftCurrent = !empty($opts['lift_current']);
    $mayDateless = !empty($opts['may_dateless']);

    $q = $db->prepare("SELECT id, user_id, action, loud, source_kind, created_at FROM user_warnings WHERE id = ?");
    $q->execute([$warningId]);
    $w = $q->fetch(PDO::FETCH_ASSOC);
    if (!$w) return moderationFail(404, 'not_found');
    $userId = (int)$w['user_id'];
    $user = userFindById($db, $userId);
    if ($user === null) return moderationFail(404, 'not_found');
    if (reportAccountGuard($db, $cfg, $userId) === 'target_is_you' && !panelIsOwner($db)) return moderationFail(403, 'target_is_you');
    $by = auditActor($db);
    $byName = mb_substr((string)($by['name'] ?? ''), 0, 64);
    $now = time();

    $own = !$db->inTransaction();
    if ($own) $db->beginTransaction();
    $lifted = ['mute' => false, 'ban' => false];
    $skipped = null;
    try {
        $lk = $db->prepare("SELECT status, banned_until, pm_muted_until FROM users WHERE id = ? FOR UPDATE");
        $lk->execute([$userId]);
        $row = $lk->fetch(PDO::FETCH_ASSOC);
        if (!$row) { if ($own) $db->rollBack(); return moderationFail(404, 'not_found'); }
        $up = $db->prepare("UPDATE user_warnings SET revoked_at = NOW(), revoked_by_id = ?, revoked_by_name = ?, revoke_note = ?, revoke_note_format = ?
                             WHERE id = ? AND revoked_at IS NULL");
        $up->execute([!empty($by['id']) ? (int)$by['id'] : null, $byName, $note !== '' ? $note : null, $fmt, $warningId]);
        if ($up->rowCount() !== 1) { if ($own) $db->rollBack(); return moderationFail(409, 'already_revoked'); }
        if ($liftCurrent) {
            $st = moderationState($row, $now);
            if ($st['mute']) { userLift($db, $userId, 'mute'); $lifted['mute'] = true; }
            if ($st['ban']) {
                if (moderationIsStaff($db, $userId) && !panelIsOwner($db)) $skipped = 'staff_ban';
                elseif ($st['dateless'] && !$mayDateless) $skipped = 'ban_is_permanent';
                else { userLift($db, $userId, 'ban'); $lifted['ban'] = true; }
            }
        }
        if ($own) $db->commit();
    } catch (\Throwable $e) {
        if ($own && $db->inTransaction()) $db->rollBack();
        throw $e;
    }
    if ($lifted['ban'] || $lifted['mute']) userPermissionsForget($userId);
    if ($lifted['ban']) repRecountUser($db, $cfg, $userId);

    $told = $tell && (int)$w['loud'] === 1;
    if ($told) moderationNoticeRevoked($db, $cfg, $user, strtotime((string)$w['created_at']) ?: $now, $note, $fmt);
    if ($told) {
        foreach (['mute', 'ban'] as $k) if ($lifted[$k]) moderationNoticeLift($db, $cfg, $user, $k, '', 'plain');
    }
    auditLog($db, 'warning.revoke', ['target_type' => 'user', 'target_id' => $user['username'],
        'say' => array_merge(['warning.revoke'], $lifted['mute'] ? ['user.lift.mute'] : [], $lifted['ban'] ? ['user.lift.ban'] : []), 'with' => ['id' => $warningId, 'name' => $user['username']],
        'detail' => ['warning' => $warningId, 'action' => (string)$w['action'], 'kind' => (string)$w['source_kind'], 'told' => $told, 'lifted' => $lifted,
                     'lift_skipped' => $skipped, 'note' => reportTextAudit($note, 80), 'note_format' => $note !== '' ? $fmt : null]]);
    return ['ok' => true, 'status' => 200, 'user_id' => $userId, 'told' => $told, 'lifted' => $lifted, 'lift_skipped' => $skipped];
}

function moderationCounted(string $lang, string $family, int $n): string
{
    return plural($n, $family, [], $lang);
}

function moderationNoticeWarning(PDO $db, array $cfg, array $user, array $w): void
{
    $lang = recipientLang($cfg, $user);
    $action = (string)$w['action'];
    $kind = (string)$w['kind'];
    if ($action === 'mute' || $action === 'ban') {
        if ($w['until'] === null) {
            $title = langFor($lang, $action === 'mute' ? 'notify.warn_muted_forever' : 'notify.warn_banned_forever');
        } else {
            $date = userDisplayTime((int)$w['until'], userDisplayTimezone($user, $cfg), 'Y-m-d H:i');
            $title = langFor($lang, $action === 'mute' ? 'notify.warn_muted' : 'notify.warn_banned', ['date' => $date]);
        }
    } else {
        $title = langFor($lang, ($action === 'remove' && $kind !== 'manual' ? 'notify.warn_removed_' : 'notify.warn_about_') . $kind, ['name' => (string)$w['name']]);
    }
    $reason = (string)$w['reason'];
    $fmt = (string)$w['fmt'];
    if ($fmt === 'plain') {
        $body = langFor($lang, 'notify.warn_reason', ['reason' => $reason])
              . ($action === 'mute' ? "\n" . langFor($lang, 'notify.warn_muted_what') : '')
              . "\n" . langFor($lang, 'notify.warn_count', ['n' => (int)$w['n']]);
        $rich = null;
    } else {
        $body = ($action === 'mute' ? langFor($lang, 'notify.warn_muted_what') . "\n" : '')
              . langFor($lang, 'notify.warn_count', ['n' => (int)$w['n']]) . "\n" . langFor($lang, 'notify.warn_reason_lead');
        $rich = $reason;
    }
    $link = null;
    $hash = (string)$w['hash'];
    if ($hash !== '' && !($kind === 'torrent' && $action === 'remove')) {
        $link = ($kind === 'comment' && $action !== 'remove' && (int)$w['id'] > 0)
            ? commentLink($hash, (int)$w['id']) : '?action=search&hash=' . $hash;
    }
    userNotify($db, (int)$user['id'], 'warning', $title, $body, $link, null, $rich, $rich !== null ? $fmt : null);
}

function moderationNoticeAuto(PDO $db, array $cfg, array $user, array $a): void
{
    $lang = recipientLang($cfg, $user);
    $vars = ['warnings' => moderationCounted($lang, 'notify.auto_warnings', (int)$a['count']),
             'window' => moderationCounted($lang, 'notify.auto_window', (int)$a['window'])];
    if ($a['until'] === null) {
        $title = langFor($lang, $a['action'] === 'ban' ? 'notify.auto_banned_forever' : 'notify.auto_muted_forever', $vars);
    } else {
        $vars['date'] = userDisplayTime((int)$a['until'], userDisplayTimezone($user, $cfg), 'Y-m-d H:i');
        $title = langFor($lang, $a['action'] === 'ban' ? 'notify.auto_banned' : 'notify.auto_muted', $vars);
    }
    $body = langFor($lang, 'notify.auto_body') . ($a['action'] === 'mute' ? "\n" . langFor($lang, 'notify.warn_muted_what') : '');
    userNotify($db, (int)$user['id'], 'warning', $title, $body, '?action=account#acc-card-standing');
}

function moderationBanWords(PDO $db, array $cfg, array $user, ?string $lang = null): array
{
    $lang ??= langCurrent();
    $dateless = trim((string)($user['banned_until'] ?? '')) === '';
    $until = moderationUntilText($user['banned_until'] ?? null, $user, $cfg);
    $out = ['text' => langFor($lang, 'account.standing_banned' . ($dateless ? '_nodate' : ($until === null ? '_forever' : '')), ['date' => (string)$until]),
            'reason' => '', 'contact' => ($cfg['contact_visible'] ?? '1') === '1' ? trim((string)($cfg['site_email'] ?? '')) : ''];
    $st = $db->prepare("SELECT reason, reason_format, source_kind, loud, revoked_at FROM user_warnings WHERE user_id = ? AND action = 'ban' ORDER BY id DESC LIMIT 1");
    $st->execute([(int)$user['id']]);
    $w = $st->fetch(PDO::FETCH_ASSOC);
    if ($dateless || !$w || (int)$w['loud'] !== 1 || $w['revoked_at'] !== null) return $out;
    if ($w['source_kind'] === 'auto') {
        [$n, $d] = array_pad(explode('|', (string)$w['reason'], 2), 2, '');
        $out['reason'] = langFor($lang, 'account.standing_auto', ['warnings' => moderationCounted($lang, 'notify.auto_warnings', (int)$n), 'window' => moderationCounted($lang, 'notify.auto_window', (int)$d)]);
    } else {
        $out['reason'] = mailRichParts((string)$w['reason'], (string)$w['reason_format'], $cfg)[1];
    }
    return $out;
}

function moderationBanMail(PDO $db, array $cfg, array $user): void
{
    if ((int)($user['email_verified'] ?? 0) !== 1) return;
    $lang = recipientLang($cfg, $user);
    $w = moderationBanWords($db, $cfg, $user, $lang);
    $words = array_filter([$w['text'], $w['reason'] !== '' ? langFor($lang, 'js.app.ban_reason', ['reason' => $w['reason']]) : '',
                           $w['contact'] !== '' ? langFor($lang, 'js.app.ban_contact', ['email' => $w['contact']]) : '']);
    userNotifyMail($db, $cfg, $user, langFor($lang, 'mail.banned_subject', ['site' => $cfg['site_name'] ?? 'Tracker']), implode("\n\n", $words), ['transactional' => true, 'lang' => $lang]);
}

function moderationNoticeLift(PDO $db, array $cfg, array $user, string $what, string $note, string $fmt): void
{
    $lang = recipientLang($cfg, $user);
    $title = langFor($lang, $what === 'mute' ? 'notify.unmuted' : 'notify.unbanned');
    $body = langFor($lang, $what === 'mute' ? 'notify.unmuted_body' : 'notify.unbanned_body');
    moderationNoticeWithNote($db, (int)$user['id'], 'account', $title, $body, $lang, $note, $fmt);
}

function moderationNoticeRevoked(PDO $db, array $cfg, array $user, int $warnedAt, string $note, string $fmt): void
{
    $lang = recipientLang($cfg, $user);
    $date = userDisplayTime($warnedAt, userDisplayTimezone($user, $cfg), 'Y-m-d');
    moderationNoticeWithNote($db, (int)$user['id'], 'account', langFor($lang, 'notify.warn_revoked'),
                             langFor($lang, 'notify.warn_revoked_body', ['date' => $date]), $lang, $note, $fmt);
}

function moderationNoticeWithNote(PDO $db, int $userId, string $type, string $title, string $body, string $lang, string $note, string $fmt): void
{
    if ($note === '') { userNotify($db, $userId, $type, $title, $body); return; }
    if ($fmt === 'plain') {
        userNotify($db, $userId, $type, $title, $body . "\n" . langFor($lang, 'notify.report_reply', ['reply' => $note]));
        return;
    }
    userNotify($db, $userId, $type, $title, $body . "\n" . langFor($lang, 'notify.report_reply_lead'), null, null, $note, $fmt);
}

function accountStandingContext(PDO $db, array $cfg, int $userId): array
{
    if ($userId <= 0) return [];
    $user = userFindById($db, $userId);
    if ($user === null) return [];
    $tz = userDisplayTimezone($user, $cfg);
    $when = static fn(int $ts): string => $tz !== null ? userDisplayTime($ts, $tz, 'Y-m-d H:i') : date('Y-m-d H:i', $ts);
    $state = moderationState($user, time());
    $out = ['mute' => null, 'ban' => null, 'warnings' => [], 'count' => moderationCount($db, $userId)];
    if ($state['mute']) $out['mute'] = ['forever' => moderationIsForever($user['pm_muted_until']), 'until' => $when((int)$state['mute_end'])];
    if ($state['ban']) {
        $out['ban'] = ['forever' => $state['dateless'] || moderationIsForever($user['banned_until']), 'until' => $state['dateless'] ? null : $when((int)$state['ban_end'])];
    }
    $st = $db->prepare("SELECT id, reason, reason_format, source_kind, source_id, action, created_at FROM user_warnings
                         WHERE user_id = ? AND loud = 1 AND revoked_at IS NULL ORDER BY id DESC LIMIT 50");
    $st->execute([$userId]);
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $w) {
        $auto = (string)$w['source_kind'] === 'auto';
        $item = ['at' => $when((int)strtotime((string)$w['created_at'])), 'action' => (string)$w['action'], 'kind' => (string)$w['source_kind'],
                 'html' => '', 'auto' => null];
        if ($auto) {
            [$n, $d] = array_pad(explode('|', (string)$w['reason'], 2), 2, '');
            $item['auto'] = ['count' => (int)$n, 'window' => (int)$d];
        } else {
            $item['html'] = reportTextHtml((string)$w['reason'], (string)$w['reason_format'], $cfg);
        }
        $out['warnings'][] = $item;
    }
    if ($out['mute'] === null && $out['ban'] === null && !$out['warnings']) return [];
    return $out;
}
