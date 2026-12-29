<?php
$input = readJsonBody();
$op = is_string($input['op'] ?? null) ? $input['op'] : '';
$r = indexBlockedAction($db, $cfg, $op, (array)($input['hashes'] ?? []));
if (empty($r['ok'])) jsonResponse(['success' => false, 'error' => $r['error'] === 'invalid' ? __('api.index.hidden_invalid') : $r['error']], 400);
auditNote(['target_type' => 'hash', 'target_id' => auditBody()[0], 'with' => ['n' => (int)$r['n']], 'detail' => ['hashes' => array_slice((array)$input['hashes'], 0, 50), 'n' => (int)$r['n']]]);
jsonResponse(['success' => true, 'n' => (int)$r['n'], 'warning' => $r['warning'] ?? null]);
