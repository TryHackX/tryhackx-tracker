<?php
require_once __DIR__ . '/../../includes/sitestate.php';
auditSuppress();

$checks = array_map(static function (array $c) use ($db, $cfg): array {
    [$page] = explode('#', $c['page'], 2);
    return ['id' => $c['id'], 'title' => __('api.state.t_' . $c['id']), 'level' => $c['level'], 'text' => $c['text'],
            'page' => $c['page'] !== '' && adminPageAllowed($db, $cfg, $page) ? $c['page'] : null];
}, siteStateChecks($db, $cfg));

$list = queueList($cfg);
$waiting = [];
foreach (array_filter(queueCounts($db, $cfg, true)) as $name => $n) $waiting[] = ['text' => __('digest.line_' . $name, ['n' => $n]), 'page' => $list[$name][0]];

$week = [];
foreach (siteStateWeek($db, $cfg) as $id => [$now, $before]) $week[] = ['id' => $id, 'title' => __('api.state.w_' . $id), 'now' => $now, 'before' => $before];

jsonResponse(['success' => true, 'at' => time(), 'level' => siteStateLevel($checks), 'checks' => $checks, 'waiting' => $waiting, 'week' => $week]);
