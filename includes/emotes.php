<?php
require_once __DIR__ . '/emoji.php';

const SHOUT_EMOTE_CODE_RE = '/^[a-z0-9_]{2,32}$/';
const SHOUT_EMOTE_MIN_BYTES = 32;
const SHOUT_EMOTE_NAME_MAX = 60;
const SHOUT_EMOTE_NAME_MIN = 2;

function shoutEmoteSeedDir(): string { return dirname(__DIR__) . '/assets/emotes'; }

function shoutEmotesEnabled(array $cfg): bool
{
    return shoutEnabled($cfg) && (($cfg['shout_emotes_enabled'] ?? '1') === '1');
}

function shoutStickersEnabled(array $cfg): bool
{
    return shoutEmotesEnabled($cfg) && (($cfg['shout_stickers_enabled'] ?? '1') === '1');
}

function shoutEmoteApproval(array $cfg): bool
{
    return ($cfg['shout_emote_approval'] ?? '1') === '1';
}

function shoutEmoteMaxKb(array $cfg): int    { return max(8, min(512, (int)($cfg['shout_emote_max_kb'] ?? 64) ?: 64)); }
function shoutEmoteMaxBytes(array $cfg): int { return shoutEmoteMaxKb($cfg) * 1024; }
function shoutEmoteMaxPx(array $cfg): int    { return max(32, min(512, (int)($cfg['shout_emote_max_px'] ?? 128) ?: 128)); }
function shoutEmoteMemberSvg(array $cfg): bool { return ($cfg['shout_emote_member_svg'] ?? '0') === '1'; }
function shoutEmotePerUser(array $cfg): int  { return max(1, min(200, (int)($cfg['shout_emote_per_user'] ?? 20) ?: 20)); }
function shoutEmoteValidCode(string $code): bool { return (bool)preg_match(SHOUT_EMOTE_CODE_RE, $code); }

function shoutEmotePrettyName(string $code): string
{
    return ucfirst(trim((string)preg_replace('/[-_]+/', ' ', $code)));
}

function shoutEmoteCleanName(string $name): string
{
    $name = trim((string)preg_replace('/[\x00-\x1f\x7f]+/', ' ', $name));
    $name = (string)preg_replace('/\s+/', ' ', $name);
    return mb_substr($name, 0, SHOUT_EMOTE_NAME_MAX);
}

function shoutEmoteNameKey(string $name): string
{
    return mb_strtolower(shoutEmoteCleanName($name), 'UTF-8');
}

function shoutEmoteNamesTaken(PDO $db, int $exceptId = 0): array
{
    $keys = [];
    try {
        $rows = $db->query("SELECT id, name FROM shout_emotes")->fetchAll(PDO::FETCH_ASSOC) ?: [];
    } catch (\Throwable $e) {
        return $keys;
    }
    foreach ($rows as $r) {
        if ((int)$r['id'] === $exceptId) continue;
        $keys[shoutEmoteNameKey((string)$r['name'])] = true;
    }
    return $keys;
}

function shoutEmoteNameProblem(PDO $db, string $name, int $exceptId = 0): ?string
{
    $name = shoutEmoteCleanName($name);
    if ($name === '') return 'api.emote.name_required';
    if (mb_strlen($name, 'UTF-8') < SHOUT_EMOTE_NAME_MIN) return 'api.emote.name_short';
    if (isset(shoutEmoteNamesTaken($db, $exceptId)[shoutEmoteNameKey($name)])) return 'api.emote.name_taken';
    return null;
}

function shoutEmotesInvalidate(): void { shoutEmotes(null, [], true, true); }

