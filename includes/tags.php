<?php
require_once __DIR__ . '/tags_forum.php';
require_once __DIR__ . '/tags_cats.php';
require_once __DIR__ . '/tags_admin.php';

const TAG_ORIGIN_MEMBER = 1;
const TAG_ORIGIN_MODERATOR = 2;
const TAG_ORIGIN_FORUM = 4;
const TAGS_LIST_CAP = 10000;

const TAGS_BASE = [
    'extended'         => ['Extended', '#ffd54f', 'extended|extended cut|extended edition|wersja rozszerzona|rozszerzona wersja'],
    'director-s-cut'   => ["Director's Cut", '#ffd54f', "director's cut|directors cut|director cut|wersja reżyserska"],
    'uncut'            => ['Uncut', '#ffd54f', 'uncut|unrated|bez cięć|wersja nieocenzurowana'],
    'remaster'         => ['Remaster', '#ffd54f', 'remaster|remastered|zremasterowana|zremasterowany|4k remaster|restored|odrestaurowana'],
    'imax'             => ['IMAX', '#ffd54f', 'imax'],
    'wersja-kinowa'    => ['Wersja kinowa', '#ffd54f', 'theatrical cut|theatrical|wersja kinowa'],
    'kolekcja'         => ['Kolekcja', '#ffd54f', 'collection|kolekcja|box set|boxset|trylogia|trilogy|quadrilogy|duology|dylogia|tetralogy|tetralogia|pentalogy|pentalogia|hexalogy|heksalogia|saga|pakiet filmów'],
    'komplet-sezonow'  => ['Komplet sezonów', '#ffd54f', 'complete series|all seasons|komplet sezonów|wszystkie sezony|the complete series|kompletny serial|cały serial|sezony 1'],
    '3d'               => ['3D', '#90caf9', '3d|h-sbs|hsbs|half-sbs|half sbs|half-ou|anaglyph|anaglif'],
    'upscale-ai'       => ['Upscale AI', '#90caf9', 'upscale|upscaled|ai upscale|upscaling|ai enhanced|topaz'],
    'czarno-bialy'     => ['Czarno-biały', '#90caf9', 'black and white|black & white|czarno-biały|czarno-biała|b&w'],
    'koloryzacja'      => ['Koloryzacja', '#90caf9', 'colorized|colourized|koloryzowana|koloryzowany|koloryzacja'],
    'lektor-ivo'       => ['Lektor IVO', '#80deea', 'ivo|ivona|lektor ivo|lektor ivona'],
    'lektor-ai'        => ['Lektor AI', '#80deea', 'lektor ai|ai lektor|lektor syntetyczny|lektor maszynowy|syntezator mowy'],
    'dubbing-ai'       => ['Dubbing AI', '#80deea', 'dubbing ai|ai dubbing|dubbing syntetyczny'],
    'lektor-amatorski' => ['Lektor amatorski', '#80deea', 'lektor amatorski|lektor ama|amatorski lektor'],
    'napisy-wtopione'  => ['Napisy wtopione', '#80deea', 'hardsub|hardsubs|hardsubbed|hardcoded subs|hc subs|napisy wtopione|wtopione napisy|wtopione'],
    'napisy-sdh'       => ['Napisy SDH', '#80deea', 'sdh|dla niesłyszących|napisy dla niesłyszących|closed captions'],
    'audiodeskrypcja'  => ['Audiodeskrypcja', '#80deea', 'audiodeskrypcja|audio description|audiodescription'],
    'polska-produkcja' => ['Polska produkcja', '#c5e1a5', 'polska produkcja|produkcja polska|produkcja: polska|kraj: polska|kraj produkcji: polska'],
    'klasyka'          => ['Klasyka', '#c5e1a5', 'klasyka|klasyka kina|classic'],
    'koncert'          => ['Koncert', '#c5e1a5', 'koncert|concert|live at|live in|unplugged|na żywo'],
    'kabaret'          => ['Kabaret', '#c5e1a5', 'kabaret|kabareton'],
    'stand-up'         => ['Stand-up', '#c5e1a5', 'stand-up|standup|stand up comedy'],
    'sport'            => ['Sport', '#c5e1a5', 'ufc|formula 1|formuła 1|wrc|nba|nfl|nhl|mecz|liga mistrzów|champions league|ekstraklasa|premier league|bundesliga|la liga|mma|ksw|boks|boxing|motogp|tour de france|igrzyska|olympics|mundial|world cup'],
    'gra'              => ['Gra', '#b0bec5', 'repack|fitgirl|dodi|elamigos|gog|pc game|gra pc|codex|skidrow|plaza|empress|tenoke|razor1911|flt|goldberg|steamrip'],
    'program'          => ['Program', '#b0bec5', 'software|portable|oprogramowanie|x64|x86|installer|multilingual'],
    'muzyka'           => ['Muzyka', '#b0bec5', 'discography|dyskografia|album|soundtrack|ost|320kbps|320 kbps|mp3 320|vinyl|winyl|24bit|24-bit|hi-res|lossless'],
    'audiobook'        => ['Audiobook', '#b0bec5', 'audiobook|audiobooki|słuchowisko|czyta|czytają|m4b'],
    'e-book'           => ['E-book', '#b0bec5', 'ebook|e-book|epub|mobi|azw3|azw|fb2|ebooki|e-booki'],
    'netflix'          => ['Netflix', '#ef9a9a', 'netflix|nf'],
    'amazon-prime'     => ['Amazon Prime', '#ffcc80', 'amazon prime|prime video|amazon|amzn'],
    'disney'           => ['Disney+', '#90caf9', 'disney+|disney plus|dsnp'],
    'hbo-max'          => ['HBO Max', '#b39ddb', 'hbo max|hbomax|hmax|hbo'],
    'apple-tv'         => ['Apple TV+', '#cfd8dc', 'apple tv+|apple tv plus|apple tv|atvp'],
    'skyshowtime'      => ['SkyShowtime', '#80cbc4', 'skyshowtime|skst'],
    'canal'            => ['Canal+', '#b0bec5', 'canal+|canal plus|cnlp'],
];

