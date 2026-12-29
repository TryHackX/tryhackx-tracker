<?php
$service = trim((string)($cfg['opentracker_service_name'] ?? ''));

if ($service === '') {
    jsonResponse(['enabled' => false]);
}

$execAvailable = trackerExecAvailable();

$warn = getTrackerServiceWarnings($cfg);
$warn['enabled']        = true;
$warn['service']        = $service;
$warn['exec_available'] = $execAvailable;

if (!$execAvailable) {
    $warn['items'][] = ['level' => 'danger', 'text' => __('api.restart.exec_disabled')];
    $warn['count']   = count($warn['items']);
    if (($warn['level'] ?? 'none') === 'none') $warn['level'] = 'danger';
}

jsonResponse($warn);
