<?php
require_once __DIR__ . '/_lib.php';
$root = dirname(__DIR__);
$db = getDb(); $cfg = getSettings($db); ensureSchema($db, $cfg);
setSettings($db, ['users_enabled' => '1', 'index_enabled' => '1', 'index_search_enabled' => '1', 'tracker_mode' => 'blacklist', 'wl_allow_description' => '1', 'wl_allow_source_url' => '1',
                  'wl_content_review' => '1', 'wl_edit_max_pending' => '9', 'rep_enabled' => '1', 'rep_mode' => 'thumbs', 'antispam_enabled' => '0', 'tags_enabled' => '1', 'index_protect_days' => '10',
                  'index_keep_saved' => '0', 'shout_system_lines' => '']);
$cfg = getSettings($db, true);
$GLOBALS['cfg'] = $cfg;
langInit([], 'en');

$who = [];
foreach (['ann', 'bea', 'cel', 'mod'] as $name) $who[$name] = userFindById($db, testAccount('mv_' . $name));
$db->exec("UPDATE user_groups SET permissions = JSON_MERGE_PATCH(permissions, '{\"content.submit\":true,\"content.propose\":true,\"content.view\":true,\"whitelist.view\":true}') WHERE slug = 'member'");
[$ann, $bea, $cel, $mod] = array_values($who);
$H = static fn(int $i): string => str_repeat('d4', 19) . sprintf('%02x', $i);
$one = static function (string $sql, array $args = []) use ($db) { $st = $db->prepare($sql); $st->execute($args); return $st->fetchColumn(); };
$row = static function (string $table, string $hash) use ($db): ?array { $st = $db->prepare("SELECT * FROM `$table` WHERE info_hash = ?"); $st->execute([$hash]); return $st->fetch(PDO::FETCH_ASSOC) ?: null; };
$text = "Restored from two prints.\nGenre: Comedy\nYear: 1921";
$indexed = static function (int $i, ?string $name = 'The Kid 1921 1080p') use ($db, $H): string {
    $db->prepare("INSERT INTO index_hashes (info_hash, name, last_seeders, meta_status, meta_fetched_at, total_size, files_count, piece_length, protected_until) VALUES (?, ?, 5, ?, NOW() - INTERVAL 3 DAY, 700000000, 2, 262144, NOW() + INTERVAL 5 DAY)")
       ->execute([$H($i), $name, $name === null ? 'none' : 'done']);
    if ($name !== null) $db->prepare("INSERT INTO index_files (info_hash, path, size) VALUES (?, 'The Kid/film.mkv', 699999000), (?, 'The Kid/napisy.srt', 1000)")->execute([$H($i), $H($i)]);
    return $H($i);
};
$described = static function (string $hash, array $by, string $words, string $status = 'approved') use ($db): void {
    $db->prepare("INSERT INTO hash_content (info_hash, description, description_format, source_url, content_status, content_user_id, content_credits, content_reviewed_at) VALUES (?, ?, 'bbcode', 'https://example.org/kid', ?, ?, ?, NOW())")
       ->execute([$hash, $words, $status, (int)$by['id'], contentCreditsStart((int)$by['id'], 1790000000)]);
};
$rated = static function (string $hash, int $n) use ($db, $cfg): void {
    for ($i = 0; $i < $n; $i++) $db->prepare("INSERT INTO hash_votes (info_hash, voter_type, voter_key, vote) VALUES (?, 'ip', ?, 1)")->execute([$hash, 'v' . $i]);
    repRecount($db, $hash, $cfg);
};
$seen = static function (string $hash) use ($db, $cfg, $row, $one): array {
    $c = richtextContentFor($db, $cfg, $hash, true);
    $wl = $row('whitelist', $hash);
    $r = $wl ?? $row('index_hashes', $hash) ?? [];
    $files = $db->prepare($wl ? "SELECT path, size FROM whitelist_files WHERE whitelist_id = (SELECT id FROM whitelist WHERE info_hash = ?) ORDER BY id" : "SELECT path, size FROM index_files WHERE info_hash = ? ORDER BY id");
    $files->execute([$hash]);
    return ['name' => $r['name'] ?? null, 'size' => $r['total_size'] ?? null, 'files' => $r['files_count'] ?? null, 'meta' => $r['meta_status'] ?? null, 'votes' => $r['votes_count'] ?? null,
            'score' => $r['score_x100'] ?? null, 'paths' => $files->fetchAll(PDO::FETCH_KEY_PAIR), 'text' => $c['description_html'], 'status' => $c['content_status'], 'author' => $c['author'],
            'link' => $c['source_url'], 'waiting' => (int)$one("SELECT COUNT(*) FROM wl_content_edits WHERE info_hash = ? AND status = 'pending'", [$hash])];
};

