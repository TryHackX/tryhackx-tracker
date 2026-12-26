<?php
try {
    $reply = indexPollHistory($db, $cfg, strInput($_GET, 'range', '24h'));
} catch (\Throwable $e) {
    jsonResponse(['success' => true, 'range' => strInput($_GET, 'range', '24h'), 'points' => [], 'lead' => [], 'passes' => [],
                  'unavailable' => true, 'message' => __('api.index.no_poll_history')]);
}
jsonResponse($reply);
