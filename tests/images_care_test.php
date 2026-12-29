<?php
require_once __DIR__ . '/_lib.php';
$root = dirname(__DIR__);
$db = getDb(); $cfg = getSettings($db); ensureSchema($db, $cfg);
setSettings($db, ['users_enabled' => '1', 'site_url' => 'https://pics.test/', 'wl_allow_description' => '1', 'wl_content_review' => '1', 'images_per_day' => '0', 'images_per_day_mb' => '0',
                  'images_quota_mb' => '0', 'lists_enabled' => '1', 'profile_bio_enabled' => '1', 'comments_enabled' => '1', 'antispam_enabled' => '0', 'desc_max_images' => '20']);
$cfg = getSettings($db, true);
$GLOBALS['cfg'] = $cfg;
langInit([], 'en');

$png = static function (int $w, int $h, ?callable $paint = null): string {
    $im = imagecreatetruecolor($w, $h);
    imagealphablending($im, false);
    imagesavealpha($im, true);
    for ($i = 0; $i < 60; $i++) imagefilledrectangle($im, random_int(0, $w), random_int(0, $h), random_int(0, $w), random_int(0, $h), imagecolorallocatealpha($im, random_int(0, 255), random_int(0, 255), random_int(0, 255), random_int(0, 100)));
    if ($paint) $im = $paint($im) ?? $im;
    ob_start();
    imagepng($im);
    return (string)ob_get_clean();
};
$jpeg = static function (int $w, int $h, bool $progressive) use ($png): string {
    $im = imagecreatefromstring($png($w, $h));
    imageinterlace($im, $progressive);
    ob_start();
    imagejpeg($im, null, 80);
    return (string)ob_get_clean();
};
$same = static function (string $a, string $b): bool {
    [$x, $y] = [imagecreatefromstring($a), imagecreatefromstring($b)];
    foreach ([$x, $y] as $im) if (!imageistruecolor($im)) imagepalettetotruecolor($im);
    if (imagesx($x) !== imagesx($y) || imagesy($x) !== imagesy($y)) return false;
    for ($i = 0; $i < imagesx($x); $i += 3) for ($j = 0; $j < imagesy($x); $j += 3) if (imagecolorat($x, $i, $j) !== imagecolorat($y, $i, $j)) return false;
    return true;
};

$plain = $png(200, 160);
$indexed = $png(200, 160, static function ($im) { imagetruecolortopalette($im, false, 32); imagecolortransparent($im, 3); return $im; });
$part = static fn(string $type, string $data): string => pack('N', strlen($data)) . $type . $data . pack('N', crc32($type . $data));
$text = $part('zTXt', "Comment\0\0" . gzcompress(str_repeat('A', 8000000), 9));
$bomb = substr($plain, 0, 33) . str_repeat($text, 60) . substr($plain, 33);
$kept = (string)userMediaPngEssence($bomb);
preg_match_all('/(?:IHDR|PLTE|tRNS|IDAT|IEND|zTXt|gAMA|tEXt)/', $kept, $names);
check('a PNG is opened without its text: sixty blocks that unpack to eight megabytes each are gone before that', strlen($bomb) > 400000 && strlen($kept) <= strlen($plain) && !str_contains($kept, 'zTXt'), strlen($bomb) . ' ' . strlen($kept));
check('… and the picture in it is the same, with its transparency and with a palette', $same($kept, $plain) && $same((string)userMediaPngEssence($indexed), $indexed)
      && imagesProcess($bomb, $cfg)['ok'] === true);
