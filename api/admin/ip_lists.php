<?php
$one = (int)($_GET['id'] ?? 0);
if ($one > 0) {
    if (!ipListFind($db, $one)) jsonResponse(['error' => __('api.iplist.no_such_list')], 404);
    $src = ipListEntriesText($db, $one);
    if ($src === null) jsonResponse(['error' => __('api.iplist.entries_read_failed')], 500);
    jsonResponse(['success' => true, 'id' => $one, 'text' => $src['text'], 'original' => $src['original']]);
}

$lists = ipListAll($db);
$counts = ['allow' => 0, 'hard' => 0, 'soft' => 0];
$cover = ['allow' => 0, 'hard' => 0, 'soft' => 0];
foreach ($lists as $l) {
    if (!$l['enabled']) continue;
    $k = $l['kind'] === 'allow' ? 'allow' : $l['mode'];
    $counts[$k] += $l['entries'];
    $cover[$k]  += $l['addr4'];
}

['conflicts' => $conflicts, 'exceptions' => $exceptions] = ipListSurprises($db, $cfg);

$owner = panelIsOwner($db);
$state = netlimitStateRead();
$failed = is_array($state['apply_error']) && str_starts_with((string)$state['apply_error']['source'], 'lists') ? $state['apply_error'] : null;
jsonResponse([
    'success'  => true,
    'enabled'  => (($cfg['net_lists_enabled'] ?? '0') === '1'),
    'lists'    => array_map(static function (array $l): array {
        return [
            'id'      => $l['id'],
            'name'    => $l['name'],
            'kind'    => $l['kind'],
            'mode'    => $l['mode'],
            'source'  => $l['source'],
            'url'     => $l['url'],
            'ttl_minutes'   => $l['ttl_minutes'],
            'enabled'       => $l['enabled'],
            'entries'       => $l['entries'],
            'addr4'         => $l['addr4'],
            'nets6'         => $l['nets6'],
            'last_fetch_at' => $l['last_fetch_at'],
            'last_error'    => $l['last_error'],
        ];
    }, $lists),
    'counts'   => $counts,
    'cover'    => $cover,
    'max'      => IPLIST_MAX_TOTAL,
    'truncated' => max(0, array_sum($counts) - IPLIST_MAX_TOTAL),
    'waiting'  => ipListsWaiting($cfg),
    'limit_on' => netlimitEnabled($cfg),
    'load_error' => $failed,
    'manual_count'  => count(netlimitTrusted($cfg)),
    'blocked_count' => count(netlimitBlocked($cfg)),
    'conflicts' => $owner ? $conflicts : [],
    'exceptions' => $owner ? $exceptions : [],
    'conflicts_count' => count($conflicts),
]);
