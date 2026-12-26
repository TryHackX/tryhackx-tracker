<?php
$input = readJsonBody();
$id = (int)($input['id'] ?? 0);
if ($id < 1) {
    jsonResponse(['error' => __('api.common.invalid_id')], 400);
}
$st = $db->prepare("SELECT * FROM api_clients WHERE id = ?");
$st->execute([$id]);
$was = $st->fetch(PDO::FETCH_ASSOC);
if (!$was) jsonResponse(['error' => __('api.federation.client_not_found')], 404);
$sets = [];
$params = [];
if (array_key_exists('enabled', $input)) {
    $sets[] = 'enabled = ?';
    $params[] = (!empty($input['enabled']) && $input['enabled'] !== '0' && $input['enabled'] !== 'false') ? 1 : 0;
}
if (isset($input['label'])) {
    $label = mb_substr(trim((string)$input['label']), 0, 100);
    if ($label === '') jsonResponse(['error' => __('api.federation.label_empty')], 400);
    $sets[] = 'label = ?';
    $params[] = $label;
}
if (array_key_exists('auto_approve', $input)) {
    $sets[] = 'auto_approve = ?';
    $params[] = (!empty($input['auto_approve']) && $input['auto_approve'] !== '0' && $input['auto_approve'] !== 'false') ? 1 : 0;
}
if (array_key_exists('abuse_auto_block', $input)) {
    $sets[] = 'abuse_auto_block = ?';
    $params[] = (!empty($input['abuse_auto_block']) && $input['abuse_auto_block'] !== '0' && $input['abuse_auto_block'] !== 'false') ? 1 : 0;
}
if (array_key_exists('required_fields', $input)) {
    $sets[] = 'required_fields = ?';
    $params[] = implode(',', apiClientCleanFields($input['required_fields'], (string)$was['scope']));
}
if (array_key_exists('image_domains', $input)) {
    $sets[] = 'image_domains = ?';
    $params[] = implode(' ', imagesDomainsClean($input['image_domains']));
}
if (array_key_exists('describe_mode', $input)) {
    $mode = (string)$input['describe_mode'];
    $sets[] = 'describe_mode = ?';
    $params[] = in_array($mode, FORUM_DESC_MODES, true) ? $mode : 'off';
}
if (array_key_exists('describe_accounts', $input)) {
    $sets[] = 'describe_accounts = ?';
    $params[] = forumDescAccountsClean($db, $input['describe_accounts'], $id);
}
if (!$sets) {
    jsonResponse(['error' => __('api.federation.nothing_to_update')], 400);
}
$params[] = $id;
$db->prepare("UPDATE api_clients SET " . implode(', ', $sets) . " WHERE id = ?")->execute($params);
$after = array_combine(array_map(fn($s) => strtok($s, ' '), $sets), array_slice($params, 0, count($sets)));
$say = array_keys($after) === ['enabled'] ? ($after['enabled'] ? 'api_client.on' : 'api_client.off') : null;
auditNote(['target_type' => 'api_client', 'target_id' => $was['label'], 'say' => $say, 'with' => ['label' => $was['label']], 'detail' => auditSettingsDiff($was, $after) ?: ['id' => $id]]);
jsonResponse(['success' => true]);
