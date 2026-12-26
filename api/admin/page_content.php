<?php
require_once __DIR__ . '/../../includes/pagecontent.php';
require_once __DIR__ . '/../../includes/homeblocks.php';

$input = $_SERVER['REQUEST_METHOD'] === 'POST' ? readJsonBody() : [];

$page = strInput($_GET, 'page');
if ($input) $page = (string)($input['page'] ?? $page);
if (!pageContentPageKnown($page, $cfg)) {
    jsonResponse(['error' => __('api.pages.unknown_page')], 400);
}
$isHome = str_starts_with($page, 'home:');

$lang = strtolower(trim(strInput($input, 'lang', strInput($_GET, 'version'))));
if ($lang === '' || !langInstalled($lang)) {
    $lang = langInstalled((string)($cfg['default_language'] ?? '')) ? (string)$cfg['default_language'] : LANG_FALLBACK;
}

$catalog = pageContentCatalog();
$baseUrl = getBaseUrl();

function pageContentLangs(PDO $db, array $cfg, string $page): array {
    $all = pageContentAll($db)[$page] ?? [];
    $out = [];
    foreach (langAvailable() as $code => $name) {
        $r = $all[$code] ?? null;
        $out[] = [
            'code'    => $code,
            'name'    => $name,
            'enabled' => $r !== null && $r['enabled'],
            'draft'   => $r !== null && $r['draft'],
        ];
    }
    return $out;
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    $stored = pageContentGet($db, $page, $lang);
    $waits = $stored !== null && $stored['draft_body'] !== null;
    $format = strInput($_GET, 'format', (string)($waits ? $stored['draft_format'] : ($stored['format'] ?? 'markdown')));
    $pageFormats = richtextFormats($cfg, 'page');
    if (!in_array($format, $pageFormats, true)) $format = in_array('markdown', $pageFormats, true) ? 'markdown' : $pageFormats[0];
    $body = $waits ? (string)$stored['draft_body'] : ($stored ? (string)$stored['body'] : pageContentDefault($cfg, $page, $format, $baseUrl, $lang));
    $conditions = pageContentConditions($cfg, $db);
    $values = pageContentValues($cfg, $db);
    $active = pageContentActive($db, $page, $cfg, $lang);
    jsonResponse([
        'success'  => true,
        'page'     => $page,
        'lang'     => $lang,
        'label'    => pageContentLabel($page, $cfg),
        'route'    => $isHome ? 'home' : $catalog[$page]['route'],
        'placeholders' => $isHome ? array_map(fn($k, $v) => ['name' => $k, 'what' => $v],
                                              array_keys(homePlaceholderList()), homePlaceholderList()) : [],
        'stored'   => $stored !== null,
        'enabled'  => $stored['enabled'] ?? false,
        'draft'    => $waits || ($stored !== null && !$stored['enabled']),
        'kept'     => $waits && $stored['body'] !== '',
        'draft_at' => $waits ? $stored['draft_at'] : null,
        'format'   => $waits ? $stored['draft_format'] : ($stored['format'] ?? $format),
        'body'     => $body,
        'default'  => [
            'markdown' => pageContentDefault($cfg, $page, 'markdown', $baseUrl, $lang),
            'bbcode'   => pageContentDefault($cfg, $page, 'bbcode', $baseUrl, $lang),
        ],
        'updated_at' => $stored['updated_at'] ?? null,
        'updated_by' => $stored['updated_by'] ?? null,
        'languages'  => pageContentLangs($db, $cfg, $page),
        'serving'    => $active ? $active['lang'] : null,
        'max'      => PAGECONTENT_MAX,
        'formats'  => $pageFormats,
        'markers'  => array_map(fn($k, $v) => ['name' => $k, 'on' => (bool)$v[0], 'what' => $v[1]], array_keys($conditions), $conditions),
        'values'   => array_map(fn($k, $v) => ['name' => $k, 'now' => pageContentValueText($v[0], $v[2]), 'what' => $v[1]], array_keys($values), $values),
        'note'     => __('settings.pc_markers_note'),
    ]);
}

requirePost();
$op = strtolower(trim((string)($input['op'] ?? '')));
if (!in_array($op, ['save', 'unpublish', 'discard', 'reset', 'preview'], true)) {
    jsonResponse(['error' => __('api.common.unknown_op')], 400);
}

