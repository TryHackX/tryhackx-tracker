<?php
$input = readJsonBody();
$text = (string)($input['input'] ?? '');
$reason = trim((string)($input['reason'] ?? ''));
if (trim($text) === '') {
    jsonResponse(['error' => __('api.wl.no_input')], 400);
}
$parsed = parseHashInput($text, 500);
$hashes = [];
$invalid = 0;
foreach ($parsed['items'] as $it) {
    if (!empty($it['hash'])) $hashes[$it['hash']] = true; else $invalid++;
}
if (!$hashes) {
    jsonResponse(['error' => __('api.wl.no_valid_hashes'), 'invalid' => $invalid], 400);
}
$r = trackerBlockHashes($db, $cfg, array_keys($hashes), ['source' => 'admin', 'reason' => $reason]);
auditNote(['target_type' => 'hash', 'target_id' => array_key_first($hashes), 'with' => ['n' => $r['banned']],
           'detail' => ['hashes' => array_slice(array_keys($hashes), 0, 50), 'n' => count($hashes), 'reason' => mb_substr($reason, 0, 200)]]);
jsonResponse(['success' => true, 'banned' => $r['banned'], 'affected' => $r['affected'], 'invalid' => $invalid, 'too_many' => $parsed['too_many'],
              'problem' => $r['problem'], 'warning' => $r['warning']]);