function tagsEnabled(array $cfg): bool
{
    return ($cfg['tags_enabled'] ?? '1') === '1';
}

function tagsLimit(array $cfg, string $key, int $default, int $min, int $max): int
{
    $v = (int)($cfg[$key] ?? $default);
    return max($min, min($max, $v));
}

function tagsSlug(string $name): string
{
    return trim(substr(factsLatin(strtr($name, ['+' => ' plus ', '#' => ' sharp '])), 0, 64), '-');
}

function tagsNameSaid(string $slug, string $name): string
{
    return (TAGS_BASE[$slug][0] ?? null) === $name ? __('tags.base_' . str_replace('-', '_', $slug)) : $name;
}

function tagsNamed(PDO $db, string $name, string $table = 'tags'): ?array
{
    $slug = tagsSlug($name);
    if ($table === 'tags') {
        foreach (TAGS_BASE as $base => [$own]) {
            if (tagsSlug(langFor('en', 'tags.base_' . str_replace('-', '_', $base))) !== $slug) continue;
            $row = tagsRow($db, 'x:' . $base);
            if ($row && $row['name'] === $own) return $row;
        }
    }
    $st = $db->prepare("SELECT * FROM `$table` WHERE name = ? OR slug IN (?, ?) OR name LIKE '%+%' OR name LIKE '%#%' ORDER BY id");
    $st->execute([$name, $slug, factsGenreSlug($name)]);
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) if (tagsSlug((string)$r['name']) === $slug) return $r;
    return null;
}

function tagsFreeSlug(PDO $db, string $slug, string $table = 'tags'): string
{
    $st = $db->prepare("SELECT 1 FROM `$table` WHERE slug = ?");
    for ($n = 2, $try = $slug; ; $n++) {
        $st->execute([$try]);
        if (!$st->fetchColumn()) return $try;
        $try = substr($slug, 0, 60) . '-' . $n;
    }
}

function tagsName(string $name, int $max): ?string
{
    $n = trim((string)preg_replace('/\s+/u', ' ', withoutHiddenMarks((string)preg_replace('/[\x{0000}-\x{001F}\x{007F}<>]/u', '', $name))));
    if (mb_strlen($n) > $max || !preg_match('/[\p{L}\p{N}]/u', $n) || tagsSlug($n) === '') return null;
    return $n;
}

function tagsColor(?string $c): ?string
{
    $c = strtolower(trim((string)$c));
    if (preg_match('/^#([0-9a-f])([0-9a-f])([0-9a-f])$/', $c, $m)) return '#' . $m[1] . $m[1] . $m[2] . $m[2] . $m[3] . $m[3];
    return preg_match('/^#[0-9a-f]{6}$/', $c) ? $c : null;
}

function tagsHashKnown(PDO $db, string $hash): bool
{
    if (!preg_match('/^[0-9a-f]{40}$/', $hash)) return false;
    $st = $db->prepare("SELECT 1 FROM whitelist WHERE info_hash = ? AND banned = 0 UNION ALL SELECT 1 FROM index_hashes WHERE info_hash = ? LIMIT 1");
    $st->execute([$hash, $hash]);
    return (bool)$st->fetchColumn();
}