function shoutEmotes(?PDO $db, array $cfg, bool $enabledOnly = true, bool $flush = false): array
{
    static $cache = [];
    if ($flush) { $cache = []; return []; }
    if ($db === null) return [];
    $on = !$enabledOnly || shoutEmotesEnabled($cfg);
    $key = ($enabledOnly ? 'on' : 'all') . ':' . ($on ? '1' : '0');
    if (isset($cache[$key])) return $cache[$key];
    if (!$on) return $cache[$key] = [];

    $sql = "SELECT id, code, name, mime, bytes, width, height, is_sticker, enabled, approved_at, uploaded_by, sha1, created_at
              FROM shout_emotes ";
    $sql .= $enabledOnly ? "WHERE enabled = 1 ORDER BY code" : "ORDER BY code";
    try {
        $rows = $db->query($sql)->fetchAll(PDO::FETCH_ASSOC) ?: [];
    } catch (\Throwable $e) {
        return $cache[$key] = [];
    }
    $out = [];
    foreach ($rows as $r) {
        $out[(string)$r['code']] = [
            'id'          => (int)$r['id'],
            'code'        => (string)$r['code'],
            'name'        => (string)$r['name'],
            'mime'        => (string)$r['mime'],
            'bytes'       => (int)$r['bytes'],
            'width'       => $r['width'] === null ? null : (int)$r['width'],
            'height'      => $r['height'] === null ? null : (int)$r['height'],
            'is_sticker'  => (int)$r['is_sticker'] === 1,
            'enabled'     => (int)$r['enabled'] === 1,
            'approved_at' => $r['approved_at'] === null ? null : (string)$r['approved_at'],
            'waiting'     => $r['approved_at'] === null,
            'uploaded_by' => $r['uploaded_by'] === null ? null : (int)$r['uploaded_by'],
            'sha1'        => (string)$r['sha1'],
            'created_at'  => (string)$r['created_at'],
        ];
    }
    return $cache[$key] = $out;
}

function shoutEmoteGet(PDO $db, int $id): ?array
{
    if ($id <= 0) return null;
    try {
        $st = $db->prepare("SELECT id, code, name, mime, bytes, width, height, is_sticker, enabled, uploaded_by, sha1, data FROM shout_emotes WHERE id = ?");
        $st->execute([$id]);
    } catch (\Throwable $e) {
        return null;
    }
    $row = $st->fetch(PDO::FETCH_ASSOC);
    return $row ?: null;
}

function shoutEmoteIssueText(string $issue): string
{
    [$kind, $what] = array_pad(explode(':', $issue, 2), 2, '');
    return __('api.emote.svg_' . (langHas('api.emote.svg_' . $kind) ? $kind : 'other'), ['what' => $what, 'n' => SHOUT_SVG_ELEMENTS_MAX, 'uses' => SHOUT_SVG_USES_MAX]);
}

function shoutEmoteSvgOld(PDO $db): array
{
    $out = [];
    foreach ($db->query("SELECT id, data FROM shout_emotes WHERE mime = 'image/svg+xml'") as $r) {
        $issue = shoutEmoteSvgIssue((string)$r['data']);
        if ($issue !== null) $out[(int)$r['id']] = shoutEmoteIssueText($issue);
    }
    return $out;
}

function shoutEmoteCountFor(PDO $db, ?int $uploader): int
{
    try {
        if ($uploader === null) {
            return (int)$db->query("SELECT COUNT(*) FROM shout_emotes WHERE uploaded_by IS NULL")->fetchColumn();
        }
        $st = $db->prepare("SELECT COUNT(*) FROM shout_emotes WHERE uploaded_by = ?");
        $st->execute([$uploader]);
        return (int)$st->fetchColumn();
    } catch (\Throwable $e) {
        return 0;
    }
}

function shoutEmoteUrl(array $row, string $baseUrl = ''): string
{
    return $baseUrl . 'api.php?endpoint=shout_emote&id=' . (int)$row['id'] . '&v=' . substr((string)$row['sha1'], 0, 8);
}

function shoutEmoteForClient(array $row, string $baseUrl = ''): array
{
    return ['id' => (int)$row['id'], 'code' => (string)$row['code'], 'name' => (string)$row['name'],
            'url' => shoutEmoteUrl($row, $baseUrl), 'sticker' => !empty($row['is_sticker']),
            'w' => $row['width'] === null ? null : (int)$row['width'],
            'h' => $row['height'] === null ? null : (int)$row['height']];
}

function emotesEverywhere(array $cfg): bool
{
    return shoutEmotesEnabled($cfg) && (($cfg['emotes_everywhere'] ?? '1') === '1');
}

function emoteContextOn(string $for, array $cfg): bool
{
    return $for === 'shout' ? shoutEmotesEnabled($cfg) : emotesEverywhere($cfg);
}

