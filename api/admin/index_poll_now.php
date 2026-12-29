<?php
if (!indexEnabled($cfg)) jsonResponse(['success' => false, 'error' => __('api.index.disabled')], 400);
ignore_user_abort(true);
@set_time_limit(indexPollBudget($cfg) * 2 + 120);
$p = indexPoll($db, $cfg, null, time());
jsonResponse(['success' => $p['ok'], 'entries' => $p['entries'], 'kept' => $p['kept'], 'truncated' => $p['truncated'],
    'partial' => $p['partial'] !== null,
    'removed_wl' => $p['removed_wl'], 'removed_ban' => $p['removed_ban'], 'bytes' => $p['bytes'], 'ms' => $p['ms'], 'error' => $p['error']]);
