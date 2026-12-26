<?php
require_once __DIR__ . '/who.php';
require_once __DIR__ . '/people.php';
require_once __DIR__ . '/antispam.php';

function listsEnabled(array $cfg): bool
{
    return usersEnabled($cfg) && (($cfg['lists_enabled'] ?? '0') === '1');
}

function listsPublicEnabled(array $cfg): bool
{
    return listsEnabled($cfg) && (($cfg['lists_public_enabled'] ?? '0') === '1');
}

function listsMaxPerUser(array $cfg): int
{
    return max(1, min(200, (int)($cfg['lists_max_per_user'] ?? 20) ?: 20));
}

function listsMaxItems(array $cfg): int
{
    return max(10, min(5000, (int)($cfg['lists_max_items'] ?? 500) ?: 500));
}

const LIST_NAME_MAX           = 80;
const LIST_DESC_MAX_MIN       = 50;
const LIST_DESC_MAX_MAX       = 5000;
const LIST_DESC_MAX_DEFAULT   = 1000;
const LIST_DESC_SOURCE_FACTOR = 4;
const LIST_DESC_SOURCE_CHARS  = 16000;
const LIST_DESC_SOURCE_BYTES  = 65000;
const LIST_DESC_RAW_BYTES     = 65536;
const LIST_DESC_EXCERPT       = 200;

function listsDescMax(array $cfg): int
{
    $v = (int)($cfg['lists_desc_max'] ?? LIST_DESC_MAX_DEFAULT);
    return max(LIST_DESC_MAX_MIN, min(LIST_DESC_MAX_MAX, $v ?: LIST_DESC_MAX_DEFAULT));
}

function listDescSourceCap(array $cfg): int
{
    return min(listsDescMax($cfg) * LIST_DESC_SOURCE_FACTOR, LIST_DESC_SOURCE_CHARS);
}

function listDescFormatOf($format): string
{
    return in_array($format, ['markdown', 'flarum'], true) ? $format : 'bbcode';
}

function listDescClean(string $raw): string
{
    $s = str_replace(["\r\n", "\r"], "\n", $raw);
    $s = preg_replace('/[\x{0000}-\x{0008}\x{000B}-\x{001F}\x{007F}-\x{009F}\x{202A}-\x{202E}\x{2066}-\x{2069}]/u', '', $s) ?? $s;
    return trim($s);
}

function listDescStrip(string $text, string $format, bool $keepJoiner = false): string
{
    $s = str_replace(["\r\n", "\r"], "\n", $text);
    $s = preg_replace('/\[magnet(?:=[^\]\n]*)?\][\s\S]*?\[\/magnet\]/iu', '', $s) ?? $s;
    if ($format !== 'markdown') {
        $s = preg_replace('/\[img(?:=[^\]\n]*)?\][\s\S]*?\[\/img\]/iu', '', $s) ?? $s;
        $s = preg_replace('/\[\/?(?:b|i|u|s|sub|sup|color|size|font|highlight|mark|center|right|left|quote|spoiler|url|email|list|table|tr|th|td|code|hide|postshide|youtube|yt|hr|thxlabels|thxrow|del|\*)(?:=[^\]\n]*)?\]/iu', '', $s) ?? $s;
    }
    if ($format !== 'bbcode') {
        $s = preg_replace('/!\[[^\]\n]*\]\([^) \t\n\x0B\f\r]*\)/u', '', $s) ?? $s;
        $s = preg_replace('/\[([^\]\n]*)\]\([^) \t\n\x0B\f\r]*\)/u', '$1', $s) ?? $s;
        $s = preg_replace('/(^|\n)[ \t]*(?:#{1,6}|>|[-*+]|\d{1,3}[.)])[ \t]+/u', '$1', $s) ?? $s;
        $s = preg_replace('/==/u', '', $s) ?? $s;
        $s = preg_replace('/[*~^`|]/u', '', $s) ?? $s;
    }
    if (!$keepJoiner) $s = str_replace("\u{2060}", '', $s);
    $s = preg_replace('/[ \t\n\x0B\f]+/u', ' ', $s) ?? $s;
    return trim($s, ' ');
}