function emoteStickerMode(string $for, array $cfg): string
{
    if (!shoutStickersEnabled($cfg)) return 'emote';
    return match ($for) {
        'shout'               => 'room',
        'message'             => 'sticker',
        'description', 'list' => 'small',
        'bio', 'comment'      => 'emote',
        default               => 'emote',
    };
}

function emoteMapFor(?PDO $db, array $cfg, string $for, ?string $baseUrl = null): array
{
    if ($db === null || !emoteContextOn($for, $cfg)) return [];
    $base = $baseUrl ?? getBaseUrl();
    $mode = emoteStickerMode($for, $cfg);
    $out = [];
    foreach (shoutEmotes($db, $cfg) as $code => $e) {
        if (!empty($e['waiting']) || empty($e['enabled'])) continue;
        $row = shoutEmoteForClient($e, $base);
        $row['draw'] = $for === 'shout' ? 'room' : (!empty($e['is_sticker']) && in_array($mode, ['sticker', 'small'], true) ? $mode : 'emote');
        $out[(string)$code] = $row;
    }
    return $out;
}

function emotePickerRows(PDO $db, array $cfg, string $for, ?string $baseUrl = null): array
{
    $stickers = emoteStickerMode($for, $cfg) !== 'emote';
    $rows = [];
    foreach (emoteMapFor($db, $cfg, $for, $baseUrl) as $r) {
        if ($r['sticker'] && !$stickers) continue;
        unset($r['draw']);
        $rows[] = $r;
    }
    return $rows;
}

const SHOUT_SVG_NS = 'http://www.w3.org/2000/svg';

const SHOUT_SVG_ELEMENTS = ['svg', 'g', 'defs', 'symbol', 'use', 'title', 'desc', 'metadata', 'style', 'path', 'circle', 'ellipse', 'rect', 'line', 'polyline', 'polygon',
    'text', 'tspan', 'linearGradient', 'radialGradient', 'stop', 'clipPath', 'mask', 'pattern', 'marker', 'filter', 'feBlend', 'feColorMatrix', 'feComponentTransfer', 'feComposite',
    'feDropShadow', 'feFlood', 'feFuncA', 'feFuncB', 'feFuncG', 'feFuncR', 'feGaussianBlur', 'feMerge', 'feMergeNode', 'feMorphology', 'feOffset'];

const SHOUT_SVG_EDITORS = '~^(?:http://www\.inkscape\.org/namespaces/|http://sodipodi\.sourceforge\.net/|http://www\.w3\.org/1999/02/22-rdf-syntax-ns#|http://creativecommons\.org/ns#|http://web\.resource\.org/cc/|http://purl\.org/dc/|http://www\.bohemiancoding\.com/|http://ns\.adobe\.com/|http://www\.serif\.com/)~';
const SHOUT_SVG_ELEMENTS_MAX = 300;
const SHOUT_SVG_USES_MAX = 16;

function shoutEmoteSvgIssue(string $b): ?string
{
    $s = ltrim($b, "\xEF\xBB\xBF \t\r\n");
    if (!preg_match('/^(<\?xml|<!--|<!DOCTYPE|<svg)/i', substr($s, 0, 64)) || stripos($s, '<svg') === false) return 'not_svg';
    if (stripos($s, '<!ENTITY') !== false || preg_match('/<!DOCTYPE[^>\[]*\[/i', $s)) return 'entity';
    $flat = strtolower((string)preg_replace('/\s+/', '', html_entity_decode($s, ENT_QUOTES | ENT_HTML5, 'UTF-8')));
    if (str_contains($flat, 'javascript:')) return 'javascript';
    if (str_contains($flat, 'data:text/html')) return 'data_html';

    $quiet = libxml_use_internal_errors(true);
    $r = XMLReader::XML($s, null, LIBXML_NONET);
    try {
        return $r instanceof XMLReader ? shoutSvgReadIssue($r) : 'not_svg';
    } finally {
        libxml_clear_errors();
        libxml_use_internal_errors($quiet);
    }
}

