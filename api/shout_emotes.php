<?php
$for = emojiPickerFor($_GET['for'] ?? null);
if ($for === null) jsonResponse(['error' => 'bad_for'], 400);
if ($for !== 'shout') {
    if (($gate = emojiPickerGate($db, $cfg, $for)) !== null) jsonResponse(['error' => $gate['error']], $gate['status']);
    if (!emotesEverywhere($cfg)) jsonResponse(['error' => 'disabled'], 403);
    if (session_status() === PHP_SESSION_ACTIVE) session_write_close();
    header('Cache-Control: private, no-store');
    jsonResponse([
        'success'  => true,
        'emotes'   => emotePickerRows($db, $cfg, $for, getBaseUrl()),
        'stickers' => emoteStickerMode($for, $cfg) !== 'emote',
    ]);
}

if (!shoutEmotesEnabled($cfg)) jsonResponse(['error' => 'disabled'], 403);
$me = currentUser($db);
if (!shoutMayView($db, $cfg)) {
    jsonResponse(['error' => $me ? 'no_permission' : 'login_required'], $me ? 403 : 401);
}
$mayUpload = $me && userCan($db, $cfg, 'shout.upload_emote');
if (session_status() === PHP_SESSION_ACTIVE) session_write_close();
header('Cache-Control: private, no-store');

$base = getBaseUrl();
$rows = [];
foreach (shoutEmotes($db, $cfg) as $e) $rows[] = shoutEmoteForClient($e, $base);

jsonResponse([
    'success'    => true,
    'emotes'     => $rows,
    'stickers'   => shoutStickersEnabled($cfg),
    'may_upload' => (bool)$mayUpload,
    'mine'       => $me ? shoutEmoteCountFor($db, (int)$me['id']) : 0,
    'max_kb'     => shoutEmoteMaxKb($cfg),
    'max_px'     => shoutEmoteMaxPx($cfg),
    'per_user'   => shoutEmotePerUser($cfg),
]);
