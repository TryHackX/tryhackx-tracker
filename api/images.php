<?php
if (!usersEnabled($cfg)) jsonResponse(['error' => __('api.images.not_allowed'), 'code' => 'not_allowed'], 404);
$me = currentUser($db);
if ($me === null) jsonResponse(['error' => __('api.images.not_allowed'), 'code' => 'not_allowed'], 403);
$forComment = strInput($_GET, 'place') === 'comment';
$place = strInput($_GET, 'place');
$may = $forComment ? commentImagesMayUpload($db, $cfg, $me)
     : (in_array($place, IMAGES_PLACES, true) ? imagesPlaceMayUpload($db, $cfg, $me, $place) : imagesMayUpload($db, $cfg, $me));
$uid = (int)$me['id'];
$maxBytes = $forComment ? commentImageMaxBytes($cfg) : imagesMaxBytes($cfg);

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
    if (session_status() === PHP_SESSION_ACTIVE) session_write_close();
    jsonResponse(['success' => true] + imagesList($db, $cfg, $uid, (int)($_GET['page'] ?? 1), $maxBytes));
}

$tooBig = fn() => jsonResponse(['error' => __('api.media.too_large', ['kb' => (int)floor($maxBytes / 1024)]), 'code' => 'too_big'], 413);

if (stripos((string)($_SERVER['CONTENT_TYPE'] ?? ''), 'multipart/form-data') === 0) {
    if (($no = mutedRefusal($me, $cfg)) !== null) jsonResponse(['error' => $no['message'], 'code' => 'muted'] + $no, 403);
    if (!$may) jsonResponse(['error' => __('api.images.not_allowed'), 'code' => 'not_allowed'], 403);
    if (!$_FILES && !$_POST) $tooBig();
    requireCsrf($_POST['csrf_token'] ?? null);
    foreach (['u' . $uid => IMAGES_RATE_PER_MINUTE, ipBucket(getClientIp($cfg)) => IMAGES_RATE_PER_MINUTE * 2] as $who => $most) {
        if (!rateLimitAllow('imgupload', (string)$who, $most, 60)) {
            jsonResponse(['error' => __('api.media.rate_limit'), 'code' => 'rate_limited', 'retry_after' => rateLimitWait('imgupload', (string)$who, $most, 60)], 429);
        }
    }
    $f = $_FILES['file'] ?? null;
    $err = is_array($f) ? (int)($f['error'] ?? UPLOAD_ERR_NO_FILE) : UPLOAD_ERR_NO_FILE;
    if ($err === UPLOAD_ERR_INI_SIZE || $err === UPLOAD_ERR_FORM_SIZE) $tooBig();
    if ($err !== UPLOAD_ERR_OK || !is_uploaded_file((string)$f['tmp_name'])) {
        jsonResponse(['error' => __('api.media.no_file'), 'code' => 'upload_failed'], 400);
    }
    if ((int)$f['size'] > $maxBytes) $tooBig();
    if (session_status() === PHP_SESSION_ACTIVE) session_write_close();
    $bytes = (string)file_get_contents((string)$f['tmp_name']);
    $r = imagesStore($db, $cfg, $uid, $bytes, (string)($f['name'] ?? ''), 'upload', null,
                     $forComment ? ['max_ratio' => COMMENT_IMAGE_RATIO_MAX] : []);
    if ((int)($r['status'] ?? 0) === 503) header('Retry-After: 5');
    if (empty($r['ok'])) jsonResponse(['error' => $r['message'], 'code' => $r['code']], (int)$r['status']);
    jsonResponse(['success' => true, 'image' => imagesRowOut($cfg, $r['row']), 'note' => imagesGifStill($cfg, $bytes, $r['row'])]);
}

$input = readJsonBody(false);
requireCsrf($input['csrf_token'] ?? null);
if ((string)($input['op'] ?? '') !== 'delete') jsonResponse(['error' => __('api.common.unknown_op'), 'code' => 'unknown_op'], 400);
$row = imagesRow($db, (int)($input['id'] ?? 0));
if ($row === null || (int)($row['user_id'] ?? 0) !== $uid) jsonResponse(['error' => __('api.images.not_found'), 'code' => 'not_found'], 404);
if (imagesReferenced($db, (int)$row['id'], false)) jsonResponse(['error' => __('api.images.in_use'), 'code' => 'in_use'], 409);
if (imagesReportOpen($db, (int)$row['id'])) {
    imagesRequestRemoval($db, $cfg, $row, $me);
    jsonResponse(['success' => true, 'message' => __('api.images.removal_reported')]);
}
imagesDelete($db, (int)$row['id']);
jsonResponse(['success' => true]);