function shoutSvgReadIssue(XMLReader $r): ?string
{
    $elements = $uses = 0;
    while (@$r->read()) {
        if (in_array($r->nodeType, [XMLReader::ENTITY, XMLReader::ENTITY_REF], true)) return 'entity';
        if ($r->nodeType === XMLReader::PI) return 'external_ref';
        if ($r->nodeType !== XMLReader::ELEMENT) continue;
        $name = $r->localName;
        $drawing = $r->namespaceURI === SHOUT_SVG_NS;
        if ($elements === 0 && (!$drawing || $name !== 'svg')) return 'not_svg';
        if (++$elements > SHOUT_SVG_ELEMENTS_MAX || ($name === 'use' && ++$uses > SHOUT_SVG_USES_MAX)) return 'too_complex';
        if ($drawing ? !in_array($name, SHOUT_SVG_ELEMENTS, true) : !preg_match(SHOUT_SVG_EDITORS, $r->namespaceURI)) {
            $low = strtolower($name);
            return match (true) {
                $low === 'script' => 'script',
                $low === 'foreignobject' => 'foreign_object',
                $low === 'image' => 'external_ref',
                in_array($low, ['iframe', 'embed', 'object', 'frame', 'set'], true) || str_starts_with($low, 'animate') => 'embed',
                default => 'element:' . mb_substr($r->name, 0, 40),
            };
        }
        if ($drawing && $name === 'style' && shoutSvgCssReaches($r->readString())) return 'style';
        while ($r->moveToNextAttribute()) {
            $an = strtolower($r->localName);
            $v = trim($r->value);
            if (str_starts_with($an, 'on')) return 'handler';
            if ($an === 'src' || (preg_match('/(?:^|:)href$/', $an) && $v !== '' && $v[0] !== '#')) return 'external_ref';
            if ($elements === 1 && in_array($an, ['width', 'height'], true) && !preg_match('/^\d+(?:\.\d+)?(?:px|%)?$/i', $v)) return 'size_unit';
            if ($r->namespaceURI !== '' || preg_match('/^(?:id|class|role|version|aria-.+|data-.+)$/', $an)) continue;
            if (shoutSvgCssReaches($v)) return $an === 'style' ? 'style' : 'external_ref';
        }
        $r->moveToElement();
    }
    foreach (libxml_get_errors() as $e) if ($e->level === LIBXML_ERR_FATAL) return 'not_svg';
    return $elements > 0 ? null : 'not_svg';
}

function shoutSvgCssReaches(string $css): bool
{
    return preg_match('~\\\\|/\*|@import|@font-face|@namespace|image-set\s*\(|image\s*\(|expression\s*\(|-moz-binding|behaviou?r\s*:|url\s*\(\s*["\']?\s*(?!["\'\s]*#)~i', $css) === 1;
}

function shoutEmoteSvgSize(string $b): array
{
    if (!preg_match('/<svg\b[^>]*>/i', $b, $m)) return [0, 0];
    $tag = $m[0];
    $num = function (string $attr) use ($tag): int {
        if (!preg_match('/\b' . $attr . '\s*=\s*(?:"([^"]*)"|\'([^\']*)\')/i', $tag, $a)) return 0;
        $v = ($a[1] ?? '') !== '' ? $a[1] : ($a[2] ?? '');
        if (str_contains($v, '%')) return 0;
        return preg_match('/^\s*([0-9]+(?:\.[0-9]+)?)/', $v, $d) ? (int)round((float)$d[1]) : 0;
    };
    $w = $num('width');
    $h = $num('height');
    if (($w <= 0 || $h <= 0)
        && preg_match('/\bviewBox\s*=\s*["\']\s*[-0-9.]+[\s,]+[-0-9.]+[\s,]+([0-9.]+)[\s,]+([0-9.]+)/i', $tag, $v)) {
        if ($w <= 0) $w = (int)round((float)$v[1]);
        if ($h <= 0) $h = (int)round((float)$v[2]);
    }
    return [max(0, $w), max(0, $h)];
}