function tagsMessage(array $r): string
{
    $code = (string)($r['error'] ?? '');
    $known = ['name', 'rejected', 'similar', 'limit', 'unavailable', 'unknown', 'blocked', 'too_many', 'forbidden', 'not_found', 'target', 'fav_limit',
              'cat_exists', 'cat_limit', 'cat_gone', 'grp_exists', 'grp_limit', 'sugg_limit', 'sugg_gone'];
    return __('api.tags.' . (in_array($code, $known, true) ? $code : 'invalid'), ['max' => $r['max'] ?? 40, 'n' => $r['n'] ?? 0, 'name' => $r['name'] ?? '']);
}

function tagsIsExplicit(string $id): bool
{
    return preg_match('/^x:[a-z0-9-]{1,64}$/', $id) === 1;
}

function tagsAutoMatch(string $name): ?string
{
    $n = mb_strtolower(trim($name));
    $slug = tagsSlug($name);
    foreach (array_merge(array_keys(FACTS_LABELS), FACTS_WORDS) as $id) {
        $label = factsTagLabel($id);
        if (mb_strtolower($label) === $n || tagsSlug($label) === $slug || str_replace('_', '-', substr($id, 2)) === $slug) return $id;
    }
    return null;
}

const TAGS_COLOR_SQL = "COALESCE(t.color, (SELECT tc.color FROM tag_categories tc WHERE tc.id = t.category_id AND tc.status = 'approved'))";

function tagsChip(array $t): array
{
    return array_filter(['id' => 'x:' . $t['slug'], 'g' => 'x', 'l' => tagsNameSaid((string)$t['slug'], (string)$t['name']), 'c' => (string)($t['shown'] ?? ''), 'd' => (string)($t['description'] ?? '')], fn($v) => $v !== '');
}

function tagsRows(PDO $db, array $ids): array
{
    $ids = array_values(array_unique(array_filter(array_map('strval', $ids), 'tagsIsExplicit')));
    $out = [];
    foreach (schemaReady($db) ? array_chunk($ids, 500) : [] as $part) {
        $st = $db->prepare("SELECT t.*, " . TAGS_COLOR_SQL . " AS shown FROM tags t WHERE t.slug IN (" . implode(',', array_fill(0, count($part), '?')) . ")");
        $st->execute(array_map(fn($id) => substr($id, 2), $part));
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) $out['x:' . $r['slug']] = $r;
    }
    return $out;
}

function tagsRow(PDO $db, string $id): ?array { return tagsRows($db, [$id])[$id] ?? null; }

function tagsCreate(PDO $db, array $cfg, string $name, ?int $userId, bool $trusted, string $origin = 'member', bool $new = false): array
{
    if (!schemaReady($db)) return ['ok' => false, 'error' => 'unavailable'];
    $max = tagsLimit($cfg, 'tags_name_max', 32, 2, 40);
    $clean = tagsName($name, $max);
    if ($clean === null) return ['ok' => false, 'error' => 'name', 'max' => $max];
    $auto = tagsAutoMatch($clean);
    if ($auto !== null) return ['ok' => true, 'id' => $auto, 'auto' => true, 'status' => 'approved'];
    $existing = tagsNamed($db, $clean);
    if ($existing) {
        if ($existing['status'] === 'rejected') return ['ok' => false, 'error' => 'rejected', 'name' => tagsNameSaid((string)$existing['slug'], (string)$existing['name'])];
        return ['ok' => true, 'id' => 'x:' . $existing['slug'], 'status' => (string)$existing['status']];
    }
    $slug = tagsSlug($clean);
    $near = tagsRow($db, 'x:' . $slug);
    if ($near && !$new && $near['status'] === 'approved' && (int)$near['hidden'] === 0) {
        return ['ok' => false, 'error' => 'similar', 'name' => tagsNameSaid((string)$near['slug'], (string)$near['name']), 'similar' => tagsChip($near)];
    }
    $slug = tagsFreeSlug($db, $slug);
    if (!$trusted && $userId !== null) {
        $st = $db->prepare("SELECT COUNT(*) FROM tags WHERE created_by = ? AND created_at >= NOW() - INTERVAL 1 DAY");
        $st->execute([$userId]);
        if ((int)$st->fetchColumn() >= tagsLimit($cfg, 'tags_create_per_day', 20, 0, 500)) return ['ok' => false, 'error' => 'limit'];
    }
    $status = $trusted || ($cfg['tags_review'] ?? 'approve') === 'open' ? 'approved' : 'pending';
    $db->prepare("INSERT IGNORE INTO tags (slug, name, status, origin, created_by, created_at) VALUES (?, ?, ?, ?, ?, NOW())")
       ->execute([$slug, $clean, $status, in_array($origin, ['member', 'moderator', 'forum'], true) ? $origin : 'member', $userId]);
    $row = tagsRow($db, 'x:' . $slug);
    return $row ? ['ok' => true, 'id' => 'x:' . $slug, 'status' => (string)$row['status'], 'created' => true] : ['ok' => false, 'error' => 'unavailable'];
}

