<?php
$input = readJsonBody();
$label = trim((string)($input['label'] ?? ''));
if ($label === '') {
    jsonResponse(['error' => __('api.api_client.label_required')], 400);
}
$scope = trim((string)($input['scope'] ?? 'whitelist'));
if (!in_array($scope, apiClientScopes(), true)) {
    jsonResponse(['error' => __('api.api_client.invalid_scope')], 400);
}
if (in_array($scope, ['users', 'all'], true)) requireAdminReauth((string)($input['confirm_password'] ?? ''), $cfg);
$c = apiClientCreate($db, $label, $scope);
$autoApprove = array_key_exists('auto_approve', $input) ? (!empty($input['auto_approve']) ? 1 : 0) : 1;
$autoBlock = !empty($input['abuse_auto_block']) && $input['abuse_auto_block'] !== '0' && $input['abuse_auto_block'] !== 'false' ? 1 : 0;
$fields = apiClientCleanFields($input['required_fields'] ?? [], $scope);
$domains = imagesDomainsClean($input['image_domains'] ?? []);
$describe = (string)($input['describe_mode'] ?? 'off');
if (!in_array($describe, FORUM_DESC_MODES, true)) $describe = 'off';
$describeAccounts = forumDescAccountsClean($db, $input['describe_accounts'] ?? null, (int)$c['id']);
$db->prepare("UPDATE api_clients SET auto_approve = ?, abuse_auto_block = ?, required_fields = ?, image_domains = ?,
                     describe_mode = ?, describe_accounts = ? WHERE id = ?")
   ->execute([$autoApprove, $autoBlock, implode(',', $fields), implode(' ', $domains), $describe, $describeAccounts, (int)$c['id']]);
auditNote(['target_type' => 'api_client', 'target_id' => $c['label'], 'with' => ['label' => $c['label'], 'scope' => $c['scope']],
           'detail' => ['id' => (int)$c['id'], 'key_id' => $c['key_id'], 'auto_approve' => $autoApprove, 'abuse_auto_block' => $autoBlock, 'required_fields' => $fields,
                        'image_domains' => $domains, 'describe_mode' => $describe]]);
jsonResponse([
    'success' => true,
    'id' => $c['id'],
    'key_id' => $c['key_id'],
    'secret' => $c['secret'],
    'label' => $c['label'],
    'scope' => $c['scope'],
    'bearer' => $c['key_id'] . '.' . $c['secret'],
    'auto_approve' => $autoApprove === 1,
    'abuse_auto_block' => $autoBlock === 1,
    'required_fields' => $fields,
    'image_domains' => $domains,
    'describe_mode' => $describe,
    'describe_accounts' => $describeAccounts,
    'docs_url' => apiClientDocsUrl((string)$c['scope'], $autoApprove === 1, $fields, $autoBlock === 1, $describe),
]);
