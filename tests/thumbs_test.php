<?php
require_once __DIR__ . '/_lib.php';
[$db, $cfg] = testStart();
$root = dirname(__DIR__);
require_once $root . '/includes/settings_catalog.php';
$src = fn(string $f): string => (string)@file_get_contents($root . '/' . $f);

check('covers of each torrent, and their settings', schemaTableExists($db, 'hash_thumbs')
      && ($cfg['thumbs_search'] ?? '') === '1' && ($cfg['thumbs_lists'] ?? '') === '1' && ($cfg['thumbs_width'] ?? '') === '64'
      && ($cfg['thumbs_speed'] ?? '') === '4' && ($cfg['thumbs_max'] ?? '') === '10');

$kept = [];
foreach (['site_url', 'thumbs_cursor'] as $k) {
    $st = $db->prepare("SELECT `value` FROM settings WHERE `key` = ?");
    $st->execute([$k]);
    $kept[$k] = $st->fetchColumn();
}
if (!preg_match('#^https?://#', (string)$kept['site_url'])) $db->prepare("REPLACE INTO settings (`key`, `value`) VALUES ('site_url', 'http://tracker.test/')")->execute();
$cfgS = getSettings($db, true);
$H = fn(int $i): string => str_repeat('e187', 9) . sprintf('%04x', $i);
$made = [];
$tidy = function () use ($db, $H, &$made, $kept): void {
    foreach ($made as $id) imagesDelete($db, $id);
    foreach ([1, 2] as $i) {
        foreach (['hash_thumbs', 'hash_votes', 'whitelist', 'desc_facts'] as $tbl) $db->prepare("DELETE FROM $tbl WHERE info_hash = ?")->execute([$H($i)]);
    }
    foreach ($kept as $k => $v) {
        if ($v === false) $db->prepare("DELETE FROM settings WHERE `key` = ?")->execute([$k]);
        else $db->prepare("REPLACE INTO settings (`key`, `value`) VALUES (?, ?)")->execute([$k, $v]);
    }
};
register_shutdown_function($tidy);
$pic = function (int $w, int $h, array $rgb): string {
    $im = imagecreatetruecolor($w, $h);
    imagefilledrectangle($im, 0, 0, $w - 1, $h - 1, imagecolorallocate($im, $rgb[0], $rgb[1], $rgb[2]));
    imagesetpixel($im, 0, 0, imagecolorallocate($im, random_int(0, 255), random_int(0, 255), random_int(0, 255)));
    ob_start();
    imagepng($im);
    return (string)ob_get_clean();
};
$store = function (int $w, int $h, array $rgb, string $name) use ($db, $cfgS, $pic, &$made): array {
    $r = imagesStore($db, $cfgS, null, $pic($w, $h, $rgb), $name, 'copy', 'https://forum.test/' . $name);
    $made[] = (int)$r['row']['id'];
    return $r['row'];
};
$a = $store(300, 450, [200, 40, 40], 'a.png');
$b = $store(320, 480, [40, 200, 40], 'b.png');
$c = $store(800, 450, [40, 40, 200], 'c.png');
$icon = $store(48, 48, [90, 90, 90], 'icon.png');
$url = fn(array $r): string => imagesUrl($cfgS, (int)$r['id'], (int)$r['w'], (int)$r['h'], imagesExt($r));
$text = "Opis [img]" . $url($a) . "[/img]\n[thxlabels][img]" . $url($b) . "[/img][/thxlabels]\n[img]" . $url($icon) . "[/img] " . $url($c) . " https://elsewhere.test/i/" . (int)$a['id'] . "-1x1.webp " . $url($a);
check('the order: posters from the labels first, then the text\'s order, each once, and only this site\'s pictures',
      thumbsIds($text, $cfgS) === [(int)$b['id'], (int)$a['id'], (int)$icon['id'], (int)$c['id']], json_encode(thumbsIds($text, $cfgS)));
$db->prepare("INSERT INTO whitelist (info_hash, name, source, created_at, banned, probe_status, description, description_format, content_status) VALUES (?, 'Zyx Covers', 'forum', NOW(), 0, 'passed', ?, 'bbcode', 'approved')")
   ->execute([$H(1), $text]);
$made1 = thumbsFromText($db, $H(1), $text);
$st = $db->prepare("SELECT image_id FROM hash_thumbs WHERE info_hash = ? ORDER BY pos");
$st->execute([$H(1)]);
$rows = array_map('intval', $st->fetchAll(PDO::FETCH_COLUMN));
$file = thumbsDir() . '/' . thumbsName((int)$b['id'], (string)$b['blob_sha']);
$size = is_file($file) ? @getimagesize($file) : false;
check('three covers kept (the icon is too small), as 160×240 WebP files beside the site', $made1 === 3 && $rows === [(int)$b['id'], (int)$a['id'], (int)$c['id']]
      && is_array($size) && $size[0] === THUMBS_W && $size[1] === THUMBS_H && ($size['mime'] ?? '') === 'image/webp', json_encode([$made1, $rows, $size]));
$cs = @getimagesize(thumbsDir() . '/' . thumbsStripName((int)$c['id'], (string)$c['blob_sha']));
check('… and beside each a strip picture in its own shape, 240 high, for Info', is_array($cs) && $cs[1] === THUMBS_H && abs($cs[0] / $cs[1] - 800 / 450) < 0.02, json_encode($cs));
factsStore($db, $H(1), 'wl', $text, 'Zyx Covers');
$for = thumbsFor($db, $cfgS, [$H(1)], true)[$H(1)] ?? null;
check('a published description\'s covers: the files and the full pictures, the width and the pace', $for !== null && count($for['t']) === 3
      && $for['t'][0] === 'thumbs/' . thumbsName((int)$b['id'], (string)$b['blob_sha']) && $for['f'][0] === 'i/' . (int)$b['id'] . '-' . (int)$b['full_w'] . 'x' . (int)$b['full_h'] . '.webp'
      && $for['w'] === 64 && $for['s'] === 4, json_encode($for));
