<?php
require_once __DIR__ . '/../includes/content.php';

$input = readJsonBody();
if (!contentEnabled($cfg)) jsonResponse(['error' => __('api.content.descriptions_disabled')], 404);
requireCsrf($input['csrf_token'] ?? null);
if (!userCan($db, $cfg, 'content.submit') && !userCan($db, $cfg, 'content.propose')) {
    jsonResponse(['error' => __('api.content.access_required')], 403);
}
if (!rateLimitAllow('content', ipBucket(getClientIp($cfg)), 30, 3600)) {
    jsonResponse(['error' => 'rate_limit', 'retry_after' => 3600], 429);
}
$p = parseMagnetOrHash((string)($input['hash'] ?? ''));
if ($p['hash'] === null) jsonResponse(['error' => __('api.common.invalid_hash')], 400);

$desc = trim((string)($input['description'] ?? ''));
$most = richtextRecordLimits($cfg)['chars'];
if ($most > 0 && mb_strlen($desc) > $most) jsonResponse(['error' => richtextValidate($desc, 'bbcode', $cfg)], 400);

$me = usersEnabled($cfg) ? currentUser($db) : null;
if (($no = mutedRefusal($me, $cfg)) !== null) jsonResponse(['error' => $no['message']] + $no, 403);
$as = antispamCheck($db, $cfg, 'description', antispamSubject($me, getClientIp($cfg)),
                    $desc . "\n" . trim((string)($input['source_url'] ?? '')), ['input' => $input]);
if (!$as['ok']) jsonResponse($as['body'], (int)$as['status']);
$r = contentAttach($db, $cfg, $p['hash'], [
    'description'        => (string)($input['description'] ?? ''),
    'description_format' => (string)($input['description_format'] ?? 'bbcode'),
    'source_url'         => (string)($input['source_url'] ?? ''),
    'kind'               => (string)($input['kind'] ?? 'rewrite'),
    'base'               => $input['base'] ?? null,
], $me, getClientIp($cfg));
if (empty($r['ok'])) {
    antispamRelease($db, $as['ticket']);
    jsonResponse(['error' => (string)$r['error']], (int)($r['code'] ?? 400));
}

jsonResponse([
    'success'  => true,
    'saved'    => !empty($r['saved']),
    'pending'  => !empty($r['pending']),
    'proposed' => !empty($r['proposed']),
    'kind'     => $r['kind'],
    'message'  => !empty($r['proposed']) ? __('api.content.proposed')
                : (!empty($r['pending']) ? __('api.content.saved_pending') : __('api.content.saved_published')),
    'note'     => $r['note'],
]);
