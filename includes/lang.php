<?php
const LANG_NAMES = [
    'en' => 'English', 'pl' => 'Polski', 'de' => 'Deutsch', 'fr' => 'Français',
    'es' => 'Español', 'it' => 'Italiano', 'nl' => 'Nederlands', 'pt' => 'Português',
    'ru' => 'Русский', 'uk' => 'Українська', 'cs' => 'Čeština', 'sk' => 'Slovenčina',
    'ja' => '日本語', 'zh' => '中文', 'ko' => '한국어', 'tr' => 'Türkçe', 'ar' => 'العربية',
    'sv' => 'Svenska', 'da' => 'Dansk', 'fi' => 'Suomi', 'no' => 'Norsk', 'hu' => 'Magyar',
    'ro' => 'Română', 'bg' => 'Български', 'el' => 'Ελληνικά', 'he' => 'עברית',
    'hi' => 'हिन्दी', 'id' => 'Bahasa Indonesia', 'vi' => 'Tiếng Việt', 'th' => 'ไทย',
    'hr' => 'Hrvatski', 'sr' => 'Српски', 'sl' => 'Slovenščina', 'bs' => 'Bosanski',
    'lt' => 'Lietuvių', 'lv' => 'Latviešu', 'et' => 'Eesti', 'be' => 'Беларуская',
    'ca' => 'Català', 'eu' => 'Euskara', 'gl' => 'Galego', 'ga' => 'Gaeilge', 'cy' => 'Cymraeg',
    'is' => 'Íslenska', 'mk' => 'Македонски', 'sq' => 'Shqip', 'mt' => 'Malti', 'lb' => 'Lëtzebuergesch',
    'fa' => 'فارسی', 'ur' => 'اردو', 'bn' => 'বাংলা', 'ta' => 'தமிழ்', 'te' => 'తెలుగు',
    'ml' => 'മലയാളം', 'mr' => 'मराठी', 'pa' => 'ਪੰਜਾਬੀ', 'gu' => 'ગુજરાતી', 'ne' => 'नेपाली',
    'si' => 'සිංහල', 'my' => 'မြန်မာ', 'km' => 'ខ្មែរ', 'lo' => 'ລາວ', 'ms' => 'Bahasa Melayu',
    'tl' => 'Filipino', 'ka' => 'ქართული', 'hy' => 'Հայերեն', 'az' => 'Azərbaycan',
    'kk' => 'Қазақ', 'uz' => 'Oʻzbek', 'mn' => 'Монгол', 'sw' => 'Kiswahili', 'am' => 'አማርኛ',
    'af' => 'Afrikaans', 'zu' => 'isiZulu', 'eo' => 'Esperanto', 'la' => 'Latina',
];

function langName(string $code): string {
    $code = strtolower($code);
    if (isset(LANG_NAMES[$code])) return LANG_NAMES[$code];
    if (class_exists('Locale') && preg_match('/^[a-z]{2,3}$/', $code)) {
        try {
            $n = (string)\Locale::getDisplayLanguage($code, $code);
            if ($n !== '' && strtolower($n) !== $code) return $n;
        } catch (\Throwable $e) {}
    }
    return strtoupper($code);
}

const LANG_BUILT_IN = ['en', 'pl'];

const LANG_FALLBACK = 'en';

const LANG_COOKIE = 'lang';
const LANG_DIR = __DIR__ . '/../lang';
const LANG_PREV_DIR = LANG_DIR . '/.prev';

const LANG_MAX_STRINGS = 30000;
const LANG_MAX_BYTES = 8 * 1024 * 1024;

const LANG_RTL = ['ar', 'he', 'fa', 'ur'];

$GLOBALS['__lang'] = ['current' => null, 'strings' => [], 'fallback' => [],
                      'available' => null, 'lists' => [], 'loaded' => [], 'broken' => []];

function langAvailable(): array {
    if ($GLOBALS['__lang']['available'] !== null) return $GLOBALS['__lang']['available'];
    $out = [];
    foreach (glob(LANG_DIR . '/*.php') ?: [] as $file) {
        $code = strtolower(basename($file, '.php'));
        if (preg_match('/^[a-z]{2,3}$/', $code)) $out[$code] = langName($code);
    }
    if (!isset($out[LANG_FALLBACK])) $out[LANG_FALLBACK] = LANG_NAMES[LANG_FALLBACK];
    $ordered = [LANG_FALLBACK => $out[LANG_FALLBACK]];
    foreach ($out as $k => $v) if ($k !== LANG_FALLBACK) $ordered[$k] = $v;
    return $GLOBALS['__lang']['available'] = $ordered;
}