function listDescVisible(string $text, string $format): int
{
    return mb_strlen(listDescStrip($text, listDescFormatOf($format)), 'UTF-8');
}

function listDescProblem(string $clean, string $format, array $cfg, ?PDO $db = null, ?array $writer = null, string $before = '', ?string $html = null): ?array
{
    if ($clean === '') return null;
    $cap = listDescSourceCap($cfg);
    if (mb_strlen($clean, 'UTF-8') > $cap || strlen($clean) > LIST_DESC_SOURCE_BYTES) {
        return ['code' => 'too_long_source', 'vars' => ['max' => $cap]];
    }
    if (!in_array($format, richtextFormats($cfg, 'list'), true)) return ['code' => 'bad_format', 'vars' => []];
    $n = listDescVisible($clean, $format);
    $max = listsDescMax($cfg);
    if ($n > $max) return ['code' => 'too_long', 'vars' => ['n' => $n, 'max' => $max]];
    $html ??= richtextRender($clean, $format, ['rt_magnet_uri' => '1'] + $cfg, true);
    $c = richtextCountHtml($html);
    if ($c['images'] > 0) {
        $pics = imagesPlacePictures($cfg, $html);
        if ($pics['foreign'] > 0 || !$pics['own'] || imagesPlaceMax($cfg, 'list') === 0) return ['code' => 'no_images', 'vars' => []];
        if (count($pics['own']) > imagesPlaceMax($cfg, 'list')) {
            return ['code' => 'images', 'vars' => ['why' => __('api.images.place_too_many', ['n' => count($pics['own']), 'max' => imagesPlaceMax($cfg, 'list')])]];
        }
        if ($db !== null) {
            $why = imagesPlaceProblem($db, $cfg, 'list', $html, $writer, imagesRefsParse($cfg, $before, [])['own'], $clean);
            if ($why !== null) return ['code' => 'images', 'vars' => ['why' => $why]];
        }
    } elseif ($db !== null && ($why = imagesPlaceProblem($db, $cfg, 'list', '', $writer, imagesRefsParse($cfg, $before, [])['own'], $clean)) !== null) {
        return ['code' => 'images', 'vars' => ['why' => $why]];
    }
    $maxLinks = richtextMaxLinks($cfg);
    if ($c['links'] > $maxLinks) return ['code' => 'too_many_links', 'vars' => ['n' => $c['links'], 'max' => $maxLinks]];
    return null;
}

function listDescRender(?PDO $db, array $cfg, ?string $text, $format, bool $linksText = false, ?string $html = null): string
{
    $text = (string)$text;
    if (trim($text) === '') return '';
    $html ??= richtextRender($text, listDescFormatOf($format), $linksText ? ['rt_links_text' => '1'] + $cfg : $cfg, richtextViewerSignedIn($db));
    $html = richtextDress('list', $db, $html, $cfg);
    $html = imagesPlaceMax($cfg, 'list') > 0 ? imagesPlaceHtml($cfg, $html, false)
          : (preg_replace('#<img class="rt-img"[^>]*>#', '', $html) ?? $html);
    return preg_replace('#<p>\s*</p>#', '', $html) ?? $html;
}

