<?php
require_once __DIR__ . '/../../includes/lang.php';

$input = $_SERVER['REQUEST_METHOD'] === 'POST' ? readJsonBody() : [];

$LISTS = [
    'enabled'  => 'enabled_languages',
    'switcher' => 'switcher_languages',
    'users'    => 'user_languages',
];

$droppedNote = function (array $dropped): string {
    $shown = array_slice($dropped, 0, 10);
    if (count($dropped) > count($shown)) $shown[] = '…';
    return __('settings.lang_upload_dropped', ['count' => count($dropped), 'keys' => implode(', ', $shown)]);
};

$write = function (string $code, array $strings, string $note): void {
    $why = langWriteFile($code, $strings, $note);
    if ($why === 'too_many') jsonResponse(['error' => __('api.lang.upload_too_many', ['max' => langNumber(LANG_MAX_STRINGS)])], 400);
    if ($why === 'too_large') jsonResponse(['error' => __('api.lang.upload_too_large', ['max' => LANG_MAX_BYTES >> 20])], 400);
    if ($why !== '') jsonResponse(['error' => __($why === 'not_writable' ? 'api.lang.write_failed' : 'api.lang.write_broken')], 500);
};

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    if (isset($_GET['export'])) {
        $code = strtolower(trim(strInput($_GET, 'export')));
        if (!langInstalled($code)) jsonResponse(['error' => __('api.lang.no_such_language')], 404);
        jsonResponse(['success' => true, 'code' => $code, 'strings' => langRead($code)]);
    }

    langInvalidate();
    $enabled  = langEnabled($cfg);
    $switcher = langForSwitcher($cfg);
    $forUsers = langForUsers($cfg);

    $langs = [];
    foreach (langAvailable() as $code => $name) {
        $cov = langCoverage($code);
        $before = langPrevious($code);
        $langs[] = [
            'code'     => $code,
            'name'     => $name,
            'enabled'  => isset($enabled[$code]),
            'switcher' => isset($switcher[$code]),
            'users'    => isset($forUsers[$code]),
            'builtIn'  => in_array($code, LANG_BUILT_IN, true),
            'strings'  => $cov['strings'],
            'missing'  => $cov['missing'],
            'coverage' => $cov['percent'],
            'broken'   => langBroken($code),
            'rtl'      => in_array($code, LANG_RTL, true),
            'previous' => $before === null ? null : ['strings' => $before['strings'], 'at' => $before['at']],
        ];
    }
    $known = [];
    foreach (LANG_NAMES as $code => $label) {
        $known[] = ['code' => $code, 'name' => $label, 'installed' => langInstalled($code), 'rtl' => in_array($code, LANG_RTL, true)];
    }
    jsonResponse([
        'success'   => true,
        'languages' => $langs,
        'known'     => $known,
        'builtIn'   => LANG_BUILT_IN,
        'fallback'  => LANG_FALLBACK,
        'default'   => (string)($cfg['default_language'] ?? LANG_FALLBACK),
        'reference' => langCoverage(LANG_FALLBACK)['total'],
        'writable'  => is_writable(LANG_DIR),
    ]);
}

requirePost();
$op = strtolower(trim((string)($input['op'] ?? '')));
$code = strtolower(trim((string)($input['code'] ?? '')));

if ($op === 'toggle') {
    if (!langInstalled($code)) jsonResponse(['error' => __('api.lang.no_such_language')], 400);
    $scope = (string)($input['scope'] ?? 'enabled');
    if (!isset($LISTS[$scope])) jsonResponse(['error' => __('api.lang.unknown_list')], 400);
    $on = !empty($input['enabled']);

    if ($scope === 'enabled' && !$on && in_array($code, LANG_BUILT_IN, true)) {
        jsonResponse(['error' => __('api.lang.builtin_cannot_disable', ['code' => strtoupper($code)])], 400);
    }
    if ($scope === 'enabled' && !$on && $code === (string)($cfg['default_language'] ?? '')) {
        jsonResponse(['error' => __('api.lang.default_cannot_disable', ['name' => langName($code)])], 400);
    }

    $current = array_keys($scope === 'enabled' ? langEnabled($cfg)
                        : ($scope === 'switcher' ? langForSwitcher($cfg) : langForUsers($cfg)));
    $next = $on ? array_values(array_unique(array_merge($current, [$code])))
                : array_values(array_diff($current, [$code]));
    if ($scope === 'enabled') $next = array_values(array_unique(array_merge($next, LANG_BUILT_IN)));
    if (!$next) {
        jsonResponse(['error' => __('api.lang.list_would_empty')], 400);
    }
    setSetting($db, $LISTS[$scope], implode(',', $next));
    langInvalidate();
    auditNote(['target_type' => 'language', 'target_id' => $code, 'say' => $on ? 'language.on' : 'language.off', 'with' => ['lang' => strtoupper($code), 'list' => ['js.languages.scope_' . $scope, []]], 'detail' => ['list' => $LISTS[$scope]]]);
    jsonResponse(['success' => true]);
}

