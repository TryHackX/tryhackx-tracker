<?php
$input = readJsonBody();
$op = (string)($input['op'] ?? '');

if ($op === 'preview') {
    auditSuppress();
    $r = otApply($cfg, true);
    if (!$r['ok']) jsonResponse(['error' => $r['error'] ?? __('api.ot.render_failed'), 'output' => $r['output']], 500);
    jsonResponse(['success' => true, 'file' => $r['json']['file'] ?? '', 'content' => $r['json']['content'] ?? '']);
}
if (!in_array($op, ['apply', 'workers', 'reset', 'restart'], true)) {
    jsonResponse(['error' => __('api.common.unknown_op')], 400);
}
$password = (string)($input['password'] ?? '');
requireAdminReauth($password, $cfg);

switch ($op) {
    case 'apply':
        $r = otApply($cfg, false);
        if (!$r['ok']) jsonResponse(['error' => $r['error'] ?? __('api.ot.write_failed'), 'output' => $r['output']], 500);
        if (!empty($r['json']['deferred'])) {
            otMarkPending('apply');
            jsonResponse(['success' => true, 'applied' => $r['json'], 'deferred' => true,
                          'message' => __('api.ot.queued', ['file' => $r['json']['file'] ?? __('api.ot.the_dropin')])]);
        }
        otMarkPending('');
        jsonResponse(['success' => true, 'applied' => $r['json'],
                      'message' => __('api.ot.written', ['file' => $r['json']['file'] ?? __('api.ot.the_dropin')])]);

    case 'workers':
        $n = (int)($input['workers'] ?? 0);
        if ($n < 1 || $n > OT_WORKERS_MAX) jsonResponse(['error' => __('api.ot.workers_range', ['max' => OT_WORKERS_MAX])], 400);
        $r = otWorkers($cfg, $n, false);
        if (!$r['ok']) jsonResponse(['error' => $r['error'] ?? __('api.ot.workers_failed'), 'output' => $r['output']], 500);
        setSettings($db, ['ot_udp_workers' => (string)$n]);
        jsonResponse(['success' => true, 'applied' => $r['json'],
                      'message' => __('api.ot.workers_set', ['n' => $n, 'files' => (int)($r['json']['files_changed'] ?? 0)])]);

    case 'reset':
        $r = otReset($cfg, false);
        if (!$r['ok']) jsonResponse(['error' => $r['error'] ?? __('api.ot.remove_failed'), 'output' => $r['output']], 500);
        $owed = !empty($r['json']['deferred']);
        otMarkPending($owed ? 'reset' : '');
        if ($owed) jsonResponse(['success' => true, 'applied' => $r['json'], 'deferred' => true, 'message' => __('api.ot.reset_queued')]);
        jsonResponse(['success' => true, 'applied' => $r['json'],
                      'message' => empty($r['json']['removed'])
                          ? __('api.ot.nothing_to_remove')
                          : __('api.ot.removed')]);

    case 'restart':
        $r = otRestart($cfg);
        if (!$r['ok']) jsonResponse(['error' => $r['error'] ?? __('api.ot.restart_failed'), 'output' => $r['output']], 500);
        jsonResponse(['success' => true, 'applied' => $r['json'],
                      'message' => empty($r['json']['active'])
                          ? __('api.ot.restart_not_active')
                          : __('api.ot.restarted')]);
}
