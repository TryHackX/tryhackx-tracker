<?php
$input = readJsonBody();
$op = is_string($input['op'] ?? null) ? $input['op'] : '';
$id = (int)($input['id'] ?? 0);
$actor = usersEnabled($cfg) ? currentUser($db) : null;
$st = $db->prepare("SELECT info_hash, name, kind FROM wl_requests WHERE id = ?");
$st->execute([$id]);
$asked = $st->fetch(PDO::FETCH_ASSOC) ?: ['info_hash' => '', 'name' => '', 'kind' => 'add'];
$removal = $asked['kind'] === 'remove';
if (!panelCan($db, $cfg, $removal ? 'panel.whitelist.delete' : 'panel.whitelist.add')) jsonResponse(['error' => __('api.common.forbidden')], 403);
auditNote(['target_type' => 'hash', 'target_id' => $asked['info_hash'] ?: $id, 'say' => $removal ? 'whitelist.removal_' . ($op === 'approve' ? 'done' : 'kept') : null, 'with' => ['name' => $asked['name'] ?: '#' . $id], 'detail' => ['request' => $id]]);
$r = wlReqDecide($db, $cfg, $id, $op, is_string($input['reply'] ?? null) ? $input['reply'] : '', $actor ? (int)$actor['id'] : null);
if (empty($r['ok'])) jsonResponse(['success' => false, 'error' => __('api.wlreq.e_' . $r['error'])], 400);
jsonResponse(['success' => true]);