function tagsBlocked(PDO $db, array $hashes): array
{
    $hashes = array_values(array_unique(array_filter(array_map('strtolower', $hashes), fn($h) => preg_match('/^[0-9a-f]{40}$/', $h) === 1)));
    if (!$hashes || !schemaReady($db)) return [];
    $out = [];
    foreach (array_chunk($hashes, 1000) as $chunk) {
        $in = implode(',', array_fill(0, count($chunk), '?'));
        $st = $db->prepare("SELECT info_hash, tag FROM hash_tag_blocks WHERE info_hash IN ($in)");
        $st->execute($chunk);
        foreach ($st->fetchAll(PDO::FETCH_NUM) as [$h, $t]) $out[strtolower((string)$h)][] = (string)$t;
    }
    return $out;
}

function tagsAttach(PDO $db, array $cfg, string $hash, string $id, ?int $userId, int $origin, bool $moderate, bool $pending = false): array
{
    $hash = strtolower($hash);
    if (!preg_match('/^[0-9a-f]{40}$/', $hash) || !schemaReady($db)) return ['ok' => false, 'error' => 'invalid'];
    if (!factsTagValid($id) || str_starts_with($id, 'g:')) return ['ok' => false, 'error' => 'invalid'];
    if (tagsIsExplicit($id)) {
        $row = tagsRow($db, $id);
        if (!$row || $row['status'] === 'rejected' || (int)$row['hidden'] === 1) return ['ok' => false, 'error' => 'unknown'];
    }
    $blocked = in_array($id, tagsBlocked($db, [$hash])[$hash] ?? [], true);
    if ($blocked && !$moderate) return ['ok' => false, 'error' => 'blocked'];
    if ($blocked) tagsUnblock($db, $hash, $id);
    $st = $db->prepare("SELECT COUNT(*) FROM hash_tags WHERE info_hash = ?");
    $st->execute([$hash]);
    $have = $db->prepare("SELECT 1 FROM hash_tags WHERE info_hash = ? AND tag = ?");
    $have->execute([$hash, $id]);
    if (!$have->fetchColumn() && (int)$st->fetchColumn() >= tagsLimit($cfg, 'tags_max_per_torrent', 40, 1, 100)) return ['ok' => false, 'error' => 'too_many'];
    $db->prepare("INSERT INTO hash_tags (info_hash, tag, origin, added_by, created_at, pending) VALUES (?, ?, ?, ?, NOW(), ?)
                  ON DUPLICATE KEY UPDATE origin = origin | VALUES(origin), added_by = COALESCE(added_by, VALUES(added_by)), pending = LEAST(pending, VALUES(pending))")
       ->execute([$hash, $id, $origin, $userId, $pending ? 1 : 0]);
    $st = $db->prepare("SELECT pending FROM hash_tags WHERE info_hash = ? AND tag = ?");
    $st->execute([$hash, $id]);
    return ['ok' => true, 'unblocked' => $blocked, 'pending' => (int)$st->fetchColumn() === 1];
}

function tagsUnblock(PDO $db, string $hash, string $id): void
{
    $db->prepare("DELETE FROM hash_tag_blocks WHERE info_hash = ? AND tag = ?")->execute([strtolower($hash), $id]);
    factsRefresh($db, $hash);
}

function tagsDetach(PDO $db, string $hash, string $id, ?int $userId, bool $moderate): array
{
    $hash = strtolower($hash);
    if (!preg_match('/^[0-9a-f]{40}$/', $hash) || !schemaReady($db)) return ['ok' => false, 'error' => 'invalid'];
    $st = $db->prepare("SELECT origin, added_by FROM hash_tags WHERE info_hash = ? AND tag = ?");
    $st->execute([$hash, $id]);
    $row = $st->fetch(PDO::FETCH_ASSOC);
    if ($row) {
        $mine = $userId !== null && (int)$row['added_by'] === $userId;
        if (!$moderate && !$mine) return ['ok' => false, 'error' => 'forbidden'];
        if (!$moderate && (int)$row['origin'] !== TAG_ORIGIN_MEMBER) {
            $db->prepare("UPDATE hash_tags SET origin = origin & ~" . TAG_ORIGIN_MEMBER . ", added_by = NULL WHERE info_hash = ? AND tag = ?")->execute([$hash, $id]);
            return ['ok' => true, 'removed' => 'kept'];
        }
        $db->prepare("DELETE FROM hash_tags WHERE info_hash = ? AND tag = ?")->execute([$hash, $id]);
        if (((int)$row['origin'] & TAG_ORIGIN_FORUM) && $moderate) {
            $db->prepare("INSERT IGNORE INTO hash_tag_blocks (info_hash, tag, blocked_by, created_at) VALUES (?, ?, ?, NOW())")->execute([$hash, $id, $userId]);
        }
        return ['ok' => true, 'removed' => 'explicit', 'others' => !$mine];
    }
    if (tagsIsExplicit($id) || !factsTagValid($id)) return ['ok' => false, 'error' => 'not_found'];
    if (!$moderate) return ['ok' => false, 'error' => 'forbidden'];
    $db->prepare("INSERT IGNORE INTO hash_tag_blocks (info_hash, tag, blocked_by, created_at) VALUES (?, ?, ?, NOW())")->execute([$hash, $id, $userId]);
    factsRefresh($db, $hash);
    return ['ok' => true, 'removed' => 'blocked'];
}

function tagsPrune(PDO $db, array $cfg, ?string $id = null): int
{
    if (($cfg['tags_prune_unused'] ?? '1') !== '1' || !schemaReady($db)) return 0;
    if ($id !== null && !tagsIsExplicit($id)) return 0;
    $base = array_keys(TAGS_BASE);
    $where = ["t.status IN ('approved','pending')", 't.hidden = 0', "t.slug NOT IN (" . implode(',', array_fill(0, count($base), '?')) . ")",
              "NOT EXISTS (SELECT 1 FROM hash_tags h WHERE h.tag = CONCAT('x:', t.slug))",
              "NOT EXISTS (SELECT 1 FROM tag_forum_map m WHERE m.target = CONCAT('x:', t.slug))", 't.category_id IS NULL'];
    $args = $base;
    if ($id !== null) {
        $where[] = 't.slug = ?';
        $args[] = substr($id, 2);
    } else {
        $where[] = 't.created_at < NOW() - INTERVAL 10 MINUTE';
    }
    $st = $db->prepare("SELECT t.id, t.slug FROM tags t WHERE " . implode(' AND ', $where) . " LIMIT 500");
    $st->execute($args);
    $rows = $st->fetchAll(PDO::FETCH_ASSOC);
    if (!$rows) return 0;
    $ids = array_map('intval', array_column($rows, 'id'));
    $slugs = array_map('strval', array_column($rows, 'slug'));
    $tagIds = array_map(fn($s) => 'x:' . $s, $slugs);
    $q = implode(',', array_fill(0, count($ids), '?'));
    $db->prepare("DELETE FROM tag_favourites WHERE tag IN ($q)")->execute($tagIds);
    $db->prepare("DELETE FROM hash_tag_blocks WHERE tag IN ($q)")->execute($tagIds);
    $db->prepare("DELETE FROM tag_cat_suggestions WHERE tag_slug IN ($q) AND status = 'open'")->execute($slugs);
    $db->prepare("DELETE FROM tags WHERE id IN ($q)")->execute($ids);
    return count($ids);
}

const TAGS_HERE_SQL = 'pending = 0 AND (EXISTS (SELECT 1 FROM index_hashes h WHERE h.info_hash = hash_tags.info_hash)
                                    OR EXISTS (SELECT 1 FROM whitelist w WHERE w.info_hash = hash_tags.info_hash))';

