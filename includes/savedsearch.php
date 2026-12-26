<?php
require_once __DIR__ . '/index.php';
require_once __DIR__ . '/facts.php';
require_once __DIR__ . '/tags.php';

const SAVED_SEARCH_FIELDS = ['search', 'type', 'tags', 'notags', 'year', 'size', 'filecount', 'seeders', 'seen', 'wl', 'content', 'desc', 'pics', 'imdb', 'filmweb', 'vbitrate', 'duration', 'seasons', 'episodes',
    'rating', 'votes', 'steam'];
const SAVED_SEARCH_HITS = 200;
const SAVED_SEARCH_DAYS = 60;
const SAVED_SEARCH_CHUNK = 5000;

function savedSearchMax(array $cfg): int { return max(0, min(200, (int)($cfg['saved_search_max'] ?? 20))); }

function savedSearchOn(array $cfg): bool {
    return usersEnabled($cfg) && indexEnabled($cfg) && ($cfg['index_search_enabled'] ?? '1') === '1' && savedSearchMax($cfg) > 0;
}

function savedSearchQuery(array $get): string
{
    $out = [];
    foreach (SAVED_SEARCH_FIELDS as $key) {
        $v = is_string($get[$key] ?? null) ? trim($get[$key]) : '';
        if ($v === '' || $v === '0' || ($key === 'content' && $v === 'any')) continue;
        $out[$key] = $key === 'search' ? mb_strtolower(mb_substr($v, 0, 200)) : mb_substr($v, 0, 300);
    }
    if (isset($out['search']) && (indexSearchTooShort($out['search']) || indexIsHashPrefix($out['search']) || parseMagnetOrHash($out['search'])['hash'] !== null)) return '';
    if (!array_diff_key($out, array_flip(['wl', 'content', 'desc', 'pics']))) return '';
    $query = http_build_query($out, '', '&', PHP_QUERY_RFC3986);
    return strlen($query) <= 1000 ? $query : '';
}

function savedSearchParams(string $query): array { parse_str($query, $p); return $p; }

function savedSearchLabel(PDO $db, array $p, string $lang): string
{
    $parts = [];
    if (($p['search'] ?? '') !== '') $parts[] = $p['search'];
    $ids = array_merge(($p['type'] ?? '') !== '' ? ['t:' . $p['type']] : [], ...factsTagsParam($p['tags'] ?? ''));
    $named = array_column(tagsFavChips($db, $ids), 'l', 'id');
    foreach ($ids as $id) $parts[] = in_array($id, FACTS_WORDS, true) ? langFor($lang, 'facts.tag.' . str_replace(':', '_', $id)) : ($named[$id] ?? $id);
    [$from, $to] = factsRange($p['year'] ?? null, 'year') ?? [null, null];
    if ($from !== null || $to !== null) $parts[] = $from === $to ? (string)$from : $from . '–' . $to;
    $more = count(array_diff_key($p, array_flip(['search', 'type', 'tags', 'year'])));
    $shown = array_slice($parts, 0, 5);
    $more += count($parts) - count($shown);
    return mb_substr(implode(', ', $shown), 0, 120) . ($more ? ' +' . $more : '');
}

function savedSearchState(PDO $db, array $cfg, ?array $user, array $get): ?array
{
    if (!$user || !savedSearchOn($cfg)) return null;
    $query = savedSearchQuery($get);
    if ($query === '') return null;
    try {
        $st = $db->prepare('SELECT id FROM saved_searches WHERE user_id = ? AND mark = ?');
        $st->execute([(int)$user['id'], sha1($query)]);
        return ['id' => (int)$st->fetchColumn(), 'query' => $query];
    } catch (PDOException $e) {
        if (dbMissing($e)) return null;
        throw $e;
    }
}