$format = (string)($input['format'] ?? 'markdown');
if (!in_array($format, richtextRichFormats(), true)) $format = 'markdown';
$body = (string)($input['body'] ?? '');

if ($op === 'preview') {
    if (mb_strlen($body) > PAGECONTENT_MAX) {
        jsonResponse(['error' => __('api.pages.body_too_long', ['max' => langNumber(PAGECONTENT_MAX)])], 400);
    }
    $err = trim($body) === '' ? null : pageContentValidate($body, $format, $cfg);
    $unknown = [];
    $resolved = pageContentResolveMarkers($body, $cfg, $db, $unknown);
    if ($unknown && $err === null) {
        $err = __(count($unknown) === 1 ? 'api.pages.unknown_marker' : 'api.pages.unknown_markers',
                  ['list' => implode(', ', $unknown), 'known' => implode(', ', array_keys(pageContentConditions($cfg, $db)))]);
    }
    $lost = (object)['n' => 0];
    if ($isHome) {
        $unknownPh = $misplaced = [];
        $html = homeTextHtml($resolved, $format, ['rt_lost' => $lost] + $cfg, true, homePlaceholders($db, $cfg, $baseUrl, $body), $unknownPh, $misplaced);
        if ($unknownPh && $err === null) {
            $err = __(count($unknownPh) === 1 ? 'api.pages.unknown_placeholder' : 'api.pages.unknown_placeholders',
                      ['list' => implode(', ', $unknownPh), 'known' => implode(', ', array_keys(homePlaceholderList()))]);
        }
        if ($misplaced && $err === null) $err = __('api.pages.placeholder_in_address', ['list' => implode(', ', $misplaced)]);
        $html = '<div class="rt-home">' . $html . '</div>';
    } else {
        $html = richtextRender($resolved, $format, ['rt_lost' => $lost] + $cfg, true);
    }
    jsonResponse(['success' => true, 'html' => $html, 'warning' => $err ?? (richtextLostNote($lost) ?: null)]);
}

if ($op === 'reset') {
    if (!pageContentReset($db, $page, $lang, $cfg)) jsonResponse(['error' => __('api.pages.restore_failed')], 500);
    auditNote(['target_type' => 'page', 'target_id' => $page . '/' . $lang]);
    jsonResponse(['success' => true, 'stored' => false, 'enabled' => false, 'lang' => $lang,
                  'body' => pageContentDefault($cfg, $page, $format, $baseUrl, $lang),
                  'message' => __('api.pages.page_restored', ['page' => pageContentLabel($page, $cfg), 'lang' => strtoupper($lang)])]);
}

$names = ['page' => pageContentLabel($page, $cfg), 'lang' => strtoupper($lang)];
if ($op !== 'save') {
    if (!pageContentStep($db, $cfg, $page, $lang, $op)) jsonResponse(['error' => __('api.pages.nothing_to_' . $op)], 409);
    auditNote(['target_type' => 'page', 'target_id' => $page . '/' . $lang, 'detail' => ['step' => $op]]);
    jsonResponse(['success' => true, 'lang' => $lang, 'message' => __('api.pages.done_' . $op, $names) . ' ' . pageContentServedText($db, $cfg, $page, $lang)]);
}

$who = (string)($_SESSION['admin_user'] ?? $_SESSION['username'] ?? 'owner');
$r = pageContentSave($db, $cfg, $page, $lang, $format, $body, !empty($input['enabled']), $who);
if (isset($r['error'])) jsonResponse(['error' => $r['error']], 400);
auditNote(['target_type' => 'page', 'target_id' => $page . '/' . $lang, 'detail' => ['published' => !empty($input['enabled']), 'format' => $format, 'chars' => mb_strlen($body)]]);
$said = !empty($input['enabled']) ? __('api.pages.page_published', $names) : __('api.pages.draft_saved') . ' ' . pageContentServedText($db, $cfg, $page, $lang);
jsonResponse(['success' => true, 'stored' => true, 'enabled' => !empty($input['enabled']), 'lang' => $lang, 'message' => trim($said . ' ' . $r['note'])]);
