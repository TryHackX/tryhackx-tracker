<?php
$input = readJsonBody();
requireCsrf($input['csrf_token'] ?? null);
$me = currentUser($db);
if (!$me) jsonResponse(['error' => 'login_required'], 401);

if (!rateLimitAllow('shoutpost', ipBucket(getClientIp($cfg)), 120, 60)) {
    jsonResponse(['error' => 'rate_limit', 'retry_after' => 60], 429);
}

$r = shoutPost($db, $cfg, $me, (string)($input['body'] ?? ''), (string)($input['format'] ?? ''), getClientIp($cfg), ['input' => $input]);
if (!empty($r['ok'])) jsonResponse(['success' => true, 'row' => $r['row'], 'note' => $r['note'], 'lang' => langCurrent()]);

switch ((string)$r['error']) {
    case 'login':
        jsonResponse(['error' => 'login_required'], 401);
    case 'disabled':
        jsonResponse(['error' => 'disabled', 'message' => __('api.shout.disabled')], 403);
    case 'no_permission':
        jsonResponse(['error' => 'no_permission', 'message' => __('api.shout.no_permission')], 403);
    case 'muted':
        jsonResponse(mutedRefusal($me, $cfg), 403);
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