$roads = [
    'the panel\'s Index page'    => static fn(string $h) => indexPromote($db, $cfg, [$h]),
    'the public form, hash only' => static fn(string $h) => whitelistAddHashes($db, $cfg, [['hash' => $h, 'name' => null, 'input' => $h]], ['source' => 'web', 'ip' => '10.0.0.1']),
    'a partner\'s API'           => static fn(string $h) => whitelistAddHashes($db, $cfg, [['hash' => $h, 'name' => 'the.kid', 'input' => $h]], ['source' => 'forum', 'ip' => '']),
    'an accepted request'        => static function (string $h) use ($db, $cfg, $ann, $mod) {
        $db->prepare("INSERT INTO wl_requests (info_hash, name, user_id, status, open_slot, created_at) VALUES (?, 'The Kid', ?, 'open', 1, NOW())")->execute([$h, (int)$ann['id']]);
        return wlReqDecide($db, $cfg, (int)$db->lastInsertId(), 'approve', '', (int)$mod['id']);
    },
];
$i = 0;
foreach ($roads as $road => $go) {
    $h = $indexed(++$i);
    $described($h, $ann, $text);
    $rated($h, 7);
    contentAttach($db, $cfg, $h, ['description' => "$text\nRuntime: 68 min", 'kind' => 'edit'], $bea, '');
    $before = $seen($h);
    $go($h);
    $after = $seen($h);
    $db->prepare("DELETE FROM index_hashes WHERE info_hash = ?")->execute([$h]);
    check("to the whitelist, by $road: the same description, link, author, proposal, name, size, files and rating", $before['votes'] === 7 && $before['waiting'] === 1 && $before['text'] !== ''
          && $after === $before && $seen($h) === $before && $row('hash_content', $h) === null, json_encode([$before, $after], JSON_UNESCAPED_UNICODE));
    $wl = $row('whitelist', $h);
    $db->prepare("UPDATE whitelist SET scrape_seeders = 4 WHERE info_hash = ?")->execute([$h]);
    whitelistRemove($db, $cfg, [(int)$wl['id']]);
    check('… off it again, nothing is missing either', $row('whitelist', $h) === null && $seen($h) === $before, json_encode($seen($h), JSON_UNESCAPED_UNICODE));
    $go($h);
    check('… and back once more', $row('whitelist', $h) !== null && $seen($h) === $before);
}
$h = $H(1);
$found = indexSearchCatalogue($db, $cfg, ['search' => 'The Kid', 'include_whitelist' => true, 'per_page' => 50]);
check('the one registered by its hash alone is still found by its name', in_array($H(2), array_column($found['rows'], 'info_hash'), true) && $row('whitelist', $H(2))['name'] === 'The Kid 1921 1080p', json_encode(array_column($found['rows'], 'name')));
$edit = contentEditById($db, (int)$one("SELECT id FROM wl_content_edits WHERE info_hash = ? AND status = 'pending'", [$h]));
whitelistRemove($db, $cfg, [(int)$row('whitelist', $h)['id']]);
$edit = contentEditById($db, (int)$edit['id']);
check('a proposal made on the whitelist can be applied after the torrent left it', contentEditApply($db, $cfg, $edit) && str_contains($seen($h)['text'], '68 min') && $seen($h)['author'] === 'mv_ann');
check('… once: a second moderator is told it is gone, and the credits are not counted twice', contentEditApply($db, $cfg, $edit) === false
      && count(contentCreditsDecode($row('hash_content', $h)['content_credits'])) === 2);
$told = (int)$one("SELECT COUNT(*) FROM user_notifications WHERE user_id = ?", [(int)$bea['id']]);
contentEditReject($db, $cfg, $edit);
check('… and turning it down afterwards changes nothing and tells nobody', $one("SELECT status FROM wl_content_edits WHERE id = ?", [(int)$edit['id']]) === 'applied'
      && (int)$one("SELECT COUNT(*) FROM user_notifications WHERE user_id = ?", [(int)$bea['id']]) === $told);
