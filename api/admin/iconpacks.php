<?php
$by = (string)(auditActor($db)['name'] ?? 'panel');
$uploadMax = min(array_filter(array_map(static fn(string $k): int => userMediaIniBytes((string)ini_get($k)), ['upload_max_filesize', 'post_max_size']), static fn(int $x): bool => $x > 0) ?: [0]);

$state = function () use ($db, $uploadMax): array {
    $c = getSettings($db, true);
    $packs = iconpackList();
    foreach ($packs as &$p) {
        $p['active'] = iconpackIsActive($p['id'], $c);
        $p['problem'] = !empty($p['problem']) ? iconpackMessage(...$p['problem']) : '';
    }
    unset($p);
    $store = iconpackDir();
    return [
        'success'  => true,
        'packages' => $packs,
        'setup'    => iconSetupSummary(iconSetup(['icon_library' => 'fontawesome'] + $c)),
        'library'  => iconLibrary($c),
        'small'    => iconSmallState($c, iconSetup($c)),
        'limits'   => ['upload' => $uploadMax, 'total' => ICONPACK_MAX_TOTAL_BYTES, 'entries' => ICONPACK_ZIP_MAX_ENTRIES,
                       'files' => ICONPACK_MAX_KEPT_FILES, 'packages' => ICONPACK_MAX_PACKAGES],
        'store'    => ['writable' => is_dir($store) ? is_writable($store) : is_writable(dirname($store))],
        'preview'  => iconPreviewNames(),
    ];
};

$audit = static fn(string $action, string $id, ?array $detail = null) => auditNote(['action' => $action, 'target_type' => 'iconpack', 'target_id' => $id, 'detail' => $detail]);

$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
if ($method !== 'POST') {
    $op = strInput($_GET, 'op');
    if ($op === 'preview') {
        $want = [
            'fa_source'      => strInput($_GET, 'source', 'cdn6'),
            'fa_pack'        => strInput($_GET, 'pack'),
            'fa_pack_styles' => strInput($_GET, 'styles', '[]'),
            'fa_style'       => strInput($_GET, 'style', 'solid'),
        ];
        $n = iconSettingsNormalise($want, []);
        if ($n['error'] !== null) {
            jsonResponse(['success' => false, 'error' => __($n['error'], $n['vars']), 'code' => $n['error']], 400);
        }
        $setup = iconSetup(['icon_library' => 'fontawesome'] + $n['data']);
        jsonResponse(['success' => true, 'setup' => iconSetupSummary($setup), 'map' => iconFaMap($setup), 'applied' => $n['data']]);
    }
    if ($op === 'verify') {
        $v = iconpackVerify(strInput($_GET, 'id'));
        if (!empty($v['error'])) jsonResponse(['success' => false, 'error' => iconpackMessage((string)$v['error'])], 404);
        $v['problem'] = $v['problem'] !== null ? iconpackMessage(...$v['problem']) : '';
        jsonResponse(['success' => true, 'verify' => $v]);
    }
    jsonResponse($state());
}

$len = (int)($_SERVER['CONTENT_LENGTH'] ?? 0);
$post = userMediaIniBytes((string)ini_get('post_max_size'));
if ($len > 0 && $post > 0 && $len > $post && empty($_POST) && empty($_FILES)) {
    auditSuppress();
    jsonResponse(['success' => false, 'error' => __('api.iconpack.upload_too_large', ['max' => (string)round($uploadMax / 1048576)])], 413);
}
$input = readJsonBody();
$op = (string)($input['op'] ?? '');
$password = (string)($input['confirm_password'] ?? '');