function langInstalled(string $code): bool {
    return isset(langAvailable()[$code]);
}

function langList(array $cfg, string $settingKey): array {
    $cache =& $GLOBALS['__lang']['lists'];
    if (isset($cache[$settingKey])) return $cache[$settingKey];

    $all = $settingKey === 'enabled_languages' ? langAvailable() : langEnabled($cfg);
    $raw = trim((string)($cfg[$settingKey] ?? ''));
    if ($raw === '') return $cache[$settingKey] = $all;

    $allow = array_filter(array_map('trim', explode(',', $raw)));
    if ($settingKey === 'enabled_languages') $allow = array_merge($allow, LANG_BUILT_IN);

    $out = [];
    foreach ($all as $code => $name) if (in_array($code, $allow, true)) $out[$code] = $name;
    return $cache[$settingKey] = ($out ?: $all);
}

function langEnabled(array $cfg): array { return langList($cfg, 'enabled_languages'); }
function langForSwitcher(array $cfg): array { return langList($cfg, 'switcher_languages'); }
function langForUsers(array $cfg): array { return langList($cfg, 'user_languages'); }

function langSupported(array $cfg, string $code): bool { return isset(langEnabled($cfg)[$code]); }

function langInvalidate(): void {
    $GLOBALS['__lang']['available'] = null;
    $GLOBALS['__lang']['lists'] = [];
}

function langBroken(string $code): bool {
    langLoad($code);
    return isset($GLOBALS['__lang']['broken'][$code]);
}

function langInit(array $cfg, ?string $userLanguage = null): void {
    if ($GLOBALS['__lang']['current'] !== null) return;

    $lang = null;

    if (isset($_GET['lang']) && is_string($_GET['lang']) && langSupported($cfg, strtolower($_GET['lang']))) {
        $lang = strtolower($_GET['lang']);
        if (!headers_sent()) {
            setcookie(LANG_COOKIE, $lang, cookieBaseParams($cfg, [
                'httponly' => false,
            ]));
        }
        $_COOKIE[LANG_COOKIE] = $lang;
    }

    if (!$lang && isset($_COOKIE[LANG_COOKIE]) && is_string($_COOKIE[LANG_COOKIE])
        && langSupported($cfg, strtolower($_COOKIE[LANG_COOKIE]))) {
        $lang = strtolower($_COOKIE[LANG_COOKIE]);
    }
    if (!$lang && $userLanguage && langSupported($cfg, $userLanguage)) $lang = $userLanguage;
    if (!$lang) {
        $default = strtolower(trim((string)($cfg['default_language'] ?? LANG_FALLBACK)));
        $lang = $default === 'auto' ? langFromAcceptLanguage($cfg) : ($default !== '' && langSupported($cfg, $default) ? $default : null);
    }

    if ($lang && langBroken($lang)) $lang = null;
    $current = $lang ?: LANG_FALLBACK;
    $GLOBALS['__lang']['current']  = $current;
    $GLOBALS['__lang']['strings']  = langLoad($current);
    $GLOBALS['__lang']['fallback'] = $current === LANG_FALLBACK
        ? $GLOBALS['__lang']['strings'] : langLoad(LANG_FALLBACK);
    $GLOBALS['__lang']['swap'] = langSwapEnabled($cfg);
}

function langSwapEnabled(array $cfg): bool { return (string)($cfg['lang_swap_enabled'] ?? '1') === '1'; }

function langCurrent(): string { return $GLOBALS['__lang']['current'] ?? LANG_FALLBACK; }

const LANG_NUMBER_MIN2 = ['pl', 'es', 'it', 'hu', 'bg', 'sl', 'lv', 'et', 'be', 'sq', 'ka', 'hy', 'la'];

