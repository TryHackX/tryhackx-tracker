<?php
const LANG_TEXTS_SHOWN = 25;

$codes = array_keys(langAvailable());
$tell = static function (string $key) use ($codes): array {
    $langs = [];
    foreach ($codes as $code) {
        $original = langRead($code)[$key] ?? null;
        if ($original === null) continue;
        $own = langOwn()[$code][$key] ?? null;
        $langs[] = ['code' => $code, 'original' => $original, 'text' => $own['text'] ?? $original, 'own' => $own !== null,
                    'moved' => $own !== null && $own['was'] !== hash('crc32b', $original)];
    }
    return ['key' => $key, 'langs' => $langs];
};
$count = static fn(): int => array_sum(array_map('count', langOwn()));

if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
    auditSuppress();
    $q = strInput($_GET, 'q');
    if ($q !== '') {
        $keys = langFind(mb_substr($q, 0, 500), $codes);
        jsonResponse(['success' => true, 'items' => array_map($tell, array_slice($keys, 0, LANG_TEXTS_SHOWN)), 'total' => count($keys), 'own' => $count()]);
    }
    $keys = array_unique(array_merge(...array_values(array_map('array_keys', langOwn() ?: [[]]))));
    sort($keys);
    jsonResponse(['success' => true, 'items' => array_map($tell, array_map('strval', $keys)), 'total' => count($keys), 'own' => $count()]);
}

requirePost();
$input = readJsonBody();
$op = (string)($input['op'] ?? '');
$key = is_string($input['key'] ?? null) ? $input['key'] : '';
$code = is_string($input['lang'] ?? null) ? strtolower($input['lang']) : '';
if (!in_array($op, ['save', 'restore'], true)) jsonResponse(['error' => __('api.common.unknown_op')], 400);
if (!in_array($code, $codes, true) || !is_string($original = langRead($code)[$key] ?? null)) jsonResponse(['error' => __('api.lang.no_such_text')], 404);

$before = langLoad($code)[$key];
$text = $op === 'save' && is_string($input['text'] ?? null) ? trim(str_replace(["\r\n", "\r"], "\n", $input['text'])) : '';
$own = $text === '' || $text === $original ? null : $text;
if ($own !== null) {
    $why = langOwnRefused($original, $own);
    if ($why !== null) {
        preg_match_all('/(?<![\w:\/]):[a-z][a-z0-9_]*/', $original, $marks);
        jsonResponse(['error' => __('api.lang.own_' . $why, ['marks' => implode(', ', array_unique($marks[0])) ?: '—', 'max' => langNumber(LANG_OWN_LENGTH)])], 400);
    }
    if (!isset(langOwn()[$code][$key]) && $count() >= LANG_OWN_MAX) jsonResponse(['error' => __('api.lang.own_too_many', ['max' => langNumber(LANG_OWN_MAX)])], 400);
}
if (!langOwnSet($code, $key, $own)) jsonResponse(['error' => __('api.lang.own_not_written')], 500);
auditNote(['target_type' => 'language', 'target_id' => $code, 'say' => $own === null ? 'language.text_back' : 'language.text', 'with' => ['lang' => strtoupper($code), 'key' => $key],
           'detail' => ['from' => mb_substr($before, 0, 200), 'to' => mb_substr($own ?? $original, 0, 200)]]);
jsonResponse(['success' => true, 'item' => $tell($key), 'own' => $count()]);