if ($op === 'upload' || $op === 'install_path') {
    if ($op === 'upload') {
        $file = $_FILES['file'] ?? null;
        if (!is_array($file) || ($file['error'] ?? UPLOAD_ERR_NO_FILE) === UPLOAD_ERR_NO_FILE) {
            auditSuppress();
            jsonResponse(['success' => false, 'error' => __('api.iconpack.no_file')], 400);
        }
        $err = (int)($file['error'] ?? UPLOAD_ERR_OK);
        if ($err === UPLOAD_ERR_INI_SIZE || $err === UPLOAD_ERR_FORM_SIZE) {
            auditSuppress();
            jsonResponse(['success' => false, 'error' => __('api.iconpack.upload_too_large', ['max' => (string)round($uploadMax / 1048576)])], 413);
        }
        if ($err !== UPLOAD_ERR_OK || !is_uploaded_file((string)($file['tmp_name'] ?? ''))) {
            auditSuppress();
            jsonResponse(['success' => false, 'error' => __('api.iconpack.upload_failed')], 400);
        }
        $source = (string)$file['tmp_name'];
        $name = mb_substr(basename(str_replace('\\', '/', (string)($file['name'] ?? 'upload.zip'))), 0, 200);
    } else {
        $source = trim((string)($input['path'] ?? ''));
        if ($source === '' || !preg_match('#^(/|[A-Za-z]:[\\\\/])#', $source) || str_contains($source, "\0")) {
            auditSuppress();
            jsonResponse(['success' => false, 'error' => __('api.iconpack.path_absolute')], 400);
        }
        $name = mb_substr($source, 0, 200);
    }
    requireAdminReauth($password, $cfg);
    $r = iconpackImport($source, ['kind' => $op === 'upload' ? 'upload' : 'path', 'name' => $name, 'by' => $by]);
    if (!$r['ok']) {
        $msg = iconpackMessage((string)$r['error'], (string)$r['detail']);
        $audit('iconpack.install', $name, ['source' => $op, 'error' => $r['error'], 'detail' => $r['detail']]);
        jsonResponse(['success' => false, 'error' => $msg, 'report' => $r, 'lines' => iconpackReportLines($r)] + $state(), 422);
    }
    if (!$r['already']) {
        $audit('iconpack.install', (string)$r['id'], ['source' => $name, 'root' => $r['root'], 'styles' => $r['styles'], 'bytes' => $r['bytes']] + ($r['repaired'] ? ['repaired' => true] : []));
    } else {
        auditSuppress();
    }
    $msg = __('api.iconpack.' . ($r['already'] ? 'msg_already' : ($r['repaired'] ? 'msg_repaired' : 'msg_installed')), ['id' => $r['id']]);
    jsonResponse(['success' => true, 'message' => $msg, 'report' => $r, 'lines' => iconpackReportLines($r)] + $state());
}

if ($op === 'activate') {
    $id = (string)($input['id'] ?? '');
    if (!iconpackValidId($id) || iconpackManifest($id) === null) {
        auditSuppress();
        jsonResponse(['success' => false, 'error' => iconpackMessage('unknown_package')], 404);
    }
    requireAdminReauth($password, $cfg);
    $r = iconSettingsApply($db, $cfg, ['fa_source' => 'pack', 'fa_pack' => $id]);
    if ($r['error'] !== null) {
        $audit('iconpack.activate', $id);
        jsonResponse(['success' => false, 'error' => __($r['error'], $r['vars'])], 400);
    }
    $audit('iconpack.activate', $id, $r['diff']);
    $s = $state();
    $msg = __($s['library'] === 'fontawesome' ? 'api.iconpack.msg_activated' : 'api.iconpack.msg_activated_bi', ['id' => $id]) . iconStylesMoved($cfg, getSettings($db, true));
    jsonResponse(['message' => $msg, 'reload' => true] + $s);
}

if ($op === 'reindex') {
    $id = (string)($input['id'] ?? '');
    if (!iconpackValidId($id) || iconpackManifest($id) === null) {
        auditSuppress();
        jsonResponse(['success' => false, 'error' => iconpackMessage('unknown_package')], 404);
    }
    $r = iconpackReindex($id);
    if (empty($r['ok']) || empty($r['written'])) {
        $audit('iconpack.reindex', $id);
        jsonResponse(['success' => false, 'error' => empty($r['ok']) ? iconpackReindexLine($id, $r) : iconpackMessage('store_not_writable', iconpackDir())] + $state(), 422);
    }
    $audit('iconpack.reindex', $id, ['icons' => count((array)($r['catalog']['icons'] ?? [])), 'categories' => count((array)($r['catalog']['cats'] ?? [])), 'bytes' => (int)($r['bytes'] ?? 0)]);
    jsonResponse(['message' => iconpackReindexLine($id, $r)] + $state());
}

if ($op === 'delete') {
    $id = (string)($input['id'] ?? '');
    if (!iconpackValidId($id) || !in_array($id, iconpackInstalledIds(), true)) {
        auditSuppress();
        jsonResponse(['success' => false, 'error' => iconpackMessage('unknown_package')], 404);
    }
    if (iconpackIsActive($id, $cfg)) {
        $audit('iconpack.delete', $id);
        jsonResponse(['success' => false, 'error' => iconpackMessage('active_package')], 409);
    }
    requireAdminReauth($password, $cfg);
    $r = iconpackDelete($id, $cfg);
    if (!$r['ok']) {
        $audit('iconpack.delete', $id);
        jsonResponse(['success' => false, 'error' => iconpackMessage((string)$r['error'])], 500);
    }
    $audit('iconpack.delete', $id);
    jsonResponse(['message' => __('api.iconpack.msg_deleted', ['id' => $id])] + $state());
}

auditSuppress();
jsonResponse(['success' => false, 'error' => __('api.common.unknown_op')], 400);