function langNumber(int|float|string $n, ?string $code = null): string {
    $v = (int)round((float)$n);
    $code = strtolower($code ?? langCurrent());
    if ($code === 'en') return number_format($v);
    $whole = abs($v) < 10000 && in_array($code, LANG_NUMBER_MIN2, true);
    if ($code === 'pl') return $whole ? (string)$v : number_format($v, 0, '', "\u{00A0}");
    static $icu = [];
    if (!array_key_exists($code, $icu)) {
        $icu[$code] = null;
        if (class_exists('NumberFormatter') && preg_match('/^[a-z]{2,3}$/', $code)) {
            try {
                $f = \NumberFormatter::create($code, \NumberFormatter::DECIMAL);
                if ($f) { $f->setAttribute(\NumberFormatter::MAX_FRACTION_DIGITS, 0); $icu[$code] = $f; }
            } catch (\Throwable $e) {}
        }
    }
    $f = $icu[$code];
    if (!$f) return number_format($v);
    if (!$whole) return (string)$f->format($v);
    $f->setAttribute(\NumberFormatter::GROUPING_USED, 0);
    $s = (string)$f->format($v);
    $f->setAttribute(\NumberFormatter::GROUPING_USED, 1);
    return $s;
}

function langDecimal(float $v, int $digits): string {
    static $point = [];
    $code = langCurrent();
    $point[$code] ??= match (true) {
        $code === 'en'                 => '.',
        $code === 'pl'                 => ',',
        class_exists('NumberFormatter') => \NumberFormatter::create($code, \NumberFormatter::DECIMAL)?->getSymbol(\NumberFormatter::DECIMAL_SEPARATOR_SYMBOL) ?: '.',
        default                        => '.',
    };
    return number_format($v, $digits, $point[$code], '');
}

function langLoad(string $code): array {
    if (isset($GLOBALS['__lang']['loaded'][$code])) return $GLOBALS['__lang']['loaded'][$code];
    $out = langRead($code);
    foreach (langOwn()[$code] ?? [] as $k => $own) if (isset($out[$k])) $out[$k] = (string)$own['text'];
    return $GLOBALS['__lang']['loaded'][$code] = $out;
}

function langKeyNow(string $key): string {
    static $moved = null;
    $moved ??= require __DIR__ . '/lang_moved.php';
    return $moved[$key] ?? $key;
}

function langRead(string $code): array {
    if (isset($GLOBALS['__lang']['read'][$code])) return $GLOBALS['__lang']['read'][$code];
    $out = [];
    if (preg_match('/^[a-z]{2,3}$/', $code)) {
        $file = LANG_DIR . '/' . $code . '.php';
        if (is_file($file)) {
            try {
                $data = require $file;
            } catch (\Throwable $e) {
                error_log('[lang] lang/' . $code . '.php cannot be read: ' . $e->getMessage() . ' in line ' . $e->getLine());
                $data = null;
            }
            if (is_array($data)) $out = $data;
            if ($out && !in_array($code, LANG_BUILT_IN, true)) {
                $out = array_filter($out, 'is_string');
                foreach ($out as $key => $text) $out += [langKeyNow((string)$key) => $text];
            }
            if (!$out) $GLOBALS['__lang']['broken'][$code] = true;
        }
    }
    return $GLOBALS['__lang']['read'][$code] = $out;
}

const LANG_OWN_MAX = 1000;
const LANG_OWN_LENGTH = 5000;

function langOwnFile(): string { return __DIR__ . '/../config/lang_own.json'; }

function langOwn(): array {
    if (!isset($GLOBALS['__lang']['own'])) {
        $own = is_file(langOwnFile()) ? json_decode((string)@file_get_contents(langOwnFile()), true) : null;
        $own = is_array($own) ? $own : [];
        foreach ($own as $code => $texts) foreach ($texts as $key => $text) if (($now = langKeyNow((string)$key)) !== $key) {
            unset($own[$code][$key]);
            $own[$code] += [$now => $text];
        }
        $GLOBALS['__lang']['own'] = $own;
    }
    return $GLOBALS['__lang']['own'];
}

function langOwnSet(string $code, string $key, ?string $text): bool {
    $lock = @fopen(langOwnFile() . '.lock', 'c');
    if ($lock) @flock($lock, LOCK_EX);
    try {
        unset($GLOBALS['__lang']['own']);
        $own = langOwn();
        if ($text === null) unset($own[$code][$key]);
        else $own[$code][$key] = ['text' => $text, 'was' => hash('crc32b', langRead($code)[$key] ?? ''), 'at' => time()];
        if (!stateFileWrite(langOwnFile(), array_filter($own))) return false;
        unset($GLOBALS['__lang']['own'], $GLOBALS['__lang']['loaded'][$code]);
        return true;
    } finally {
        if ($lock) { @flock($lock, LOCK_UN); @fclose($lock); }
    }
}

