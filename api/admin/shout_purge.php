<?php
require_once __DIR__ . '/../../includes/shout.php';
$input = readJsonBody();
requireAdminReauth((string)($input['password'] ?? ''), $cfg);

$raw = $input['older_than_days'] ?? null;
if ($raw === '') $raw = null;
if ($raw !== null && !is_numeric($raw)) jsonResponse(['error' => __('api.shout.purge_days')], 400);
$days = $raw === null ? null : max(0, min(3650, (int)$raw));

$r = shoutPurge($db, $cfg, $days);
auditNote(['target_type' => 'table', 'target_id' => 'shouts', 'detail' => ['deleted' => $r['deleted'], 'older_than_days' => $days] + ($r['ok'] ? [] : ['stopped' => true])]);
if (!$r['ok']) jsonResponse(['error' => __('api.shout.purge_stopped', ['n' => $r['deleted']]), 'deleted' => $r['deleted']], 500);

jsonResponse(['success' => true, 'deleted' => $r['deleted'], 'message' => __('api.shout.purged', ['n' => $r['deleted']])]);
