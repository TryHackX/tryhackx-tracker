<?php
$input = readJsonBody();
requireCsrf($input['csrf_token'] ?? null);
if (!shoutEnabled($cfg)) jsonResponse(['error' => 'disabled'], 403);
$me = currentUser($db);
if (!$me) jsonResponse(['error' => 'login_required'], 401);

$r = shoutDelete($db, $cfg, $me, (int)($input['id'] ?? 0));
if (!empty($r['ok'])) jsonResponse(['success' => true]);
if ($r['error'] === 'too_late') jsonResponse(['error' => 'too_late', 'message' => __('api.shout.delete_too_late')], 403);
jsonResponse(['error' => $r['error']], $r['error'] === 'not_found' ? 404 : 403);
