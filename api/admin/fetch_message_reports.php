<?php
if (!panelCan($db, $cfg, 'panel.messages.view')) jsonResponse(['error' => 'no_permission'], 403);
if (!pmEnabled($cfg)) jsonResponse(['error' => 'pm_disabled'], 404);

$status  = strInput($_GET, 'status', 'open');
if (!in_array($status, ['open', 'closed', 'all'], true)) $status = 'open';
$search  = trim(strInput($_GET, 'search'));
$page    = max(1, (int)($_GET['page'] ?? 1));
$perPage = max(1, min(100, (int)($cfg['items_per_page'] ?? 25)));

$where  = [];
$params = [];
if ($status !== 'all') { $where[] = 'r.status = ?'; $params[] = $status; }
if ($search !== '') {
    $where[] = '(reporter.username LIKE ? OR reported.username LIKE ? OR r.reason LIKE ?)';
    $like = '%' . likeEscape($search) . '%';
    array_push($params, $like, $like, $like);
}
[$clause, $shieldArgs] = reportShieldSql($db, $cfg, 'message');
if ($clause !== '') { $where[] = $clause; array_push($params, ...$shieldArgs); }
$w = $where ? 'WHERE ' . implode(' AND ', $where) : '';

$base = "FROM message_reports r
          JOIN users reporter ON reporter.id = r.reporter_id
          JOIN users reported ON reported.id = r.reported_user_id";

$cnt = $db->prepare("SELECT COUNT(*) $base $w");
$cnt->execute($params);
$total = (int)$cnt->fetchColumn();
$pages = max(1, (int)ceil($total / $perPage));
$page  = min($page, $pages);

$sql = "SELECT r.*, reporter.username AS reporter_name, reported.username AS reported_name,
               reporter.avatar_sha AS reporter_avatar_sha, reported.avatar_sha AS reported_avatar_sha,
               m.body AS msg_body, m.body_format AS msg_format, m.created_at AS msg_at, m.id AS msg_id,
               c.body AS ctx_body, c.body_format AS ctx_format, c.created_at AS ctx_at,
               c.sender_id AS ctx_sender
          $base
          LEFT JOIN user_messages m ON m.id = r.message_id
          LEFT JOIN user_messages c ON c.id = r.context_id
          $w ORDER BY r.created_at DESC LIMIT ? OFFSET ?";
$st = $db->prepare($sql);
$i = 1;
foreach ($params as $v) $st->bindValue($i++, $v, PDO::PARAM_STR);
$st->bindValue($i++, $perPage, PDO::PARAM_INT);
$st->bindValue($i, ($page - 1) * $perPage, PDO::PARAM_INT);
$st->execute();

$rows = [];
$base = getBaseUrl();
$face = static fn(string $name, $sha): string => userAvatarField(['username' => $name, 'avatar_sha' => $sha], 20, $base, $cfg);
$found = $st->fetchAll(PDO::FETCH_ASSOC);
$authors = reportAuthorStates($db, $cfg, array_column($found, 'reported_user_id'));
foreach ($found as $r) {
    $reporterAv = $face((string)$r['reporter_name'], $r['reporter_avatar_sha']);
    $reportedAv = $face((string)$r['reported_name'], $r['reported_avatar_sha']);
    $ctxMine = (int)$r['ctx_sender'] === (int)$r['reported_user_id'];
    $rows[] = [
        'id'         => (int)$r['id'],
        'status'     => (string)$r['status'],
        'reason'     => (string)$r['reason'],
        'note'       => (string)($r['note'] ?? ''),
        'reply'      => (string)($r['reply'] ?? ''),
        'reply_format' => (string)($r['reply_format'] ?? 'plain'),
        'reply_html' => (($r['reply_format'] ?? 'plain') !== 'plain' && (string)($r['reply'] ?? '') !== '')
            ? reportTextHtml((string)$r['reply'], (string)$r['reply_format'], $cfg) : '',
        'reporter'   => (string)$r['reporter_name'],
        'reported'   => (string)$r['reported_name'],
        'reporter_avatar' => $reporterAv,
        'reported_avatar' => $reportedAv,
        'created_at' => (string)$r['created_at'],
        'handled_by' => (string)$r['handled_by'],
        'handled_at' => $r['handled_at'] ? (string)$r['handled_at'] : null,
        'outcome'    => (string)$r['outcome'],
        'message'    => $r['msg_id'] || $r['snapshot'] !== null ? [
            'copy' => !$r['msg_id'],
            'html' => pmRenderBody((string)($r['msg_id'] ? $r['msg_body'] : $r['snapshot']), (string)($r['msg_id'] ? $r['msg_format'] : $r['snapshot_format']), $cfg, true, $db),
            'at'   => (string)$r['msg_at'],
        ] : null,
        'context_gone' => !$r['ctx_at'] && $r['context_id'] !== null,
        'context'    => $r['ctx_at'] ? [
            'html' => pmRenderBody((string)$r['ctx_body'], (string)$r['ctx_format'], $cfg, true, $db),
            'at'   => (string)$r['ctx_at'],
            'from' => $ctxMine ? (string)$r['reported_name'] : (string)$r['reporter_name'],
            'from_avatar' => $ctxMine ? $reportedAv : $reporterAv,
        ] : null,
        'state'      => array_diff_key($authors[(int)$r['reported_user_id']], ['name' => 1, 'avatar_sha' => 1]),
    ];
}

$clause = $clause !== '' ? ' AND ' . $clause : '';
$openSt = $db->prepare("SELECT COUNT(*) FROM message_reports r WHERE r.status = 'open'$clause");
$openSt->execute($shieldArgs);
$open = (int)$openSt->fetchColumn();
$reader = auditActor($db);
if ($rows && rateLimitAllow('pmread', $reader['type'] . (int)$reader['id'], 1, 3600)) {
    auditLog($db, 'pm.report.read', ['target_type' => 'report', 'with' => ['n' => count($rows)], 'detail' => ['reports' => array_column($rows, 'id')]]);
}
jsonResponse([
    'reports' => $rows,
    'total'   => $total,
    'page'    => $page,
    'pages'   => $pages,
    'open'    => $open,
    'may_handle' => panelCan($db, $cfg, 'panel.messages.handle'),
]);
