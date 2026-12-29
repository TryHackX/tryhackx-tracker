<?php
$input = readJsonBody();
$id = (int)($input['id'] ?? 0);
$st = $db->prepare("SELECT name FROM fed_peers WHERE id = ?");
$st->execute([$id]);
$name = (string)$st->fetchColumn();
if (!fedPeerDelete($db, $id)) jsonResponse(['error' => __('api.federation.peer_not_found')], 404);
auditNote(['target_type' => 'fed_peer', 'target_id' => $name, 'with' => ['name' => $name], 'detail' => ['id' => $id]]);
jsonResponse(['success' => true]);
