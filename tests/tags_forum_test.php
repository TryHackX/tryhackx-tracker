<?php
require_once __DIR__ . '/_lib.php';
[$db, $cfg] = testStart();
$root = dirname(__DIR__);
require_once $root . '/includes/settings_catalog.php';

$cfgF = array_merge($cfg, ['users_enabled' => '1', 'wl_allow_description' => '1', 'wl_allow_source_url' => '1',
    'desc_allow_bbcode' => '1', 'desc_allow_markdown' => '1', 'desc_allow_flarum' => '1', 'desc_max_chars' => '4000',
    'desc_max_images' => '10', 'desc_max_links' => '30', 'forum_desc_conflict' => 'proposal', 'images_remote_scan_at' => '0',
    'tags_enabled' => '1', 'tags_forum' => '1', 'tags_forum_review' => 'bypass']);

check('the forum map, the forum tags of each torrent and an import switch for each key', schemaTableExists($db, 'tag_forum_map') && schemaTableExists($db, 'hash_forum_tags') && schemaColumnExists($db, 'api_clients', 'tags_import')
      && schemaReady($db));
check('settings: tags from the forum on, a tag the forum sends for the first time applies at once',
      ($cfg['tags_forum'] ?? null) === '1' && ($cfg['tags_forum_review'] ?? null) === 'bypass');

$H = fn(int $i): string => str_repeat('fe', 19) . sprintf('%02x', $i);
$keptCounts = $db->query("SELECT `value` FROM settings WHERE `key` = 'facts_counts'")->fetchColumn();
$tidy = function () use ($db, $H): void {
    foreach ([1, 2, 3] as $i) {
        foreach (['forum_descs', 'wl_content_edits', 'whitelist', 'hash_tags', 'hash_tag_blocks', 'hash_forum_tags'] as $tbl) {
            $db->prepare("DELETE FROM $tbl WHERE info_hash = ?")->execute([$H($i)]);
        }
    }
    $db->exec("DELETE m FROM tag_forum_map m JOIN api_clients c ON c.id = m.client_id WHERE c.label LIKE 'ft1853-%'");
    $db->exec("DELETE FROM api_clients WHERE label LIKE 'ft1853-%'");
    $db->exec("DELETE FROM tags WHERE slug IN ('ft-pl', 'ft-ivo', 'ft-nowy', 'ft-czeka')");
};
$tidy();
register_shutdown_function(function () use ($tidy, $db, $keptCounts): void {
    $tidy();
    if ($keptCounts === false) $db->exec("DELETE FROM settings WHERE `key` = 'facts_counts'");
    else $db->prepare("REPLACE INTO settings (`key`, `value`) VALUES ('facts_counts', ?)")->execute([$keptCounts]);
});
$db->prepare("REPLACE INTO settings (`key`, `value`) VALUES ('facts_counts', ?)")->execute([json_encode(['at' => time(), 'n' => [],
    'g' => ['dramat' => 'Dramat', 'dramat-historyczny' => 'Dramat historyczny', 'komedia' => 'Komedia', 'akcja' => 'Akcja', 'animacja' => 'Animacja',
            'fantasy' => 'Fantasy', 'kryminal' => 'Kryminał', 'dla-dzieci' => 'Dla dzieci', 'komediodramat' => 'Komediodramat',
            'komedia-kryminalna' => 'Komedia kryminalna', 'animowany' => 'Animowany', 'romans' => 'Romans', 'romantyczne' => 'Romantyczne',
            'surrealistyczny' => 'Surrealistyczny', 'przygodowy' => 'Przygodowy']])]);

$prop = fn(string $name, string $slug): string => tagsForumTarget($db, $name, $slug);
$got = [$prop('Ultra HD (2160p)', 'ultra-hd-2160p'), $prop('Full HD (1080p)', 'full-hd-1080p'), $prop('HD (720p)', 'hd-720p'), $prop('VHS / SD', 'vhs-sd'),
        $prop('BluRay', 'bluray'), $prop('WEB-DL', 'web-dl'), $prop('WEBRip', 'webrip'), $prop('REMUX', 'remux'), $prop('HDR', 'hdr'), $prop('TS', 'ts'), $prop('CAM', 'cam')];
