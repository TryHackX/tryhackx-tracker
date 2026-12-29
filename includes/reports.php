<?php
require_once __DIR__ . '/antispam.php';
require_once __DIR__ . '/moderation.php';
require_once __DIR__ . '/report_text.php';
require_once __DIR__ . '/report_kinds.php';
require_once __DIR__ . '/reports_panel.php';

const CONTENT_REPORT_REASON_MAX    = 300;
const CONTENT_REPORT_RATE_PER_HOUR = 20;

function contentReportMayReport(PDO $db, array $cfg, ?array $me): bool
{
    $uid = (int)($me['id'] ?? 0);
    return $uid > 0 && usersEnabled($cfg) && userIdHasPermission($db, $cfg, $uid, 'content.report');
}

function contentReportClean($s, int $max): string
{
    if (!is_string($s)) return '';
    if (!mb_check_encoding($s, 'UTF-8')) $s = (string)mb_convert_encoding($s, 'UTF-8', 'UTF-8');
    $s = (string)preg_replace('/[\x00-\x1F\x7F]+/u', ' ', $s);
    $s = trim((string)preg_replace('/\s{2,}/u', ' ', withoutHiddenMarks($s)));
    return mb_substr($s, 0, $max, 'UTF-8');
}

function contentReportOpenBy(PDO $db, string $kind, int $targetId, string $hash, int $uid): bool
{
    $st = $db->prepare("SELECT 1 FROM content_reports WHERE kind = ? AND target_id = ? AND info_hash = ? AND reporter_id = ? AND status = 'open' LIMIT 1");
    $st->execute([$kind, $targetId, $hash, $uid]);
    return (bool)$st->fetchColumn();
}

function contentReportFlags(PDO $db, array $cfg, ?array $me, string $kind, array $rows): array
{
    $out = [];
    foreach ($rows as $r) $out[(int)($r['id'] ?? 0)] = ['can' => false, 'reported' => false];
    $uid = (int)($me['id'] ?? 0);
    if (!$rows || $uid <= 0 || !in_array($kind, ['comment', 'shout'], true) || !contentReportKindOn($cfg, $kind)
        || !contentReportMayReport($db, $cfg, $me)) return $out;
    $ids = [];
    foreach ($rows as $r) {
        $id = (int)($r['id'] ?? 0);
        $author = ($r['user_id'] ?? null) === null ? 0 : (int)$r['user_id'];
        if ($id <= 0 || $author === $uid) continue;
        if ($kind === 'comment' && (string)($r['status'] ?? 'visible') !== 'visible') continue;
        if ($kind === 'shout' && !empty($r['is_system'])) continue;
        $out[$id]['can'] = true;
        $ids[] = $id;
    }
    if (!$ids) return $out;
    $in = implode(',', array_fill(0, count($ids), '?'));
    $st = $db->prepare("SELECT target_id FROM content_reports WHERE kind = ? AND reporter_id = ? AND status = 'open' AND target_id IN ($in)");
    $st->execute(array_merge([$kind, $uid], $ids));
    foreach ($st->fetchAll(PDO::FETCH_COLUMN) as $t) if (isset($out[(int)$t])) $out[(int)$t]['reported'] = true;
    return $out;
}

function contentReportDescFlags(PDO $db, array $cfg, ?array $me, string $hash, ?array $rec): array
{
    $no = ['can' => false, 'reported' => false];
    $uid = (int)($me['id'] ?? 0);
    if ($uid <= 0 || $rec === null || !contentOccupied($rec) || ($rec['content_status'] ?? '') !== 'approved' || !empty($rec['banned'])) return $no;
    if (!contentReportKindOn($cfg, 'description') || !contentReportMayReport($db, $cfg, $me)) return $no;
    if (($rec['content_user_id'] ?? null) !== null && (int)$rec['content_user_id'] === $uid) return $no;
    return ['can' => true, 'reported' => contentReportOpenBy($db, 'description', 0, strtolower($hash), $uid)];
}

function contentReportFloodCheck(PDO $db, array $cfg, ?array $me, string $ip, array $input = [], ?array &$ticket = null): ?array
{
    $ticket = null;
    $uid = (int)($me['id'] ?? 0);
    $t = antispamCheck($db, $cfg, 'report', antispamSubject($me, $ip), null, ['input' => $input]);
    if (!$t['ok']) return ['status' => (int)$t['status'], 'error' => (string)$t['body']['error'], 'body' => $t['body']];
    if (!rateLimitAllow('creport', 'u' . $uid, CONTENT_REPORT_RATE_PER_HOUR, 3600)) {
        antispamRelease($db, $t['ticket']);
        return ['status' => 429, 'error' => 'rate_limit', 'retry_after' => 3600];
    }
    $ticket = $t['ticket'];
    return null;
}

