<?php
$isPost = ($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST';
$input = [];
if ($isPost) {
    $input = readJsonBody();
    requireCsrf($input['csrf_token'] ?? null);
}
if (!shoutEnabled($cfg)) jsonResponse(['error' => 'disabled'], 403);
$me = currentUser($db);
if (!$me) jsonResponse(['error' => 'login_required'], 401);
if (!$isPost && session_status() === PHP_SESSION_ACTIVE) session_write_close();
header('Cache-Control: private, no-store');

if (!rateLimitAllow('shoutedit', ipBucket(getClientIp($cfg)), 120, 60)) {
    jsonResponse(['error' => 'rate_limit', 'retry_after' => 60], 429);
}

$id = max(0, (int)($isPost ? ($input['id'] ?? 0) : ($_GET['id'] ?? 0)));
$r = $isPost
    ? shoutEdit($db, $cfg, $me, $id, (string)($input['body'] ?? ''), getClientIp($cfg))
    : shoutEditSource($db, $cfg, $me, $id);

if (!empty($r['ok'])) {
    jsonResponse($isPost
        ? ['success' => true, 'row' => $r['row'], 'changed' => !empty($r['changed']), 'note' => $r['note'], 'lang' => langCurrent()]
        : ['success' => true, 'id' => $r['id'], 'body' => $r['body'], 'format' => $r['format'], 'left' => (int)$r['left']]);
}

switch ((string)$r['error']) {
    case 'login':
        jsonResponse(['error' => 'login_required'], 401);
    case 'disabled':
        jsonResponse(['error' => 'disabled', 'message' => __('api.shout.disabled')], 403);
    case 'no_permission':
        jsonResponse(['error' => 'no_permission', 'message' => __('api.shout.edit_no_permission')], 403);
    case 'too_late':
        jsonResponse(['error' => 'too_late', 'message' => __('api.shout.edit_too_late')], 403);
    case 'muted':
        jsonResponse(mutedRefusal($me, $cfg), 403);
    case 'not_found':
        jsonResponse(['error' => 'not_found'], 404);
    case 'flood':
    case 'antispam':
        if (!empty($r['antispam']['body'])) {
            $b = $r['antispam']['body'];
            if ($r['error'] === 'flood') $b['error'] = 'flood';
            jsonResponse($b, (int)$r['antispam']['status']);
        }
        jsonResponse(['error' => 'flood', 'retry_after' => (int)$r['retry_after'],
                      'message' => __('api.shout.flood', ['seconds' => (int)$r['retry_after']])], 429);
    case 'too_long':
        jsonResponse(['error' => 'too_long', 'limit' => (int)$r['limit'],
                      'message' => __('api.shout.too_long', ['limit' => (int)$r['limit']])], 400);
    case 'invalid_body':
        jsonResponse(['error' => 'invalid_body', 'message' => (string)($r['detail'] ?? '')], 400);
}
jsonResponse(['error' => 'empty'], 400);
