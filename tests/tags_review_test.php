<?php
require_once __DIR__ . '/_lib.php';
[$db, $cfg] = testStart();
$root = dirname(__DIR__);
require_once $root . '/includes/settings_catalog.php';

tagsUsesTick($db);

check('a tag on a torrent can wait, and every change is logged', schemaColumnExists($db, 'hash_tags', 'pending')
      && schemaTableExists($db, 'hash_tag_log') && schemaColumnExists($db, 'hash_tags', 'pending') && ($cfg['tags_add_review'] ?? null) === 'open');
$in = implode(',', array_fill(0, count(TAGS_BASE), '?'));
$st = $db->prepare("SELECT slug, name, color, status FROM tags WHERE slug IN ($in)");
$st->execute(array_keys(TAGS_BASE));
$base = $st->fetchAll(PDO::FETCH_UNIQUE | PDO::FETCH_ASSOC);
check('thirty-seven base tags, approved, each in the colour of its kind', count(TAGS_BASE) === 37 && count($base) === 37
      && ($base['napisy-wtopione']['name'] ?? '') === 'Napisy wtopione' && ($base['imax']['color'] ?? '') === '#ffd54f'
      && !array_filter($base, fn($b) => $b['status'] !== 'approved'), json_encode(array_diff(array_keys(TAGS_BASE), array_keys($base))));
check('… and every base tag is found by its name', !array_filter(array_keys(TAGS_BASE), fn($s) => (tagsNamed($db, TAGS_BASE[$s][0])['slug'] ?? '') !== $s));

$H = fn(int $i): string => str_repeat('fe57', 9) . sprintf('%04x', $i);
$tidy = function () use ($db, $H): void {
    foreach ([1, 2, 3] as $i) {
        foreach (['hash_tags', 'hash_tag_blocks', 'hash_tag_log', 'whitelist'] as $tbl) $db->prepare("DELETE FROM $tbl WHERE info_hash = ?")->execute([$H($i)]);
    }
};
$tidy();
register_shutdown_function($tidy);
foreach ([1, 2] as $i) {
    $db->prepare("INSERT INTO whitelist (info_hash, name, source, created_at, banned, probe_status) VALUES (?, ?, 'forum', NOW(), 0, 'passed')")
       ->execute([$H($i), 'Zyx Tag Test ' . $i]);
}

$sug = tagsSuggest($db, $H(1), 'Zyx.Movie.2020.EXTENDED.IMAX.1080p.HardSub', 'Lektor: IVO. Produkcja: Polska. To nie jest live.', ['x:imax']);
$ids = array_column($sug, 'id');
check('suggestions: the base tags whose words are in the name first, then in the description; what the torrent has is left out',
      array_slice($ids, 0, 2) === ['x:extended', 'x:napisy-wtopione'] && in_array('x:lektor-ivo', $ids, true) && in_array('x:polska-produkcja', $ids, true)
      && !in_array('x:imax', $ids, true) && !in_array('x:koncert', $ids, true) && ($sug[0]['w'] ?? '') === 'extended', json_encode($sug));
$db->prepare("INSERT IGNORE INTO hash_tag_blocks (info_hash, tag, blocked_by, created_at) VALUES (?, 'x:extended', NULL, NOW())")->execute([$H(1)]);
check('… a tag a moderator took off is not suggested again', !in_array('x:extended', array_column(tagsSuggest($db, $H(1), 'Zyx.EXTENDED', '', []), 'id'), true));
check('the tag search knows the base words', in_array('x:napisy-wtopione', array_column(tagsSearch($db, $cfg, 'hardsub'), 'id'), true)
      && in_array('x:3d', array_column(tagsSearch($db, $cfg, 'sbs'), 'id'), true));

$cfgA = ['tags_add_review' => 'approve', 'tags_max_per_torrent' => '40'] + $cfg;
$a1 = tagsAttach($db, $cfgA, $H(1), 'x:imax', 77101, TAG_ORIGIN_MEMBER, false, true);
$a2 = tagsAttach($db, $cfgA, $H(2), 'x:3d', 77102, TAG_ORIGIN_MEMBER, false, true);
tagsLog($db, $H(1), 'x:imax', 'add', 77101);
tagsLog($db, $H(2), 'x:3d', 'add', 77102);
$seen = fn(?int $viewer, bool $mod, int $i): array => array_combine(array_column($rows = tagsForHashes($db, [$H($i)], $viewer, $mod)[$H($i)]['add'] ?? [], 'id'),
                                                                   array_map(fn($c) => $c['p'] ?? 0, $rows));
check('a member\'s tag that waits: its author and the moderators see it dashed, nobody else, and no filter finds it',
      $a1['ok'] && $a1['pending'] === true && $seen(77101, false, 1) === ['x:imax' => 1] && $seen(77102, false, 1) === [] && $seen(null, false, 1) === []
      && $seen(5, true, 1) === ['x:imax' => 1] && !in_array($H(1), tagsFilterExplicit($db, ['x:imax'])['hashes'] ?? [], true), json_encode([$a1, $seen(77101, false, 1)]));
$adm = tagsChangesAdmin($db, $cfgA);
$mine = array_values(array_filter($adm['pending'], fn($r) => in_array($r['hash'], [$H(1), $H(2)], true)));
check('the panel lists what waits, with the torrent and the tag as a chip', count($mine) === 2 && $adm['review'] === 'approve' && $adm['n_pending'] >= 2
      && ($mine[0]['torrent'] ?? '') === 'Zyx Tag Test 1' && ($mine[0]['chip']['l'] ?? '') === 'IMAX', json_encode($mine));