function savedSearchAdd(PDO $db, array $cfg, int $userId, string $query): array
{
    $query = savedSearchQuery(savedSearchParams($query));
    if ($query === '') return ['error' => 'nothing'];
    $db->beginTransaction();
    $db->prepare('SELECT id FROM users WHERE id = ? FOR UPDATE')->execute([$userId]);
    $st = $db->prepare('SELECT COUNT(*), MAX(IF(mark = ?, id, 0)) FROM saved_searches WHERE user_id = ?');
    $st->execute([sha1($query), $userId]);
    [$n, $id] = array_map('intval', $st->fetch(PDO::FETCH_NUM));
    if (!$id && $n >= savedSearchMax($cfg)) { $db->rollBack(); return ['error' => 'limit']; }
    if (!$id) {
        $db->prepare('INSERT INTO saved_searches (user_id, query, mark) VALUES (?, ?, ?)')->execute([$userId, $query, sha1($query)]);
        $id = (int)$db->lastInsertId();
    }
    $db->commit();
    return ['id' => $id];
}

function savedSearchRemove(PDO $db, int $userId, int $id): bool
{
    $db->prepare('DELETE h FROM saved_search_hits h JOIN saved_searches s ON s.id = h.search_id WHERE s.id = ? AND s.user_id = ?')->execute([$id, $userId]);
    $st = $db->prepare('DELETE FROM saved_searches WHERE id = ? AND user_id = ?');
    $st->execute([$id, $userId]);
    return $st->rowCount() > 0;
}

function savedSearchCount(PDO $db, int $userId): int
{
    try {
        $st = $db->prepare('SELECT COUNT(*) FROM saved_searches WHERE user_id = ?');
        $st->execute([$userId]);
        return (int)$st->fetchColumn();
    } catch (PDOException $e) {
        if (dbMissing($e)) return 0;
        throw $e;
    }
}

