<?php
$input = readJsonBody();
$after = strtolower(strInput($input, 'after'));
$st = $db->prepare("SELECT id, name FROM fed_peers WHERE id = ?");
$st->execute([(int)($input['id'] ?? 0)]);
$peer = $st->fetch(PDO::FETCH_ASSOC);
if (!$peer || !preg_match('/^(?:[a-f0-9]{40})?$/', $after)) jsonResponse(['error' => __('api.federation.which_peer')], 400);
auditNote(['target_type' => 'fed_peer', 'target_id' => $peer['name'], 'with' => ['name' => $peer['name']]]);
requireAdminReauth((string)($input['password'] ?? ''), $cfg);

try {
    if ($after === '') $db->prepare("UPDATE fed_peers SET pull_enabled = 0 WHERE id = ?")->execute([(int)$peer['id']]);
    else auditSuppress();
    $r = fedPurgeStep($db, $cfg, (int)$peer['id'], $after);
    if ($r['next'] === null) fedPurgeEnd($db, (int)$peer['id'], (string)$peer['name']);
} catch (\Throwable $e) {
    error_log('[fed purge] ' . $e->getMessage());
    jsonResponse(['error' => __('api.federation.purge_stopped', ['err' => $e->getMessage()])], 500);
}
jsonResponse(['success' => true] + $r);
