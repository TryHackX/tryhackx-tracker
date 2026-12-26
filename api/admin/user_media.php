<?php
$umOwner = panelIsOwner($db);
$base = getBaseUrl();

$siteState = function () use ($db, $base): array {
    $c = getSettings($db, true);
    $avSha = strtolower((string)($c['avatar_default_sha'] ?? ''));
    $cvSha = strtolower((string)($c['cover_default_sha'] ?? ''));
    $src = userAvatarSourceRow($db, null);
    return [
        'avatar' => ['has' => $src !== null && userMediaValidSha($avSha),
                     'src' => $src !== null ? userMediaUrl((string)$src['sha1'], 0, $base) : '',
                     'preview' => userMediaValidSha($avSha) ? userMediaUrl($avSha, 128, $base) : '',
                     'x' => (float)($c['avatar_default_x'] ?? 50), 'y' => (float)($c['avatar_default_y'] ?? 50),
                     'zoom' => (float)($c['avatar_default_zoom'] ?? 1)],
        'cover'  => ['has' => userMediaValidSha($cvSha),
                     'src' => userMediaValidSha($cvSha) ? userMediaUrl($cvSha, 0, $base) : '',
                     'x' => (float)($c['cover_default_x'] ?? 50), 'y' => (float)($c['cover_default_y'] ?? 50),
                     'zoom' => (float)($c['cover_default_zoom'] ?? 1)],
        'max_bytes' => userMediaMaxBytes($c), 'max_mp' => userMediaMaxMp($c),
        'cover_h' => userCoverHeight($c), 'cover_hm' => userCoverHeightMobile($c),
        'desk_w' => USER_COVER_DESKTOP_W, 'phone_w' => USER_COVER_PHONE_W,
    ];
};
$userState = function (array $u) use ($base, $cfg): array {
    $hasAv = userMediaValidSha((string)($u['avatar_sha'] ?? ''));
    $hasCv = userMediaValidSha((string)($u['cover_sha'] ?? ''));
    return ['id' => (int)$u['id'], 'username' => (string)$u['username'],
            'has_avatar' => $hasAv, 'avatar' => $hasAv ? userMediaUrl((string)$u['avatar_sha'], 128, $base) : '',
            'has_cover' => $hasCv, 'cover' => $hasCv ? userMediaUrl((string)$u['cover_sha'], USER_COVER_THUMB_EDGE, $base) : '',
            'name_avatar' => userAvatarField($u, 24, $base, $cfg)];
};
$fail = function (array $r): void {
    $key = (string)($r['error'] ?? 'api.media.store_failed');
    $detail = (string)($r['detail'] ?? '');
    $c = $GLOBALS['cfg'] ?? [];
    jsonResponse(['error' => __($key, ['kb' => (int)floor(userMediaMaxBytes($c) / 1024), 'mp' => userMediaMaxMp($c),
                                       'px' => $detail, 'kind' => strtoupper($detail)]),
                  'code' => substr($key, strlen('api.media.')), 'detail' => $detail], (int)($r['status'] ?? 400));
};

if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'POST') {
    $id = (int)($_GET['id'] ?? 0);
    if ($id > 0) {
        $u = userFindById($db, $id);
        if (!$u) jsonResponse(['error' => __('api.users.not_found')], 404);
        jsonResponse(['success' => true, 'user' => $userState($u)]);
    }
    jsonResponse(['success' => true, 'site' => $siteState(), 'owner' => $umOwner]);
}

$len = (int)($_SERVER['CONTENT_LENGTH'] ?? 0);
$post = userMediaIniBytes((string)ini_get('post_max_size'));
if ($len > 0 && $post > 0 && $len > $post && empty($_POST) && empty($_FILES)) {
    jsonResponse(['error' => __('api.media.too_large', ['kb' => (int)floor(userMediaMaxBytes($cfg) / 1024)])], 413);
}
$input = readJsonBody();
$op = (string)($input['op'] ?? '');