function shoutEmoteSniff(string $b): ?array
{
    if ($b === '') return null;
    $png  = str_starts_with($b, "\x89PNG\r\n\x1a\n");
    $gif  = str_starts_with($b, 'GIF87a') || str_starts_with($b, 'GIF89a');
    $webp = strlen($b) > 12 && str_starts_with($b, 'RIFF') && substr($b, 8, 4) === 'WEBP';
    if ($png || $gif || $webp) {
        $info = @getimagesizefromstring($b);
        if (!is_array($info) || (int)($info[0] ?? 0) <= 0 || (int)($info[1] ?? 0) <= 0) return null;
        $want = $png ? IMAGETYPE_PNG : ($gif ? IMAGETYPE_GIF : IMAGETYPE_WEBP);
        if ((int)($info[2] ?? 0) !== $want) return null;
        $kind = [IMAGETYPE_PNG => ['image/png', 'png'], IMAGETYPE_GIF => ['image/gif', 'gif'],
                 IMAGETYPE_WEBP => ['image/webp', 'webp']][$want];
        return ['mime' => $kind[0], 'ext' => $kind[1], 'w' => (int)$info[0], 'h' => (int)$info[1]];
    }
    if (shoutEmoteSvgIssue($b) !== null) return null;
    [$w, $h] = shoutEmoteSvgSize($b);
    return ['mime' => 'image/svg+xml', 'ext' => 'svg', 'w' => $w, 'h' => $h];
}

function shoutEmoteExt(string $mime): string
{
    return ['image/svg+xml' => 'svg', 'image/png' => 'png', 'image/gif' => 'gif', 'image/webp' => 'webp'][$mime] ?? 'bin';
}

function shoutEmoteStore(PDO $db, array $cfg, string $code, string $name, string $bytes, ?int $uploader, bool $sticker): array
{
    $code = strtolower(trim($code));
    if (!shoutEmoteValidCode($code)) return ['ok' => false, 'status' => 400, 'error' => 'api.emote.bad_code'];
    if (isset(richtextEmoji()[$code])) {
        return ['ok' => false, 'status' => 409, 'error' => 'api.emote.code_reserved'];
    }
    $name = shoutEmoteCleanName($name);
    if ($name === '') $name = shoutEmotePrettyName($code);
    if (($bad = shoutEmoteNameProblem($db, $name)) !== null) {
        return ['ok' => false, 'status' => 409, 'error' => $bad, 'detail' => $name];
    }

    $len = strlen($bytes);
    if ($len < SHOUT_EMOTE_MIN_BYTES) return ['ok' => false, 'status' => 400, 'error' => 'api.emote.too_small'];
    $maxKb = shoutEmoteMaxKb($cfg);
    if ($len > $maxKb * 1024) return ['ok' => false, 'status' => 413, 'error' => 'api.emote.too_large', 'limit' => $maxKb];

    $kind = shoutEmoteSniff($bytes);
    $svg = $kind === null ? shoutEmoteSvgIssue($bytes) : null;
    if ($uploader !== null && !shoutEmoteMemberSvg($cfg) && ($svg !== 'not_svg' && ($kind === null || $kind['ext'] === 'svg'))) {
        return ['ok' => false, 'status' => 415, 'error' => 'api.emote.member_svg'];
    }
    if ($kind === null) {
        return ['ok' => false, 'status' => 400, 'detail' => (string)$svg, 'error' => $svg !== null && $svg !== 'not_svg' ? 'api.emote.unsafe_svg' : 'api.emote.not_image'];
    }
    $px = shoutEmoteMaxPx($cfg);
    if ($kind['w'] > $px || $kind['h'] > $px) {
        return ['ok' => false, 'status' => 400, 'error' => 'api.emote.too_big_px', 'limit' => $px,
                'detail' => $kind['w'] . 'x' . $kind['h']];
    }
    if ($uploader !== null) {
        $cap = shoutEmotePerUser($cfg);
        if (shoutEmoteCountFor($db, $uploader) >= $cap) {
            return ['ok' => false, 'status' => 409, 'error' => 'api.emote.too_many', 'limit' => $cap];
        }
    }

    $sha = sha1($bytes);
    $st = $db->prepare("SELECT code FROM shout_emotes WHERE sha1 = ? LIMIT 1");
    $st->execute([$sha]);
    $same = $st->fetchColumn();
    if ($same !== false) return ['ok' => false, 'status' => 409, 'error' => 'api.emote.duplicate', 'detail' => (string)$same];
    $st = $db->prepare("SELECT id FROM shout_emotes WHERE code = ? LIMIT 1");
    $st->execute([$code]);
    if ($st->fetchColumn() !== false) return ['ok' => false, 'status' => 409, 'error' => 'api.emote.code_taken'];

    $auto = $uploader !== null
            && userIdHasPermission($db, $cfg, $uploader, 'shout.emote_auto');
    $approved = $uploader === null || !shoutEmoteApproval($cfg) || $auto;
    $enabled = $approved ? 1 : 0;
    $approvedAt = $approved ? date('Y-m-d H:i:s') : null;

    $st = $db->prepare("INSERT INTO shout_emotes (code, name, mime, bytes, width, height, is_sticker, enabled, uploaded_by, approved_at, sha1, data)
                        VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)");
    $st->bindValue(1, $code);
    $st->bindValue(2, $name);
    $st->bindValue(3, $kind['mime']);
    $st->bindValue(4, $len, PDO::PARAM_INT);
    $st->bindValue(5, $kind['w'] > 0 ? $kind['w'] : null, $kind['w'] > 0 ? PDO::PARAM_INT : PDO::PARAM_NULL);
    $st->bindValue(6, $kind['h'] > 0 ? $kind['h'] : null, $kind['h'] > 0 ? PDO::PARAM_INT : PDO::PARAM_NULL);
    $st->bindValue(7, $sticker ? 1 : 0, PDO::PARAM_INT);
    $st->bindValue(8, $enabled, PDO::PARAM_INT);
    $st->bindValue(9, $uploader, $uploader === null ? PDO::PARAM_NULL : PDO::PARAM_INT);
    $st->bindValue(10, $approvedAt, $approved ? PDO::PARAM_STR : PDO::PARAM_NULL);
    $st->bindValue(11, $sha);
    $st->bindValue(12, $bytes, PDO::PARAM_LOB);
    $st->execute();
    shoutEmotesInvalidate();

    $id = (int)$db->lastInsertId();
    return ['ok' => true, 'status' => 200, 'pending' => !$approved, 'row' => [
        'id' => $id, 'code' => $code, 'name' => $name, 'mime' => $kind['mime'], 'bytes' => $len,
        'width' => $kind['w'] > 0 ? $kind['w'] : null, 'height' => $kind['h'] > 0 ? $kind['h'] : null,
        'is_sticker' => $sticker, 'enabled' => $enabled === 1, 'approved_at' => $approvedAt,
        'waiting' => !$approved, 'uploaded_by' => $uploader, 'sha1' => $sha,
    ]];
}