function langOwnRefused(string $original, string $text): ?string {
    if (mb_strlen($text) > LANG_OWN_LENGTH) return 'long';
    $marks = static function (string $s): array {
        preg_match_all('/(?<![\w:\/]):([a-z][a-z0-9_]*)/', $s, $m);
        $m = array_unique($m[1]);
        sort($m);
        return $m;
    };
    if ($marks($original) !== $marks($text)) return 'marks';
    if (langSanitizeValue($text, $original) === null) return 'html';
    preg_match_all('~<(/?)([a-z][a-z0-9]*)[^<>]*>~i', $text, $tags, PREG_SET_ORDER);
    $open = [];
    foreach ($tags as [, $end, $tag]) {
        $tag = strtolower($tag);
        if (in_array($tag, ['br', 'img', 'hr', 'wbr', 'input'], true)) continue;
        if ($end === '') $open[] = $tag; elseif (array_pop($open) !== $tag) return 'html';
    }
    return $open === [] ? null : 'html';
}

function langPlainText(string $s): string {
    return mb_strtolower(trim((string)preg_replace('/\s+/u', ' ', html_entity_decode(strip_tags($s), ENT_QUOTES | ENT_HTML5, 'UTF-8'))));
}

function langFind(string $fragment, array $codes): array {
    $q = langPlainText($fragment);
    if (mb_strlen($q) < 2) return [];
    $found = [];
    foreach ($codes as $code) {
        foreach (langLoad($code) as $key => $text) {
            if (!is_string($text)) continue;
            $said = langPlainText($text);
            $rank = $said === $q ? 0 : (str_starts_with($said, $q) ? 1 : (str_contains($said, $q) ? 2 : null));
            if ($rank === null && str_contains($said, ':') && mb_strlen($q) > 5) {
                $parts = array_values(array_filter(array_map('trim', preg_split('/(?<![\w:\/]):[a-z][a-z0-9_]*/', $said) ?: []), static fn(string $x): bool => mb_strlen($x) > 2));
                $at = 0;
                foreach ($parts as $part) { $at = mb_strpos($q, $part, $at); if ($at === false) break; $at += mb_strlen($part); }
                if ($parts !== [] && $at !== false && mb_strlen(implode('', $parts)) * 2 > mb_strlen($q)) $rank = 3;
            }
            if ($rank !== null) $found[$key] = min($found[$key] ?? PHP_INT_MAX, $rank * 100000 + min(99999, mb_strlen($said)));
        }
    }
    asort($found);
    return array_map('strval', array_keys($found));
}

function langFromAcceptLanguage(array $cfg): ?string {
    $offerable = langForUsers($cfg);
    $header = (string)($_SERVER['HTTP_ACCEPT_LANGUAGE'] ?? '');
    $candidates = [];
    foreach (explode(',', $header) as $position => $part) {
        $segments = array_map('trim', explode(';', $part));
        $tag = strtolower((string)array_shift($segments));
        $quality = 1.0;
        foreach ($segments as $parameter) {
            if (preg_match('/\Aq\s*=\s*(0(?:\.\d{0,3})?|1(?:\.0{0,3})?)\z/iD', $parameter, $m)) {
                $quality = (float)$m[1];
                break;
            }
        }
        if ($quality <= 0.0) continue;
        if (!preg_match('/^([a-z]{2,3})(?:-|$)/', $tag, $m)) continue;
        foreach ([$m[1], ['nb' => 'no', 'nn' => 'no', 'no' => 'nb', 'fil' => 'tl', 'iw' => 'he', 'in' => 'id'][$m[1]] ?? ''] as $code) {
            if (!isset($offerable[$code])) continue;
            $candidates[] = ['code' => $code, 'q' => $quality, 'pos' => $position];
            break;
        }
    }
    usort($candidates, function (array $a, array $b): int {
        $q = $b['q'] <=> $a['q'];
        return $q !== 0 ? $q : $a['pos'] <=> $b['pos'];
    });
    return $candidates ? $candidates[0]['code'] : null;
}

function langEnsure(): void {
    if ($GLOBALS['__lang']['current'] !== null || !empty($GLOBALS['__lang']['strings'])) return;
    $GLOBALS['__lang']['strings']  = langLoad(LANG_FALLBACK);
    $GLOBALS['__lang']['fallback'] = $GLOBALS['__lang']['strings'];
}