function tagsCount(PDO $db, string $id): void
{
    if (!tagsIsExplicit($id) || !schemaReady($db)) return;
    $db->prepare("UPDATE tags SET uses = (SELECT COUNT(*) FROM hash_tags WHERE tag = ? AND " . TAGS_HERE_SQL . ") WHERE slug = ?")->execute([$id, substr($id, 2)]);
}

function tagsForHashes(PDO $db, array $hashes, ?int $viewerId, bool $moderate): array
{
    $hashes = array_values(array_unique(array_filter(array_map('strtolower', array_map('strval', $hashes)), fn($h) => preg_match('/^[0-9a-f]{40}$/', $h) === 1)));
    if (!$hashes || !schemaReady($db)) return [];
    $out = [];
    $genres = null;
    foreach (array_chunk($hashes, 500) as $chunk) {
        $in = implode(',', array_fill(0, count($chunk), '?'));
        $st = $db->prepare("SELECT ht.info_hash, ht.tag, ht.origin, ht.added_by, ht.pending, t.slug, t.name, " . TAGS_COLOR_SQL . " AS shown, t.description, t.status, t.hidden
                              FROM hash_tags ht LEFT JOIN tags t ON ht.tag LIKE 'x:%' AND t.slug = SUBSTRING(ht.tag, 3)
                             WHERE ht.info_hash IN ($in) ORDER BY ht.created_at, ht.tag");
        $st->execute($chunk);
        foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
            $id = (string)$r['tag'];
            $mine = $viewerId !== null && (int)$r['added_by'] === $viewerId;
            if ((int)$r['pending'] === 1 && !$mine && !$moderate) continue;
            if (tagsIsExplicit($id)) {
                if ($r['status'] === null || $r['status'] === 'rejected' || (int)$r['hidden'] === 1) continue;
                if ($r['status'] === 'pending' && !$mine && !$moderate) continue;
                $chip = tagsChip($r);
                if ($r['status'] === 'pending') $chip['p'] = 1;
            } elseif (factsTagValid($id)) {
                $chip = ['id' => $id, 'g' => substr($id, 0, 1), 'l' => str_starts_with($id, 'g:') ? tagsGenreLabel($id, $genres ??= tagsGenreLabels($db)) : factsTagLabel($id)];
            } else {
                continue;
            }
            if ($mine && (int)$r['origin'] === TAG_ORIGIN_MEMBER) $chip['m'] = 1;
            if ((int)$r['pending'] === 1) $chip['p'] = 1;
            $out[strtolower((string)$r['info_hash'])]['add'][] = $chip;
        }
    }
    foreach (tagsBlocked($db, $hashes) as $h => $ids) $out[$h]['blocks'] = $ids;
    return $out;
}