$took = static function (string $bytes) use ($cfg): float {
    $best = INF;
    for ($i = 0; $i < 3; $i++) {
        $t0 = microtime(true);
        imagesProcess($bytes, $cfg);
        $best = min($best, microtime(true) - $t0);
    }
    return $best;
};
[$slow, $quick] = [$took($bomb), $took($plain)];
check('… and takes about as long as the picture alone', $slow < 5 * $quick + 0.05, round($slow, 3) . ' s against ' . round($quick, 3) . ' s');
check('a PNG cut in the middle is no picture', (imagesProcess(substr($plain, 0, intdiv(strlen($plain), 2)), $cfg)['error'] ?? '') === 'api.media.unreadable');
$scans = $jpeg(300, 200, true);
$last = strrpos($scans, "\xFF\xDA");
$many = substr($scans, 0, $last) . str_repeat(substr($scans, $last, -2), 200) . "\xFF\xD9";
check('a JPEG that draws itself two hundred times over is refused', substr_count($scans, "\xFF\xDA") > 5 && (imagesProcess($many, $cfg)['error'] ?? '') === 'api.media.too_big_to_process', json_encode(imagesProcess($many, $cfg)));
$ok = [];
foreach (['png' => $plain, 'palette' => $indexed, 'jpeg' => $jpeg(300, 200, false), 'progressive' => $scans] as $k => $bytes) $ok[$k] = imagesProcess($bytes, $cfg)['ok'] ?? false;
ob_start(); imagewebp(imagecreatefromstring($plain)); $ok['webp'] = imagesProcess((string)ob_get_clean(), $cfg)['ok'] ?? false;
ob_start(); imagegif(imagecreatefromstring($plain)); $ok['gif'] = imagesProcess((string)ob_get_clean(), $cfg)['ok'] ?? false;
check('… and every ordinary kind still passes', !in_array(false, $ok, true), json_encode($ok));

$file = tempnam(sys_get_temp_dir(), 'pic');
file_put_contents($file, $plain);
$other = static function () use ($root, $file): string {
    $code = "foreach (['config/app.php','config/database.php','includes/settings.php','includes/functions.php','includes/usermedia.php'] as \$f) require_once \$f;"
          . "echo json_encode(array_diff_key(userMediaPrepare(file_get_contents(\$argv[1]), ['media_decode_max' => '2'], 500), ['im' => 1]));";
    $p = proc_open([PHP_BINARY, '-r', $code, '--', $file], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $root);
    $out = stream_get_contents($pipes[1]) . stream_get_contents($pipes[2]);
    proc_close($p);
    return $out;
};
$second = fopen("$root/config/media_decode_2.lock", 'c');
flock($second, LOCK_EX | LOCK_NB);
$full = json_decode($other(), true);
flock($second, LOCK_UN);
$free = json_decode($other(), true);
check('no more pictures are processed at once than Settings say: the next one is asked to wait, and gets in when a place is free',
      ($full['status'] ?? 0) === 503 && ($full['error'] ?? '') === 'api.media.busy' && ($free['ok'] ?? false) === true, json_encode([$full, $free]));
fclose($second);
unlink($file);

imagesRefsEnsure($db, $cfg);
$people = [];
foreach (['ann', 'bob', 'eve'] as $n) $people[$n] = userFindById($db, testAccount('care_' . $n));
[$ann, $bob, $eve] = array_values($people);
$put = static fn(array $who, int $w = 210, int $h = 140): array => imagesStore($db, $cfg, (int)$who['id'], $png($w, $h), 'p.png')['row'];
$at = static fn(array $r): string => imagesUrl($cfg, (int)$r['id'], (int)$r['w'], (int)$r['h'], 'webp');
$sees = static fn(array $r, ?array $who): bool => imagesServe($db, (int)$r['id'], (int)$r['w'], (int)$r['h'], 'webp', false, $who ? (int)$who['id'] : null, false) !== null;
$row = static fn(array $r): ?array => imagesRow($db, (int)$r['id']);
$write = static function (string $sql, array $args, string $kind) use ($db, $cfg): int {
    $db->prepare($sql)->execute($args);
    $id = (int)$db->lastInsertId();
    imagesRefsTouch($db, $cfg, $kind, (string)$id);
    return $id;
};
$H = static fn(int $i): string => str_repeat('ce', 19) . sprintf('%02x', $i);
$describe = static function (int $i, array $who, string $text, string $status = 'pending') use ($write, $H): int {
    return $write("INSERT INTO hash_content (info_hash, description, description_format, content_status, content_user_id, content_credits, content_reviewed_at) VALUES (?, ?, 'bbcode', ?, ?, ?, IF(? = 'approved', NOW(), NULL))",
                  [$H($i), $text, $status, (int)$who['id'], contentCreditsStart((int)$who['id']), $status], 'idx');
};
$pair = [min((int)$ann['id'], (int)$bob['id']), max((int)$ann['id'], (int)$bob['id'])];
$db->prepare("INSERT INTO message_threads (u_low, u_high) VALUES (?, ?)")->execute($pair);
$thread = (int)$db->lastInsertId();
$tell = static fn(array $from, string $text): int => $write("INSERT INTO user_messages (thread_id, sender_id, body, body_format) VALUES (?, ?, ?, 'bbcode')", [$thread, (int)$from['id'], $text], 'pm');

