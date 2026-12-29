<?php
if (!shoutEnabled($cfg)) jsonResponse(['error' => 'disabled'], 403);
$me = currentUser($db);
if (!shoutMayView($db, $cfg)) {
    jsonResponse(['error' => $me ? 'no_permission' : 'login_required'], $me ? 403 : 401);
}
if (session_status() === PHP_SESSION_ACTIVE) session_write_close();
header('Cache-Control: private, no-store');

if (!rateLimitAllow('shoutpoll', ipBucket(getClientIp($cfg)), 600, 60)) {
    jsonResponse(['error' => 'rate_limit', 'retry_after' => 60], 429);
}

$ask = fn (string $name): int => max(0, (int)($_GET[$name] ?? 0));
$after = $ask('after');
$before = $ask('before');
$reader = $me ?? [];

$clock = shoutClock($db);
if ($after > 0) {
    $limit = shoutPageRows($cfg);
    $rows = shoutRows($db, $cfg, $reader, $limit, $after);
} else {
    $rows = shoutRows($db, $cfg, $reader, $ask('page') ? shoutPageRows($cfg) : shoutWidgetRows($cfg), null, $before > 0 ? $before : null);
}

$out = [
    'success'  => true,
    'rows'     => $rows,
    'newest'   => $rows ? (int)$rows[count($rows) - 1]['id'] : $after,
    'has_more' => $after <= 0 && shoutHasOlder($db, $rows ? (int)$rows[0]['id'] : 0),
    'now'      => $clock['now'],
    'live'     => shoutLiveSecondsFor($cfg, $me === null),
    'lang'     => langCurrent(),
];
if ($after > 0) {
    $out['more'] = count($rows) === $limit;
    if ($ask('from') > 0 && $ask('since') > 0) {
        $out += ['first' => $clock['first'] ?? $after + 1] + shoutChanges($db, $cfg, $reader, $ask('from'), $after, $ask('since'), $ask('pin'));
    }
} else {
    $out['pinned'] = shoutPinned($db, $cfg, $me);
}
jsonResponse($out);
