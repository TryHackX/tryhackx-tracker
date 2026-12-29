<?php
if (PHP_SAPI !== 'cli-server') exit;
$says = json_decode((string)@file_get_contents(getenv('TEST_FILES') . '/tracker.json'), true) ?: [];
if (!empty($says['silent'])) { http_response_code(503); exit; }
if (str_starts_with((string)$_SERVER['REQUEST_URI'], '/stats')) {
    header('Content-Type: text/xml');
    exit('<stats><uptime>' . (int)($says['uptime'] ?? 0) . '</uptime></stats>');
}
if (!empty($says['deaf'])) { http_response_code(503); exit; }
preg_match_all('/info_hash=([^&]*)/', (string)($_SERVER['QUERY_STRING'] ?? ''), $asked);
$out = 'd5:filesd';
foreach ($asked[1] as $one) {
    $hash = rawurldecode($one);
    $swarm = $says['swarms'][bin2hex($hash)] ?? null;
    if ($swarm !== null && strlen($hash) === 20) $out .= "20:{$hash}d8:completei{$swarm[0]}e10:downloadedi9e10:incompletei{$swarm[1]}ee";
}
echo $out, 'ee';
