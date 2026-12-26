<?php

function tagsCatalog(PDO $db, int $limit = 300): array
{
    if (!schemaReady($db)) return [];
    $limit = max(1, (int)$limit);
    $st = $db->query("SELECT t.slug, t.name, " . TAGS_COLOR_SQL . " AS shown, t.description, t.uses, t.origin, c.slug AS k, c.name AS kn, c.grp AS kg, c.sort AS ko, c.origin AS kor,
                             gg.slug AS p, gg.name AS pn, gg.sort AS po, gg.pinned AS pp
                        FROM tags t LEFT JOIN tag_categories c ON c.id = t.category_id AND c.status = 'approved' LEFT JOIN tag_cat_groups gg ON gg.id = c.group_id
                       WHERE t.status = 'approved' AND t.hidden = 0 AND t.uses > 0 ORDER BY t.uses DESC, t.name LIMIT $limit");
    $out = [];
    foreach ($st->fetchAll(PDO::FETCH_ASSOC) as $r) {
        $c = tagsChip($r) + ['a' => str_replace('-', ' ', (string)$r['slug']), 'n' => (int)$r['uses']];
        if (!empty($r['k'])) {
            $c['k'] = (string)$r['k'];
            $c['kl'] = tagsCatLabel(['slug' => $r['k'], 'name' => $r['kn'], 'grp' => $r['kg'], 'origin' => $r['kor']]);
            $c['ko'] = (int)$r['ko'];
            if (!empty($r['kg'])) $c['kg'] = (string)$r['kg'];
            if (!empty($r['p'])) {
                $c['p'] = (string)$r['p'];
                $c['pl'] = (string)$r['pn'];
                $c['po'] = (int)$r['po'];
                $c['pp'] = (int)$r['pp'];
            }
        } elseif ($r['origin'] === 'forum') {
            $c['k'] = '~forum';
            $c['kl'] = __('tags.cat_forum');
            $c['ko'] = 100000;
        }
        $out[] = $c;
    }
    return $out;
}

const TAGS_CAT_SYSTEM = ['q' => 'resolution', 'v' => 'video', 'h' => 'hdr', 'a' => 'audio', 's' => 'source', 'l' => 'language', 'g' => 'genre'];

const TAGS_CAT_START = [
    'release'  => ['extended', 'director-s-cut', 'uncut', 'remaster', 'imax', 'wersja-kinowa', 'kolekcja', 'komplet-sezonow'],
    'picture'  => ['3d', 'upscale-ai', 'czarno-bialy', 'koloryzacja'],
    'kind'     => ['gra', 'program', 'muzyka', 'audiobook', 'e-book'],
    'platform' => ['netflix', 'amazon-prime', 'disney', 'hbo-max', 'apple-tv', 'skyshowtime', 'canal'],
    'other'    => ['polska-produkcja', 'klasyka', 'koncert', 'kabaret', 'stand-up', 'sport'],
    'language' => ['lektor-ivo', 'lektor-ai', 'dubbing-ai', 'lektor-amatorski', 'napisy-wtopione', 'napisy-sdh', 'audiodeskrypcja'],
];

const TAGS_CAT_MAX = 60;
const TAGS_GROUP_MAX = 20;
const TAGS_SUGGEST_PER_DAY = 30;

function tagsGroupList(PDO $db): array
{
    if (!schemaReady($db)) return [];
    $rows = $db->query("SELECT g.id, g.slug, g.name, g.sort, g.pinned, (SELECT COUNT(*) FROM tag_categories c WHERE c.group_id = g.id) AS n
                          FROM tag_cat_groups g ORDER BY g.sort, g.id")->fetchAll(PDO::FETCH_ASSOC);
    foreach ($rows as &$r) {
        $r['id'] = (int)$r['id'];
        $r['sort'] = (int)$r['sort'];
        $r['pinned'] = (int)$r['pinned'];
        $r['n'] = (int)$r['n'];
    }
    unset($r);
    return $rows;
}

function tagsGroupAction(PDO $db, string $op, array $in): array
{
    if (!schemaReady($db)) return ['ok' => false, 'error' => 'unavailable'];
    if ($op === 'grp_add') {
        $name = tagsName((string)($in['name'] ?? ''), 40);
        if ($name === null) return ['ok' => false, 'error' => 'name'];
        if (tagsNamed($db, $name, 'tag_cat_groups')) return ['ok' => false, 'error' => 'grp_exists'];
        if ((int)$db->query("SELECT COUNT(*) FROM tag_cat_groups")->fetchColumn() >= TAGS_GROUP_MAX) return ['ok' => false, 'error' => 'grp_limit', 'n' => TAGS_GROUP_MAX];
        $slug = tagsFreeSlug($db, tagsSlug($name), 'tag_cat_groups');
        $sort = (int)$db->query("SELECT COALESCE(MAX(sort), 0) FROM tag_cat_groups")->fetchColumn() + 10;
        $db->prepare("INSERT INTO tag_cat_groups (slug, name, sort, pinned, created_at) VALUES (?, ?, ?, ?, NOW())")
           ->execute([$slug, $name, $sort, !empty($in['pinned']) ? 1 : 0]);
        return ['ok' => true, 'n' => 1, 'id' => (int)$db->lastInsertId()];
    }
    if ($op === 'cat_group') {
        $gid = (int)($in['group'] ?? 0);
        if ($gid > 0) {
            $st = $db->prepare("SELECT 1 FROM tag_cat_groups WHERE id = ?");
            $st->execute([$gid]);
            if (!$st->fetchColumn()) return ['ok' => false, 'error' => 'cat_gone'];
        }
        $st = $db->prepare("UPDATE tag_categories SET group_id = ? WHERE id = ? AND grp IS NULL");
        $st->execute([$gid > 0 ? $gid : null, (int)($in['id'] ?? 0)]);
        return ['ok' => true, 'n' => (int)$st->rowCount()];
    }
    $st = $db->prepare("SELECT * FROM tag_cat_groups WHERE id = ?");
    $st->execute([(int)($in['id'] ?? 0)]);
    $g = $st->fetch(PDO::FETCH_ASSOC);
    if (!$g) return ['ok' => false, 'error' => 'cat_gone'];
    if ($op === 'grp_save') {
        $name = tagsName((string)($in['name'] ?? $g['name']), 40);
        if ($name === null) return ['ok' => false, 'error' => 'name'];
        $db->prepare("UPDATE tag_cat_groups SET name = ?, pinned = ? WHERE id = ?")
           ->execute([$name, array_key_exists('pinned', $in) ? (!empty($in['pinned']) ? 1 : 0) : (int)$g['pinned'], (int)$g['id']]);
        return ['ok' => true, 'n' => 1];
    }
    if ($op === 'grp_move') {
        $dir = (int)($in['dir'] ?? 0) < 0 ? -1 : 1;
        $ids = array_map('intval', $db->query("SELECT id FROM tag_cat_groups ORDER BY sort, id")->fetchAll(PDO::FETCH_COLUMN));
        $at = array_search((int)$g['id'], $ids, true);
        $to = $at + $dir;
        if ($at === false || $to < 0 || $to >= count($ids)) return ['ok' => true, 'n' => 0];
        [$ids[$at], $ids[$to]] = [$ids[$to], $ids[$at]];
        $up = $db->prepare("UPDATE tag_cat_groups SET sort = ? WHERE id = ?");
        foreach ($ids as $k => $id) $up->execute([($k + 1) * 10, $id]);
        return ['ok' => true, 'n' => 1];
    }
    if ($op === 'grp_delete') {
        $db->prepare("UPDATE tag_categories SET group_id = NULL WHERE group_id = ?")->execute([(int)$g['id']]);
        $db->prepare("DELETE FROM tag_cat_groups WHERE id = ?")->execute([(int)$g['id']]);
        return ['ok' => true, 'n' => 1];
    }
    return ['ok' => false, 'error' => 'invalid'];
}

function tagsCatSeed(PDO $db): int
{
    $ins = $db->prepare("INSERT IGNORE INTO tag_categories (slug, name, grp, sort, status, origin, created_at) VALUES (?, ?, ?, ?, 'approved', 'system', NOW())");
    $sort = 0;
    foreach (TAGS_CAT_SYSTEM as $g => $slug) $ins->execute([$slug, $slug, $g, $sort += 10]);
    foreach (array_keys(TAGS_CAT_START) as $slug) {
        if (!in_array($slug, TAGS_CAT_SYSTEM, true)) $ins->execute([$slug, $slug, null, $sort += 10]);
    }
    $set = $db->prepare("UPDATE tags t JOIN tag_categories c ON c.slug = ? SET t.category_id = c.id WHERE t.slug = ? AND t.category_id IS NULL");
    $n = 0;
    foreach (TAGS_CAT_START as $cat => $slugs) {
        foreach ($slugs as $s) {
            $set->execute([$cat, $s]);
            $n += $set->rowCount();
        }
    }
    return $n;
}

function tagsCatLabel(array $c): string
{
    if (($c['origin'] ?? '') === 'system') {
        if (!empty($c['grp'])) return __('js.filters.t_' . $c['grp']);
        if (isset(TAGS_CAT_START[$c['slug'] ?? ''])) return __('tags.cat_' . $c['slug']);
    }
    return (string)($c['name'] ?? '');
}

function tagsCatList(PDO $db, bool $all = false): array
{
    if (!schemaReady($db)) return [];
    $rows = $db->query("SELECT c.id, c.slug, c.name, c.color, c.sort, c.grp, c.status, c.origin, c.created_at, u.username AS created_by_name, c.group_id,
                               (SELECT COUNT(*) FROM tags t WHERE t.category_id = c.id) AS n
                          FROM tag_categories c LEFT JOIN users u ON u.id = c.created_by"
                       . ($all ? '' : " WHERE c.status = 'approved'") . " ORDER BY c.sort, c.id")->fetchAll(PDO::FETCH_ASSOC);
    foreach ($rows as &$r) {
        $r['id'] = (int)$r['id'];
        $r['sort'] = (int)$r['sort'];
        $r['n'] = (int)$r['n'];
        $r['group_id'] = $r['group_id'] !== null ? (int)$r['group_id'] : null;
        $r['l'] = tagsCatLabel($r);
    }
    unset($r);
    return $rows;
}

function tagsCatAdmin(PDO $db): array
{
    if (!schemaReady($db)) return ['cats' => [], 'suggestions' => [], 'groups' => []];
    $cats = tagsCatList($db, true);
    $byId = array_column($cats, null, 'id');
    $rows = $db->query("SELECT s.id, s.tag_slug, s.category_id, s.new_name, s.created_at, u.username, t.name AS tag_name, t.color AS tag_color, t.category_id AS tag_cat
                          FROM tag_cat_suggestions s LEFT JOIN users u ON u.id = s.user_id LEFT JOIN tags t ON t.slug = s.tag_slug
                         WHERE s.status = 'open' ORDER BY s.created_at LIMIT 300")->fetchAll(PDO::FETCH_ASSOC);
    $out = [];
    foreach ($rows as $r) {
        $cat = $r['category_id'] !== null ? ($byId[(int)$r['category_id']] ?? null) : null;
        $now = $r['tag_cat'] !== null ? ($byId[(int)$r['tag_cat']] ?? null) : null;
        $out[] = ['id' => (int)$r['id'], 'tag' => 'x:' . $r['tag_slug'], 'tag_name' => (string)($r['tag_name'] ?? $r['tag_slug']), 'tag_color' => $r['tag_color'],
                  'cat' => $cat ? $cat['l'] : null, 'new' => $r['new_name'], 'now' => $now ? $now['l'] : null,
                  'who' => $r['username'], 'at' => $r['created_at']];
    }
    return ['cats' => $cats, 'suggestions' => $out, 'groups' => tagsGroupList($db)];
}

function tagsCatCreate(PDO $db, string $name, ?string $color, string $origin, ?int $userId, string $status = 'approved'): array
{
    $clean = tagsName($name, 40);
    if ($clean === null) return ['ok' => false, 'error' => 'name'];
    $have = tagsNamed($db, $clean, 'tag_categories');
    if ($have) return ['ok' => true, 'id' => (int)$have['id'], 'exists' => true];
    if ((int)$db->query("SELECT COUNT(*) FROM tag_categories")->fetchColumn() >= TAGS_CAT_MAX) return ['ok' => false, 'error' => 'cat_limit', 'n' => TAGS_CAT_MAX];
    $slug = tagsFreeSlug($db, tagsSlug($clean), 'tag_categories');
    $sort = (int)$db->query("SELECT COALESCE(MAX(sort), 0) FROM tag_categories")->fetchColumn() + 10;
    $db->prepare("INSERT INTO tag_categories (slug, name, color, sort, status, origin, created_by, created_at) VALUES (?, ?, ?, ?, ?, ?, ?, NOW())")
       ->execute([$slug, $clean, tagsColor($color), $sort, $status, $origin, $userId]);
    return ['ok' => true, 'id' => (int)$db->lastInsertId()];
}

function tagsCatAction(PDO $db, string $op, array $in, ?int $actor): array
{
    if (!schemaReady($db)) return ['ok' => false, 'error' => 'unavailable'];
    if ($op === 'cat_add') {
        $r = tagsCatCreate($db, (string)($in['name'] ?? ''), is_string($in['color'] ?? null) ? $in['color'] : null, 'moderator', $actor);
        if (!empty($r['exists'])) return ['ok' => false, 'error' => 'cat_exists'];
        return empty($r['ok']) ? $r : ['ok' => true, 'n' => 1, 'id' => $r['id']];
    }
    if ($op === 'cat_assign') {
        $ids = array_values(array_filter(array_map('intval', (array)($in['ids'] ?? [])), fn($v) => $v > 0));
        if (!$ids || count($ids) > 500) return ['ok' => false, 'error' => 'invalid'];
        $cat = (int)($in['category'] ?? 0);
        if ($cat > 0) {
            $st = $db->prepare("SELECT 1 FROM tag_categories WHERE id = ?");
            $st->execute([$cat]);
            if (!$st->fetchColumn()) return ['ok' => false, 'error' => 'cat_gone'];
        }
        $ph = implode(',', array_fill(0, count($ids), '?'));
        $db->prepare("UPDATE tags SET category_id = ? WHERE id IN ($ph)")->execute(array_merge([$cat > 0 ? $cat : null], $ids));
        return ['ok' => true, 'n' => count($ids)];
    }
    if ($op === 'sugg_accept' || $op === 'sugg_reject') {
        $st = $db->prepare("SELECT * FROM tag_cat_suggestions WHERE id = ? AND status = 'open'");
        $st->execute([(int)($in['id'] ?? 0)]);
        $s = $st->fetch(PDO::FETCH_ASSOC);
        if (!$s) return ['ok' => false, 'error' => 'sugg_gone'];
        if ($op === 'sugg_accept') {
            $cat = $s['category_id'] !== null ? (int)$s['category_id'] : 0;
            if ($cat === 0) {
                $r = tagsCatCreate($db, (string)$s['new_name'], null, 'member', (int)$s['user_id']);
                if (empty($r['ok'])) return $r;
                $cat = (int)$r['id'];
                $db->prepare("UPDATE tag_categories SET status = 'approved' WHERE id = ?")->execute([$cat]);
            }
            $db->prepare("UPDATE tags SET category_id = ? WHERE slug = ?")->execute([$cat, $s['tag_slug']]);
        }
        $db->prepare("UPDATE tag_cat_suggestions SET status = ?, decided_by = ?, decided_at = NOW() WHERE id = ?")
           ->execute([$op === 'sugg_accept' ? 'accepted' : 'rejected', $actor, (int)$s['id']]);
        return ['ok' => true, 'n' => 1];
    }
    $st = $db->prepare("SELECT * FROM tag_categories WHERE id = ?");
    $st->execute([(int)($in['id'] ?? 0)]);
    $c = $st->fetch(PDO::FETCH_ASSOC);
    if (!$c) return ['ok' => false, 'error' => 'cat_gone'];
    if ($op === 'cat_save') {
        $color = tagsColor(is_string($in['color'] ?? null) ? $in['color'] : null);
        if (!empty($c['grp'])) {
            $db->prepare("UPDATE tag_categories SET color = ? WHERE id = ?")->execute([$color, (int)$c['id']]);
            return ['ok' => true, 'n' => 1];
        }
        $name = tagsName((string)($in['name'] ?? ''), 40);
        if ($name === null) return ['ok' => false, 'error' => 'name'];
        $same = $c['origin'] === 'system' && $name === tagsCatLabel($c);
        $db->prepare("UPDATE tag_categories SET name = ?, color = ?, origin = ?, status = 'approved' WHERE id = ?")
           ->execute([$same ? $c['name'] : $name, $color, $same ? 'system' : ($c['origin'] === 'system' ? 'moderator' : $c['origin']), (int)$c['id']]);
        return ['ok' => true, 'n' => 1];
    }
    if ($op === 'cat_move') {
        $dir = (int)($in['dir'] ?? 0) < 0 ? -1 : 1;
        $all = $db->query("SELECT id, sort FROM tag_categories ORDER BY sort, id")->fetchAll(PDO::FETCH_ASSOC);
        $ids = array_map(fn($r) => (int)$r['id'], $all);
        $at = array_search((int)$c['id'], $ids, true);
        $to = $at + $dir;
        if ($at === false || $to < 0 || $to >= count($ids)) return ['ok' => true, 'n' => 0];
        [$ids[$at], $ids[$to]] = [$ids[$to], $ids[$at]];
        $up = $db->prepare("UPDATE tag_categories SET sort = ? WHERE id = ?");
        foreach ($ids as $k => $id) $up->execute([($k + 1) * 10, $id]);
        return ['ok' => true, 'n' => 1];
    }
    if ($op === 'cat_delete') {
        if (!empty($c['grp'])) return ['ok' => false, 'error' => 'forbidden'];
        $db->prepare("UPDATE tags SET category_id = NULL WHERE category_id = ?")->execute([(int)$c['id']]);
        $db->prepare("DELETE FROM tag_cat_suggestions WHERE category_id = ? AND status = 'open'")->execute([(int)$c['id']]);
        $db->prepare("DELETE FROM tag_categories WHERE id = ?")->execute([(int)$c['id']]);
        return ['ok' => true, 'n' => 1];
    }
    return ['ok' => false, 'error' => 'invalid'];
}

function tagsCatSuggest(PDO $db, string $tagId, string $catSlug, string $newName, int $userId, bool $direct): array
{
    if (!schemaReady($db)) return ['ok' => false, 'error' => 'unavailable'];
    $row = tagsRow($db, $tagId);
    if (!$row || $row['status'] !== 'approved' || (int)$row['hidden'] === 1) return ['ok' => false, 'error' => 'unknown'];
    $cat = null;
    if ($catSlug !== '') {
        $st = $db->prepare("SELECT id FROM tag_categories WHERE slug = ? AND status = 'approved'");
        $st->execute([$catSlug]);
        $cat = $st->fetchColumn();
        if ($cat === false) return ['ok' => false, 'error' => 'cat_gone'];
        $cat = (int)$cat;
        if ($row['category_id'] !== null && (int)$row['category_id'] === $cat) return ['ok' => true, 'same' => true];
    } else {
        $newName = (string)tagsName($newName, 40);
        if ($newName === '') return ['ok' => false, 'error' => 'name'];
        $have = tagsNamed($db, $newName, 'tag_categories');
        if ($have && $have['status'] === 'approved') $cat = (int)$have['id'];
    }
    if ($direct) {
        if ($cat === null) {
            $r = tagsCatCreate($db, $newName, null, 'moderator', $userId);
            if (empty($r['ok'])) return $r;
            $cat = (int)$r['id'];
        }
        $db->prepare("UPDATE tags SET category_id = ? WHERE id = ?")->execute([$cat, (int)$row['id']]);
        $db->prepare("UPDATE tag_cat_suggestions SET status = 'accepted', decided_by = ?, decided_at = NOW() WHERE tag_slug = ? AND status = 'open' AND category_id <=> ?")
           ->execute([$userId, $row['slug'], $cat]);
        return ['ok' => true, 'direct' => true];
    }
    $st = $db->prepare("SELECT COUNT(*) FROM tag_cat_suggestions WHERE user_id = ? AND created_at >= NOW() - INTERVAL 1 DAY");
    $st->execute([$userId]);
    if ((int)$st->fetchColumn() >= TAGS_SUGGEST_PER_DAY) return ['ok' => false, 'error' => 'sugg_limit', 'n' => TAGS_SUGGEST_PER_DAY];
    $db->prepare("DELETE FROM tag_cat_suggestions WHERE tag_slug = ? AND user_id = ? AND status = 'open'")->execute([$row['slug'], $userId]);
    $db->prepare("INSERT INTO tag_cat_suggestions (tag_slug, category_id, new_name, user_id, created_at, status) VALUES (?, ?, ?, ?, NOW(), 'open')")
       ->execute([$row['slug'], $cat, $cat === null ? $newName : null, $userId]);
    return ['ok' => true, 'direct' => false];
}
