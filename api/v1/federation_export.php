<?php
$rawBody = apiReadRawBody();
$client = apiAuthenticate($db, $cfg, 'v1/federation/export', $rawBody);
apiRequireScope($client, 'federation');
if (!fedExportEnabled($cfg)) jsonResponse(['ok' => false, 'error' => 'export_disabled'], 403);

$payload = json_decode((string)$rawBody, true);
if (!is_array($payload)) $payload = [];
$since = max(0, (int)($payload['since'] ?? 0));
$after = strtolower(trim((string)($payload['after'] ?? '')));
$limit = (int)($payload['limit'] ?? fedExportMaxBatch($cfg));
$withFiles = fedExportFiles($cfg) && (!isset($payload['files']) || !empty($payload['files']));
$callerPeer = fedPeerIdForClient($db, (int)($client['id'] ?? 0));

if (($payload['format'] ?? '') === 'ndjson') {
    while (ob_get_level()) ob_end_clean();

    $gzip = !empty($payload['gzip']) && function_exists('deflate_init');
    $ctx = $gzip ? deflate_init(ZLIB_ENCODING_GZIP, ['level' => 6]) : null;
    if ($gzip && $ctx === false) { $gzip = false; $ctx = null; }

    header('Content-Type: application/x-ndjson; charset=utf-8');
    header('Cache-Control: no-store');
    if ($gzip) header('Content-Encoding: gzip');

    $sent = 0;
    register_shutdown_function(static function () use ($db, $client, &$sent): void { apiChargeBytes($db, $client, $sent); });
    $pending = 0;
    $flushEvery = 64;
    $put = static function (string $chunk, bool $final = false) use (&$ctx, $gzip, &$sent, &$pending, $flushEvery): int {
        if (!$gzip) { echo $chunk; $sent += strlen($chunk); flush(); return strlen($chunk); }
        $pending++;
        $mode = ($final || $pending >= $flushEvery) ? ($final ? ZLIB_FINISH : ZLIB_SYNC_FLUSH) : ZLIB_NO_FLUSH;
        if ($mode !== ZLIB_NO_FLUSH) $pending = 0;
        $out = deflate_add($ctx, $chunk, $mode);
        if ($out === false) return 0;
        echo $out;
        $sent += strlen($out);
        if ($mode !== ZLIB_NO_FLUSH) flush();
        return strlen($out);
    };

    $put(json_encode([
        'ok' => true, 'node' => fedNodeName($cfg), 'server_time' => time(),
        'format' => 'ndjson',
        'limits' => ['rows' => min($limit, fedExportMaxBatch($cfg)),
                     'bytes' => fedExportMaxBytes($cfg), 'files' => fedExportMaxFiles($cfg)],
    ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n");

    $res = fedExportStream($db, $cfg, $since, $after, $limit, $withFiles, $put, $callerPeer);

    $put(json_encode([
        'end' => true, 'rows' => $res['rows'], 'files' => $res['files'],
        'next' => $res['next'], 'has_more' => $res['has_more'], 'stopped_by' => $res['stopped_by'],
    ], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n", true);
    exit;
}

$res = fedExportRows($db, $cfg, $since, $after, $limit, $withFiles, $callerPeer);

$out = [
    'ok' => true, 'node' => fedNodeName($cfg), 'server_time' => time(),
    'rows' => $res['rows'], 'next' => $res['next'], 'has_more' => $res['has_more'],
];
if (!empty($payload['gzip'])) {
    $json = json_encode($out, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE);
    if ($json !== false) {
        $body = gzencode($json, 6);
        apiChargeBytes($db, $client, strlen($body));
        while (ob_get_level()) ob_end_clean();
        header('Content-Type: application/json; charset=utf-8');
        header('Content-Encoding: gzip');
        echo $body;
        exit;
    }
}
$plain = json_encode($out, JSON_UNESCAPED_UNICODE);
apiChargeBytes($db, $client, $plain === false ? 0 : strlen($plain));
jsonResponse($out);