setSettings($db, ['tracker_mode' => 'whitelist']);
$white = getSettings($db, true);
$db->prepare("DELETE FROM index_hashes WHERE info_hash = ?")->execute([$H(3)]);
whitelistRemove($db, $white, [(int)$row('whitelist', $H(3))['id']]);
check('while the tracker serves the whitelist only, a removed torrent is gone from the index as well; its words wait for it', $row('index_hashes', $H(3)) === null && $row('hash_content', $H(3))['description'] === $text);
setSettings($db, ['tracker_mode' => 'blacklist']);
$cfg = $GLOBALS['cfg'] = getSettings($db, true);

$h = $indexed(20);
$db->prepare("INSERT INTO whitelist (info_hash, name, source, description, description_format, content_status, content_user_id, content_reviewed_at) VALUES (?, 'Both', 'web', 'the text on the whitelist', 'bbcode', 'approved', ?, NOW())")->execute([$h, (int)$cel['id']]);
$described($h, $ann, 'the older text of the index');
check('until they are put together the whitelist\'s text is the one that shows', str_contains($seen($h)['text'], 'the text on the whitelist'));
$moved = contentHomesTick($db, $cfg);
$old = $db->query("SELECT description, user_id, status, note FROM wl_content_edits WHERE info_hash = '$h'")->fetch(PDO::FETCH_ASSOC);
check('… and it stays; the other one is kept with the replaced versions', $moved === 1 && $row('hash_content', $h) === null && $seen($h)['author'] === 'mv_cel'
      && $old === ['description' => 'the older text of the index', 'user_id' => (int)$ann['id'], 'status' => 'rejected', 'note' => CONTENT_ARCHIVE_NOTE], json_encode($old));
$h = $indexed(21);
$db->prepare("INSERT INTO whitelist (info_hash, name, source) VALUES (?, 'Hidden until now', 'web')")->execute([$h]);
$described($h, $ann, $text);
check('a description hidden by a registration of before shows at once, and the author may take it down', $seen($h)['author'] === 'mv_ann'
      && contentRecordFor($db, $h)['kind'] === 'idx' && contentHomesTick($db, $cfg) === 1 && contentRecordFor($db, $h)['kind'] === 'wl' && $seen($h)['author'] === 'mv_ann');
$db->prepare("INSERT INTO hash_content (info_hash, description, content_status) VALUES (?, 'left behind', 'approved')")->execute([$h]);
factsTick($db);
check('two texts are not read again and again for the facts', factsTick($db) === 0 && $one("SELECT src FROM desc_facts WHERE info_hash = ?", [$h]) === 'wl');
$db->prepare("DELETE FROM hash_content WHERE info_hash = ?")->execute([$h]);

$h = $indexed(30);
$described($h, $ann, $text);
whitelistAddHashes($db, $cfg, [['hash' => $h, 'name' => 'Held', 'input' => $h]], ['source' => 'api', 'review' => 'pending']);
check('while a registration waits for a person, the torrent in the index keeps its description', contentRecordFor($db, $h)['kind'] === 'idx' && $seen($h)['author'] === 'mv_ann');
$db->prepare("UPDATE whitelist SET review_status = 'approved' WHERE info_hash = ?")->execute([$h]);
contentMoveToWhitelist($db, $cfg, [$h]);
check('… and takes it along when it is accepted', contentRecordFor($db, $h)['kind'] === 'wl' && $seen($h)['author'] === 'mv_ann');
$h = $indexed(31);
$db->prepare("INSERT INTO whitelist (info_hash, name, source, review_status) VALUES (?, 'Turned down', 'api', 'rejected')")->execute([$h]);
$r = contentAttach($db, $cfg, $h, ['description' => 'the first words'], $bea, '');
check('the first words about a torrent whose registration was turned down go where the reader of the index sees them', $r['ok'] && $r['kind'] === 'idx' && $row('whitelist', $h)['description'] === null, json_encode($r));