check('proposals: the qualities, sources, HDR and CAM/TS the tracker knows',
      $got === ['q:2160p', 'q:1080p', 'q:720p', 'q:sd', 's:bluray', 's:webdl', 's:webrip', 's:remux', 'h:hdr', 's:cam', 's:cam'], json_encode($got));
$got = [$prop('Dramatyczne', 'dramatyczne'), $prop('Komediowe', 'komediowe'), $prop('Akcji', 'akcji'), $prop('Animowane', 'animowane'),
        $prop('Fantastyczne', 'fantastyczne'), $prop('Kryminalne', 'kryminalne'), $prop('Romantyczne', 'romantyczne'), $prop('Surrealistyczne', 'surrealistyczne'),
        $prop('Przygodowe', 'przygodowe')];
check('… a genre read from the descriptions, whose whole name the word begins with (Dramatyczne is Dramat, Komediowe Komedia — not Dramat historyczny or Komediodramat)',
      $got === ['g:dramat', 'g:komedia', 'g:akcja', 'g:animacja', 'g:fantasy', 'g:kryminal', 'g:romantyczne', 'g:surrealistyczny', 'g:przygodowy'], json_encode($got));
$got = [$prop('PL', 'pl'), $prop('IVO', 'ivo'), $prop('3D / SBS / OU', '3d-sbs-ou'), $prop('Dla młodzieży', 'dla-mlodziezy')];
check('… PL is the PL audio tag (1.90.0), and anything else a new tag', $got === ['l:audio_pl', 'x:ivo', 'x:3d-sbs-ou', 'x:dla-mlodziezy'], json_encode($got));

$ft = [['slug' => 'full-hd-1080p', 'name' => 'Full HD (1080p)', 'color' => '', 'parent' => null],
       ['slug' => 'dramatyczne', 'name' => 'Dramatyczne', 'color' => '#34495e'],
       ['slug' => 'ft-pl', 'name' => 'FT PL', 'color' => '#ABC'],
       ['slug' => 'ft-ivo', 'name' => 'FT IVO', 'color' => null]];
$tp = forumDescTopic(['discussion_id' => 1, 'post_id' => 2, 'hashes' => [$H(1)],
                      'tags' => array_merge($ft, [['slug' => 'ft-pl', 'name' => 'twice'], ['slug' => ''], 'x', ['slug' => "a\x07b", 'name' => '<b>', 'color' => 'red', 'parent' => 'gatunki']])]);
check('a topic\'s tags: each once, none empty or broken, the colour checked, control characters gone',
      count($tp['tags']) === 5 && $tp['tags'][2]['color'] === '#aabbcc' && $tp['tags'][2]['name'] === 'FT PL'
      && $tp['tags'][4] === ['slug' => 'ab', 'name' => 'b', 'color' => null, 'parent' => 'gatunki'], json_encode($tp['tags']));
check('… a topic without the key changes nothing, an empty list clears, at most 30 a topic',
      forumDescTopic(['discussion_id' => 1, 'post_id' => 2, 'hashes' => [$H(1)]])['tags'] === null
      && forumDescTopic(['discussion_id' => 1, 'post_id' => 2, 'hashes' => [$H(1)], 'tags' => []])['tags'] === []
      && count(tagsForumList(array_map(fn($i) => ['slug' => 's' . $i, 'name' => 'S' . $i], range(1, 40)))) === TAGS_FORUM_MAX && TAGS_FORUM_MAX === 30);