if ($op === 'duplicate') {
    $source = strtolower(trim((string)($input['source'] ?? '')));
    if (!langInstalled($source)) jsonResponse(['error' => __('api.lang.no_such_source')], 400);
    if (!preg_match('/^[a-z]{2,3}$/', $code)) {
        jsonResponse(['error' => __('api.lang.code_format')], 400);
    }
    if (langInstalled($code)) jsonResponse(['error' => __('api.lang.already_installed', ['code' => strtoupper($code)])], 400);
    $strings = langRead($source);
    if (!$strings) jsonResponse(['error' => __('api.lang.file_empty')], 400);

    $english = langRead(LANG_FALLBACK);
    $dropped = [];
    if (!in_array($source, LANG_BUILT_IN, true)) {
        foreach ($strings as $k => $v) {
            if (langSanitizeValue($v, $english[$k] ?? null) === null) { $dropped[] = $k; unset($strings[$k]); }
        }
        if (!$strings) jsonResponse(['error' => $droppedNote($dropped), 'dropped' => $dropped], 400);
    }

    setSetting($db, 'enabled_languages', implode(',', array_keys(langEnabled($cfg))));
    $write($code, $strings, 'Copied from ' . strtoupper($source) . '.');
    langInvalidate();
    auditNote(['target_type' => 'language', 'target_id' => $code, 'say' => 'api.lang.duplicated', 'with' => ['code' => strtoupper($code), 'source' => strtoupper($source), 'count' => count($strings)],
               'detail' => ['dropped' => count($dropped)]]);
    jsonResponse(['success' => true, 'code' => $code, 'strings' => count($strings), 'dropped' => $dropped,
                  'message' => __('api.lang.duplicated', ['code' => strtoupper($code), 'source' => strtoupper($source),
                                                         'count' => langNumber(count($strings))])
                             . ($dropped ? ' ' . $droppedNote($dropped) : '')]);
}