function tagsMergeChips(?array $facts, ?array $extra, array $cfg): ?array
{
    if (!$extra) return $facts;
    $blocks = array_flip($extra['blocks'] ?? []);
    $tags = [];
    $seen = [];
    foreach ($facts['tags'] ?? [] as $t) {
        if (isset($blocks[$t['id']]) || isset($seen[$t['id']])) continue;
        $seen[$t['id']] = true;
        $tags[] = $t;
    }
    foreach ($extra['add'] ?? [] as $t) {
        if (isset($seen[$t['id']])) {
            if (!empty($t['m'])) foreach ($tags as &$x) if ($x['id'] === $t['id']) $x['m'] = 1;
            unset($x);
            continue;
        }
        $seen[$t['id']] = true;
        $tags[] = $t;
    }
    if (!$tags && $facts === null) return null;
    $out = $facts ?? ['max' => factsChipsMax($cfg)];
    $out['tags'] = $tags;
    return $out;
}

function tagsFilterExplicit(PDO $db, array $ids, int $cap = TAGS_LIST_CAP): ?array
{
    if (!schemaReady($db)) return null;
    $ok = [];
    $rows = tagsRows($db, $ids);
    foreach ($ids as $id) {
        if (tagsIsExplicit($id)) {
            $row = $rows[$id] ?? null;
            if ($row && $row['status'] === 'approved' && (int)$row['hidden'] === 0) $ok[] = $id;
        } elseif (factsTagValid($id)) {
            $ok[] = $id;
        }
    }
    if (!$ok) return ['hashes' => []];
    $in = implode(',', array_fill(0, count($ok), '?'));
    $st = $db->prepare("SELECT DISTINCT info_hash FROM hash_tags WHERE tag IN ($in) AND pending = 0 LIMIT " . ($cap + 1));
    $st->execute($ok);
    $hashes = array_map('strtolower', $st->fetchAll(PDO::FETCH_COLUMN));
    if (count($hashes) <= $cap) return ['hashes' => $hashes];
    return ['tpl' => "(SELECT 1 FROM hash_tags ht WHERE ht.info_hash = {T}.info_hash AND ht.tag IN ($in) AND ht.pending = 0 LIMIT 1) IS NOT NULL", 'args' => $ok];
}

