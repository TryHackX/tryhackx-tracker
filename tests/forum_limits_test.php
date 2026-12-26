<?php
require_once __DIR__ . '/_lib.php';
[$db, $cfg] = testStart();
$base = ['desc_allow_bbcode' => '1', 'desc_allow_markdown' => '1', 'desc_allow_flarum' => '1', 'desc_max_chars' => '4000', 'desc_max_images' => '3', 'desc_max_links' => '10',
         'site_url' => 'https://tracker.test/', 'link_trusted_domains' => ''];
$H = fn(int $i): string => sha1("forum limits $i");

$hf = $H(2);
$db->prepare("INSERT INTO whitelist (info_hash, name, source, created_at, probe_status, description, description_format, content_status)
              VALUES (?, 'Forum release', 'api', NOW(), 'passed', 'x', 'flarum', 'approved')")->execute([$hf]);
$db->prepare("INSERT INTO forum_descs (info_hash, client_id, discussion_id, post_id, forum_chars, forum_images, forum_links, audience, import_sha, state)
              VALUES (?, 1, 1, 1, 9000, 12, 15, 'members', ?, 'imported')")->execute([$hf, str_repeat('0', 64)]);
$lim = forumDescLimits($db, $hf);
$rl = richtextRecordLimits(['rt_record_limits' => $lim] + $base);
check('record limits: the larger of the site\'s and the forum record\'s', $rl === ['chars' => 9000, 'images' => 12, 'links' => 15], json_encode($rl));
$longText = str_repeat('word ', 1500);
check('… a 7500-character edit of a forum record passes, the same text on another hash does not',
      richtextValidate($longText, 'bbcode', ['rt_record_limits' => $lim] + $base) === null && richtextValidate($longText, 'bbcode', $base) !== null);
check('… and the renderer\'s 500 000 becomes up to a million for such a record',
      richtextRecordLimits(['rt_record_limits' => ['chars' => 2000000]] + $base)['chars'] === 1000000);

check('audience: members is read from a topic, anything else is guests',
      forumDescTopic(['discussion_id' => 1, 'post_id' => 1, 'audience' => 'members'])['audience'] === 'members'
      && forumDescTopic(['discussion_id' => 1, 'post_id' => 1, 'audience' => 'everyone'])['audience'] === 'guests'
      && forumDescTopic(['discussion_id' => 1, 'post_id' => 1])['audience'] === 'guests');
check('… a members-only record is known as one', forumDescMembersOnly($db, $hf) && !forumDescMembersOnly($db, $H(3)));

$db->prepare("UPDATE whitelist SET description = 'a zorilla in the words' WHERE info_hash = ?")->execute([$hf]);
$found = fn(bool $guest): array => array_column(indexSearchCatalogue($db, $cfg, ['search' => 'zorilla', 'search_desc' => true, 'include_whitelist' => true, 'desc_guest' => $guest])['rows'], 'info_hash');
check('… and a member finds it by them', $found(true) === [] && $found(false) === [$hf], json_encode([$found(true), $found(false)]));

check('a topic may ask for a turned-down text back', forumDescTopic(['discussion_id' => 1, 'post_id' => 2, 'restore' => true])['restore'] === true
      && forumDescTopic(['discussion_id' => 1, 'post_id' => 2])['restore'] === false);

finish();
