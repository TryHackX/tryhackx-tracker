<?php
require_once __DIR__ . '/whitelist.php';
require_once __DIR__ . '/users.php';
require_once __DIR__ . '/lang.php';
require_once __DIR__ . '/homelayout.php';
require_once __DIR__ . '/pagemarkers.php';
require_once __DIR__ . '/pagedefaults.php';

const PAGECONTENT_PAGES = ['tos', 'info'];

function pageContentPageKnown(string $page, array $cfg = []): bool {
    if (in_array($page, PAGECONTENT_PAGES, true)) return true;
    if (!str_starts_with($page, 'home:')) return false;
    $key = substr($page, 5);
    return preg_match('/^[a-z_0-9]{1,24}$/', $key) === 1 && in_array($key, homeLayoutOrder($cfg), true);
}

function pageContentLabel(string $page, array $cfg = []): string {
    $cat = pageContentCatalog();
    if (isset($cat[$page])) return $cat[$page]['label'];
    if (str_starts_with($page, 'home:')) {
        return __('a.pages.home_section', ['section' => homeSectionLabel($cfg, substr($page, 5))]);
    }
    return $page;
}
const PAGECONTENT_MAX = 60000;

function pageContentLangChain(array $cfg, ?string $lang = null): array {
    $chain = [];
    foreach ([$lang ?: langCurrent(), (string)($cfg['default_language'] ?? ''), LANG_FALLBACK] as $c) {
        $c = strtolower(trim((string)$c));
        if ($c !== '' && $c !== 'auto' && !in_array($c, $chain, true)) $chain[] = $c;
    }
    return $chain;
}

function pageContentCatalog(): array {
    return [
        'tos'  => ['label' => __('tos.h1'), 'route' => 'tos',  'template' => 'templates/pages/tos.php'],
        'info' => ['label' => __('info.h1'), 'route' => 'info', 'template' => 'templates/pages/info.php'],
    ];
}

function pageContentGet(PDO $db, string $page, string $lang): ?array {
    if (!in_array($page, PAGECONTENT_PAGES, true) && !str_starts_with($page, 'home:')) return null;
    if (!preg_match('/^[a-z]{2,3}$/', $lang)) return null;
    try {
        $st = $db->prepare("SELECT page, lang, format, body, enabled, updated_at, updated_by, draft_body, draft_format, draft_at
                            FROM page_content WHERE page = ? AND lang = ?");
        $st->execute([$page, $lang]);
        $r = $st->fetch(PDO::FETCH_ASSOC);
    } catch (\Throwable $e) {
        return null;
    }
    if (!$r) return null;
    $r['enabled'] = (int)$r['enabled'] === 1;
    return $r;
}

function pageContentAll(PDO $db): array {
    $out = [];
    try {
        $st = $db->query("SELECT page, lang, format, enabled, updated_at, updated_by, draft_body IS NOT NULL OR (enabled = 0 AND body <> '') AS draft FROM page_content");
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
            if (!in_array($r['page'], PAGECONTENT_PAGES, true) && !str_starts_with((string)$r['page'], 'home:')) continue;
            $r['enabled'] = (int)$r['enabled'] === 1;
            $r['draft'] = (int)$r['draft'] === 1;
            $out[$r['page']][$r['lang']] = $r;
        }
    } catch (\Throwable $e) {
        return [];
    }
    return $out;
}

function pageContentSave(PDO $db, array $cfg, string $page, string $lang, string $format, string $body, bool $enabled, string $who): array {
    if (!pageContentPageKnown($page, $cfg)) return ['error' => __('api.pages.unknown_page')];
    if (!langInstalled($lang)) return ['error' => __('api.pages.lang_not_installed')];
    if (!in_array($format, richtextFormats($cfg, 'page'), true)) return ['error' => __('api.pages.unknown_format')];
    if (mb_strlen($body) > PAGECONTENT_MAX) {
        return ['error' => __('api.pages.body_too_long', ['max' => langNumber(PAGECONTENT_MAX)])];
    }
    if (trim($body) === '' && $enabled) {
        return ['error' => __('api.pages.empty_page_enabled')];
    }
    $lost = (object)['n' => 0];
    if (trim($body) !== '') {
        $err = pageContentValidate($body, $format, ['rt_lost' => $lost] + $cfg);
        if ($err !== null) return ['error' => $err];
    }
    $sql = $enabled
        ? "INSERT INTO page_content (page, lang, format, body, enabled, updated_at, updated_by) VALUES (?, ?, ?, ?, 1, NOW(), ?)
           ON DUPLICATE KEY UPDATE format = VALUES(format), body = VALUES(body), enabled = 1, updated_at = NOW(), updated_by = VALUES(updated_by),
                                   draft_body = NULL, draft_format = NULL, draft_at = NULL"
        : "INSERT INTO page_content (page, lang, body, draft_format, draft_body, draft_at, updated_by) VALUES (?, ?, '', ?, ?, NOW(), ?)
           ON DUPLICATE KEY UPDATE draft_format = VALUES(draft_format), draft_body = VALUES(draft_body), draft_at = NOW()";
    try {
        $db->prepare($sql)->execute([$page, $lang, $format, $body, mb_substr($who, 0, 64)]);
    } catch (\Throwable $e) {
        error_log('[pages] ' . $page . '/' . $lang . ' was not stored: ' . $e->getMessage());
        return ['error' => __('api.pages.store_failed')];
    }
    pageContentChanged($db, $cfg, $page, $lang);
    return ['ok' => true, 'note' => richtextLostNote($lost)];
}