$client = (int)apiClientCreate($db, 'moves', 'whitelist')['id'];
$forum = static function (int $i, string $words, string $audience, ?string $asSent = null) use ($db, $H, $client): string {
    $db->prepare("INSERT INTO whitelist (info_hash, name, source, description, description_format, content_status) VALUES (?, 'From the forum', 'forum', ?, 'flarum', 'approved')")->execute([$H($i), $words]);
    $db->prepare("INSERT INTO forum_descs (info_hash, client_id, discussion_id, audience, import_sha) VALUES (?, ?, 1, ?, ?)")->execute([$H($i), $client, $audience, forumDescSha('flarum', $asSent ?? $words)]);
    return $H($i);
};
$own = $forum(40, 'as the forum sent it', 'guests');
$changed = $forum(41, 'changed here since', 'guests', 'as the forum sent it');
$members = $forum(42, 'changed here, for members', 'members', 'for members');
whitelistDeleteRows($db, [(int)$row('whitelist', $own)['id'], (int)$row('whitelist', $changed)['id'], (int)$row('whitelist', $members)['id']]);
check('the forum\'s own text leaves with the registration and one changed here stays', $row('hash_content', $own) === null && $row('hash_content', $changed)['description'] === 'changed here since');
check('… but what the forum shows to its members only is not published: a moderator can still find it', ($row('hash_content', $members)['description'] ?? null) === null
      && $one("SELECT description FROM wl_content_edits WHERE info_hash = ? AND status = 'rejected'", [$members]) === 'changed here, for members');
$h = $indexed(43);
$described($h, $ann, $text);
indexPromote($db, $cfg, [$h]);
whitelistBan($db, $cfg, [$h], ['source' => 'admin', 'reason' => 'x']);
whitelistRemove($db, $cfg, [(int)$row('whitelist', $h)['id']]);
$hidden = richtextContentFor($db, $cfg, $h);
whitelistUnban($db, $cfg, $h);
check('a banned torrent taken off the whitelist does not publish its description, and has it again when the ban is lifted', $hidden['description_html'] === '' && $row('hash_content', $h)['content_status'] === 'approved'
      && $row('index_hashes', $h) === null && $seen($h)['author'] === 'mv_ann', json_encode($row('hash_content', $h)));

$h = $indexed(50);
$described($h, $ann, 'Directed by Jan Kowalsky, 1998');
contentAttach($db, $cfg, $h, ['description' => 'Directed by Jan Kowalski, 1998', 'kind' => 'edit'], $bea, '');
contentAttach($db, $cfg, $h, ['description' => 'Directed by Jan Kowalsky, 1999', 'kind' => 'edit'], $cel, '');
[$first, $second] = array_map(fn($id) => contentEditById($db, (int)$id), $db->query("SELECT id FROM wl_content_edits WHERE info_hash = '$h' ORDER BY id")->fetchAll(PDO::FETCH_COLUMN));
$cur = static fn() => contentRowById($db, 'idx', (int)$row('hash_content', $h)['id']);
$fresh = [contentEditStale($cur(), $first), contentEditStale($cur(), $second)];
contentEditApply($db, $cfg, $first);
check('of two proposals written on one version, the second is known for old once the first is in', $fresh === [false, false] && contentEditStale($cur(), $second) === true && contentEditStale($cur(), ['base_sha' => null] + $second) === false);
$late = contentAttach($db, $cfg, $h, ['description' => 'Directed by Jan Kowalski in 1998', 'kind' => 'edit', 'base' => contentSha(['description_format' => 'bbcode', 'description' => 'Directed by Jan Kowalsky, 1998', 'source_url' => 'https://example.org/kid'])], $cel, '');
$third = contentEditById($db, (int)$one("SELECT MAX(id) FROM wl_content_edits WHERE info_hash = ?", [$h]));
check('… and so is one sent from an editor that was opened before the change', $late['ok'] && contentEditStale($cur(), $third) === true);
$db->exec("UPDATE wl_content_edits SET whitelist_id = 999999, hash_content_id = NULL WHERE id = " . (int)$third['id']);
$moved = contentHomesTick($db, $cfg);
check('a proposal whose whitelist row was deleted before finds its torrent again', $moved === 1 && contentEditById($db, (int)$third['id'])['target_id'] === (int)$row('hash_content', $h)['id'] && contentHomesTick($db, $cfg) === 0);

