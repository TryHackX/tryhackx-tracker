<?php
require_once __DIR__ . '/../../includes/homelayout.php';
require_once __DIR__ . '/../../includes/pagecontent.php';

$catalog = homeSectionCatalog();

function homeSectionAvailable(array $cfg, PDO $db, string $key): array {
    switch ($key) {
        case 'stats':
            if (($cfg['tracker_stats_enabled'] ?? '0') !== '1') {
                return [false, __('api.pages.why_stats_off')];
            }
            if (($cfg['tracker_stats_show_home'] ?? '1') !== '1') {
                return [false, __('api.pages.why_stats_home_off')];
            }
            if (empty(userEffectivePermissions($db, null, $cfg)['home.stats'])) {
                return [false, __('api.pages.why_stats_no_permission')];
            }
            return [true, ''];
        case 'shoutbox':
            if (!shoutEnabled($cfg)) return [false, __('api.pages.why_shout_off')];
            if (shoutPlacement($cfg) === 'page') return [false, __('api.pages.why_shout_page')];
            if (empty(userEffectivePermissions($db, null, $cfg)['shout.view'])) return [false, __('api.pages.why_shout_no_permission')];
            return [true, ''];
        case 'announce':
            if (empty($cfg['announce_url']) && empty($cfg['announce_url_https'])) {
                return [false, __('api.pages.why_no_announce')];
            }
            return [true, ''];
        case 'donations':
            if (($cfg['donations_enabled'] ?? '0') !== '1') {
                return [false, __('api.pages.why_donations_off')];
            }
            $f = json_decode((string)($cfg['donation_fields'] ?? '[]'), true);
            if (!is_array($f) || !$f) {
                return [false, __('api.pages.why_donations_empty')];
            }
            return [true, ''];
        case 'contact':
            if (($cfg['contact_visible'] ?? '1') !== '1') {
                return [false, __('api.pages.why_contact_off')];
            }
            return [true, ''];
    }
    return [true, ''];
}

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    $layout = homeLayout($cfg);
    $content = pageContentAll($db);
    $sections = [];
    foreach ($layout['order'] as $key) {
        $isCustom = homeSectionIsCustom($key);
        $meta = $isCustom
            ? ['label' => homeSectionLabel($cfg, $key), 'about' => __('api.pages.custom_about'),
               'fixed' => false, 'heading' => 'custom']
            : $catalog[$key];
        [$live, $why] = $isCustom ? [true, ''] : homeSectionAvailable($cfg, $db, $key);
        $rows = $content['home:' . $key] ?? [];
        $sections[] = [
            'key'      => $key,
            'label'    => $meta['label'],
            'about'    => $meta['about'],
            'fixed'    => !empty($meta['fixed']),
            'is_custom' => $isCustom,
            'hidden'   => in_array($key, $layout['hidden'], true),
            'heading'  => $isCustom ? $meta['label'] : ($meta['heading'] === null ? null : homeHeadingDefault($key)),
            'value'    => $layout['headings'][$key] ?? ($isCustom ? $meta['label'] : ($meta['heading'] === null ? '' : homeHeadingDefault($key))),
            'live'     => $live,
            'why'      => $why,
            'content'  => $rows ? (count(array_filter($rows, fn($r) => $r['enabled'])) ? 'live' : 'draft') : 'none',
        ];
    }
    jsonResponse([
        'success'    => true,
        'sections'   => $sections,
        'mark'       => homeLayoutMark($cfg),
        'tagline'    => homeTagline($cfg),
        'tagline_default' => homeTaglineDefault(),
        'custom_max' => HOME_CUSTOM_MAX,
        'note'       => __('api.pages.layout_note'),
    ]);
}

requirePost();
$input = readJsonBody();
$op = strtolower(trim((string)($input['op'] ?? 'save')));

if ($op === 'reset') {
    try { $db->prepare("DELETE FROM page_content WHERE page LIKE 'home:%'")->execute(); }
    catch (\Throwable $e) {
        error_log('[admin] home_layout reset: the section texts could not be removed: ' . $e->getMessage());
        jsonResponse(['error' => __('api.db_unavailable')], 503);
    }
    setSetting($db, 'home_layout', '');
    auditNote(['target_type' => 'setting', 'target_id' => 'home_layout']);
    jsonResponse(['success' => true, 'message' => __('api.pages.layout_reset')]);
}
if ($op !== 'save') jsonResponse(['error' => __('api.common.unknown_op')], 400);
if ((string)($input['mark'] ?? '') !== homeLayoutMark($cfg)) {
    auditSuppress();
    jsonResponse(['error' => __('api.pages.layout_changed_elsewhere'), 'code' => 'changed'], 409);
}

$order    = is_array($input['order'] ?? null) ? $input['order'] : [];
$hidden   = is_array($input['hidden'] ?? null) ? $input['hidden'] : [];
$headings = is_array($input['headings'] ?? null) ? $input['headings'] : [];
$tagline  = (string)($input['tagline'] ?? '');
$custom   = is_array($input['custom'] ?? null) ? $input['custom'] : [];

$taken = array_map(fn($k) => (int)substr($k, 7), array_merge(array_column(homeLayout($cfg)['custom'], 'key'),
    array_map(fn($p) => substr($p, 5), array_filter(array_keys(pageContentAll($db)), fn($p) => str_starts_with($p, 'home:custom_')))));
foreach ($custom as $i => $c) {
    if (!is_array($c)) continue;
    if (!empty($c['key']) && preg_match('/^custom_[1-9][0-9]?$/', (string)$c['key'])) continue;
    $n = 1;
    while (in_array($n, $taken, true)) $n++;
    $taken[] = $n;
    $newKey = 'custom_' . $n;
    $old = (string)($c['key'] ?? '');
    $order  = array_map(fn($k) => $k === $old ? $newKey : $k, $order);
    $hidden = array_map(fn($k) => $k === $old ? $newKey : $k, $hidden);
    if (isset($headings[$old])) { $headings[$newKey] = $headings[$old]; unset($headings[$old]); }
    $custom[$i]['key'] = $newKey;
}

$r = homeLayoutValidate($order, $hidden, $headings, $tagline, $custom);
if (isset($r['error'])) jsonResponse(['error' => $r['error']], 400);

$keep = array_column(json_decode($r['json'], true)['custom'] ?? [], 'key');
try {
    foreach (is_array($input['removed'] ?? null) ? $input['removed'] : [] as $k) {
        if (is_string($k) && homeSectionIsCustom($k) && !in_array($k, $keep, true)) $db->prepare("DELETE FROM page_content WHERE page = ?")->execute(['home:' . $k]);
    }
} catch (\Throwable $e) {
    error_log('[admin] home_layout save: a removed section\'s text could not be removed: ' . $e->getMessage());
    jsonResponse(['error' => __('api.db_unavailable')], 503);
}

setSetting($db, 'home_layout', $r['json']);

$stored = (array)json_decode($r['json'], true);
auditNote(['target_type' => 'setting', 'target_id' => 'home_layout', 'detail' => array_filter([
    'order' => $order !== homeSectionKeys() ? $order : null, 'hidden' => $stored['hidden'] ?? null, 'renamed' => array_keys($stored['headings'] ?? []),
    'tagline' => isset($stored['tagline']) ? 'new' : null, 'custom' => count($stored['custom'] ?? [])])]);

jsonResponse(['success' => true, 'message' => __('api.pages.layout_saved')]);
