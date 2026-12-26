<?php
$input = readJsonBody();
$op = (string)($input['op'] ?? '');

$refuse = fn(array $m) => jsonResponse(['success' => false] + array_diff_key($m, ['ok' => 1, 'status' => 1]), (int)$m['status']);
$mayDateless = panelCan($db, $cfg, 'panel.users.edit');
$flag = static fn($v): bool => $v === true || $v === 1 || $v === '1' || $v === 'true';

if ($op === 'apply') {
    $action = (string)($input['action'] ?? '');
    if (!in_array($action, ['warn', 'mute', 'ban'], true)) jsonResponse(['success' => false, 'error' => 'unknown_action'], 400);
    $src = is_array($input['src'] ?? null) && in_array($input['src']['kind'] ?? '', ['description', 'comment', 'shout'], true)
        ? ['kind' => (string)$input['src']['kind'], 'id' => (int)($input['src']['id'] ?? 0), 'hash' => strInput($input['src'], 'hash')]
        : ['kind' => 'manual'];
    if (preg_match('/^[0-9a-f]{40}$/', $src['hash'] ?? '')) {
        $src['name'] = $src['kind'] === 'comment' ? commentTorrentName($db, $src['hash']) : contentNameFor($db, $src['hash']);
        if ($src['kind'] === 'description') $src['id'] = contentReportWordsId((string)contentReportCurrent($db, $cfg, 'description', 0, $src['hash'])['text']);
    }
    $m = userModerate($db, $cfg, ['user_id' => (int)($input['user_id'] ?? 0), 'action' => $action, 'days' => $input['days'] ?? null, 'shorten' => !empty($input['shorten']),
                                  'loud' => $action === 'warn' || $flag($input['loud'] ?? false), 'reason' => $input['reason'] ?? '',
                                  'reason_format' => $input['reason_format'] ?? 'plain', 'src' => $src]);
    if (empty($m['ok'])) $refuse($m);
    auditSuppress();
    jsonResponse(['success' => true, 'op' => 'apply', 'action' => $action, 'warning' => $m['warning'], 'count' => $m['count'],
                  'until' => $m['forever'] ? null : $m['until'], 'forever' => $m['forever'],
                  'auto' => $m['auto'] ? ['rule' => $m['auto']['rule'], 'action' => $m['auto']['action']] : null]);
}

if ($op === 'lift') {
    $what = (string)($input['what'] ?? '');
    if (!in_array($what, ['mute', 'ban'], true)) jsonResponse(['success' => false, 'error' => 'unknown_action'], 400);
    $m = userModerate($db, $cfg, ['user_id' => (int)($input['user_id'] ?? 0), 'action' => $what === 'mute' ? 'unmute' : 'unban',
                                  'loud' => $flag($input['loud'] ?? false), 'reason' => $input['note'] ?? '', 'reason_format' => $input['note_format'] ?? 'plain',
                                  'may_dateless' => $mayDateless]);
    if (empty($m['ok'])) $refuse($m);
    auditSuppress();
    jsonResponse(['success' => true, 'op' => 'lift', 'what' => $what, 'noop' => $m['noop']]);
}

if ($op === 'revoke') {
    $m = userWarningRevoke($db, $cfg, (int)($input['id'] ?? 0), ['note' => $input['note'] ?? '', 'note_format' => $input['note_format'] ?? 'plain',
                           'tell' => $flag($input['tell'] ?? false), 'lift_current' => $flag($input['lift_current'] ?? false), 'may_dateless' => $mayDateless]);
    if (empty($m['ok'])) $refuse($m);
    auditSuppress();
    jsonResponse(['success' => true, 'op' => 'revoke', 'told' => $m['told'], 'lifted' => $m['lifted'], 'lift_skipped' => $m['lift_skipped']]);
}

jsonResponse(['success' => false, 'error' => 'unknown_action'], 400);