function shoutEmoteDelete(PDO $db, int $id, ?int $asUser = null): array
{
    if ($id <= 0) return ['ok' => false, 'status' => 404, 'error' => 'api.emote.unknown'];
    $st = $db->prepare("SELECT id, code, name, uploaded_by, approved_at FROM shout_emotes WHERE id = ?");
    $st->execute([$id]);
    $row = $st->fetch(PDO::FETCH_ASSOC);
    if (!$row) return ['ok' => false, 'status' => 404, 'error' => 'api.emote.unknown'];
    if ($asUser !== null && ($row['uploaded_by'] === null || (int)$row['uploaded_by'] !== $asUser)) {
        return ['ok' => false, 'status' => 403, 'error' => 'api.emote.not_yours'];
    }
    $db->prepare("DELETE FROM shout_emotes WHERE id = ?")->execute([$id]);
    shoutEmotesInvalidate();
    return ['ok' => true, 'status' => 200,
            'row' => ['id' => (int)$row['id'], 'code' => (string)$row['code'], 'name' => (string)$row['name'], 'approved_at' => $row['approved_at'],
                      'uploaded_by' => $row['uploaded_by'] === null ? null : (int)$row['uploaded_by']]];
}

function shoutEmoteRename(PDO $db, int $id, string $name): array
{
    if ($id <= 0) return ['ok' => false, 'status' => 404, 'error' => 'api.emote.unknown'];
    $st = $db->prepare("SELECT id, code FROM shout_emotes WHERE id = ?");
    $st->execute([$id]);
    $row = $st->fetch(PDO::FETCH_ASSOC);
    if (!$row) return ['ok' => false, 'status' => 404, 'error' => 'api.emote.unknown'];
    $name = shoutEmoteCleanName($name);
    if ($name === '') $name = shoutEmotePrettyName((string)$row['code']);
    if (($bad = shoutEmoteNameProblem($db, $name, $id)) !== null) {
        return ['ok' => false, 'status' => 409, 'error' => $bad, 'detail' => $name];
    }
    $db->prepare("UPDATE shout_emotes SET name = ? WHERE id = ?")->execute([$name, $id]);
    shoutEmotesInvalidate();
    return ['ok' => true, 'status' => 200, 'row' => ['id' => $id, 'code' => (string)$row['code'], 'name' => $name]];
}