$c = apiClientCreate($db, 'ft1853-one', 'whitelist');
$k = (int)$c['id'];
$db->prepare("UPDATE api_clients SET describe_mode = 'publish' WHERE id = ?")->execute([$k]);
$client = function (int $id) use ($db): array {
    $st = $db->prepare("SELECT id, label, key_id, scope, enabled, auto_approve, abuse_auto_block, required_fields, describe_mode, describe_accounts
                          FROM api_clients WHERE id = ?");
    $st->execute([$id]);
    return $st->fetch(PDO::FETCH_ASSOC);
};
foreach ([1, 2] as $i) {
    $db->prepare("INSERT INTO whitelist (info_hash, name, source, api_client_id, created_at, banned, probe_status) VALUES (?, ?, 'forum', ?, NOW(), 0, 'passed')")
       ->execute([$H($i), 'Forum tags release ' . $i, $k]);
}
$topic = fn(int $disc, string $hash, ?array $tags, array $over = []): array => forumDescTopic(array_merge(['discussion_id' => $disc, 'post_id' => $disc + 1000,
    'url' => 'https://forum.ft.test/d/' . $disc, 'author' => ['id' => 'ft-1', 'name' => 'Ola'], 'edited_at' => '2026-10-27T10:00:00+00:00',
    'format' => 'flarum', 'content' => 'Opis ' . $disc, 'chars' => mb_strlen('Opis ' . $disc), 'hashes' => [$hash]], $tags !== null ? ['tags' => $tags] : [], $over));
$imp = fn(array $t, string $hash, array $over = []): array => forumDescImport($db, $over + $cfgF, $client($k), $t, $hash, 5000);
$map = function () use ($db, $k): array {
    $st = $db->prepare("SELECT forum_slug, target, state FROM tag_forum_map WHERE client_id = ? ORDER BY forum_slug");
    $st->execute([$k]);
    return $st->fetchAll(PDO::FETCH_ASSOC);
};
$forumTags = function (string $hash) use ($db): array {
    $st = $db->prepare("SELECT tag, origin FROM hash_tags WHERE info_hash = ? AND (origin & 4) <> 0 ORDER BY tag");
    $st->execute([$hash]);
    return array_map('intval', $st->fetchAll(PDO::FETCH_KEY_PAIR));
};
$hft = function (string $hash) use ($db): array {
    $st = $db->prepare("SELECT forum_slug FROM hash_forum_tags WHERE info_hash = ? ORDER BY forum_slug");
    $st->execute([$hash]);
    return $st->fetchAll(PDO::FETCH_COLUMN);
};

$r1 = $imp($topic(501, $H(1), $ft), $H(1));
check('the description comes in as before, and with the import off the forum\'s tags are only proposals',
      in_array($r1['status'], ['created', 'queued'], true) && $hft($H(1)) === ['dramatyczne', 'ft-ivo', 'ft-pl', 'full-hd-1080p'] && $forumTags($H(1)) === []
      && array_column($map(), 'state', 'forum_slug') === ['dramatyczne' => 'proposed', 'ft-ivo' => 'proposed', 'ft-pl' => 'proposed', 'full-hd-1080p' => 'proposed'],
      json_encode([$r1, $map(), $hft($H(1))]));
check('… each with its match', array_column($map(), 'target', 'forum_slug') === ['dramatyczne' => 'g:dramat', 'ft-ivo' => 'x:ft-ivo', 'ft-pl' => 'x:ft-pl', 'full-hd-1080p' => 'q:1080p']
      && tagsRow($db, 'x:ft-pl') === null, json_encode($map()));

$on = tagsForumDecide($db, $cfgF, 'forum_import', ['client' => $k, 'on' => true]);
check('turning the import on applies nothing that is not approved', $on['ok'] && $forumTags($H(1)) === [], json_encode($on));
$all = tagsForumDecide($db, $cfgF, 'forum_all', ['client' => $k]);
$pl = tagsRow($db, 'x:ft-pl');
check('approving every proposal puts the tags on the torrent, the new ones made in the forum\'s colour',
      $all['ok'] && $all['n'] === 4 && $forumTags($H(1)) === ['g:dramat' => 4, 'q:1080p' => 4, 'x:ft-ivo' => 4, 'x:ft-pl' => 4]
      && ($pl['color'] ?? '') === '#aabbcc' && ($pl['status'] ?? '') === 'approved' && ($pl['origin'] ?? '') === 'forum' && ($pl['name'] ?? '') === 'FT PL',
      json_encode([$all, $forumTags($H(1)), $pl]));
$chips = array_column(tagsForHashes($db, [$H(1)], null, false)[$H(1)]['add'] ?? [], 'l', 'id');
check('the chips: the genre named as in the descriptions, the quality, the new tags', $chips == ['q:1080p' => '1080p', 'g:dramat' => 'Dramat', 'x:ft-pl' => 'FT PL', 'x:ft-ivo' => 'FT IVO'],
      json_encode($chips));
check('the filters find the torrent by the forum\'s genre and by the new tag', in_array($H(1), tagsFilterExplicit($db, ['g:dramat'])['hashes'] ?? [], true)
      && in_array($H(1), tagsFilterExplicit($db, ['x:ft-ivo'])['hashes'] ?? [], true));

$imp($topic(502, $H(2), [['slug' => 'full-hd-1080p', 'name' => 'Full HD (1080p)'], ['slug' => 'ft-nowy', 'name' => 'FT Nowy', 'color' => '#123456']]), $H(2));
check('with the import on, a tag the forum sends for the first time applies at once',
      $forumTags($H(2)) === ['q:1080p' => 4, 'x:ft-nowy' => 4] && (array_column($map(), 'state', 'forum_slug')['ft-nowy'] ?? '') === 'approved',
      json_encode([$forumTags($H(2)), $map()]));
$imp($topic(502, $H(2), [['slug' => 'full-hd-1080p', 'name' => 'Full HD (1080p)'], ['slug' => 'ft-nowy', 'name' => 'FT Nowy'], ['slug' => 'ft-czeka', 'name' => 'FT Czeka']],
            ['edited_at' => '2026-10-27T11:00:00+00:00']), $H(2), ['tags_forum_review' => 'queue']);
check('… and with "waits" it is a proposal and stays off the torrent', (array_column($map(), 'state', 'forum_slug')['ft-czeka'] ?? '') === 'proposed'
      && !isset($forumTags($H(2))['x:ft-czeka']) && tagsRow($db, 'x:ft-czeka') === null, json_encode([$forumTags($H(2)), $map()]));

$r3 = $imp($topic(501, $H(1), [['slug' => 'dramatyczne', 'name' => 'Dramatyczne']]), $H(1));
check('the same text with fewer tags: the description as it was, the tags as the forum has them',
      in_array($r3['status'], ['unchanged', 'updated'], true) && $forumTags($H(1)) === ['g:dramat' => 4], json_encode([$r3, $forumTags($H(1))]));
$imp($topic(501, $H(1), null), $H(1));
check('a forum that sends no tags at all (before 2.13.0) changes none', $forumTags($H(1)) === ['g:dramat' => 4]);

$mem = tagsAttach($db, $cfgF, $H(1), 'x:ft-pl', 77001, TAG_ORIGIN_MEMBER, false);
$det = tagsDetach($db, $H(1), 'g:dramat', 77002, true);
$imp($topic(501, $H(1), [['slug' => 'dramatyczne', 'name' => 'Dramatyczne'], ['slug' => 'ft-pl', 'name' => 'FT PL']]), $H(1));
tagsForumReconcile($db, $cfgF);
check('a forum tag a moderator took off stays off; one a member added as well carries both marks',
      $mem['ok'] && $det['ok'] && !isset($forumTags($H(1))['g:dramat']) && ($forumTags($H(1))['x:ft-pl'] ?? 0) === 5, json_encode([$mem, $det, $forumTags($H(1))]));

$hide = forumDescHide($db, $client($k), forumDescTopic(['discussion_id' => 501, 'post_id' => 1501, 'hashes' => [$H(1)], 'visible' => false]), $H(1));
$st = $db->prepare("SELECT origin FROM hash_tags WHERE info_hash = ? AND tag = 'x:ft-pl'");
$st->execute([$H(1)]);
check('a withdrawn topic takes its forum tags off and leaves the member\'s', $hide['status'] === 'withdrawn' && $hft($H(1)) === [] && $forumTags($H(1)) === []
      && (int)$st->fetchColumn() === TAG_ORIGIN_MEMBER, json_encode([$hide, $hft($H(1)), $forumTags($H(1))]));

$ig = tagsForumDecide($db, $cfgF, 'forum_ignore', ['client' => $k, 'slug' => 'full-hd-1080p']);
check('an ignored forum tag comes off every torrent', $ig['ok'] && !isset($forumTags($H(2))['q:1080p']) && isset($forumTags($H(2))['x:ft-nowy']), json_encode($forumTags($H(2))));
$rt = tagsForumDecide($db, $cfgF, 'forum_target', ['client' => $k, 'slug' => 'full-hd-1080p', 'target' => 'q:2160p']);
check('choosing another match approves it and moves the torrents to it', $rt['ok'] && isset($forumTags($H(2))['q:2160p'])
      && (array_column($map(), 'state', 'forum_slug')['full-hd-1080p'] ?? '') === 'approved', json_encode([$rt, $forumTags($H(2))]));
check('… a match that is no tag is refused', tagsForumDecide($db, $cfgF, 'forum_target', ['client' => $k, 'slug' => 'full-hd-1080p', 'target' => 'nonsense'])['error'] === 'unknown'
      && tagsForumDecide($db, $cfgF, 'forum_approve', ['client' => 0, 'slug' => 'x'])['error'] === 'invalid');
tagsForumReconcile($db, ['tags_forum' => '0'] + $cfgF);
$offAll = $forumTags($H(2));
tagsForumReconcile($db, $cfgF);
check('with tags from the forum off in Settings none stays on a torrent, and they come back when it is on', $offAll === [] && isset($forumTags($H(2))['x:ft-nowy']),
      json_encode([$offAll, $forumTags($H(2))]));
tagsForumDecide($db, $cfgF, 'forum_import', ['client' => $k, 'on' => false]);
check('turning the forum\'s import off takes all its tags off; the matches stay', $forumTags($H(2)) === [] && count($map()) === 6, json_encode($map()));

$adm = tagsForumAdmin($db, $cfgF);
$mine = array_values(array_filter($adm['clients'], fn($x) => $x['id'] === $k))[0] ?? null;
$ids = array_column($adm['targets'], 'id');
check('the panel lists the forum with its tags, torrents and matches, and every tag one can match them to',
      $mine !== null && count($mine['rows']) === 6 && $mine['proposed'] === 1 && $mine['on'] === false
      && in_array('q:2160p', $ids, true) && in_array('g:dramat', $ids, true) && in_array('x:ft-pl', $ids, true) && !in_array('x:ft-czeka', $ids, true)
      && (array_column($mine['rows'], 'to', 'slug')['ft-czeka']['new'] ?? null) === true, json_encode($mine));

$page = testRoute('admin/tag_forum', ['panel' => true, 'cfg' => ['tags_enabled' => '1', 'tags_forum' => '1']])['json'] ?? [];
check('… and so does its page', !empty($page['manage']) && !empty($page['on']) && array_values(array_filter($page['clients'], static fn(array $x): bool => $x['id'] === $k))[0]['rows'] === $mine['rows'], json_encode($page['clients'] ?? $page));

$k2 = (int)apiClientCreate($db, 'ft1853-two', 'whitelist')['id'];
$db->prepare("INSERT INTO tag_forum_map (client_id, forum_slug, name, target, state, seen_at) VALUES (?, 'gone', 'Gone', 'x:ft-pl', 'approved', NOW())")->execute([$k2]);
$db->prepare("INSERT INTO hash_forum_tags (info_hash, client_id, forum_slug) VALUES (?, ?, 'gone')")->execute([$H(2), $k2]);
$db->prepare("DELETE FROM api_clients WHERE id = ?")->execute([$k2]);
tagsUsesTick($db);
$st = $db->prepare("SELECT (SELECT COUNT(*) FROM tag_forum_map WHERE client_id = ?) + (SELECT COUNT(*) FROM hash_forum_tags WHERE client_id = ?)");
$st->execute([$k2, $k2]);
check('a deleted key leaves no matches or forum tags behind', (int)$st->fetchColumn() === 0);

check('the forum map can be refreshed: proposals matched again, the approved put back', (function () use ($db, $cfg) {
    $r = tagsForumDecide($db, $cfg, 'forum_refresh', []);
    return !empty($r['ok']) && isset($r['n'], $r['added'], $r['removed']);
})());

check('forum tags PL and EN become the language tags', tagsForumAuto($db, 'PL', 'pl') === 'l:audio_pl' && tagsForumAuto($db, 'Angielski', 'angielski') === 'l:audio_en');

finish();