if ($op === 'upload') {
    if (!preg_match('/^[a-z]{2,3}$/', $code)) {
        jsonResponse(['error' => __('api.lang.code_format')], 400);
    }
    if (in_array($code, LANG_BUILT_IN, true)) {
        jsonResponse(['error' => __('api.lang.builtin_no_upload', ['code' => strtoupper($code)])], 400);
    }
    $strings = $input['strings'] ?? null;
    if (!is_array($strings) || !$strings) jsonResponse(['error' => __('api.lang.upload_no_strings')], 400);
    if (count($strings) > LANG_MAX_STRINGS) jsonResponse(['error' => __('api.lang.upload_too_many', ['max' => langNumber(LANG_MAX_STRINGS)])], 400);
    $merge = ($input['mode'] ?? 'merge') !== 'replace';

    $english = langRead(LANG_FALLBACK);
    $clean = [];
    $bytes = 0;
    $skipped = 0;
    $dropped = [];
    foreach ($strings as $k => $v) {
        if (!is_string($k) || !is_string($v) || strlen($k) > 160 || strlen($v) > 10000
            || !preg_match('/^[a-z0-9_.]+$/i', $k)) { $skipped++; continue; }
        if (langSanitizeValue($v, $english[$k] ?? null) === null) { $dropped[] = $k; continue; }
        $bytes += strlen($k) + strlen($v);
        if ($bytes > LANG_MAX_BYTES) jsonResponse(['error' => __('api.lang.upload_too_large', ['max' => LANG_MAX_BYTES >> 20])], 400);
        $clean[$k] = $v;
    }
    if (!$clean) {
        jsonResponse(['error' => $dropped ? $droppedNote($dropped) : __('api.lang.upload_nothing_usable'),
                      'dropped' => $dropped], 400);
    }

    $isNew = !langInstalled($code);
    if ($isNew) setSetting($db, 'enabled_languages', implode(',', array_keys(langEnabled($cfg))));
    $before = $isNew ? [] : langRead($code);
    $sent = count($clean);
    if ($merge) $clean += $before;
    if (!langKeepPrevious($code)) jsonResponse(['error' => __('api.lang.write_failed')], 500);
    $write($code, $clean, 'Installed from an uploaded JSON file.');
    langInvalidate();
    auditNote(['target_type' => 'language', 'target_id' => $code, 'say' => 'api.lang.uploaded_count', 'with' => ['code' => strtoupper($code), 'count' => count($clean)],
               'detail' => ['new' => $isNew, 'mode' => $merge ? 'merge' : 'replace', 'sent' => $sent, 'before' => count($before), 'strings' => count($clean), 'dropped' => count($dropped), 'skipped' => $skipped]]);
    jsonResponse(['success' => true, 'code' => $code, 'strings' => count($clean), 'sent' => $sent,
                  'skipped' => $skipped, 'dropped' => $dropped, 'enabled' => !$isNew,
                  'message' => __('api.lang.uploaded_count', ['code' => strtoupper($code), 'count' => langNumber(count($clean))])
                             . ($skipped ? __('api.lang.uploaded_skipped', ['skipped' => langNumber($skipped)]) : '')
                             . ($isNew ? __('api.lang.uploaded_new_tail') : '.')
                             . ($dropped ? ' ' . $droppedNote($dropped) : '')]);
}

if ($op === 'restore') {
    $was = langInstalled($code) ? langPrevious($code) : null;
    if ($was === null) jsonResponse(['error' => __('api.lang.no_previous')], 400);
    $why = langRestorePrevious($code);
    if ($why !== '') jsonResponse(['error' => __($why === 'not_writable' ? 'api.lang.write_failed' : 'api.lang.write_broken')], 500);
    langInvalidate();
    auditNote(['target_type' => 'language', 'target_id' => $code, 'say' => 'language.restored', 'with' => ['lang' => strtoupper($code), 'count' => $was['strings']]]);
    jsonResponse(['success' => true, 'strings' => $was['strings'], 'message' => __('api.lang.restored', ['code' => strtoupper($code), 'count' => langNumber($was['strings'])])]);
}

if ($op === 'delete') {
    if (!langInstalled($code)) jsonResponse(['error' => __('api.lang.no_such_language')], 400);
    if (in_array($code, LANG_BUILT_IN, true)) {
        jsonResponse(['error' => __('api.lang.builtin_cannot_remove', ['code' => strtoupper($code)])], 400);
    }
    if (!langDeleteFile($code)) jsonResponse(['error' => __('api.lang.remove_failed')], 500);
    @unlink(LANG_PREV_DIR . '/' . $code . '.php');

    if ((string)($cfg['default_language'] ?? '') === $code) setSetting($db, 'default_language', LANG_FALLBACK);
    langInvalidate();
    foreach ($LISTS as $scope => $setting) {
        if (trim((string)($cfg[$setting] ?? '')) === '') continue;
        $list = array_keys($scope === 'enabled' ? langEnabled($cfg)
                         : ($scope === 'switcher' ? langForSwitcher($cfg) : langForUsers($cfg)));
        setSetting($db, $setting, implode(',', array_values(array_diff($list, [$code]))));
    }
    try { $db->prepare("UPDATE users SET language = NULL WHERE language = ?")->execute([$code]); }
    catch (\Throwable $e) {}
    langInvalidate();
    auditNote(['target_type' => 'language', 'target_id' => $code]);
    jsonResponse(['success' => true, 'message' => __('api.lang.removed', ['code' => strtoupper($code)])]);
}

jsonResponse(['error' => __('api.common.unknown_op')], 400);
