<?php
$viewer = usersEnabled($cfg) ? currentUser($db) : null;
[$id, $w, $h, $ext] = [(int)($_GET['id'] ?? 0), (int)($_GET['w'] ?? 0), (int)($_GET['h'] ?? 0), strtolower(strInput($_GET, 'ext'))];
$moderator = imagesPanelMaySee($db, $cfg, $id);
if (session_status() === PHP_SESSION_ACTIVE) session_write_close();

$from = ipBucket(getClientIp($cfg));
if (!rateLimitPeek('imgmiss', $from, IMAGES_MISSES_PER_MINUTE, 60)) jsonResponse(['error' => __('api.media.rate_limit'), 'code' => 'rate_limited'], 429);
$img = imagesServe($db, $id, $w, $h, $ext, isset($_GET['full']), $viewer ? (int)$viewer['id'] : null, $moderator, isset($_GET['small']), imagesHave())
    ?? imagesServeRemoved($db, $id, $w, $h, $ext, __('images.removed_placeholder'));
if ($img === null) {
    rateLimitAllow('imgmiss', $from, IMAGES_MISSES_PER_MINUTE, 60);
    if ($w < 1 || $h < 1) jsonResponse(['error' => 'not_found'], 404);
    http_response_code(404);
    $img = ['data' => imagesRemovedSvg($w, $h, __('images.gone_placeholder')), 'mime' => 'image/svg+xml', 'public' => false, 'etag' => '"gone"', 'name' => 'image.svg'];
}
imagesSend($img);
