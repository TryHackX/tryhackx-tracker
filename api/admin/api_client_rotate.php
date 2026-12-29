<?php
$input = readJsonBody();
$st = $db->prepare("SELECT * FROM api_clients WHERE id = ?");
$st->execute([(int)($input['id'] ?? 0)]);
$client = $st->fetch(PDO::FETCH_ASSOC);
if (!$client) jsonResponse(['error' => __('api.federation.client_not_found')], 404);
if (in_array($client['scope'], ['users', 'all'], true)) requireAdminReauth((string)($input['confirm_password'] ?? ''), $cfg);
$new = apiClientRotate($db, (int)$client['id']);
auditNote(['target_type' => 'api_client', 'target_id' => $client['label'], 'with' => ['label' => $client['label']], 'detail' => ['id' => (int)$client['id'], 'key_id' => $new['key_id']]]);
jsonResponse(['success' => true, 'label' => $client['label'], 'key_id' => $new['key_id'], 'bearer' => $new['key_id'] . '.' . $new['secret'],
    'docs_url' => apiClientDocsUrl((string)$client['scope'], (int)$client['auto_approve'] === 1, apiClientCleanFields($client['required_fields'], (string)$client['scope']),
                                   (int)$client['abuse_auto_block'] === 1, forumDescMode($client))]);