check('… at most as many as Settings says', count(thumbsFor($db, ['thumbs_max' => '2'] + $cfgS, [$H(1)], true)[$H(1)]['t'] ?? []) === 2);
$gal = thumbsGallery($db, $H(1), true);
check('Info\'s strip: every picture in the same order, in its own shape, with the full picture behind it', count($gal) === 3
      && $gal[0]['t'] === 'thumbs/' . thumbsStripName((int)$b['id'], (string)$b['blob_sha']) && $gal[0]['f'] === ($for['f'][0] ?? null)
      && $gal[2]['w'] === (int)$c['full_w'] && $gal[2]['h'] === (int)$c['full_h'], json_encode($gal));
$db->prepare("UPDATE whitelist SET content_status = 'pending' WHERE info_hash = ?")->execute([$H(1)]);
check('… and none while the description waits', thumbsFor($db, $cfgS, [$H(1)], true) === [] && thumbsGallery($db, $H(1), true) === []);
$db->prepare("UPDATE whitelist SET content_status = 'approved' WHERE info_hash = ?")->execute([$H(1)]);
thumbsForget($db, (int)$b['id']);
check('a picture taken away loses its cover file and its place at once', !is_file($file) && count(thumbsFor($db, $cfgS, [$H(1)], true)[$H(1)]['t'] ?? []) === 2);
$cFile = thumbsDir() . '/' . thumbsName((int)$c['id'], (string)$c['blob_sha']);
imagesDelete($db, (int)$c['id']);
$made = array_values(array_diff($made, [(int)$c['id']]));
check('deleting a picture deletes its cover', !is_file($cFile));
$db->prepare("REPLACE INTO settings (`key`, `value`) VALUES ('thumbs_cursor', '')")->execute();
$tick = thumbsTick($db, getSettings($db, true), 500);
$st = $db->prepare("SELECT `value` FROM settings WHERE `key` = 'thumbs_cursor'");
$st->execute();
check('the janitor walks the descriptions already there and moves its cursor', $tick['read'] >= 1 && (string)$st->fetchColumn() !== '', json_encode($tick));
$aFile = thumbsDir() . '/' . thumbsName((int)$a['id'], (string)$a['blob_sha']);
$aStrip = thumbsDir() . '/' . thumbsStripName((int)$a['id'], (string)$a['blob_sha']);
@unlink($aFile);
@unlink($aStrip);
$db->prepare("REPLACE INTO settings (`key`, `value`) VALUES ('thumbs_cursor', 'done')")->execute();
$tick = thumbsTick($db, getSettings($db, true));
check('a cover file lost from the disk is made again on the next run', is_file($aFile) && is_file($aStrip) && $tick['made'] >= 1, json_encode($tick));
check('a description read again makes its covers again', str_contains($src('includes/facts.php'), "thumbsFromText(\$db, \$hash, \$text);")
      && str_contains($src('tools/janitor.php'), 'thumbsTick($db, $cfg)'));
check('the moderation removal and the deletion both take the cover', str_contains($src('includes/imagespanel.php'), "thumbsForget(\$db, \$one);")
      && str_contains($src('includes/images.php'), "thumbsForget(\$db, \$id);"));

foreach ([[10, 'u1'], [9, 'u2'], [4, 'u3']] as [$v, $who]) {
    $db->prepare("INSERT INTO hash_votes (info_hash, voter_type, voter_key, vote, scale) VALUES (?, 'ip', ?, ?, 'stars')")->execute([$H(2), $who, $v]);
}
check('the stars\' histogram and the last rating', repHistogram($db, $H(2)) === [5 => 2, 4 => 0, 3 => 0, 2 => 1, 1 => 0]
      && preg_match('/^\d{4}-\d{2}-\d{2}$/', (string)repLastRated($db, $H(2))) === 1 && repLastRated($db, $H(1)) === null, json_encode(repHistogram($db, $H(2))));
$panel = repPanel($db, ['rep_enabled' => '1', 'rep_mode' => 'stars'] + $cfg, $H(2));
check('Info and a vote answer with them', array_keys($panel) === ['rating', 'rating_hist', 'rated_at', 'my_vote', 'can_vote', 'vote_refusal'] && $panel['rating_hist'] === repHistogram($db, $H(2))
      && $panel['rated_at'] === repLastRated($db, $H(2)) && $panel['rating']['total'] === 3 && $panel['can_vote'] === ($panel['vote_refusal'] === null), json_encode($panel));
check('Info sends the strip where the reader may read the description and Settings has it on, up to 30 pictures',
      str_contains($src('api/index_info.php'), "'gallery' => (\$canContent && \$hasWords && thumbsOn(\$cfg, 'info')) ? thumbsGallery(\$db, \$hash, richtextViewerSignedIn(\$db)) : [],")
      && thumbsOn(['thumbs_info' => '0'], 'info') === false && thumbsOn([], 'info') === true && THUMBS_KEEP === 30 && str_contains($src('includes/thumbs.php'), 'if (count($keep) >= THUMBS_KEEP) break;'));

finish();