function listDescExcerpt(?string $text, $format, array $cfg, int $len = LIST_DESC_EXCERPT): string
{
    $s = (string)$text;
    if (trim(str_replace("\u{2060}", '', $s)) === '') return '';
    $fmt = listDescFormatOf($format);
    $s = richtextStripHidden($s);
    if ($fmt !== 'bbcode') $s = preg_replace('/\|\|[\s\S]*?\|\|/', ' ', $s) ?? $s;
    if ($fmt === 'flarum') $s = preg_replace(['/>![^\n]*?!</', '/(^|\n)[ \t]*>![^\n]*/'], [' ', '$1'], $s) ?? $s;
    if ($fmt !== 'markdown') $s = richtextNested($s, 'spoiler(?:=[^\]]{0,200})?', 'spoiler', fn() => ' ');
    $plain = listDescStrip($s, $fmt, true);
    $map = richtextEmoji();
    $plain = preg_replace_callback('/:([a-z0-9_+-]{1,24}):/', fn($m) => $map[$m[1]] ?? $m[0], $plain) ?? $plain;
    if (str_contains($plain, ':fa-')) {
        $html = emojiFaRenderHtml(htmlspecialchars($plain, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'), array_merge($cfg, ['shout_emoji_fa' => 'off']));
        $plain = html_entity_decode(strip_tags($html), ENT_QUOTES | ENT_HTML5, 'UTF-8');
    }
    $plain = str_replace("\u{2060}", '', $plain);
    $plain = trim(preg_replace('/\s+/u', ' ', $plain) ?? $plain);
    return mb_strlen($plain, 'UTF-8') > $len ? rtrim(mb_substr($plain, 0, $len - 1, 'UTF-8')) . '…' : $plain;
}

function listDescForClient(array $row, array $cfg, bool $isOwner): array
{
    $text = (string)($row['description'] ?? '');
    $fmt = listDescFormatOf($row['description_format'] ?? null);
    return ['excerpt' => listDescExcerpt($text, $fmt, $cfg)] + ($isOwner ? ['description' => $text, 'description_format' => $fmt] : []);
}

function listEditRequest(PDO $db, array $cfg, array $me, array $own, array $input, bool $withName = true): array
{
    $fail = static function (int $status, string $code, array $vars = []): array {
        return ['status' => $status, 'body' => ['success' => false, 'error' => $code, 'message' => __('api.lists.' . $code, $vars)]];
    };
    if (isset($input['base']) && $input['base'] !== listWordsMark($own) && listEditChangesWords($own, $input, $withName)) {
        $no = $fail(409, 'changed');
        $no['body'] += ['now' => ['name' => (string)$own['name'], 'visibility' => listVisibilityOf($own['visibility'] ?? null)] + listDescForClient($own, $cfg, true)];
        return $no;
    }
    $name = (string)$own['name'];
    if ($withName && isset($input['name'])) {
        $name = listNameClean($input['name']);
        if (($why = listNameProblem($name)) !== null) return $fail(400, $why, ['max' => LIST_NAME_MAX]);
        if ($name !== (string)$own['name'] && ($no = mutedRefusal($me, $cfg)) !== null) return ['status' => 403, 'body' => $no];
    }
    $wasText = (string)($own['description'] ?? '');
    $wasFmt = listDescFormatOf($own['description_format'] ?? null);
    $raw = $input['description'] ?? ($withName ? null : ($input['value'] ?? null)) ?? $wasText;
    if (!is_string($raw)) return $fail(400, 'invalid');
    if (strlen($raw) > LIST_DESC_RAW_BYTES) return $fail(413, 'too_long_source', ['max' => listDescSourceCap($cfg)]);
    if (!mb_check_encoding($raw, 'UTF-8')) return $fail(400, 'bad_encoding');
    $desc = listDescClean($raw);
    $lost = (object)['n' => 0];

    $fmtIn = $input['format'] ?? null;
    if ($fmtIn !== null && !is_string($fmtIn)) return $fail(400, 'bad_format');
    $fmt = $fmtIn === null || $fmtIn === '' ? $wasFmt : $fmtIn;
    if ($desc === '') {
        $allowed = richtextFormats($cfg, 'list');
        $fmt = in_array($fmt, $allowed, true) ? $fmt : ($allowed[0] ?? 'bbcode');
    } elseif ($desc !== $wasText || $fmt !== $wasFmt) {
        if (($no = mutedRefusal($me, $cfg)) !== null) return ['status' => 403, 'body' => $no];
        $bad = listDescProblem($desc, $fmt, ['rt_lost' => $lost] + $cfg, $db, $me, (string)$wasText);
        if ($bad !== null) return $fail(400, $bad['code'], $bad['vars']);
    }
    $fmt = listDescFormatOf($fmt);
    $wasVis = listVisibilityOf($own['visibility'] ?? null);
    $vis = $wasVis;
    if (($input['visibility'] ?? null) !== null) {
        $vis = listVisibilityFromInput($input['visibility']);
        if ($vis === null) return $fail(400, 'bad_visibility');
        if ($vis !== $wasVis && !listVisibilityAllowed($db, $cfg, (int)$me['id'], $vis)) return $fail(403, 'no_permission');
        if ($vis !== $wasVis && $vis !== 'private' && ($no = mutedRefusal($me, $cfg)) !== null) return ['status' => 403, 'body' => $no];
    }
    $said = listWordsMark(['name' => $name, 'description' => $desc, 'description_format' => $fmt]);
    $db->prepare("UPDATE user_lists SET name = ?, description = ?, description_format = ?, visibility = ?" . ($said !== listWordsMark($own) ? ', desc_updated_at = NOW()' : '') . " WHERE id = ? AND user_id = ?")
       ->execute([$name, $desc, $fmt, $vis, (int)$own['id'], (int)$me['id']]);
    if (str_contains($desc, '/i/') || str_contains((string)$wasText, '/i/')) imagesRefsTouch($db, $cfg, 'list', (string)$own['id']);
    return ['status' => 200, 'body' => [
        'success'            => true,
        'name'               => $name,
        'slug'               => (string)$own['slug'],
        'description'        => $desc,
        'description_format' => $fmt,
        'visibility'         => $vis,
        'excerpt'            => listDescExcerpt($desc, $fmt, $cfg),
        'chars'              => $desc === '' ? 0 : listDescVisible($desc, $fmt),
        'max'                => listsDescMax($cfg),
        'base'               => $said,
        'message'            => __('api.common.saved'),
        'note'               => richtextLostNote($lost),
    ]];
}

function listEditChangesWords(array $own, array $input, bool $withName = true): bool
{
    if ($withName && isset($input['name']) && listNameClean($input['name']) !== (string)$own['name']) return true;
    $wasText = (string)($own['description'] ?? '');
    $wasFmt = listDescFormatOf($own['description_format'] ?? null);
    $raw = $input['description'] ?? ($withName ? null : ($input['value'] ?? null)) ?? $wasText;
    if (!is_string($raw) || strlen($raw) > LIST_DESC_RAW_BYTES || !mb_check_encoding($raw, 'UTF-8')) return true;
    $desc = listDescClean($raw);
    if ($desc !== $wasText) return true;
    $fmtIn = $input['format'] ?? null;
    if ($fmtIn !== null && !is_string($fmtIn)) return true;
    $fmt = $fmtIn === null || $fmtIn === '' ? $wasFmt : $fmtIn;
    return $desc !== '' && $fmt !== $wasFmt;
}

function listNameClean(mixed $raw): string
{
    if (!is_string($raw) || !mb_check_encoding($raw, 'UTF-8')) return '';
    $s = preg_replace('/[\x{0000}-\x{0008}\x{000E}-\x{001F}\x{007F}-\x{0084}\x{0086}-\x{009F}\x{115F}\x{1160}\x{2800}\x{3164}]/u', '', withoutHiddenMarks($raw)) ?? '';
    return trim((string)preg_replace('/\s+/u', ' ', $s));
}

function listNameProblem(string $name): ?string
{
    return $name === '' ? 'name_required' : (mb_strlen($name, 'UTF-8') > LIST_NAME_MAX ? 'name_too_long' : null);
}

function listWordsMark(array $row): string
{
    return md5(json_encode([(string)($row['name'] ?? ''), listDescFormatOf($row['description_format'] ?? null), (string)($row['description'] ?? '')]));
}

function listSlugify(string $name): string
{
    $s = function_exists('transliterator_transliterate')
        ? (string)transliterator_transliterate('Any-Latin; Latin-ASCII', $name)
        : $name;
    $s = strtolower($s);
    $s = preg_replace('/[^a-z0-9]+/', '-', $s) ?? '';
    $s = trim($s, '-');
    $s = mb_substr($s, 0, 60);
    return $s === '' ? 'list' : $s;
}

function listUniqueSlug(PDO $db, int $userId, string $name, int $exceptId = 0): string
{
    $base = listSlugify($name);
    $st = $db->prepare("SELECT 1 FROM user_lists WHERE user_id = ? AND slug = ? AND id <> ? LIMIT 1");
    for ($i = 0; $i < 50; $i++) {
        $try = $i === 0 ? $base : ($base . '-' . ($i + 1));
        $st->execute([$userId, $try, $exceptId]);
        if (!$st->fetchColumn()) return $try;
    }
    return $base . '-' . bin2hex(random_bytes(3));
}

const LIST_VISIBILITIES = ['private', 'friends', 'public'];

function listVisibilityOf($v): string
{
    return is_string($v) && in_array($v, LIST_VISIBILITIES, true) ? $v : 'private';
}

function listVisibilityFromInput($v): ?string
{
    if (is_string($v) && in_array($v, LIST_VISIBILITIES, true)) return $v;
    if ($v === true || $v === 1 || $v === '1' || $v === 'true') return 'public';
    if ($v === false || $v === 0 || $v === '0' || $v === 'false' || $v === '') return 'private';
    return null;
}

function listsFriendsEnabled(array $cfg): bool
{
    return listsPublicEnabled($cfg) && friendsEnabled($cfg);
}

function listsMayPublish(PDO $db, array $cfg, int $userId): bool
{
    return $userId > 0 && listsPublicEnabled($cfg) && userIdHasGrantedPermission($db, $cfg, $userId, 'lists.public');
}

function listsMayShareFriends(PDO $db, array $cfg, int $userId): bool
{
    return $userId > 0 && listsFriendsEnabled($cfg) && userIdHasPermission($db, $cfg, $userId, 'friends.use');
}

function listVisibilityAllowed(PDO $db, array $cfg, int $userId, string $vis): bool
{
    if ($vis === 'public') return listsMayPublish($db, $cfg, $userId);
    if ($vis === 'friends') return listsMayShareFriends($db, $cfg, $userId);
    return $vis === 'private';
}

function listsFriendOf(PDO $db, int $ownerId, int $viewerId): bool
{
    if ($ownerId <= 0 || $viewerId <= 0 || $ownerId === $viewerId) return false;
    return areFriends($db, $ownerId, $viewerId)
        && blockRow($db, $ownerId, $viewerId) === null && blockRow($db, $viewerId, $ownerId) === null;
}

function listsVisibilitiesFor(PDO $db, array $cfg, array $owner, int $viewerId = 0): array
{
    $oid = (int)($owner['id'] ?? 0);
    if ($oid <= 0 || !listsPublicEnabled($cfg) || (int)($owner['lists_public'] ?? 0) !== 1) return [];
    $out = [];
    if (userIdHasGrantedPermission($db, $cfg, $oid, 'lists.public')) $out[] = 'public';
    if ($viewerId > 0 && $viewerId !== $oid && listsMayShareFriends($db, $cfg, $oid) && listsFriendOf($db, $oid, $viewerId)) $out[] = 'friends';
    return $out;
}

function listsVisibleFor(PDO $db, array $cfg, array $owner, int $viewerId = 0): bool
{
    return listsVisibilitiesFor($db, $cfg, $owner, $viewerId) !== [];
}

function listsContext(PDO $db, array $cfg, ?array $viewer): array
{
    $on = listsEnabled($cfg);
    $mayUse = $on && $viewer !== null && userCan($db, $cfg, 'lists.use');
    $uid = $viewer !== null ? (int)$viewer['id'] : 0;
    $grant = $uid > 0 && userIdHasGrantedPermission($db, $cfg, $uid, 'lists.public');
    $friends = $mayUse && listsMayShareFriends($db, $cfg, $uid);
    return [
        'enabled'     => $on,
        'public_ok'   => listsPublicEnabled($cfg),
        'may_use'     => $mayUse,
        'may_publish' => $mayUse && listsPublicEnabled($cfg) && $grant,
        'publish_blocked' => $mayUse && listsPublicEnabled($cfg) && !$grant,
        'may_friends' => $friends,
        'public_why'  => !$mayUse ? '' : (!listsPublicEnabled($cfg) ? 'sharing_off' : ($grant ? '' : 'no_grant')),
        'friends_why' => !$mayUse || $friends ? '' : (!listsPublicEnabled($cfg) ? 'sharing_off'
                         : (!listsFriendsEnabled($cfg) ? 'friends_off' : 'no_friends')),
        'may_view'    => $on && $uid > 0 && userIdHasPermission($db, $cfg, $uid, 'favourites.view_others'),
    ];
}

function listHashKnown(PDO $db, string $hash, bool $canWl = true): array
{
    $hash = strtolower(trim($hash));
    $r = listHashesKnown($db, [$hash], $canWl)[$hash] ?? null;
    return ['known' => $r !== null, 'name' => $r['name'] ?? null, 'source' => $r['source'] ?? null];
}

function listHashesKnown(PDO $db, array $hashes, bool $canWl = true): array
{
    $out = [];
    $hashes = array_values(array_unique(array_filter($hashes, static fn($h): bool => preg_match('/^[0-9a-f]{40}$/', (string)$h) === 1)));
    foreach (array_chunk($hashes, 500) as $chunk) {
        $in = implode(',', array_fill(0, count($chunk), '?'));
        try {
            $st = $db->prepare("SELECT info_hash, name FROM index_hashes WHERE info_hash IN ($in)");
            $st->execute($chunk);
            $rows = $st->fetchAll(PDO::FETCH_ASSOC);
            $hidden = indexHiddenRows($db, $GLOBALS['cfg'] ?? [], $rows);
            foreach ($rows as $r) if (!isset($hidden[strtolower((string)$r['info_hash'])])) $out[strtolower((string)$r['info_hash'])] = ['name' => $r['name'] ?: null, 'source' => 'index'];
            if (!$canWl) continue;
            $st = $db->prepare("SELECT info_hash, name FROM whitelist WHERE info_hash IN ($in)");
            $st->execute($chunk);
            foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) $out[strtolower((string)$r['info_hash'])] = ['name' => $r['name'] ?: null, 'source' => 'whitelist'];
        } catch (Throwable $e) {}
    }
    return $out;
}

const LIST_PASTE_MAX = 200;

function listAdd(PDO $db, array $cfg, int $uid, int $listId, array $pieces, bool $canWl): array
{
    $lines = [];
    foreach (array_slice($pieces, 0, LIST_PASTE_MAX) as $piece) {
        $p = parseMagnetOrHash((string)$piece);
        if ($p['hash'] !== null && isset($lines[$p['hash']])) continue;
        $lines[$p['hash'] ?? 'x' . count($lines)] = ['text' => mb_substr((string)$piece, 0, 80), 'hash' => $p['hash'], 'name' => $p['name'], 'state' => $p['hash'] === null ? 'invalid' : 'added'];
    }
    $known = listHashesKnown($db, array_filter(array_column($lines, 'hash')), $canWl);
    foreach ($lines as $hash => &$l) {
        if ($l['hash'] === null) continue;
        if (isHashBlocked($db, $cfg, (string)$hash)) $l['state'] = 'blocked';
        elseif (!isset($known[$hash])) $l['state'] = 'unknown';
        $name = mb_substr((string)(($known[$hash]['name'] ?? '') ?: cleanTorrentName((string)$l['name'])), 0, 255);
        $l['name'] = $name !== '' && $l['state'] === 'added' ? $name : null;
    }
    unset($l);
    $max = listsMaxItems($cfg);
    $own = !$db->inTransaction();
    try {
        if ($own) $db->beginTransaction();
        $db->prepare("SELECT id FROM users WHERE id = ? FOR UPDATE")->execute([$uid]);
        $st = $db->prepare("SELECT info_hash FROM user_list_items WHERE list_id = ?");
        $st->execute([$listId]);
        $have = array_flip($st->fetchAll(PDO::FETCH_COLUMN));
        $items = count($have);
        $new = [];
        foreach ($lines as $hash => &$l) {
            if ($l['state'] !== 'added') continue;
            if (isset($have[$hash])) $l['state'] = 'already';
            elseif ($items >= $max) $l['state'] = 'full';
            else { $new[] = [$listId, (string)$hash, $l['name']]; $items++; }
        }
        unset($l);
        foreach (array_chunk(array_reverse($new), 100) as $rows) {
            $db->prepare("INSERT INTO user_list_items (list_id, info_hash, name) VALUES " . implode(', ', array_fill(0, count($rows), '(?, ?, ?)')))->execute(array_merge(...$rows));
        }
        if ($new) $db->prepare("UPDATE user_lists SET updated_at = NOW() WHERE id = ?")->execute([$listId]);
        if ($own) $db->commit();
    } catch (Throwable $e) {
        if ($own && $db->inTransaction()) $db->rollBack();
        throw $e;
    }
    return ['lines' => array_values($lines), 'items' => $items];
}

function listItemCount(PDO $db, int $listId): int
{
    $st = $db->prepare("SELECT COUNT(*) FROM user_list_items WHERE list_id = ?");
    $st->execute([$listId]);
    return (int)$st->fetchColumn();
}

function listSeenCount(PDO $db, array $cfg, int $listId, bool $canWl): int
{
    $st = $db->prepare('SELECT info_hash, name FROM user_list_items WHERE list_id = ? LIMIT ' . listsMaxItems($cfg));
    $st->execute([$listId]);
    return count(listItemsWithMeta($db, $st->fetchAll(PDO::FETCH_ASSOC), $canWl, false));
}

function listItemsWithMeta(PDO $db, array $rows, bool $canWl = true, bool $isOwner = true): array
{
    if (!$rows) return [];
    $names = $fill = [];
    foreach ($rows as $r) $names[strtolower((string)$r['info_hash'])] = $r['name'] ?? null;
    $meta = array_column(favRowsFor($db, array_map('strval', array_keys($names)), $canWl, $isOwner, $names), null, 'info_hash');
    $out = [];
    foreach ($rows as $r) {
        $h = strtolower((string)$r['info_hash']);
        $m = $meta[$h] ?? null;
        if ($m === null) continue;
        if ($isOwner && isset($r['id']) && ($r['name'] ?? '') === '' && ($m['name'] ?? '') !== '') $fill[(int)$r['id']] = (string)$m['name'];
        $out[] = [
            'id'         => isset($r['id']) ? (int)$r['id'] : null,
            'info_hash'  => $h,
            'name'       => $m['name'],
            'total_size' => $m['total_size'],
            'seeders'    => $m['seeders'],
            'leechers'   => $m['leechers'],
            'banned'     => $m['banned'],
            'hidden'     => $m['hidden'],
            'added_at'   => $r['added_at'] ?? null,
            'gone'       => $m['gone'],
        ];
    }
    if ($fill) {
        $st = $db->prepare("UPDATE user_list_items SET name = ? WHERE id = ? AND name IS NULL");
        foreach (array_slice($fill, 0, 200, true) as $id => $name) $st->execute([mb_substr($name, 0, 255), $id]);
    }
    return $out;
}

function listsContainingHash(PDO $db, array $cfg, string $hash, int $limit = 20, int $viewerId = 0): array
{
    try {
        return whoListsPage($db, $cfg, $hash, $viewerId, ['page' => 1, 'per_page' => max(1, min(100, $limit)), 'search' => ''])['rows'];
    } catch (\Throwable $e) { return []; }
}