if ($op === 'remove_avatar' || $op === 'remove_cover') {
    $what = $op === 'remove_cover' ? 'cover' : 'avatar';
    $u = userFindById($db, (int)($input['id'] ?? 0));
    if (!$u) jsonResponse(['error' => __('api.users.not_found')], 404);
    if (!panelMayTouchAccount($db, $cfg, $u)) jsonResponse(['error' => __('api.users.owner_only_staff')], 403);
    $had = userMediaValidSha((string)($u[$what . '_sha'] ?? ''));
    $r = userMediaRemove($db, (int)$u['id'], $what);
    if (empty($r['ok'])) $fail($r);
    auditNote(['target_type' => 'user', 'target_id' => $u['username'], 'detail' => ['what' => $what, 'rows' => (int)$r['removed']]]);
    $uLang = recipientLang($cfg, $u);
    if ($had) userNotify($db, (int)$u['id'], 'account', langFor($uLang, 'notify.media_removed_' . $what), langFor($uLang, 'notify.media_removed_body'));
    jsonResponse(['success' => true, 'message' => __('api.media.removed_' . $what), 'user' => $userState(userFindById($db, (int)$u['id']) ?? $u)]);
}

if (!in_array($op, ['default_upload', 'default_position', 'default_remove'], true)) {
    jsonResponse(['error' => __('api.common.unknown_op')], 400);
}
if (!$umOwner) jsonResponse(['error' => __('api.common.owner_only'), 'code' => 'owner_only'], 403);
$kind = (string)($input['kind'] ?? '') === 'cover' ? 'cover' : ((string)($input['kind'] ?? '') === 'avatar' ? 'avatar' : '');
if ($kind === '') jsonResponse(['error' => __('api.common.unknown_op')], 400);

$pre = $kind === 'cover' ? 'cover_default_' : 'avatar_default_';
if ($op === 'default_remove') {
    $r = userMediaRemove($db, null, $kind);
    if (empty($r['ok'])) $fail($r);
    auditNote(['target_type' => 'settings', 'target_id' => $pre . 'sha']);
    jsonResponse(['success' => true, 'message' => __('api.media.removed_' . $kind), 'site' => $siteState()]);
}

$c = getSettings($db, true);
$keep = $op === 'default_position';
$x = userMediaFocusValue($input['x'] ?? null, $keep ? (float)($c[$pre . 'x'] ?? 50) : 50.0);
$y = userMediaFocusValue($input['y'] ?? null, $keep ? (float)($c[$pre . 'y'] ?? 50) : 50.0);
$zoom = userMediaZoomValue($input['zoom'] ?? null, $keep ? (float)($c[$pre . 'zoom'] ?? 1) : 1.0);
if ($x === null || $y === null) jsonResponse(['error' => __('api.media.bad_focus')], 422);
if ($zoom === null) jsonResponse(['error' => __('api.media.bad_zoom')], 422);

if ($op === 'default_position') {
    $r = $kind === 'cover' ? userCoverReposition($db, $cfg, null, $x, $y, $zoom) : userAvatarReposition($db, $cfg, null, $x, $y, $zoom);
    if (empty($r['ok'])) $fail($r);
    auditNote(['target_type' => 'settings', 'target_id' => $pre . 'zoom',
               'detail' => ['x' => $x, 'y' => $y, 'zoom' => $zoom]]);
    jsonResponse(['success' => true, 'message' => __('api.common.saved'), 'site' => $siteState()]);
}

$file = $_FILES['file'] ?? null;
if (!is_array($file) || ($file['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_NO_FILE) jsonResponse(['error' => __('api.media.no_file')], 400);
$err = (int)($file['error'] ?? UPLOAD_ERR_OK);
if ($err === UPLOAD_ERR_INI_SIZE || $err === UPLOAD_ERR_FORM_SIZE || (int)@filesize((string)($file['tmp_name'] ?? '')) > userMediaMaxBytes($cfg)) {
    jsonResponse(['error' => __('api.media.too_large', ['kb' => (int)floor(userMediaMaxBytes($cfg) / 1024)])], 413);
}
if ($err !== UPLOAD_ERR_OK || !is_uploaded_file((string)($file['tmp_name'] ?? ''))) jsonResponse(['error' => __('api.media.upload_failed')], 400);
$bytes = (string)@file_get_contents((string)$file['tmp_name']);
$r = $kind === 'cover' ? userCoverStore($db, $cfg, null, $bytes, $x, $y, $zoom) : userAvatarStore($db, $cfg, null, $bytes, $x, $y, $zoom);
unset($bytes);
if (empty($r['ok'])) $fail($r);
auditNote(['target_type' => 'settings', 'target_id' => $pre . 'sha',
           'detail' => ['w' => (int)($r['w'] ?? 0), 'h' => (int)($r['h'] ?? 0), 'x' => $x, 'y' => $y, 'zoom' => $zoom]]);
jsonResponse(['success' => true, 'message' => __('api.common.saved'), 'site' => $siteState()]);