function contentReportFail(int $status, string $code, array $vars = [], array $extra = []): array
{
    return ['status' => $status, 'body' => ['success' => false, 'error' => $code, 'message' => __('api.creport.' . $code, $vars)] + $extra];
}

function contentReportRequest(PDO $db, array $cfg, ?array $me, array $input, string $ip = ''): array
{
    if (!verifyCsrfToken($input['csrf_token'] ?? null)) return ['status' => 403, 'body' => csrfRefusal()];
    $kind = is_string($input['kind'] ?? null) ? (string)$input['kind'] : '';
    if (!isset(CONTENT_REPORT_KINDS[$kind])) return contentReportFail(400, 'bad_kind');
    $uid = (int)($me['id'] ?? 0);
    if ($uid <= 0 || !usersEnabled($cfg)) return contentReportFail(401, 'login');
    if (!contentReportKindOn($cfg, $kind)) return contentReportFail(404, 'disabled');
    if (!contentReportMayReport($db, $cfg, $me)) return contentReportFail(403, 'no_permission');
    $id = is_numeric($input['id'] ?? null) ? (int)$input['id'] : 0;
    $hash = is_string($input['hash'] ?? null) ? strtolower(trim((string)$input['hash'])) : '';
    $t = contentReportTargetFor($db, $cfg, $me, $kind, $id, $hash);
    if ($t === null) return contentReportFail(404, 'not_found');
    if ($t['author_id'] !== null && (int)$t['author_id'] === $uid) return contentReportFail(400, CONTENT_REPORT_KINDS[$kind]['own']);
    if (contentReportOpenBy($db, $kind, (int)$t['target_id'], (string)$t['info_hash'], $uid)) {
        return ['status' => 200, 'body' => ['success' => true, 'reported' => true, 'already' => true, 'message' => __('api.creport.already')]];
    }
    $ticket = null;
    $flood = contentReportFloodCheck($db, $cfg, $me, $ip, $input, $ticket);
    if ($flood !== null) {
        if (isset($flood['body']) && is_array($flood['body'])) return ['status' => (int)$flood['status'], 'body' => $flood['body']];
        $extra = $flood;
        unset($extra['status'], $extra['error']);
        return contentReportFail((int)$flood['status'], (string)$flood['error'], [], $extra);
    }
    $raw = is_string($input['reason'] ?? null) ? (string)$input['reason'] : '';
    $reason = contentReportClean($raw, CONTENT_REPORT_REASON_MAX + 1);
    if ($reason === '') { antispamRelease($db, $ticket); return contentReportFail(400, 'reason_required'); }
    if (mb_strlen($reason, 'UTF-8') > CONTENT_REPORT_REASON_MAX) {
        antispamRelease($db, $ticket);
        return contentReportFail(400, 'reason_too_long', ['max' => CONTENT_REPORT_REASON_MAX]);
    }
    try {
        $db->prepare("INSERT INTO content_reports (kind, target_id, info_hash, author_id, reporter_id, reason, snapshot, snapshot_format)
                      VALUES (?, ?, ?, ?, ?, ?, ?, ?)")
           ->execute([$kind, (int)$t['target_id'], (string)$t['info_hash'], $t['author_id'], $uid, $reason,
                      contentReportSnapshot((string)$t['text']), mb_substr((string)$t['format'], 0, 16)]);
    } catch (\PDOException $e) {
        antispamRelease($db, $ticket);
        if ($e->getCode() === '23000') {
            return ['status' => 200, 'body' => ['success' => true, 'reported' => true, 'already' => true, 'message' => __('api.creport.already')]];
        }
        return contentReportFail(500, 'failed');
    }
    $rid = (int)$db->lastInsertId();
    auditLog($db, 'creport.file', ['target_type' => $kind, 'target_id' => CONTENT_REPORT_KINDS[$kind]['id'] ? (string)$t['target_id'] : $t['info_hash'],
        'say' => 'creport.file.' . $kind, 'detail' => ['report' => $rid, 'hash' => (string)$t['info_hash'], 'author_id' => $t['author_id']]]);
    return ['status' => 200, 'body' => ['success' => true, 'reported' => true, 'already' => false, 'message' => __('api.creport.reported')]];
}
