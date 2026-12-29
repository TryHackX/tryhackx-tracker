<?php
if (PHP_SAPI !== 'cli-server') exit;
$n = (int)($_GET['n'] ?? 300);
mt_srand(1);
function mkbody($entries) { $b = 'd5:filesd'; foreach ($entries as $e) $b .= '20:' . $e[0] . 'd8:completei' . $e[1] . 'e10:downloadedi' . $e[3] . 'e10:incompletei' . $e[2] . 'ee'; return $b . 'ee'; }
if (isset($_GET['info_hash'])) {
    $hs = is_array($_GET['info_hash']) ? $_GET['info_hash'] : [$_GET['info_hash']];
    $entries = [];
    foreach ($hs as $raw) { $bin = $raw; if (strlen($bin) === 20) $entries[] = [$bin, mt_rand(0, 50), mt_rand(0, 20), mt_rand(0, 100)]; }
    header('Content-Type: application/octet-stream'); echo mkbody($entries); exit;
}
$entries = [];
for ($i = 1; $i <= $n; $i++) { $entries[] = [random_bytes(20), mt_rand(0, 100) < 50 ? mt_rand(0, 2) : mt_rand(1, 500), mt_rand(0, 50), mt_rand(0, 1000)]; }
$body = mkbody($entries);
if (str_contains($_SERVER['HTTP_ACCEPT_ENCODING'] ?? '', 'gzip')) { header('Content-Encoding: gzip'); header('Content-Type: application/octet-stream'); echo gzencode($body, 1); }
else { header('Content-Type: application/octet-stream'); echo $body; }
