<?php
$input = readJsonBody();
requireCsrf($input['csrf_token'] ?? null);
if (!shoutEnabled($cfg)) jsonResponse(['error' => 'disabled'], 403);
$me = currentUser($db);
if (!$me) jsonResponse(['error' => 'login_required'], 401);

$on = !array_key_exists('pin', $input) || !in_array($input['pin'], [false, 0, '0', 'false'], true);
$r = shoutPin($db, $cfg, $me, (int)($input['id'] ?? 0), $on);
if (!empty($r['ok'])) {
    jsonResponse(['success' => true, 'pinned' => shoutPinned($db, $cfg, $me)]);
}
jsonResponse(['error' => $r['error']], $r['error'] === 'not_found' ? 404 : 403);
