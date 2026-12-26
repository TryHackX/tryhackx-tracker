<?php
$input = readJsonBody();
$op = (string)($input['op'] ?? 'list');
if (!in_array($op, ['list', 'actors'], true)) jsonResponse(['error' => __('api.common.unknown_op')], 400);

auditSuppress();

if ($op === 'actors') {
    jsonResponse(['success' => true, 'actors' => auditActors($db),
                  'groups' => [...array_keys(AUDIT_GROUPS), 'other']]);
}

$r = auditFetch($db, [
    'page'        => (int)($input['page'] ?? 1),
    'per_page'    => (int)($input['per_page'] ?? 50),
    'group'       => (string)($input['group'] ?? ''),
    'actor'       => (string)($input['actor'] ?? ''),
    'search'      => (string)($input['search'] ?? ''),
    'failed_only' => !empty($input['failed_only']),
], panelIsOwner($db));

jsonResponse(['success' => true, 'enabled' => ($cfg['audit_enabled'] ?? '1') === '1',
              'keep_days' => auditKeepDays($cfg), 'groups' => [...array_keys(AUDIT_GROUPS), 'other']] + $r);
