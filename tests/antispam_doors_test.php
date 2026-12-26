<?php
require_once __DIR__ . '/_lib.php';
$root = dirname(__DIR__);
$db = getDb();
setSettings($db, ['users_enabled' => '1', 'index_enabled' => '1', 'index_search_enabled' => '1', 'tracker_mode' => 'whitelist', 'whitelist_public_enabled' => '1', 'whitelist_submit_mode' => 'users', 'whitelist_path' => '',
                  'wl_allow_description' => '1', 'pm_enabled' => '1', 'pm_who' => 'all', 'shout_enabled' => '1', 'shout_emotes_enabled' => '1', 'shout_edit_minutes' => '60', 'comments_enabled' => '1', 'comment_edit_minutes' => '60',
                  'lists_enabled' => '1', 'profiles_enabled' => '1', 'profile_bio_enabled' => '1', 'rep_enabled' => '1', 'rep_mode' => 'thumbs', 'recaptcha_enabled' => '0', 'default_language' => 'en', 'antispam_enabled' => '1']);
$db->prepare('UPDATE user_groups SET permissions = ?')->execute([json_encode(array_fill_keys(preg_grep('/^panel\./', array_keys(userPermissionList()), PREG_GREP_INVERT), true))]);
[$me, $other] = [testAccount('ad_me'), testAccount('ad_other')];
$hash = sha1('described');
$db->prepare("INSERT INTO index_hashes (info_hash, name, meta_status) VALUES (?, 'Described', 'done')")->execute([$hash]);
$made = static function (string $sql, array $with) use ($db): int { $db->prepare($sql)->execute($with); return (int)$db->lastInsertId(); };
$line = "INSERT INTO shouts (user_id, body, body_format) VALUES (?, 'A line', 'bbcode')";
$mine = $made($line, [$me]);
$theirs = $made($line, [$other]);
$comment = $made("INSERT INTO hash_comments (info_hash, user_id, body, body_format, status) VALUES (?, ?, 'A comment', 'bbcode', 'visible')", [$hash, $me]);
$message = $made("INSERT INTO user_messages (thread_id, sender_id, body, body_format) VALUES (?, ?, 'A message', 'bbcode')", [(int)pmThreadFor($db, $me, testAccount('ad_third'))['id'], $other]);
$db->exec("UPDATE message_threads SET u_low = LEAST($me, $other), u_high = GREATEST($me, $other)");
$picture = imagecreatetruecolor(24, 24);
for ($i = 0; $i < 576; $i++) imagesetpixel($picture, $i % 24, intdiv($i, 24), $i * 7919 % 0xFFFFFF);
ob_start();
imagepng($picture);
$png = base64_encode((string)ob_get_clean());

$doors = [
    ['shout_post', 'shout', ['body' => 'Words of mine'], "SELECT COUNT(*) FROM shouts WHERE body = 'Words of mine'"],
    ['shout_edit', 'shout', ['id' => $mine, 'body' => 'Words of mine, corrected'], "SELECT COUNT(*) FROM shouts WHERE body = 'Words of mine, corrected'"],
    ['shout_emote_upload', 'emote', ['code' => 'zzmine', 'name' => 'Mine', 'data' => $png], "SELECT COUNT(*) FROM shout_emotes WHERE code = 'zzmine'"],
    ['user_messages', 'message', ['op' => 'send', 'to' => 'ad_third', 'body' => 'Words of mine'], "SELECT COUNT(*) FROM user_messages WHERE sender_id = $me"],
    ['user_messages', 'report', ['op' => 'report', 'message' => $message, 'reason' => 'Words of mine'], 'SELECT COUNT(*) FROM message_reports'],
    ['content_report', 'report', ['kind' => 'shout', 'id' => $theirs, 'reason' => 'Words of mine'], 'SELECT COUNT(*) FROM content_reports'],
    ['comment_post', 'comment', ['hash' => $hash, 'body' => 'Words of mine, long enough to be a comment'], "SELECT COUNT(*) FROM hash_comments WHERE body LIKE 'Words of mine%'"],
    ['comment_edit', 'comment', ['id' => $comment, 'body' => 'The comment, corrected by its author'], "SELECT COUNT(*) FROM hash_comments WHERE body LIKE 'The comment, corrected%'"],
    ['content_submit', 'description', ['hash' => $hash, 'description' => 'Words of mine about a torrent'], "SELECT COUNT(*) FROM hash_content WHERE description LIKE 'Words of mine%'"],
    ['whitelist_submit', 'description', ['input' => sha1('registered'), 'description' => 'Words of mine about another one'], "SELECT COUNT(*) FROM whitelist WHERE info_hash = '" . sha1('registered') . "'"],
    ['user_lists', 'list', ['op' => 'create', 'name' => 'Words of mine'], 'SELECT COUNT(*) FROM user_lists'],
    ['profile_bio', 'bio', ['bio' => 'Words of mine'], "SELECT COUNT(*) FROM users WHERE bio <> ''"],
    ['rate_hash', 'vote', ['hash' => $hash, 'vote' => 1], 'SELECT COUNT(*) FROM hash_votes'],
];
$count = static fn(string $sql): int => (int)$db->query($sql)->fetchColumn();
$now = (int)$db->query('SELECT UNIX_TIMESTAMP()')->fetchColumn();
$wait = $db->prepare('REPLACE INTO antispam_state (context, subject, level, last_at, edit_at, updated_at) VALUES (?, ?, 50, ?, ?, ?)');
foreach ($doors as [$endpoint, $context, $body, $kept]) {
    $was = $count($kept);
    $wait->execute([$context, "u:$me", $now + 600, $now + 600, $now]);
    $refused = testRoute($endpoint, ['as' => $me, 'body' => $body]);
    $after = $count($kept);
    $db->exec('DELETE FROM antispam_state');
    $taken = testRoute($endpoint, ['as' => $me, 'body' => $body]);
    check("$endpoint, $context: somebody told to wait waits, and nothing is kept; without it the same words are taken",
          $refused['code'] === 429 && $after === $was && $taken['code'] === 200 && $count($kept) === $was + 1 && $count("SELECT COUNT(*) FROM antispam_state WHERE context = '$context' AND (last_at > 0 OR edit_at > 0)") === 1,
          json_encode([$refused['code'], $refused['text'], $taken['code'], $taken['text'], $was, $after, $count($kept)]));
}

$writes = '/INSERT INTO (shouts|user_messages|hash_comments|wl_content_edits|user_lists|content_reports|message_reports|shout_emotes)\b|UPDATE (shouts|hash_comments|user_lists) SET (body|name|description)'
        . '|\b(shoutPost|shoutEdit|contentAttach|commentPostRequest|commentEditRequest|contentReportRequest|profileBioSaveRequest|listEditRequest|shoutEmoteStore|repCastVote|repRemoveVote)\(/';
$found = array_map(static fn(string $f): string => basename($f, '.php'), array_filter(glob($root . '/api/*.php'), static fn(string $f): bool => (bool)preg_match($writes, php_strip_whitespace($f))));
check('no other address writes what people say', array_diff($found, array_column($doors, 0)) === [], implode(', ', array_diff($found, array_column($doors, 0))));

finish();