function tagsSearch(PDO $db, array $cfg, string $q, int $limit = 12): array
{
    $q = mb_strtolower(trim($q));
    if ($q === '') return [];
    $out = [];
    foreach (factsCatalog($cfg) as $c) {
        if ($c['g'] === 'x' || $c['g'] === 't') continue;
        if (str_contains(mb_strtolower($c['l']), $q) || str_contains((string)($c['a'] ?? ''), $q)) $out[] = ['id' => $c['id'], 'g' => $c['g'], 'l' => $c['l']];
        if (count($out) >= $limit) return $out;
    }
    if (!schemaReady($db)) return $out;
    $like = '%' . likeEscape($q) . '%';
    $limit = max(1, (int)$limit);
    $st = $db->prepare("SELECT t.slug, t.name, t.description, " . TAGS_COLOR_SQL . " AS shown FROM tags t
                         WHERE t.status = 'approved' AND t.hidden = 0 AND (t.name LIKE ? OR t.slug LIKE ?) ORDER BY t.uses DESC, t.name LIMIT $limit");
    $st->execute([$like, $like]);
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $out[] = tagsChip($r);
        if (count($out) >= $limit) break;
    }
    foreach (TAGS_BASE as $slug => [, , $aliases]) {
        if (count($out) >= $limit) break;
        if (!str_contains(mb_strtolower($aliases . '|' . __('tags.base_' . str_replace('-', '_', $slug))), $q) || in_array('x:' . $slug, array_column($out, 'id'), true)) continue;
        $row = tagsRow($db, 'x:' . $slug);
        if (!$row || $row['status'] !== 'approved' || (int)$row['hidden'] === 1) continue;
        $out[] = tagsChip($row);
    }
    return $out;
}

function tagsHashChips(PDO $db, array $cfg, string $hash, ?int $viewerId, bool $moderate, bool $signedIn, bool $canContent, string $place = 'info'): ?array
{
    $hash = strtolower($hash);
    $desc = $canContent ? (factsChipsFor($db, [$hash], $signedIn)[$hash] ?? null) : null;
    $st = $db->prepare("SELECT name FROM index_catalog WHERE info_hash = ? UNION ALL SELECT name FROM whitelist WHERE info_hash = ? UNION ALL SELECT name FROM index_hashes WHERE info_hash = ? LIMIT 1");
    $st->execute([$hash, $hash, $hash]);
    $name = (string)($st->fetchColumn() ?: '');
    if (!factsChipsOn($cfg, $place)) return null;
    return tagsMergeChips(factsRowChips($desc, $name, $cfg, $place), tagsForHashes($db, [$hash], $viewerId, $moderate)[$hash] ?? null, $cfg);
}

