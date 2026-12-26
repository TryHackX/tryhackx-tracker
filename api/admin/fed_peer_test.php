<?php
$input = readJsonBody();
$id = (int)($input['id'] ?? 0);
$st = $db->prepare("SELECT name, base_url, bearer FROM fed_peers WHERE id = ?");
$st->execute([$id]);
$peer = $st->fetch(PDO::FETCH_ASSOC);
if (!$peer) jsonResponse(['error' => __('api.federation.peer_not_found')], 404);
if (trim((string)$peer['bearer']) === '') jsonResponse(['error' => __('api.federation.no_outbound_bearer')], 400);
if (!function_exists('curl_init')) jsonResponse(['error' => __('api.federation.no_curl')], 500);

$url = rtrim($peer['base_url'], '/') . '/api.php?endpoint=v1/federation/ping';
$ch = curl_init($url);
curl_setopt_array($ch, [
    CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 8, CURLOPT_CONNECTTIMEOUT => 5,
    CURLOPT_FOLLOWLOCATION => false, CURLOPT_USERAGENT => TRACKER_AGENT . ' fed-test',
    CURLOPT_HTTPHEADER => ['Authorization: Bearer ' . trim($peer['bearer']), 'Accept: application/json'],
    CURLOPT_SSL_VERIFYPEER => true, CURLOPT_SSL_VERIFYHOST => 2,
]);
$body = curl_exec($ch);
$code = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
$err = curl_error($ch);
if ($body === false) jsonResponse(['success' => false, 'error' => __('api.federation.connection_failed', ['err' => $err])]);
if ($code >= 300 && $code < 400) jsonResponse(['success' => false, 'error' => __('api.federation.redirects')]);
$json = json_decode((string)$body, true);
if (!is_array($json)) jsonResponse(['success' => false, 'error' => __('api.federation.reply_not_json', ['code' => $code])]);
if ($code !== 200 || empty($json['ok'])) jsonResponse(['success' => false, 'error' => __('api.federation.reply_error', ['code' => $code, 'err' => (string)($json['error'] ?? __('api.federation.unexpected_reply'))]), 'reply' => $json]);
jsonResponse(['success' => true, 'reply' => $json]);
