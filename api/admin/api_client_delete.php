<?php
$input = readJsonBody();
$id = (int)($input['id'] ?? 0);
$st = $db->prepare("SELECT id, label, scope FROM api_clients WHERE id = ?");
$st->execute([$id]);
$client = $st->fetch(PDO::FETCH_ASSOC);
if (!$client) jsonResponse(['error' => __('api.federation.client_not_found')], 404);
$heirs = apiClientHeirs($db, $id, (string)$client['scope']);
$moveTo = (int)($input['move_to'] ?? 0);
if ($moveTo > 0 && !in_array($moveTo, array_column($heirs, 'id'), true)) jsonResponse(['error' => __('api.api_client.cannot_move')], 400);
$uses = apiClientUses($db, $id);
if ($uses && $moveTo === 0 && empty($input['force'])) {
    auditSuppress();
    jsonResponse(['error' => __('api.api_client.in_use'), 'code' => 'in_use', 'uses' => $uses, 'heirs' => $heirs], 409);
}
$db->beginTransaction();
$left = $moveTo > 0 ? apiClientMove($db, $id, $moveTo) : 0;
$db->prepare("DELETE FROM api_clients WHERE id = ?")->execute([$id]);
$db->commit();
$to = array_column($heirs, 'label', 'id')[$moveTo] ?? '';
auditNote(['target_type' => 'api_client', 'target_id' => $client['label'], 'say' => $moveTo > 0 ? 'api_client.moved' : 'api_client.delete',
           'with' => ['label' => $client['label'], 'to' => $to], 'detail' => ['id' => $id, 'uses' => $uses, 'moved_to' => $moveTo ?: null, 'accounts_left' => $left]]);
jsonResponse(['success' => true, 'accounts_left' => $left]);