function tagsUsesTick(PDO $db): void
{
    if (!schemaReady($db)) return;
    $db->exec("DELETE hf FROM hash_forum_tags hf LEFT JOIN whitelist w ON w.info_hash = hf.info_hash LEFT JOIN api_clients c ON c.id = hf.client_id
               WHERE w.info_hash IS NULL OR c.id IS NULL");
    $db->exec("DELETE m FROM tag_forum_map m LEFT JOIN api_clients c ON c.id = m.client_id WHERE c.id IS NULL");
    $db->exec("DELETE ht FROM hash_tags ht LEFT JOIN index_hashes h ON h.info_hash = ht.info_hash LEFT JOIN whitelist w ON w.info_hash = ht.info_hash
               WHERE h.info_hash IS NULL AND w.info_hash IS NULL AND ht.origin = " . TAG_ORIGIN_FORUM);
    $db->exec("UPDATE tags t LEFT JOIN (SELECT SUBSTRING(tag, 3) AS slug, COUNT(*) AS n FROM hash_tags WHERE tag LIKE 'x:%' AND " . TAGS_HERE_SQL . " GROUP BY tag) c ON c.slug = t.slug
               SET t.uses = COALESCE(c.n, 0)");
    $db->exec("DELETE FROM hash_tag_log WHERE created_at < NOW() - INTERVAL 90 DAY");
    tagsPrune($db, $GLOBALS['cfg'] ?? []);
}

function tagsLog(PDO $db, string $hash, string $tag, string $action, ?int $userId): void
{
    if (!schemaReady($db) || !in_array($action, ['add', 'remove', 'approve', 'reject', 'block'], true)) return;
    $db->prepare("INSERT INTO hash_tag_log (info_hash, tag, action, user_id, created_at) VALUES (?, ?, ?, ?, NOW())")
       ->execute([strtolower($hash), $tag, $action, $userId]);
}

function tagsSeedBase(PDO $db): int
{
    $st = $db->prepare("INSERT IGNORE INTO tags (slug, name, color, status, origin, created_by, created_at) VALUES (?, ?, ?, 'approved', 'moderator', NULL, NOW())");
    $n = 0;
    foreach (TAGS_BASE as $slug => [$name, $color]) {
        $st->execute([$slug, $name, $color]);
        $n += $st->rowCount();
    }
    return $n;
}

function tagsNorm(string $s): string
{
    $s = strtr(mb_strtolower($s), ['ą' => 'a', 'ć' => 'c', 'ę' => 'e', 'ł' => 'l', 'ń' => 'n', 'ó' => 'o', 'ś' => 's', 'ź' => 'z', 'ż' => 'z', "'" => '', '’' => '', '`' => '']);
    return ' ' . trim((string)preg_replace('/[^a-z0-9&+]+/', ' ', $s)) . ' ';
}

function tagsSuggest(PDO $db, string $hash, string $name, string $text, array $have, int $limit = 8): array
{
    if (!schemaReady($db)) return [];
    $inName = tagsNorm($name);
    $inText = $text !== '' ? tagsNorm(mb_substr($text, 0, 20000)) : '';
    $skip = array_flip(array_merge($have, tagsBlocked($db, [$hash])[strtolower($hash)] ?? []));
    $first = [];
    $later = [];
    $all = $db->query("SELECT t.slug, t.name, t.description, " . TAGS_COLOR_SQL . " AS shown FROM tags t WHERE t.status = 'approved' AND t.hidden = 0 ORDER BY t.uses DESC, t.name LIMIT 2000");
    foreach ($all->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $id = 'x:' . $r['slug'];
        if (isset($skip[$id])) continue;
        foreach (explode('|', (TAGS_BASE[$r['slug']][2] ?? '') . '|' . $r['name']) as $w) {
            $needle = tagsNorm($w);
            $len = strlen(trim($needle));
            if ($len < 2) continue;
            $at = str_contains($inName, $needle) ? 1 : ($len >= 3 && $inText !== '' && str_contains($inText, $needle) ? 2 : 0);
            if ($at === 0) continue;
            $chip = tagsChip($r) + ['w' => trim($w)];
            if ($at === 1) $first[] = $chip;
            else $later[] = $chip;
            break;
        }
    }
    return array_slice(array_merge($first, $later), 0, $limit);
}

const TAGS_FAV_MAX = 200;

function tagsFavList(PDO $db, int $userId): array
{
    if (!schemaReady($db)) return [];
    $st = $db->prepare("SELECT tag FROM tag_favourites WHERE user_id = ? ORDER BY created_at, tag LIMIT " . TAGS_FAV_MAX);
    $st->execute([$userId]);
    return array_map('strval', $st->fetchAll(PDO::FETCH_COLUMN));
}

function tagsFavChips(PDO $db, array $ids): array
{
    $genres = null;
    $out = [];
    $rows = tagsRows($db, $ids);
    foreach ($ids as $id) {
        if (tagsIsExplicit($id)) {
            $row = $rows[$id] ?? null;
            if (!$row || $row['status'] !== 'approved' || (int)$row['hidden'] === 1) continue;
            $chip = tagsChip($row);
        } elseif (factsTagValid($id)) {
            $chip = ['id' => $id, 'g' => substr($id, 0, 1), 'l' => str_starts_with($id, 'g:') ? tagsGenreLabel($id, $genres ??= tagsGenreLabels($db)) : factsTagLabel($id)];
        } else {
            continue;
        }
        $out[] = $chip;
    }
    return $out;
}

function tagsFavSet(PDO $db, int $userId, string $id, bool $on): array
{
    if (!schemaReady($db)) return ['ok' => false, 'error' => 'unavailable'];
    if (!factsTagValid($id) || !tagsFavChips($db, [$id])) return ['ok' => false, 'error' => 'unknown'];
    if (!$on) {
        $db->prepare("DELETE FROM tag_favourites WHERE user_id = ? AND tag = ?")->execute([$userId, $id]);
        return ['ok' => true, 'on' => false];
    }
    $st = $db->prepare("SELECT COUNT(*) FROM tag_favourites WHERE user_id = ?");
    $st->execute([$userId]);
    if ((int)$st->fetchColumn() >= TAGS_FAV_MAX) return ['ok' => false, 'error' => 'fav_limit'];
    $db->prepare("INSERT IGNORE INTO tag_favourites (user_id, tag, created_at) VALUES (?, ?, NOW())")->execute([$userId, $id]);
    return ['ok' => true, 'on' => true];
}

function tagsPopularMax(array $cfg): int
{
    return tagsLimit($cfg, 'tags_popular_max', 100, 0, 500);
}
