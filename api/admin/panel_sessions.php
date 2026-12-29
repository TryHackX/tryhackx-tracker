<?php
$all = panelCan($db, $cfg, 'panel.settings.__never__');
$mine = $all ? null : (int)($_SESSION['admin_via_user'] ?? 0);
$open = panelSessionsOpen($db, $cfg, $mine);
if ($_SERVER['REQUEST_METHOD'] !== 'POST') jsonResponse(['success' => true, 'sessions' => $open, 'all' => $all]);

$input = readJsonBody();
if (strInput($input, 'op') !== 'end') jsonResponse(['error' => __('api.common.unknown_op')], 400);
$one = array_values(array_filter($open, static fn(array $s): bool => $s['id'] === (int)($input['id'] ?? 0) && !$s['current']))[0] ?? null;
if ($one === null) jsonResponse(['error' => __('api.auth.session_gone'), 'code' => 'gone'], 404);
$ended = panelSessionEnd($db, $one['id']);
auditNote(['target_type' => 'panel', 'target_id' => $one['name'], 'with' => ['name' => $one['name'], 'where' => implode(', ', array_filter([$one['device'], $one['ip']]))]]);
jsonResponse(['success' => true, 'ended' => $ended]);