function langPluralCategory(string $code, int|float $n): string {
    $code = strtolower($code);
    if (is_int($n) || (is_float($n) && floor($n) === $n && abs($n) < 1e15)) {
        $i = abs((int)$n);
        static $fmt = [];
        if (class_exists('MessageFormatter') && preg_match('/^[a-z]{2,3}$/', $code)) {
            if (!array_key_exists($code, $fmt)) {
                try {
                    $fmt[$code] = \MessageFormatter::create($code, '{0,plural,zero{zero} one{one} two{two} few{few} many{many} other{other}}') ?: null;
                } catch (\Throwable $e) { $fmt[$code] = null; }
            }
            if ($fmt[$code]) {
                $c = $fmt[$code]->format([$i]);
                if (is_string($c) && in_array($c, ['zero', 'one', 'two', 'few', 'many', 'other'], true)) return $c;
            }
        }
        $m10 = $i % 10; $m100 = $i % 100;
        $fewSlav = $m10 >= 2 && $m10 <= 4 && ($m100 < 12 || $m100 > 14);
        switch ($code) {
            case 'pl': return $i === 1 ? 'one' : ($fewSlav ? 'few' : 'many');
            case 'ru': case 'uk': case 'be':
                return ($m10 === 1 && $m100 !== 11) ? 'one' : ($fewSlav ? 'few' : 'many');
            case 'hr': case 'sr': case 'bs':
                return ($m10 === 1 && $m100 !== 11) ? 'one' : ($fewSlav ? 'few' : 'other');
            case 'cs': case 'sk': return $i === 1 ? 'one' : (($i >= 2 && $i <= 4) ? 'few' : 'other');
            default: return $i === 1 ? 'one' : 'other';
        }
    }
    return 'other';
}

function langCountOf(mixed $v): int|float|null {
    if (is_int($v) || is_float($v)) return $v;
    if (!is_string($v)) return null;
    $s = str_replace(["\u{00A0}", "\u{202F}", ' '], '', trim($v));
    $s = (string)preg_replace('/(?<=\d),(?=\d{3}(?:,|$))/', '', $s);
    return preg_match('/^-?\d{1,15}$/', $s) ? (int)$s : null;
}

function langPluralKey(string $key, array $params, string $code, array $own): string {
    if (!isset($params['n']) || !str_ends_with($key, '_many')) return $key;
    $n = langCountOf($params['n']);
    if ($n === null) return $key;
    $base = substr($key, 0, -5);
    if (!isset($own[$base . '_one'])) return $key;
    $cat = langPluralCategory($code, $n);
    if (($cat === 'few' || $cat === 'two') && isset($own[$base . '_few'])) return $base . '_few';
    if ($cat === 'one' && ($n == 1 || str_contains((string)$own[$base . '_one'], ':n'))) return $base . '_one';
    return $key;
}

function __(string $key, array $params = []): string {
    langEnsure();
    $asked = $key;
    if ($params) $key = langPluralKey($key, $params, langCurrent(), $GLOBALS['__lang']['strings'] ?? []);
    $s = $GLOBALS['__lang']['strings'][$key] ?? $GLOBALS['__lang']['fallback'][$key] ?? $key;
    if ($params) {
        $repl = [];
        foreach ($params as $k => $v) $repl[':' . $k] = (string)$v;
        $s = strtr($s, $repl);
    }
    if (isset($GLOBALS['__audit_endpoint'])) $GLOBALS['__said'][$s] = [$asked, $params];
    return $s;
}

function plural(int|float $n, string $base, array $params = [], ?string $lang = null): string {
    if (!array_key_exists('n', $params)) $params['n'] = $n;
    $key = $base . ($n == 1 ? '_one' : '_many');
    return $lang === null ? __($key, $params) : langFor($lang, $key, $params);
}

function _h(string $key, array $params = []): string {
    return htmlspecialchars(__($key, $params), ENT_QUOTES, 'UTF-8');
}

function langHas(string $key): bool {
    langEnsure();
    return isset($GLOBALS['__lang']['strings'][$key]) || isset($GLOBALS['__lang']['fallback'][$key]);
}

function langFor(?string $code, string $key, array $params = []): string {
    $code = strtolower(trim((string)$code));
    if (!preg_match('/^[a-z]{2,3}$/', $code) || !langInstalled($code)) $code = LANG_FALLBACK;
    if ($params) $key = langPluralKey($key, $params, $code, langLoad($code));
    $s = langLoad($code)[$key] ?? langLoad(LANG_FALLBACK)[$key] ?? $key;
    if ($params) {
        $repl = [];
        foreach ($params as $k => $v) $repl[':' . $k] = (string)$v;
        $s = strtr($s, $repl);
    }
    return $s;
}