function pageContentStep(PDO $db, array $cfg, string $page, string $lang, string $step): bool {
    $sql = $step === 'unpublish' ? "UPDATE page_content SET enabled = 0 WHERE page = ? AND lang = ? AND enabled = 1"
                                 : "UPDATE page_content SET draft_body = NULL, draft_format = NULL, draft_at = NULL WHERE page = ? AND lang = ? AND draft_body IS NOT NULL";
    $st = $db->prepare($sql);
    $st->execute([$page, $lang]);
    if ($st->rowCount() < 1) return false;
    $db->prepare("DELETE FROM page_content WHERE page = ? AND lang = ? AND body = '' AND draft_body IS NULL")->execute([$page, $lang]);
    pageContentChanged($db, $cfg, $page, $lang);
    return true;
}

function pageContentChanged(PDO $db, array $cfg, string $page, string $lang): void {
    pageContentLive(null);
    imagesRefsTouch($db, $cfg, 'page', $page . "\t" . $lang);
    imagesRefsTouch($db, $cfg, 'page', $page . "\t" . $lang . "\tdraft");
}

function pageContentServedText(PDO $db, array $cfg, string $page, string $lang): string {
    $active = pageContentActive($db, $page, $cfg, $lang);
    if ($active !== null) return $active['lang'] === $lang ? __('api.pages.served_this') : __('api.pages.served_other', ['lang' => strtoupper((string)$active['lang'])]);
    return str_starts_with($page, 'home:') && homeSectionIsCustom(substr($page, 5)) ? __('api.pages.served_nothing') : __('api.pages.served_builtin');
}

function pageContentValidate(string $body, string $format, array $cfg): ?string {
    if (!in_array($format, richtextFormats($cfg, 'page'), true)) return __('api.pages.unknown_format');
    $pageCfg = array_merge($cfg, ['desc_allow_bbcode' => '1', 'desc_allow_markdown' => '1']);
    $c = richtextCount($body, $format, $pageCfg);
    $maxImg = richtextMaxImages($cfg);
    if ($c['images'] > $maxImg) return $maxImg === 0 ? __('api.richtext.no_images') : __('api.richtext.images', ['n' => $c['images'], 'max' => $maxImg]);
    if ($c['links'] > 100) return __('api.richtext.links', ['n' => $c['links'], 'max' => 100]);
    return null;
}

function pageContentReset(PDO $db, string $page, ?string $lang = null, array $cfg = []): bool {
    if (!in_array($page, PAGECONTENT_PAGES, true) && !str_starts_with($page, 'home:')) return false;
    if ($lang !== null && !preg_match('/^[a-z]{2,3}$/', $lang)) return false;
    try {
        if ($lang === null) {
            $db->prepare("DELETE FROM page_content WHERE page = ?")->execute([$page]);
        } else {
            $db->prepare("DELETE FROM page_content WHERE page = ? AND lang = ?")->execute([$page, $lang]);
        }
        if ($cfg && $lang !== null) pageContentChanged($db, $cfg, $page, $lang);
        else pageContentLive(null);
        return true;
    } catch (\Throwable $e) {
        return false;
    }
}

function pageContentActive(PDO $db, string $page, array $cfg = [], ?string $lang = null): ?array {
    $has = pageContentLive($db)[$page] ?? [];
    foreach (array_merge(pageContentLangChain($cfg, $lang), $has) as $code) {
        if (in_array($code, $has, true)) return pageContentGet($db, $page, $code);
    }
    return null;
}

function pageContentLive(?PDO $db): array {
    static $live = null;
    if ($db === null) { $live = null; return []; }
    if ($live !== null) return $live;
    $live = [];
    foreach ($db->query("SELECT page, lang FROM page_content WHERE enabled = 1 AND body REGEXP '[^[:space:]]' ORDER BY lang = 'en' DESC, lang")->fetchAll(PDO::FETCH_ASSOC) as $r) $live[$r['page']][] = $r['lang'];
    return $live;
}