$h = $indexed(51);
preg_match("/new PDO\\(\\s*'([^']+)',\\s*'([^']*)',\\s*'([^']*)'/", (string)file_get_contents("$root/config/database.php"), $way);
$quick = new class($way[1], $way[2], $way[3], [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]) extends PDO {
    public $then = null;
    public function prepare(string $query, array $options = []): PDOStatement|false {
        if ($this->then && str_starts_with($query, 'UPDATE `hash_content` SET source_url')) { $then = $this->then; $this->then = null; $then(); }
        return parent::prepare($query, $options);
    }
};
$other = null;
$quick->then = static function () use (&$other, $db, $cfg, $h, $ann): void { $other = contentAttach($db, $cfg, $h, ['description' => 'a moment sooner'], $ann, ''); };
$r = contentAttach($quick, $cfg, $h, ['description' => 'a moment later'], $bea, '');
check('two people who write the first description at the same moment both keep their words', ($other['saved'] ?? null) === true && ($r['proposed'] ?? null) === true && $row('hash_content', $h)['description'] === 'a moment sooner'
      && $one("SELECT description FROM wl_content_edits WHERE info_hash = ?", [$h]) === 'a moment later', json_encode([$other, $r]));

$bad = $indexed(60);
$good = $indexed(61);
$db->prepare("INSERT INTO banned_hashes (info_hash, reason, source) VALUES (?, 'x', 'admin')")->execute([$bad]);
$r = indexPromote($db, $cfg, [$bad, $good]);
check('promoting counts what is on the whitelist now, not what was asked', $r['promoted'] === 1 && $r['summary']['banned'] === 1 && $row('index_hashes', $bad)['promoted_at'] === null && $row('index_hashes', $good)['promoted_at'] !== null
      && indexPromote($db, $cfg, [$bad])['promoted'] === 0, json_encode($r));
whitelistAddHashes($db, $cfg, [['hash' => $H(62), 'name' => null, 'input' => $H(62)]], ['source' => 'web']);
$w = $row('whitelist', $H(62));
check('a torrent registered by a hash nobody can name is looked up, after everything else', $w['meta_status'] === 'pending' && (int)$w['meta_priority'] === -1);
$db->prepare("INSERT INTO index_hashes (info_hash, name, meta_status, total_size, files_count) VALUES (?, 'Named by a partner', 'done', 5, 1)")->execute([$H(63)]);
whitelistAddHashes($db, $cfg, [['hash' => $H(63), 'name' => null, 'input' => $H(63)]], ['source' => 'admin', 'auto_meta' => true]);
$w = $row('whitelist', $H(63));
check('… and one the index knows by name only keeps the name while its files are being read', $w['name'] === 'Named by a partner' && $w['meta_status'] === 'pending' && (int)$w['total_size'] === 5);

$db->prepare("INSERT INTO whitelist (info_hash, source) VALUES (?, 'web'), (?, 'web')")->execute([$indexed(64), $H(65)]);
$ticks = [whitelistNamelessTick($db, $cfg), whitelistNamelessTick($db, $cfg)];
check('… and so are those registered before, once', $ticks === [2, 0] && $row('whitelist', $H(64))['name'] === 'The Kid 1921 1080p' && $row('whitelist', $H(64))['meta_status'] === 'done'
      && $row('whitelist', $H(65))['meta_status'] === 'pending', json_encode($ticks));

$h = $indexed(70);
$t = tagsCreate($db, $cfg, 'silent film', (int)$ann['id'], true);
$tag = 'x:' . $db->query("SELECT slug FROM tags WHERE name = 'silent film'")->fetchColumn();
tagsAttach($db, $cfg, $h, $tag, (int)$ann['id'], 1, false);
$db->prepare("INSERT INTO hash_tags (info_hash, tag, origin, created_at) VALUES (?, 'x:from-the-forum', 4, NOW())")->execute([$h]);
$db->exec("UPDATE tags SET created_at = NOW() - INTERVAL 1 DAY");
$db->prepare("UPDATE index_hashes SET protected_until = NOW() - INTERVAL 1 DAY, last_seen = NOW() - INTERVAL 11 DAY WHERE info_hash = ?")->execute([$h]);
indexPrune($db, $cfg, null, true);
tagsUsesTick($db);
$uses = static fn(): int => (int)$one("SELECT uses FROM tags WHERE CONCAT('x:', slug) = ?", [$tag]);
$away = [$row('index_hashes', $h), $uses(), $db->query("SELECT GROUP_CONCAT(tag) FROM hash_tags WHERE info_hash = '$h'")->fetchColumn()];
$indexed(70);
tagsUsesTick($db);
check('a tag a person added waits for a torrent that is away, uncounted, and is there when it comes back; the forum\'s goes', $away === [null, 0, $tag] && $uses() === 1
      && array_column(tagsForHashes($db, [$h], null, false)[$h]['add'], 'id') === [$tag], json_encode([$away, $uses()]));

finish();
