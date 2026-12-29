<?php
if (!dbmemEnabled($cfg)) {
    jsonResponse(['ok' => true, 'enabled' => false]);
}

$st = dbmemStatus($cfg);
if (empty($st['ok'])) {
    jsonResponse(['ok' => false, 'enabled' => true, 'error' => $st['error'] ?? __('api.helper.silent'),
                  'output' => mb_substr((string)($st['output'] ?? ''), 0, 600)]);
}
$sizes = ['db' => null, 'tables' => []];
try {
    $sizes['db'] = (int)$db->query("SELECT SUM(DATA_LENGTH + INDEX_LENGTH) FROM information_schema.TABLES
                                     WHERE TABLE_SCHEMA = DATABASE()")->fetchColumn();
    $st2 = $db->query("SELECT TABLE_NAME, DATA_LENGTH, INDEX_LENGTH, TABLE_ROWS
                         FROM information_schema.TABLES
                        WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME IN ('index_hashes', 'index_files')");
    foreach ($st2->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $sizes['tables'][(string)$r['TABLE_NAME']] = [
            'data'  => (int)$r['DATA_LENGTH'],
            'index' => (int)$r['INDEX_LENGTH'],
            'total' => (int)$r['DATA_LENGTH'] + (int)$r['INDEX_LENGTH'],
            'rows'  => $r['TABLE_ROWS'] === null ? null : (int)$r['TABLE_ROWS'],
        ];
    }
} catch (\Throwable $e) { $sizes = ['db' => null, 'tables' => []]; }

$state = dbmemStateRead();
jsonResponse([
    'ok'          => true,
    'enabled'     => true,
    'server_time' => time(),
    'status'      => $st,
    'pending'     => is_array($state['pending'] ?? null) ? $state['pending'] : null,
    'last_error'  => $state['last_error'] ?? null,
    'restart_pending' => dbmemRestartPending($st),
    'advice'      => dbmemAdvice($st),
    'key_names'   => dbmemKeyNames(),
    'sizes'       => $sizes,
]);
