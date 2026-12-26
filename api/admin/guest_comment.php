<?php
$input = readJsonBody();
$op = strInput($input, 'op');
$row = commentRow($db, (int)strInput($input, 'id'));
if ($row === null || (string)$row['status'] !== 'pending') jsonResponse(['error' => __('api.comment.not_pending')], 409);
$me = userFindById($db, (int)($_SESSION['admin_via_user'] ?? 0));
$done = $op === 'approve' ? commentApprove($db, $cfg, $me, $row, true)
      : ($op === 'delete' ? commentDelete($db, $cfg, $me, $row, __('api.comment.guest_refused'), ['authority' => 'panel']) : ['ok' => false, 'error' => 'bad_op', 'status' => 400]);
if (empty($done['ok'])) jsonResponse(['error' => __('api.comment.not_pending')], (int)($done['status'] ?? 409));
auditSuppress();
jsonResponse(['success' => true, 'message' => __($op === 'approve' ? 'api.comment.approved' : 'api.comment.deleted')]);
