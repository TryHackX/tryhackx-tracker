<?php
if (!repEnabled($cfg)) jsonResponse(['error' => __('api.rep.disabled')], 404);
$input = readJsonBody();
requireCsrf($input['csrf_token'] ?? null);
$hash = strtolower(trim(strInput($input, 'hash')));
if (!preg_match('/^[0-9a-f]{40}$/', $hash)) jsonResponse(['error' => __('api.common.invalid_hash')], 400);

$op = $input['op'] ?? 'vote';
if (!is_string($op) || !in_array($op, ['vote', 'remove'], true)) {
    jsonResponse(['error' => __('api.rep.unknown_op')], 400);
}

if (($why = repVoteRefusal($db, $cfg, false, $op === 'remove')) !== null) jsonResponse(['error' => $why], 403);
if ($op === 'vote') {
    if (isHashBlocked($db, $cfg, $hash)) jsonResponse(['error' => __('api.wl.hash_banned')], 403);
    $canWl = userCan($db, $cfg, 'whitelist.view') && ($cfg['index_search_include_whitelist'] ?? '1') === '1';
    if (!listHashKnown($db, $hash, $canWl)['known']) jsonResponse(['error' => __('api.rep.unknown_hash')], 404);
}
$as = antispamCheck($db, $cfg, 'vote', antispamSubject(usersEnabled($cfg) ? currentUser($db) : null, getClientIp($cfg)), null, ['input' => $input]);
if (!$as['ok']) jsonResponse($as['body'] + ['captcha' => $as['kind'] === 'captcha'], (int)$as['status']);
addCaptchaPoints($cfg, 'vote');

if ($op === 'remove') {
    $r = repRemoveVote($db, $cfg, $hash);
    if (!empty($r['error'])) { antispamRelease($db, $as['ticket']); jsonResponse(['error' => $r['error']], 403); }
    jsonResponse(['success' => true, 'removed' => (bool)$r['removed']] + repPanel($db, $cfg, $hash));
}
$vote = (int)($input['vote'] ?? 0);
$r = repCastVote($db, $cfg, $hash, $vote);
if (!empty($r['error'])) { antispamRelease($db, $as['ticket']); jsonResponse(['error' => $r['error']], 403); }
jsonResponse(['success' => true] + repPanel($db, $cfg, $hash));
