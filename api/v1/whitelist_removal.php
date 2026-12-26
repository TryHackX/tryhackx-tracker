<?php
$rawBody = apiReadRawBody();
$client  = apiAuthenticate($db, $cfg, 'v1/whitelist/removal', $rawBody);
apiRequireScope($client, 'whitelist');

$payload = json_decode((string)$rawBody, true);
if (!is_array($payload)) jsonResponse(['ok' => false, 'error' => 'invalid_json', 'message' => 'Body must be a JSON object with a "hash".'], 422);

$hash = strtolower((string)parseMagnetOrHash(trim(strInput($payload, 'magnet', strInput($payload, 'hash'))))['hash']);
if ($hash === '') jsonResponse(['ok' => false, 'error' => 'invalid_hash'], 422);

$status = wlRemovalAsk($db, $cfg, (int)$client['id'], $hash, strInput($payload, 'reason'));
if ($status !== 'asked') auditSuppress();
if (!in_array($status, ['asked', 'already', 'kept'], true)) jsonResponse(['ok' => false, 'error' => $status, 'hash' => $hash], 422);

auditNote(['target_type' => 'hash', 'target_id' => $hash, 'with' => ['name' => (string)($client['label'] ?? $client['key_id'])]]);
jsonResponse(['ok' => true, 'hash' => $hash, 'status' => $status, 'removal' => wlRemovalStates($db, (int)$client['id'], [$hash])[$hash] ?? null, 'server_time' => time()]);
