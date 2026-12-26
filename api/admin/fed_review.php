<?php
$input = readJsonBody();
$op = (string)($input['op'] ?? 'list');
$peer = mb_substr(trim((string)($input['peer'] ?? '')), 0, 64);
$ids = is_array($input['ids'] ?? null) ? array_slice($input['ids'], 0, 5000) : [];

if ($op === 'counts' || $op === 'list') auditSuppress();

if ($op === 'counts') {
    jsonResponse(['success' => true, 'counts' => fedReviewCounts($db)]);
}

if ($op === 'list') {
    $state = ($input['state'] ?? 'pending') === 'rejected' ? 'rejected' : 'pending';
    jsonResponse([
        'success' => true,
        'state'   => $state,
        'rows'    => fedReviewList($db, $peer, $state, (int)($input['limit'] ?? 50), (int)($input['offset'] ?? 0)),
        'counts'  => fedReviewCounts($db),
    ]);
}

if (!in_array($op, ['accept', 'reject', 'unreject'], true)) {
    jsonResponse(['error' => __('api.common.unknown_op')], 400);
}
if (!$ids && $peer === '') {
    jsonResponse(['error' => __('api.federation.nothing_selected')], 400);
}
if (!$ids) {
    $password = (string)($input['password'] ?? '');
    requireAdminReauth($password, $cfg);
}

auditNote(['target_type' => 'fed_peer', 'target_id' => $peer !== '' ? $peer : (string)$ids[0], 'detail' => ['ids' => array_slice($ids, 0, 50), 'n' => count($ids)]]);
try {
    if ($op === 'accept') {
        $t = fedReviewAccept($db, $cfg, $ids, $peer);
        jsonResponse(['success' => true, 'tally' => $t, 'counts' => fedReviewCounts($db)]);
    }
    $n = fedReviewMark($db, $op === 'reject', $ids, $peer);
    jsonResponse(['success' => true, 'counts' => fedReviewCounts($db),
        'message' => __($op === 'reject' ? 'api.federation.review_rejected' : 'api.federation.review_unrejected', ['n' => langNumber($n)])]);
} catch (\Throwable $e) {
    error_log('[fed review] ' . $e->getMessage());
    jsonResponse(['error' => __('api.federation.review_failed', ['err' => $e->getMessage()])], 500);
}
