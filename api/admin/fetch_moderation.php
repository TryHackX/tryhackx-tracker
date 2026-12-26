<?php
$tab = strInput($_GET, 'tab', 'restricted');
if (!in_array($tab, ['restricted', 'warnings', 'auto'], true)) $tab = 'restricted';

$out = [
    'tab' => $tab,
    'may_handle' => panelCan($db, $cfg, 'panel.moderation.handle'),
    'may_rules' => panelCan($db, $cfg, 'panel.moderation.rules'),
    'may_clean' => panelCan($db, $cfg, 'panel.moderation.clean'),
    'may_dateless' => panelCan($db, $cfg, 'panel.users.edit'),
    'owner' => panelIsOwner($db),
    'enabled' => ($cfg['auto_penalties_enabled'] ?? '0') === '1',
    'formats' => richtextFormats($cfg, 'report'),
];

try {
    if ($tab === 'restricted') {
        $r = moderationRestricted($db, $cfg);
        $out += $r;
    } elseif ($tab === 'warnings') {
        $f = moderationFilters($_GET);
        $r = moderationWarningsPage($db, $cfg, $f, max(0, (int)($_GET['after'] ?? 0)));
        $out += $r + ['filters' => $f];
    } else {
        $r = moderationWarningsPage($db, $cfg, ['member' => '', 'moderator' => '', 'action' => 'auto', 'state' => '', 'from' => '', 'to' => '', 'user' => 0],
                                    max(0, (int)($_GET['after'] ?? 0)));
        $out += $r + ['rules' => moderationRules($db)];
    }
} catch (\Throwable $e) {
    error_log('[admin] fetch_moderation: ' . $e->getMessage());
    jsonResponse(['error' => __('api.db_unavailable')], 503);
}
jsonResponse($out);
