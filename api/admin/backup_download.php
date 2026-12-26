<?php
$id    = trim(strInput($_GET, 'id'));
$token = trim(strInput($_GET, 'token'));

$deny = function (string $msg, int $code = 403) {
    while (ob_get_level()) ob_end_clean();
    http_response_code($code);
    header('Content-Type: text/plain; charset=utf-8');
    header('X-Content-Type-Options: nosniff');
    echo $msg . "\n";
    exit;
};

if (!backupValidId($id)) $deny(__('api.backup.not_our_archive'), 400);

$secret = (string)($cfg['hmac_secret'] ?? '');
if ($secret === '') $deny(__('api.backup.dl_no_secret'), 500);
if (!backupVerifyToken($token, $id, $secret)) {
    $deny(__('api.backup.dl_invalid', ['ttl' => BACKUP_TOKEN_TTL]), 410);
}
switch (backupRedeemToken($token, $id)) {
    case 'ok':         break;
    case 'used':       $deny(__('api.backup.dl_used'), 410);
    case 'unrecorded': $deny(__('api.backup.state_unwritable'), 500);
    default:           $deny(__('api.backup.dl_not_issued'), 403);
}

if (backupCommand($cfg) === '' || !trackerExecAvailable()) {
    $deny(__('api.backup.dl_no_helper'), 500);
}

$one = array_column((array)(backupList($cfg)['archives'] ?? []), null, 'id')[$id] ?? null;
if ($one === null) $deny(__('api.backup.dl_gone'), 404);
$file = preg_replace('/[^A-Za-z0-9._-]/', '', (string)($one['file'] ?? $id . '.tar.gz'));
$size = (int)($one['size'] ?? 0);

@set_time_limit(0);
$wrong = backupStream($cfg, $id, function () use ($file, $size): void {
    while (ob_get_level()) ob_end_clean();
    header('Content-Type: application/octet-stream');
    header('Content-Disposition: attachment; filename="' . $file . '"');
    header('X-Content-Type-Options: nosniff');
    header('Cache-Control: no-store, no-cache, must-revalidate, private');
    header('Pragma: no-cache');
    if ($size > 0) header('Content-Length: ' . $size);
});
if ($wrong !== null) {
    error_log("[backup] $id was not downloaded: $wrong");
    $deny($wrong, 500);
}
exit;
