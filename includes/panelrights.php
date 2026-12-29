<?php
require_once __DIR__ . '/endpoints.php';

function panelMay(PDO $db, array $cfg, string $what): bool
{
    $right = str_starts_with($what, 'admin/') ? adminEndpointPermission($what) : ($what === 'owner' ? null : $what);
    return panelCan($db, $cfg, $right ?? 'panel.owner.__never__');
}

function panelOnly(string $what): string
{
    return panelMay($GLOBALS['db'], $GLOBALS['cfg'], $what) ? '' : 'data-no-right ';
}

function panelPicks(string ...$what): string
{
    foreach ($what as $w) if (panelMay($GLOBALS['db'], $GLOBALS['cfg'], $w)) return '';
    return ' no-pick';
}

function panelRights(PDO $db, array $cfg): string
{
    if (panelIsOwner($db)) return ' data-owner="1"';
    $rights = array_filter(array_keys(userPermissionList()), static fn($r) => str_starts_with($r, 'panel.') && panelCan($db, $cfg, $r));
    return ' data-may="' . sanitize(implode(' ', $rights)) . '" data-map="' . sanitize((string)json_encode(array_filter(adminEndpointPermission(''), static fn($r) => in_array($r, $rights, true)))) . '"';
}