$secret = $put($ann);
$tell($ann, 'only for you [img]' . $at($secret) . '[/img]');
$odd = 'https://pics.test/i/' . $secret['id'] . '-1x1.webp';
$write("INSERT INTO user_lists (user_id, name, slug, description, description_format, visibility) VALUES (?, 'x', ?, ?, 'bbcode', 'private')", [(int)$eve['id'], 'x' . $secret['id'], "see $odd"], 'list');
$write("INSERT INTO shouts (user_id, body, body_format) VALUES (?, ?, 'bbcode')", [(int)$eve['id'], "see $odd"], 'shout');
$db->prepare("UPDATE users SET bio = ? WHERE id = ?")->execute(["see $odd", (int)$eve['id']]);
imagesRefsTouch($db, $cfg, 'bio', (string)$eve['id']);
check('naming somebody\'s private picture in a list, a shout and a profile shows it to nobody', $sees($secret, $ann) && $sees($secret, $bob) && !$sees($secret, $eve) && !$sees($secret, null));
$says = __('api.images.place_not_yours');
check('… and such a text is refused when it is saved, in every place',
      imagesPlaceCheck($db, $cfg, 'pm', "see $odd", 'bbcode', $eve) === $says && imagesPlaceCheck($db, $cfg, 'shout', "[code]{$odd}[/code]", 'bbcode', $eve) === $says
      && listDescProblem("see $odd", 'bbcode', $cfg, $db, $eve)['code'] === 'images' && contentAttach($db, $cfg, $H(90), ['description' => "see $odd"], $eve, '')['ok'] === false
      && imagesPlaceCheck($db, $cfg, 'pm', "see $odd", 'bbcode', $ann) === null);
$c = commentPostRequest($db, $cfg, $eve, ['csrf_token' => $_SESSION['csrf_token'] = 'care', 'hash' => $H(1), 'body' => "[url]{$odd}[/url]"], '');
check('… in a comment too', imagesStrangers($db, $cfg, "[url]{$odd}[/url]", [(int)$eve['id']]) === [(int)$secret['id'] => 'care_ann'] && $c['status'] !== 200, json_encode($c));

$d = $describe(1, $eve, "source: $odd");
check('a moderator cannot make it public by approving a description that names it', contentApprove($db, $cfg, 'idx', $d) === false && $row($secret)['public_at'] === null && !$sees($secret, null));
$db->prepare("UPDATE hash_content SET content_status = 'approved', content_reviewed_at = NOW() WHERE id = ?")->execute([$d]);
imagesRefsTouch($db, $cfg, 'idx', (string)$d);
check('… and one approved before this rule does not either', $row($secret)['public_at'] === null && !$sees($secret, $eve));
$mine = $put($bob);
$d2 = $describe(2, $ann, 'mine', 'approved');
$db->prepare("INSERT INTO wl_content_edits (hash_content_id, info_hash, description, description_format, kind, ip, user_id) VALUES (?, ?, ?, 'bbcode', 'edit', '', ?)")
   ->execute([$d2, $H(2), 'mine [img]' . $at($mine) . '[/img]', (int)$bob['id']]);
$edit = contentEditById($db, (int)$db->lastInsertId());
check('a picture its owner adds to somebody\'s description does become public with it', contentEditApply($db, $cfg, $edit) && $row($mine)['public_at'] !== null && $sees($mine, null));
$gone = imagesRequestRemoval($db, $cfg, $row($secret), $ann);
check('the owner deletes a private picture at once, whoever named it', $gone['deleted'] === true && $gone['proposals'] === 0 && $row($secret) === null, json_encode($gone));
$wait = imagesRequestRemoval($db, $cfg, $row($mine), $bob);
check('… one in a published description waits for a moderator', $wait['deleted'] === false && $wait['proposals'] === 1 && $row($mine)['removal_at'] !== null);

