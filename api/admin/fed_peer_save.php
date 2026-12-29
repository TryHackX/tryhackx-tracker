<?php
$input = readJsonBody();
$id = isset($input['id']) && (int)$input['id'] > 0 ? (int)$input['id'] : null;
$res = fedPeerSave($db, $id, $input);
if (isset($res['error'])) jsonResponse(['error' => $res['error']], $res['code'] ?? 400);
$peerId = (int)$res['id'];

$inbound = null;
if (!empty($input['grant_inbound'])) {
    $c = fedPeerGrant($db, $peerId);
    if ($c === null) jsonResponse(['error' => __('api.federation.inbound_exists')], 400);
    $inbound = ['bearer' => $c['key_id'] . '.' . $c['secret'], 'key_id' => $c['key_id']];
}
$name = mb_substr(trim((string)($input['name'] ?? '')), 0, 64);
auditNote(['target_type' => 'fed_peer', 'target_id' => $name !== '' ? $name : $peerId, 'with' => ['name' => $name !== '' ? $name : '#' . $peerId],
           'detail' => ['id' => $peerId, 'new' => $id === null, 'key' => $inbound['key_id'] ?? null, 'from_start' => !empty($input['from_start'])]]);
jsonResponse(['success' => true, 'id' => $peerId, 'inbound' => $inbound]);