function savedSearchList(PDO $db, int $userId, string $lang): array
{
    $st = $db->prepare('SELECT s.id, s.query, s.mail, (SELECT COUNT(*) FROM saved_search_hits h WHERE h.search_id = s.id) AS found,
                               EXISTS (SELECT 1 FROM user_notifications n WHERE n.id = s.told_id AND n.read_at IS NULL) AS fresh
                          FROM saved_searches s WHERE s.user_id = ? ORDER BY s.id DESC');
    $st->execute([$userId]);
    return array_map(static fn(array $r): array => ['id' => (int)$r['id'], 'query' => $r['query'], 'label' => savedSearchLabel($db, savedSearchParams($r['query']), $lang),
        'mail' => (int)$r['mail'] === 1, 'found' => (int)$r['found'], 'fresh' => (int)$r['fresh'] === 1], $st->fetchAll(PDO::FETCH_ASSOC));
}

function savedSearchFound(PDO $db, int $userId, int $id): ?array
{
    $st = $db->prepare('SELECT id, query, told_id FROM saved_searches WHERE id = ? AND user_id = ?');
    $st->execute([$id, $userId]);
    if (!($one = $st->fetch(PDO::FETCH_ASSOC))) return null;
    if ($one['told_id']) $db->prepare('UPDATE user_notifications SET read_at = NOW() WHERE id = ? AND user_id = ? AND read_at IS NULL')->execute([$one['told_id'], $userId]);
    $st = $db->prepare('SELECT info_hash FROM saved_search_hits WHERE search_id = ? ORDER BY found_at DESC, info_hash LIMIT ' . SAVED_SEARCH_HITS);
    $st->execute([$id]);
    return ['id' => $id, 'query' => $one['query'], 'hashes' => $st->fetchAll(PDO::FETCH_COLUMN)];
}

function savedSearchWords(string $search): array
{
    preg_match_all('/[\p{L}\p{N}]+(?:\+\+|#)?/u', $search, $m);
    $held = indexHeldWords($search);
    $out = ['begin' => [], 'whole' => []];
    foreach (array_unique($m[0]) as $word) {
        if (in_array($word, $held, true) && ($plain = factsLatin($word)) !== '') $out['begin'][] = '-' . $plain;
        elseif (!$held || !in_array($word, INDEX_FT_STOPWORDS, true)) $out['whole'][] = '/' . indexRankWordRe($word) . '/u';
    }
    return $out;
}

function savedSearchHas(array $words, string $name, string $plain): bool
{
    foreach ($words['begin'] as $w) if (!str_contains($plain, $w)) return false;
    foreach ($words['whole'] as $w) if (preg_match($w, $name) !== 1) return false;
    return true;
}

function savedSearchFits(PDO $db, array $cfg, array $saved, array $hashes): array
{
    $may = static fn(string $right): bool => userIdHasPermission($db, $cfg, $saved['user_id'], $right);
    $p = $saved['params'];
    if (!$may('index.view') || !$may('index.browse') || (($p['search'] ?? '') !== '' && !$may('index.search'))) return [];
    $wl = $may('whitelist.view') && ($cfg['index_search_include_whitelist'] ?? '1') === '1';
    $words = $may('content.view') && ($cfg['wl_allow_description'] ?? '0') === '1';
    $q = ['sort' => 'last:desc', 'per_page' => 500, 'include_whitelist' => $wl, 'wl_only' => $wl && ($p['wl'] ?? '') === '1', 'content' => (string)($p['content'] ?? 'any'),
          'desc_only' => $words && ($p['desc'] ?? '') === '1'] + factsEngineFilters($db, $cfg, factsRequest($p), $words, true);
    $out = [];
    foreach (array_chunk($hashes, 500) as $chunk) $out = array_merge($out, array_column(indexSearchCatalogue($db, $cfg, $q + ['within' => $chunk])['rows'], 'info_hash'));
    return $out;
}

function savedSearchTell(PDO $db, array $cfg, array $saved, array $hashes): int
{
    $new = 0;
    $now = (string)$db->query('SELECT NOW()')->fetchColumn();
    foreach (array_chunk(array_slice($hashes, 0, SAVED_SEARCH_HITS), 100) as $chunk) {
        $st = $db->prepare('INSERT IGNORE INTO saved_search_hits (search_id, info_hash, found_at) VALUES ' . implode(',', array_fill(0, count($chunk), '(?, ?, ?)')));
        $st->execute(array_merge(...array_map(static fn(string $h): array => [$saved['id'], $h, $now], $chunk)));
        $new += $st->rowCount();
    }
    if (!$new) return 0;
    $st = $db->prepare('SELECT found_at FROM saved_search_hits WHERE search_id = ? ORDER BY found_at DESC LIMIT 1 OFFSET ' . SAVED_SEARCH_HITS);
    $st->execute([$saved['id']]);
    if ($last = $st->fetchColumn()) $db->prepare('DELETE FROM saved_search_hits WHERE search_id = ? AND found_at <= ?')->execute([$saved['id'], $last]);

    $st = $db->prepare('SELECT 1 FROM user_notifications WHERE id = ? AND user_id = ? AND read_at IS NULL');
    $st->execute([(int)$saved['told_id'], $saved['user_id']]);
    $waiting = (bool)$st->fetchColumn();
    if (!$waiting) $db->prepare('UPDATE saved_searches SET told_from = ? WHERE id = ?')->execute([$now, $saved['id']]);
    $st = $db->prepare("SELECT h.info_hash, COALESCE(w.name, i.name, h.info_hash) AS name FROM saved_searches s JOIN saved_search_hits h ON h.search_id = s.id AND h.found_at >= s.told_from
                          LEFT JOIN whitelist w ON w.info_hash = h.info_hash LEFT JOIN index_hashes i ON i.info_hash = h.info_hash WHERE s.id = ? ORDER BY h.found_at DESC, h.info_hash");
    $st->execute([$saved['id']]);
    $names = $st->fetchAll(PDO::FETCH_COLUMN, 1);
    $lang = recipientLangOf($db, $cfg, $saved['user_id']);
    $title = plural(count($names), 'saved.n_title', ['search' => savedSearchLabel($db, $saved['params'], $lang)], $lang);
    $body = implode("\n", array_slice($names, 0, 5)) . (count($names) > 5 ? "\n" . plural(count($names) - 5, 'saved.n_more', [], $lang) : '');
    if ($waiting) {
        $db->prepare('UPDATE user_notifications SET title = ?, body = ? WHERE id = ?')->execute([mb_substr($title, 0, 190), $body, $saved['told_id']]);
    } else {
        userNotify($db, $saved['user_id'], 'saved_search', $title, $body, '?action=search&saved=' . $saved['id']);
        $db->prepare('UPDATE saved_searches SET told_id = ? WHERE id = ?')->execute([(int)$db->lastInsertId(), $saved['id']]);
    }
    return $new;
}

function savedSearchTick(PDO $db, array $cfg, float $seconds = 20.0): int
{
    if (!savedSearchOn($cfg)) return 0;
    $every = 60 * max(5, min(1440, (int)($cfg['saved_search_minutes'] ?? 60) ?: 60));
    if (time() - (int)($cfg['saved_search_at'] ?? 0) < $every) return 0;
    $start = microtime(true);
    $synced = (string)(indexStateRead()['catalog_recent_from'] ?? '');
    $st = $db->prepare("SELECT LEAST(NOW() - INTERVAL 1 MINUTE, COALESCE(NULLIF(?, ''), NOW() - INTERVAL 5 MINUTE))");
    $st->execute([$synced]);
    $until = (string)$st->fetchColumn();
    [$from, $after, $fromWl] = array_pad(explode('|', (string)($cfg['saved_search_from'] ?? '')), 3, '');
    $done = static fn() => setSettings($db, ['saved_search_from' => "$until||$until", 'saved_search_at' => (string)time()]);
    $all = [];
    foreach ($db->query('SELECT id, user_id, query, told_id FROM saved_searches ORDER BY id')->fetchAll(PDO::FETCH_ASSOC) as $s) {
        $p = savedSearchParams($s['query']);
        $all[(int)$s['id']] = ['id' => (int)$s['id'], 'user_id' => (int)$s['user_id'], 'told_id' => $s['told_id'], 'params' => $p, 'words' => savedSearchWords((string)($p['search'] ?? ''))];
    }
    if ($from === '' || !$all) { $done(); return 0; }

    $total = 0;
    $look = static function (array $rows) use ($db, $cfg, &$all, &$total): void {
        $fits = [];
        foreach ($rows as [$hash, $name]) {
            $plain = '-' . factsLatin((string)$name) . '-';
            foreach ($all as $id => $s) if (savedSearchHas($s['words'], (string)$name, $plain)) $fits[$id][] = $hash;
        }
        foreach ($fits as $id => $hashes) {
            if (!($found = savedSearchFits($db, $cfg, $all[$id], $hashes))) continue;
            $total += savedSearchTell($db, $cfg, $all[$id], $found);
            $st = $db->prepare('SELECT told_id FROM saved_searches WHERE id = ?');
            $st->execute([$id]);
            $all[$id]['told_id'] = $st->fetchColumn();
        }
    };
    $st = $db->prepare("SELECT info_hash, name FROM whitelist WHERE name <> '' AND " . WL_SERVED_SQL . " AND (created_at >= ? AND created_at < ? OR meta_fetched_at >= ? AND meta_fetched_at < ?)");
    $st->execute([$fromWl, $until, $fromWl, $until]);
    $rows = $st->fetchAll(PDO::FETCH_NUM);
    if ($rows && factsMode($cfg) === 'desc_name') factsNameStore($db, array_map(static fn(array $r): array => ['info_hash' => $r[0], 'name' => $r[1]], $rows));
    $look($rows);
    $st = $db->prepare("SELECT info_hash, name, meta_fetched_at FROM index_hashes
                         WHERE meta_status = 'done' AND meta_fetched_at >= ? AND meta_fetched_at < ? AND (meta_fetched_at > ? OR info_hash > ?) AND name <> ''
                         ORDER BY meta_fetched_at, info_hash LIMIT " . SAVED_SEARCH_CHUNK);
    do {
        $st->execute([$from, $until, $from, $after]);
        $rows = $st->fetchAll(PDO::FETCH_NUM);
        $look($rows);
        if (count($rows) < SAVED_SEARCH_CHUNK) { $done(); break; }
        [$after, , $from] = end($rows);
        setSettings($db, ['saved_search_from' => "$from|$after|$until"]);
    } while (microtime(true) - $start < $seconds);
    $db->exec('DELETE FROM saved_search_hits WHERE found_at < NOW() - INTERVAL ' . SAVED_SEARCH_DAYS . ' DAY');
    savedSearchMail($db, $cfg);
    return $total;
}

function savedSearchMail(PDO $db, array $cfg): int
{
    if (($cfg['saved_search_mail'] ?? '0') !== '1') return 0;
    $sent = 0;
    $due = $db->query('SELECT s.user_id FROM saved_searches s WHERE s.mail = 1 AND EXISTS (SELECT 1 FROM saved_search_hits h WHERE h.search_id = s.id AND h.found_at >= COALESCE(s.mailed_at, s.created_at))
                        AND NOT EXISTS (SELECT 1 FROM saved_searches o WHERE o.user_id = s.user_id AND o.mailed_at > NOW() - INTERVAL 1 DAY) GROUP BY s.user_id')->fetchAll(PDO::FETCH_COLUMN);
    foreach ($due as $userId) {
        $st = $db->prepare('SELECT * FROM users WHERE id = ?');
        $st->execute([$userId]);
        $user = $st->fetch(PDO::FETCH_ASSOC);
        if (!$user || !userIsEmailTrusted($db, (int)$userId) || !userIdHasPermission($db, $cfg, (int)$userId, 'index.browse')) continue;
        $lang = recipientLang($cfg, $user);
        $st = $db->prepare("SELECT s.id, s.query, COUNT(*) AS n, GROUP_CONCAT(COALESCE(w.name, i.name, h.info_hash) ORDER BY h.found_at DESC, h.info_hash SEPARATOR '\n' LIMIT 3) AS some
                              FROM saved_searches s JOIN saved_search_hits h ON h.search_id = s.id AND h.found_at >= COALESCE(s.mailed_at, s.created_at)
                              LEFT JOIN whitelist w ON w.info_hash = h.info_hash LEFT JOIN index_hashes i ON i.info_hash = h.info_hash WHERE s.user_id = ? AND s.mail = 1 GROUP BY s.id, s.query ORDER BY s.id");
        $st->execute([$userId]);
        $lines = array_map(static fn(array $r): string => plural((int)$r['n'], 'saved.n_title', ['search' => savedSearchLabel($db, savedSearchParams($r['query']), $lang)], $lang) . "\n" . $r['some'], $found = $st->fetchAll(PDO::FETCH_ASSOC));
        $db->prepare('UPDATE saved_searches SET mailed_at = NOW() WHERE user_id = ? AND mail = 1')->execute([$userId]);
        $link = mailAbsoluteUrl($cfg, '?action=search' . (count($found) === 1 ? '&saved=' . $found[0]['id'] : ''));
        if (userNotifyMail($db, $cfg, $user, langFor($lang, 'saved.mail_subject', ['site' => (string)($cfg['site_name'] ?? 'Tracker')]), langFor($lang, 'saved.mail_intro') . "\n\n" . implode("\n\n", $lines) . "\n\n" . langFor($lang, 'saved.mail_off'),
                           ['action_url' => $link, 'action_label' => langFor($lang, 'saved.mail_open'), 'lang' => $lang]) === 'sent') $sent++;
    }
    return $sent;
}