function langAll(): array {
    return ($GLOBALS['__lang']['strings'] ?? []) + ($GLOBALS['__lang']['fallback'] ?? []);
}

const LANG_JS_JSON = JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES;

function langJsStrings(string $code, array $prefixes): array {
    $out = [];
    $not = $prefixes === LANG_JS_PUBLIC ? LANG_JS_PANEL_ONLY : [];
    foreach (langLoad($code) + langLoad(LANG_FALLBACK) as $k => $v) {
        foreach ($prefixes as $p) {
            if (!str_starts_with((string)$k, $p)) continue;
            foreach ($not as $n) if (str_starts_with((string)$k, $n)) continue 3;
            $out[$k] = (string)$v;
            break;
        }
    }
    return $out;
}

function langJsVersion(string $code, array $prefixes): string {
    $of = [implode(',', $prefixes === LANG_JS_PUBLIC ? [...$prefixes, ...LANG_JS_PANEL_ONLY] : $prefixes)];
    foreach (array_unique([$code, LANG_FALLBACK]) as $c) $of[] = $c . ':' . @filemtime(LANG_DIR . '/' . $c . '.php') . ':' . @filesize(LANG_DIR . '/' . $c . '.php');
    $of[] = 'own:' . @filemtime(langOwnFile()) . ':' . @filesize(langOwnFile());
    return substr(hash('sha256', implode('|', $of)), 0, 16);
}

function langJsPrefixes(mixed $p): ?array {
    if ($p === 'site') return LANG_JS_PUBLIC;
    if (!is_string($p) || $p === '' || strlen($p) > 1000) return null;
    $list = explode(',', $p);
    if (count($list) > 40) return null;
    foreach ($list as $one) if (!preg_match('/^[a-z0-9_]+(?:\.[a-z0-9_]+)*\.?$/', $one)) return null;
    return $list;
}

function langJsServeRequest(array $get, array $server): array {
    $js = ['Content-Type: text/javascript; charset=utf-8', 'X-Content-Type-Options: nosniff'];
    $method = strtoupper((string)($server['REQUEST_METHOD'] ?? 'GET'));
    if ($method !== 'GET' && $method !== 'HEAD') return ['status' => 405, 'headers' => array_merge($js, ['Allow: GET, HEAD', 'Cache-Control: no-store']), 'body' => ''];
    $code = is_string($get['l'] ?? null) ? strtolower($get['l']) : '';
    $prefixes = langJsPrefixes($get['p'] ?? null);
    if (!preg_match('/^[a-z]{2,3}$/', $code) || !langInstalled($code) || $prefixes === null) {
        return ['status' => 404, 'headers' => array_merge($js, ['Cache-Control: no-store']), 'body' => "/* no such dictionary */\n"];
    }
    $strings = langJsStrings($code, $prefixes);
    $few = array_filter(array_keys($strings), static fn($k) => str_ends_with((string)$k, '_few') && !isset(langLoad($code)[$k]));
    if ($few) $strings['#few'] = implode(' ', $few);
    $json = (string)json_encode($strings, LANG_JS_JSON);
    $hash = langJsVersion($code, $prefixes);
    $fresh = is_string($get['v'] ?? null) && hash_equals($hash, (string)$get['v']);
    $headers = array_merge($js, [$fresh ? 'Cache-Control: public, max-age=31536000, immutable' : 'Cache-Control: no-store']);
    $body = '(window.I18N_DICT=window.I18N_DICT||{})[' . json_encode($code . '.' . $hash) . ']=' . $json . ";\n";
    return ['status' => 200, 'headers' => $headers, 'body' => $body];
}

const LANG_JS_PUBLIC = ['js.common.', 'js.err.', 'js.app.', 'js.saved.', 'js.drafts.', 'js.captcha.', 'js.timeline.', 'js.fav.', 'js.lists.', 'js.pm.', 'js.people.', 'js.sec.', 'js.sounds.', 'js.shout.', 'js.media.', 'js.bio.', 'js.votes.', 'js.descs.', 'js.who.', 'js.comments.', 'js.report.', 'js.antispam.', 'js.images.', 'js.video.', 'js.magnet.', 'js.filters.', 'js.tags.', 'facts.tag.',
    'api.antispam.', 'api.rep.', 'api.index.source_auto_'];