$ok = tagsChangesAction($db, 'change_approve', [['hash' => $H(1), 'tag' => 'x:imax']], null);
$no = tagsChangesAction($db, 'change_reject', [['hash' => $H(2), 'tag' => 'x:3d']], null);
check('approving shows it to everyone and filters find it; rejecting takes it off',
      $ok === ['ok' => true, 'n' => 1] && $no === ['ok' => true, 'n' => 1] && $seen(null, false, 1) === ['x:imax' => 0]
      && in_array($H(1), tagsFilterExplicit($db, ['x:imax'])['hashes'] ?? [], true) && $seen(5, true, 2) === [], json_encode([$ok, $no, $seen(null, false, 1)]));
$again = tagsAttach($db, $cfgA, $H(1), 'x:imax', 77102, TAG_ORIGIN_MEMBER, false, true);
$mod = tagsAttach($db, $cfgA, $H(2), 'x:kolekcja', 77102, TAG_ORIGIN_MEMBER, false, true);
$modOn = tagsAttach($db, $cfgA, $H(2), 'x:kolekcja', 5, TAG_ORIGIN_MODERATOR, true, false);
check('a tag already on the torrent does not wait again, and a moderator adding a waiting one makes it visible',
      $again['pending'] === false && $mod['pending'] === true && $modOn['pending'] === false && $seen(null, false, 2) === ['x:kolekcja' => 0]);
$rm = tagsChangesAction($db, 'change_remove', [['hash' => $H(2), 'tag' => 'x:kolekcja']], null);
$recent = array_values(array_filter(tagsChangesAdmin($db, $cfgA)['recent'], fn($r) => in_array($r['hash'], [$H(1), $H(2)], true)));
check('a moderator can take a tag off from the list; the log says who did what, newest first',
      $rm === ['ok' => true, 'n' => 1] && $seen(null, false, 2) === [] && array_column($recent, 'action') === ['remove', 'reject', 'approve', 'add', 'add']
      && $recent[2]['still'] === 0 && $recent[0]['still'] === null && ($recent[3]['chip']['l'] ?? '') === '3D', json_encode($recent));
check('bad items are skipped', tagsChangesAction($db, 'change_approve', [['hash' => 'nope', 'tag' => 'x:imax'], 'x', ['hash' => $H(1), 'tag' => 'bad tag']], null) === ['ok' => true, 'n' => 0]);

$forum = (int)apiClientCreate($db, 'forum 1857', 'whitelist')['id'];
$db->exec("UPDATE api_clients SET tags_import = 1 WHERE id = $forum");
$waits = str_repeat('1857', 10);
$db->exec("INSERT INTO whitelist (info_hash, name, source, ip, ip_bucket) VALUES ('$waits', 'waits', 'admin', '', '')");
$db->exec("INSERT INTO tag_forum_map (client_id, forum_slug, name, target, state, seen_at) VALUES ($forum, 'f1857', 'F', 'q:1080p', 'approved', NOW())");
$db->exec("INSERT INTO hash_forum_tags (info_hash, client_id, forum_slug) VALUES ('$waits', $forum, 'f1857')");
$db->exec("INSERT INTO hash_tags (info_hash, tag, origin, created_at, pending) VALUES ('$waits', 'q:1080p', 1, NOW(), 1)");
$db->exec("INSERT INTO hash_tag_log (info_hash, tag, action, created_at) VALUES ('$waits', 'q:1080p', 'add', NOW() - INTERVAL 91 DAY), ('$waits', 'q:720p', 'add', NOW() - INTERVAL 89 DAY)");
tagsForumReconcile($db, ['tags_enabled' => '1', 'tags_forum' => '1'], $waits);
tagsUsesTick($db);
check('the forum and the log keep to the rules: a forum tag never waits, the log keeps 90 days',
      (int)$db->query("SELECT pending FROM hash_tags WHERE info_hash = '$waits'")->fetchColumn() === 0
      && $db->query("SELECT GROUP_CONCAT(tag) FROM hash_tag_log WHERE info_hash = '$waits'")->fetchColumn() === 'q:720p');
foreach (['whitelist', 'hash_tags', 'hash_tag_log', 'hash_forum_tags'] as $t) $db->exec("DELETE FROM $t WHERE info_hash = '$waits'");
$db->exec("DELETE FROM tag_forum_map WHERE client_id = $forum");
$db->exec("DELETE FROM api_clients WHERE id = $forum");

$bad = array_filter(array_keys(TAGS_BASE), fn($s) => (tagsNamed($db, TAGS_BASE[$s][0])['slug'] ?? '') !== $s);
check('base tags: 37, each found by its name, the streaming services among them, seeded again once',
      count(TAGS_BASE) === 37 && !$bad && isset(TAGS_BASE['netflix'], TAGS_BASE['disney'], TAGS_BASE['hbo-max'], TAGS_BASE['canal'])
      && !schemaOnce($db, 'v113_base_tags'), json_encode($bad));
check('a base tag is suggested by its new words', (function () use ($db) {
    tagsSeedBase($db);
    $s = tagsSuggest($db, str_repeat('d1', 20), 'Show.S01.1080p.AMZN.WEB-DL', '', []);
    return in_array('x:amazon-prime', array_column($s, 'id'), true);
})());

finish();