function shoutEmoteSetFlag(PDO $db, int $id, string $field, bool $on): bool
{
    $sql = match ($field) {
        'enabled'    => "UPDATE shout_emotes SET enabled = ? WHERE id = ?",
        'is_sticker' => "UPDATE shout_emotes SET is_sticker = ? WHERE id = ?",
        default      => '',
    };
    if ($sql === '' || $id <= 0) return false;
    $st = $db->prepare($sql);
    $st->execute([$on ? 1 : 0, $id]);
    shoutEmotesInvalidate();
    return $st->rowCount() > 0;
}

function shoutEmoteTell(PDO $db, array $cfg, int $userId, string $code, bool $approved): void
{
    $lang = recipientLangOf($db, $cfg, $userId);
    $key = $approved ? 'notify.emote_approved' : 'notify.emote_refused';
    userNotify($db, $userId, 'emote', langFor($lang, $key, ['code' => ':' . $code]), langFor($lang, $key . '_body'));
}

function shoutEmoteApprove(PDO $db, int $id): bool
{
    if ($id <= 0) return false;
    $st = $db->prepare("UPDATE shout_emotes SET enabled = 1, approved_at = COALESCE(approved_at, ?) WHERE id = ?");
    $st->execute([date('Y-m-d H:i:s'), $id]);
    shoutEmotesInvalidate();
    return $st->rowCount() > 0;
}

const EMOTE_TOKEN_RE = '/:([a-z0-9_]{2,32}):/';
const EMOTE_DRAWN = ['emote' => 'rt-emote', 'sticker' => 'rt-sticker', 'small' => 'rt-sticker rt-sticker-small', 'room' => 'shout-emote', 'alone' => 'shout-sticker'];

function emoteSafeUrl(string $u): bool {
    return !preg_match('/[\s"\'<>`\\\\]/', $u) && (bool)preg_match('#(?:^|/)api\.php\?endpoint=shout_emote&id=[1-9][0-9]{0,9}&v=[0-9a-f]{0,40}$#', $u);
}

function emoteImgHtml(array $e): string {
    $url = (string)($e['url'] ?? '');
    $code = (string)($e['code'] ?? '');
    if ($url === '' || !emoteSafeUrl($url) || !preg_match('/^[a-z0-9_]{2,32}$/', $code)) return '';
    $w = (int)($e['w'] ?? 0);
    $h = (int)($e['h'] ?? 0);
    $out = '<img class="' . (EMOTE_DRAWN[$e['draw'] ?? ''] ?? 'rt-emote') . '" src="' . htmlspecialchars($url, ENT_QUOTES, 'UTF-8') . '"'
         . ' alt="' . htmlspecialchars(':' . $code . ':', ENT_QUOTES, 'UTF-8') . '"'
         . ' title="' . htmlspecialchars((string)($e['name'] ?? $code), ENT_QUOTES, 'UTF-8') . '"'
         . ' loading="lazy" decoding="async"';
    if ($w > 0 && $h > 0 && $w <= 4096 && $h <= 4096) $out .= ' width="' . $w . '" height="' . $h . '"';
    return $out . '>';
}

function emoteRenderHtml(string $html, array $map, bool $alone = false): string {
    if ($html === '' || !$map || !str_contains($html, ':')) return $html;
    if ($alone && !preg_match('#<(?:code|pre|kbd)\b#i', $html)
        && preg_match('/^:([a-z0-9_]{2,32}):$/', trim(html_entity_decode(strip_tags($html), ENT_QUOTES | ENT_HTML5, 'UTF-8')), $m) && !empty($map[$m[1]]['sticker'])) {
        return emoteImgHtml(['draw' => 'alone'] + $map[$m[1]]);
    }
    return htmlWords($html, fn (string $words): string => preg_replace_callback(EMOTE_TOKEN_RE, static function (array $m) use ($map): string {
        $e = $map[$m[1]] ?? null;
        $img = is_array($e) ? emoteImgHtml($e) : '';
        return $img !== '' ? $img : $m[0];
    }, $words) ?? $words);
}
