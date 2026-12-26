<?php
$input = readJsonBody();
$clean = moderationRulesClean($input['rules'] ?? null);
if (isset($clean['error'])) {
    jsonResponse(['success' => false, 'error' => $clean['error'], 'row' => (int)$clean['row'], 'message' => __('api.moderation.' . $clean['error'], ['n' => (int)$clean['row'] + 1, 'max' => MODERATION_RULES_MAX])], 400);
}
$enabled = array_key_exists('enabled', $input) ? ($input['enabled'] === true || $input['enabled'] === 1 || $input['enabled'] === '1') : null;
$before = moderationRules($db);
$wasOn = ($cfg['auto_penalties_enabled'] ?? '0') === '1';
$saved = moderationRulesSave($db, $clean['rows'], $enabled);
$strip = static fn(array $rs): array => array_map(static fn($r) => [(int)$r['warnings'], (int)$r['window_days'], (string)$r['action'], (int)$r['duration_days'], (int)$r['enabled']], $rs);
auditNote(['target_type' => 'setting', 'target_id' => 'auto_penalties_enabled',
    'say' => ($enabled ?? $wasOn) ? 'autopenalty.rules.on' : 'autopenalty.rules.off', 'with' => ['n' => count($saved['rules'])],
    'detail' => ['before' => $strip($before), 'after' => $strip($saved['rules']), 'was_enabled' => $wasOn, 'enabled' => $enabled ?? $wasOn,
                 'columns' => ['warnings', 'window_days', 'action', 'duration_days', 'enabled']]]);
jsonResponse(['success' => true, 'rules' => $saved['rules'], 'enabled' => ($enabled ?? $wasOn)]);