$again = imagesStore($db, $cfg, (int)$bob['id'], (string)$db->query("SELECT data_page FROM image_blobs WHERE sha256 = '" . $row($mine)['blob_sha'] . "'")->fetchColumn(), 'again')['row'];
$bytes = $png(230, 150);
$first = imagesStore($db, $cfg, (int)$bob['id'], $bytes, 'one')['row'];
$db->prepare("UPDATE images SET removal_at = NOW() WHERE id = ?")->execute([(int)$first['id']]);
$second = imagesStore($db, $cfg, (int)$bob['id'], $bytes, 'two');
imagesDelete($db, (int)$first['id']);
check('the same file uploaded again while the old one waits to be deleted is a picture of its own', (int)$second['row']['id'] !== (int)$first['id'] && $second['row']['removal_at'] === null && $sees($second['row'], $bob));

$whole = $put($ann);
$cm = $write("INSERT INTO hash_comments (info_hash, user_id, body, status) VALUES (?, ?, ?, 'visible')", [$H(1), (int)$ann['id'], '[img]' . $at($whole) . '[/img]'], 'cm');
$db->prepare("UPDATE users SET bio = ? WHERE id = ?")->execute(['me [img]' . $at($whole) . '[/img]', (int)$ann['id']]);
imagesRefsTouch($db, $cfg, 'bio', (string)$ann['id']);
$list = $write("INSERT INTO user_lists (user_id, name, slug, description, description_format, visibility) VALUES (?, 'y', ?, ?, 'bbcode', 'private')", [(int)$ann['id'], 'y' . $whole['id'], 'pack [img]' . $at($whole) . '[/img]'], 'list');
check('the question says it goes at once when only the member\'s own words have it', imagesRemovalWaits($db, $row($whole)) === false && imagesRemovalWaits($db, $row($mine)) === true);
imagesRequestRemoval($db, $cfg, $row($whole), $ann);
$left = $db->query("SELECT (SELECT status FROM hash_comments WHERE id = $cm) AS cm, (SELECT bio FROM users WHERE id = " . (int)$ann['id'] . ") AS bio, (SELECT description FROM user_lists WHERE id = $list) AS list")->fetch(PDO::FETCH_ASSOC);
check('it leaves the profile and the list with their words, and a comment that was nothing but the picture goes with it', $row($whole) === null && $left === ['cm' => 'deleted', 'bio' => 'me', 'list' => 'pack'], json_encode($left));

$bad = $put($eve);
$write("INSERT INTO hash_comments (info_hash, user_id, body, status) VALUES (?, ?, ?, 'visible')", [$H(1), (int)$eve['id'], 'look [img]' . $at($bad) . '[/img]'], 'cm');
$db->prepare("INSERT INTO content_reports (kind, target_id, author_id, reporter_id, reason, snapshot, status, open_slot) VALUES ('image', ?, ?, ?, 'bad', '', 'open', 1)")->execute([(int)$bad['id'], (int)$eve['id'], (int)$bob['id']]);
$r = imagesRequestRemoval($db, $cfg, $row($bad), $eve);
$db->exec("UPDATE images SET created_at = NOW() - INTERVAL 9 DAY WHERE id = " . (int)$bad['id']);
imagesSweep($db, getSettings($db, true), true);
check('a reported picture its author deletes is hidden at once and stays for the moderator', $r['deleted'] === false && $r['reported'] === true && $row($bad) !== null && !$sees($bad, null) && !$sees($bad, $bob));
$db->exec("UPDATE content_reports SET status = 'closed', open_slot = NULL WHERE kind = 'image'");
imagesSweep($db, getSettings($db, true), true);
check('… and is deleted by the first clean-up after the report is closed', $row($bad) === null);

$copy = imagesStore($db, $cfg, null, $png(240, 160), 'banner.png', 'copy', 'https://forum.test/banner.png')['row'];
$db->prepare("INSERT INTO image_remote (url_sha, url, host, status, image_id) VALUES (?, 'https://forum.test/banner.png', 'forum.test', 'done', ?)")->execute([hash('sha256', 'https://forum.test/banner.png'), (int)$copy['id']]);
for ($i = 10; $i < 70; $i++) $describe($i, $ann, "post $i [img]" . ($i % 2 ? $at($copy) : $at($copy) . '?full=1') . '[/img]', 'approved');
$db->exec("CREATE TRIGGER care_no BEFORE UPDATE ON hash_content FOR EACH ROW IF OLD.info_hash = '" . $H(69) . "' THEN SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'no'; END IF");
$r = imagesPanelDelete($db, (int)$copy['id'], $cfg);
check('a copied picture is not deleted while one text could not get the first address back', $r === ['ok' => false, 'left' => 1] && $row($copy) !== null && count(imagesWhereUsed($db, (int)$copy['id'])) === 1, json_encode($r));
$db->exec("DROP TRIGGER care_no");
$left = static fn(): int => (int)$db->query("SELECT COUNT(*) FROM hash_content WHERE description LIKE '%/i/" . (int)$copy['id'] . "-%'")->fetchColumn();
check('… and then all sixty texts have it', imagesPanelDelete($db, (int)$copy['id'], $cfg)['ok'] === true && $row($copy) === null && $left() === 0
      && (int)$db->query("SELECT COUNT(*) FROM hash_content WHERE description LIKE '%[img]https://forum.test/banner.png[/img]'")->fetchColumn() === 60);
