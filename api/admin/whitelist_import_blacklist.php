<?php
$r = whitelistImportBlacklist($db, $cfg);

auditNote(['target_type' => 'file', 'target_id' => basename((string)($cfg['blacklist_path'] ?? '')) ?: 'blacklist', 'with' => ['n' => (int)$r['imported']],
           'detail' => ['imported' => (int)$r['imported'], 'skipped' => (int)$r['skipped'], 'invalid' => (int)$r['invalid']]]);
jsonResponse([
    'success' => $r['error'] === null,
    'imported' => (int)$r['imported'],
    'skipped' => (int)$r['skipped'],
    'invalid' => (int)$r['invalid'],
    'error' => $r['error'],
]);