const LANG_JS_PANEL_ONLY = ['js.tags.by_', 'js.tags.c_', 'js.tags.f_', 'js.tags.g_', 'js.tags.k_', 'js.tags.merge', 'js.tags.n_', 'js.tags.st_',
    'js.common.session_', 'js.common.ps_end', 'js.common.ps_last', 'js.common.ps_note_', 'js.common.ps_own', 'js.common.ps_t', 'js.common.ps_unknown'];

function langJsBridge(string $baseUrl, ?array $prefixes = null): string {
    $prefixes = array_values($prefixes ?? ['js.']);
    $code = langCurrent();
    $v = langJsVersion($code, $prefixes);
    $src = $baseUrl . 'i18n.php?' . http_build_query(['l' => $code, 'p' => $prefixes === LANG_JS_PUBLIC ? 'site' : implode(',', $prefixes), 'v' => $v]);
    $meta = ['lang' => $code, 'swap' => (bool)($GLOBALS['__lang']['swap'] ?? false), 'id' => $code . '.' . $v, 'src' => $src];
    $json = json_encode($meta, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    $base = htmlspecialchars($baseUrl, ENT_QUOTES, 'UTF-8');
    $out = '<script' . nonceAttr() . ' id="i18n-data" type="application/json">' . $json . "</script>\n" . '    <script src="' . htmlspecialchars($src, ENT_QUOTES, 'UTF-8') . '"></script>';
    foreach (['i18n', 'lang-swap', 'net', 'drafts', 'marks', 'ui'] as $one) {
        $out .= "\n" . '    <script src="' . $base . 'assets/js/' . $one . '.js' . (function_exists('assetVer') ? assetVer("assets/js/$one.js") : '') . '"></script>';
    }
    return $out;
}

function langCoverage(string $code): array {
    $base = langRead(LANG_FALLBACK);
    $mine = langRead($code);
    $total = count($base);
    $have = 0;
    foreach ($base as $k => $_) if (isset($mine[$k]) && trim((string)$mine[$k]) !== '') $have++;
    return ['strings' => count($mine), 'total' => $total,
            'percent' => $total > 0 ? (int)round($have / $total * 100) : 0,
            'missing' => max(0, $total - $have)];
}

const LANG_SAFE_TAGS = ['a', 'strong', 'em', 'b', 'i', 'code', 'kbd', 'br', 'span', 'small', 'sup'];

function langSanitizeValue(string $v, ?string $original = null): ?string {
    if (preg_match('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', $v)) return null;
    $given = $v;
    if ($original !== null && preg_match_all('~</?[a-zA-Z][^<>]*>~', $original, $own)) {
        $v = str_replace(array_unique($own[0]), "\x01", $v);
        if (preg_match('~<[^<>]*\x01~', $v)) return null;
        $v = str_replace("\x01", '', $v);
    }
    if (preg_match('/<(?:script|iframe|object|embed|svg|style)|(?<![a-z0-9])(?:javascript|vbscript|data):/i', $v)) {
        return null;
    }
    if (strpos($v, '<') === false) return $given;

    $bad = false;
    $rest = preg_replace_callback('~<(/?)([a-zA-Z][a-zA-Z0-9]*)([^<>]*)>~', function (array $m) use (&$bad): string {
        $tag = strtolower($m[2]);
        $attrs = trim($m[3]);
        if (!in_array($tag, LANG_SAFE_TAGS, true) || preg_match('/on\w+\s*=/i', $attrs)) { $bad = true; return ''; }
        if ($m[1] === '/') { if ($attrs !== '') $bad = true; return ''; }
        $attrs = rtrim(preg_replace('~/\z~', '', $attrs));
        if ($tag !== 'a') { if ($attrs !== '') $bad = true; return ''; }
        if ($attrs === '') return '';
        if (!preg_match('~\Ahref\s*=\s*(?:"([^"]*)"|\'([^\']*)\'|([^\s"\'=<>`]+))\z~i', $attrs, $h)) { $bad = true; return ''; }
        $href = $h[1] !== '' ? $h[1] : (($h[2] ?? '') !== '' ? $h[2] : ($h[3] ?? ''));
        $href = preg_replace('/&#(x[0-9a-f]++|[0-9]++)(?!;)/i', '$0;', $href) ?? $href;
        $url = html_entity_decode($href, ENT_QUOTES | ENT_HTML5, 'UTF-8');
        if (preg_match('/[\x00-\x20\x7F]/', $url)) { $bad = true; return ''; }
        if (preg_match('~\A[a-z][a-z0-9+.\-]*:~i', $url)) {
            if (!preg_match('~\Ahttps?://~i', $url)) $bad = true;
        } elseif (preg_match('~\A(?:/[/\\\\]|\\\\)~', $url)) {
            $bad = true;
        }
        return '';
    }, $v);
    if ($bad || $rest === null || preg_match('~<[a-zA-Z/!?]~', $rest)) return null;
    return $given;
}

function langWriteFile(string $code, array $strings, string $note): string {
    if (count($strings) > LANG_MAX_STRINGS) return 'too_many';
    if (!preg_match('/^[a-z]{2,3}$/', $code)) return 'failed';
    foreach ($strings as $k => $v) {
        if (!is_string($k) || !is_string($v)) return 'failed';
    }
    $body = "<?php\n"
        . "/**\n"
        . " * " . strtoupper($code) . " strings — written by the panel on " . date('Y-m-d H:i') . ".\n"
        . " *\n"
        . " * " . str_replace('*/', '', $note) . "\n"
        . " *\n"
        . " * Generated from vetted data: the array below is written by the app, never supplied\n"
        . " * verbatim. Keys missing here fall back to English (see includes/lang.php).\n"
        . " */\n"
        . "return " . var_export($strings, true) . ";\n";
    if (strlen($body) > LANG_MAX_BYTES) return 'too_large';

    if (!is_dir(LANG_DIR) || !is_writable(LANG_DIR)) return 'not_writable';
    $target = LANG_DIR . '/' . $code . '.php';
    $temp = $target . '.tmp.' . getmypid() . '.' . bin2hex(random_bytes(8));
    try {
        if (@file_put_contents($temp, $body, LOCK_EX) !== strlen($body)) return 'not_writable';
        $verified = require $temp;
        if (!is_array($verified) || $verified !== $strings) return 'failed';
        @chmod($temp, 0644);
        if (!@rename($temp, $target)) return 'not_writable';
        if (function_exists('opcache_invalidate')) @opcache_invalidate($target, true);
        unset($GLOBALS['__lang']['loaded'][$code], $GLOBALS['__lang']['read'][$code], $GLOBALS['__lang']['broken'][$code]);
        return '';
    } catch (\Throwable $e) {
        return 'failed';
    } finally {
        if (is_file($temp)) @unlink($temp);
    }
}

function langPrevious(string $code): ?array {
    $file = LANG_PREV_DIR . '/' . $code . '.php';
    if (!preg_match('/^[a-z]{2,3}$/', $code) || !is_file($file)) return null;
    try { $was = require $file; } catch (\Throwable $e) { return null; }
    return is_array($was) && $was ? ['strings' => count($was), 'at' => (int)filemtime($file), 'texts' => $was] : null;
}

function langKeepPrevious(string $code): bool {
    $file = LANG_DIR . '/' . $code . '.php';
    if (!is_file($file)) return true;
    if (!is_dir(LANG_PREV_DIR) && !@mkdir(LANG_PREV_DIR, 0775)) return false;
    $kept = LANG_PREV_DIR . '/' . $code . '.php';
    if (!@copy($file, $kept)) return false;
    @touch($kept);
    if (function_exists('opcache_invalidate')) @opcache_invalidate($kept, true);
    return true;
}

function langRestorePrevious(string $code): string {
    $was = langPrevious($code);
    if ($was === null) return 'failed';
    if (!langKeepPrevious($code)) return 'not_writable';
    return langWriteFile($code, $was['texts'], 'The version before the last upload, put back.');
}

function langDeleteFile(string $code): bool {
    if (!preg_match('/^[a-z]{2,3}$/', $code) || in_array($code, LANG_BUILT_IN, true)) return false;
    $target = LANG_DIR . '/' . $code . '.php';
    if (!is_file($target)) return false;
    $ok = @unlink($target);
    if ($ok && function_exists('opcache_invalidate')) @opcache_invalidate($target, true);
    return $ok;
}

function langHtmlAttrs(string $page, ?int $member = null): string
{
    return 'lang="' . sanitize(langCurrent()) . '" data-page="' . sanitize($page) . '" data-user="'
        . ($member ?? 'panel-' . (int)($_SESSION['admin_via_user'] ?? 0)) . '"';
}
