<?php
$input = readJsonBody();
requireCsrf($input['csrf_token'] ?? null);
if (!shoutEnabled($cfg)) jsonResponse(['error' => 'disabled'], 403);
$me = currentUser($db);
if (!$me) jsonResponse(['error' => 'login_required'], 401);
if (!shoutMayView($db, $cfg)) jsonResponse(['error' => 'no_permission'], 403);

$id = max(0, (int)($input['id'] ?? 0));
shoutSeen($db, (int)$me['id'], $id);
$st = $db->prepare("SELECT shout_seen_id FROM users WHERE id = ?");
$st->execute([(int)$me['id']]);
jsonResponse(['success' => true, 'seen' => (int)($st->fetchColumn() ?: 0)]);
