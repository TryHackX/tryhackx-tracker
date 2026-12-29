<?php
$input = readJsonBody();
requireCsrf($input['csrf_token'] ?? null);
$me = currentUser($db);
if (!$me) jsonResponse(['error' => 'login_required'], 401);
if (!shoutEmotesEnabled($cfg)) jsonResponse(['error' => 'disabled', 'message' => __('api.shout.disabled')], 403);
if (!userCan($db, $cfg, 'shout.upload_emote')) {
    jsonResponse(['error' => 'no_permission', 'message' => __('api.emote.no_permission')], 403);
}
if (($no = mutedRefusal($me, $cfg)) !== null) jsonResponse($no, 403);
if (!rateLimitAllow('emoteupload', ipBucket(getClientIp($cfg)), 30, 300)) {
    jsonResponse(['error' => 'rate_limit', 'retry_after' => 300], 429);
}
$as = antispamCheck($db, $cfg, 'emote', antispamSubject($me, getClientIp($cfg)), null, ['input' => $input]);
if (!$as['ok']) jsonResponse($as['body'], (int)$as['status']);
$emoteTicket = $as['ticket'];

$maxKb = shoutEmoteMaxKb($cfg);
$b64 = (string)($input['data'] ?? '');
if (($comma = strpos($b64, ',')) !== false && str_starts_with($b64, 'data:')) $b64 = substr($b64, $comma + 1);
if (strlen($b64) > (int)($maxKb * 1024 * 4 / 3) + 64) {
    antispamRelease($db, $emoteTicket);
    jsonResponse(['error' => 'too_large', 'message' => __('api.emote.too_large', ['kb' => $maxKb])], 413);
}
$bytes = base64_decode($b64, true);
if ($bytes === false || $bytes === '') {
    antispamRelease($db, $emoteTicket);
    jsonResponse(['error' => 'not_image', 'message' => __('api.emote.not_image')], 400);
}

$r = shoutEmoteStore($db, $cfg, (string)($input['code'] ?? ''), (string)($input['name'] ?? ''), $bytes,
                     (int)$me['id'], !empty($input['sticker']));
if (empty($r['ok'])) {
    antispamRelease($db, $emoteTicket);
    $vars = ['kb' => $maxKb, 'px' => shoutEmoteMaxPx($cfg), 'n' => shoutEmotePerUser($cfg),
             'code' => (string)($r['detail'] ?? ''), 'name' => (string)($r['detail'] ?? '')];
    if ($r['error'] === 'api.emote.unsafe_svg') $vars['why'] = shoutEmoteIssueText((string)$r['detail']);
    jsonResponse(['error' => substr((string)$r['error'], strlen('api.emote.')), 'message' => __((string)$r['error'], $vars),
                  'detail' => (string)($r['detail'] ?? '')], (int)($r['status'] ?? 400));
}
$pending = !empty($r['pending']);
jsonResponse(['success' => true, 'pending' => $pending,
              'message' => __($pending ? 'api.emote.waiting' : 'api.emote.added'),
              'emote' => shoutEmoteForClient($r['row'], getBaseUrl())]);