$many = $put($ann);
for ($i = 100; $i < 160; $i++) $write("INSERT INTO wl_content_edits (info_hash, description, description_format, status, ip, user_id) VALUES (?, ?, 'bbcode', 'rejected', '', ?)", [$H($i % 256), $at($many), (int)$ann['id']], 'edit');
$tell($ann, 'the sixty-first [img]' . $at($many) . '[/img]');
check('a picture whose first sixty uses are dead is still in use by the message after them', $sees($many, $bob) && imagesReferenced($db, (int)$many['id'], false));

$live = [];
foreach ([71, 72, 73] as $i) {
    $live[$i] = $put($ann, 220, 100 + $i);
    $describe($i, $ann, "poster [img]" . $at($live[$i]) . "[/img] and [url=" . $at($live[$i]) . "?full=1]full[/url]", 'approved');
}
$db->exec("UPDATE images SET created_at = NOW() - INTERVAL 10 DAY");
imagesSweep($db, getSettings($db, true), true);
$count = static fn(): int => (int)$db->query("SELECT COUNT(*) FROM images")->fetchColumn();
$had = $count();
foreach (['https://www.pics.test/', 'https://pics.test/tracker/', 'https://typo.tset/', 'https://new.test/'] as $now) {
    setSettings($db, ['site_url' => $now, 'images_swept_at' => '0']);
    imagesSweep($db, getSettings($db, true), true);
    imagesSweep($db, getSettings($db, true), true);
}
$moved = getSettings($db, true);
check('another address of the site deletes no picture, however it was changed', $count() === $had && $row($live[71])['public_at'] !== null && $row($many) !== null, $count() . ' of ' . $had);
$text = "poster [img]https://pics.test/i/{$live[71]['id']}-{$live[71]['w']}x{$live[71]['h']}.webp[/img]";
check('… and a text with the old address shows the picture from the new one',
      str_contains(richtextRenderIn('description', null, $text, 'bbcode', $moved, true), 'src="https://new.test/i/' . $live[71]['id'] . '-') && str_contains(commentRenderHtml($text, 'bbcode', $moved, ['images' => commentImageView($db, $moved)]), 'data-src="https://new.test/i/'));
$steps = $changed = 0;
for ($from = ''; $steps === 0 || $from !== ''; $steps++) {
    $step = imagesReaddressStep($db, $moved, $from);
    $changed += $step['changed'];
    $from = $step['next'];
}
$old = (int)$db->query("SELECT (SELECT COUNT(*) FROM hash_content WHERE description LIKE '%pics.test%') + (SELECT COUNT(*) FROM user_messages WHERE body LIKE '%pics.test%') + (SELECT COUNT(*) FROM users WHERE bio LIKE '%pics.test%')")->fetchColumn();
$own = (string)$db->query("SELECT description FROM hash_content WHERE info_hash = '" . $H(71) . "'")->fetchColumn();
check('the button writes the new address into the texts, the full-size link too', $changed >= 5 && substr_count($own, 'https://new.test/i/' . $live[71]['id'] . '-') === 2 && str_contains($own, '?full=1]full') && (getSettings($db, true)['images_readdress'] ?? '') === '0', "$changed, $own");
check('… of this site\'s own pictures only: a stranger\'s private one it could only name stays as typed', $old <= 3, (string)$old);

setSettings($db, ['site_url' => 'https://pics.test/']);
$cfg = getSettings($db, true);
for ($i = 0; $i < 30; $i++) $put($bob, 120 + $i, 100);
$db->exec("UPDATE images SET created_at = NOW() - INTERVAL 10 DAY");
$had = $count();
imagesSweep($db, getSettings($db, true), true);
$held = imagesSweepHeld(getSettings($db, true));
check('a clean-up that would delete a large part of all pictures deletes none and says so to the owner', $count() === $had && ($held['n'] ?? 0) >= 30 && ($held['of'] ?? 0) === $had
      && str_contains(implode(' ', upkeepProblems(getSettings($db, true))), (string)$held['n']), json_encode($held));
$db->exec("INSERT INTO image_blobs (sha256, w, h, full_w, full_h, bytes, data_page, created_at) VALUES ('" . str_repeat('a', 64) . "', 1, 1, 1, 1, 1, 'x', NOW() - INTERVAL 2 HOUR), ('" . str_repeat('b', 64) . "', 1, 1, 1, 1, 1, 'x', NOW())");
imagesSweep($db, getSettings($db, true), true, true);
check('… and does it once the owner agrees', $count() === $had - $held['n'] && imagesSweepHeld(getSettings($db, true)) === null && $row($live[72]) !== null);
$blobs = $db->query("SELECT sha256 FROM image_blobs b WHERE NOT EXISTS (SELECT 1 FROM images i WHERE i.blob_sha = b.sha256)")->fetchAll(PDO::FETCH_COLUMN);
check('a file no picture belongs to goes after an hour, a fresh one stays', $blobs === [str_repeat('b', 64)], json_encode($blobs));
$db->exec("DELETE FROM image_blobs WHERE sha256 = '" . $row($live[72])['blob_sha'] . "'");
$bytes = $png(150, 150);
$broken = imagesStore($db, $cfg, (int)$bob['id'], $bytes, 'x')['row'];
$db->exec("DELETE FROM image_blobs WHERE sha256 = '" . $broken['blob_sha'] . "'");
$fixed = imagesStore($db, $cfg, (int)$bob['id'], $bytes, 'x');
check('a picture that lost its file gets it back from the same upload', $fixed['ok'] && (int)$fixed['row']['id'] === (int)$broken['id'] && $sees($fixed['row'], $bob));

$late = $put($ann, 160, 120);
$db->exec("UPDATE images SET created_at = NOW() - INTERVAL 10 DAY WHERE id = " . (int)$late['id']);
preg_match("/new PDO\\(\\s*'([^']+)',\\s*'([^']*)',\\s*'([^']*)'/", (string)file_get_contents("$root/config/database.php"), $way);
$spy = new class($way[1], $way[2], $way[3], [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC]) extends PDO {
    public $seen = [];
    public $then = null;
    public function prepare(string $query, array $options = []): PDOStatement|false {
        $this->seen[] = $query;
        if ($this->then && str_contains($query, 'FROM image_refs WHERE src = ?') && count(array_filter($this->seen, static fn($q) => $q === $query)) === 2) ($this->then)();
        return parent::prepare($query, $options);
    }
};
$spy->then = static function () use ($describe, $ann, $at, $late): void { $describe(80, $ann, 'just now [img]' . $at($late) . '[/img]', 'approved'); };
imagesSweep($spy, getSettings($db, true), true);
check('a text saved while the clean-up reads the others keeps its picture', $row($late) !== null && imagesRefsCount($db, (int)$late['id']) === 1);

$shown = $put($ann, 170, 170);
$covered = $put($ann, 171, 171);
$words = 'Genre: Comedy [img]' . $at($shown) . '[/img] [postshide]Genre: Secret [img]' . $at($covered) . '[/img][/postshide]';
check('a cover is not made of a picture hidden from guests', thumbsIds($words, $cfg) === [(int)$shown['id']] && thumbsIds('[hide]a [hide]b[/hide] ' . $at($covered) . '[/hide]', $cfg) === [] && thumbsIds('[hide]' . $at($covered), $cfg) === []);
$plainOf = static fn(string $t): string => factsPlain($t);
check('… and no fact of words hidden from them', str_contains($plainOf($words), 'Comedy') && !str_contains($plainOf($words), 'Secret') && !str_contains($plainOf('[hide]a [hide]b[/hide] Genre: Secret[/hide]'), 'Secret')
      && !str_contains($plainOf('Genre: Comedy [hide]Genre: Secret'), 'Secret') && richtextStripHidden('a [hide=x]b[/hide] c') === 'a   c');

finish();
