<?php
require_once __DIR__ . '/_lib.php';
[$db, $cfg] = testStart();
@unlink(indexStatusCacheFile('counts'));
[$cv, $stale] = indexSharedCounts($db, 'counts', 'indexCountsCompute');
check('index counts: a small index counts at once and keeps one shared copy', $stale === false && isset($cv['total']) && is_file(indexStatusCacheFile('counts')));
indexStatusCacheDrop();
$kept = json_decode((string)file_get_contents(indexStatusCacheFile('counts')), true);
check('… a change marks the copy stale and keeps its numbers', !empty($kept['stale']) && isset($kept['v']['total']));
@unlink(indexCountsSeenFile());
check('… the janitor refreshes it only when somebody looked recently', indexCountsTick($db) === false);
touch(indexCountsSeenFile());
check('… and then it does', indexCountsTick($db) === true && empty(json_decode((string)file_get_contents(indexStatusCacheFile('counts')), true)['stale']));
indexStatusCacheWrite('counts', ['total' => 4321, 'meta_failed' => 1234] + $kept['v']);
check('… and the list reads the same copy', indexListSelect($db, $cfg, [])['total'] === 4321 && indexListSelect($db, $cfg, ['meta' => 'failed'])['total'] === 1234);
@unlink(indexStatusCacheFile('counts'));

$hash = sha1('described');
$db->prepare("INSERT INTO whitelist (info_hash, name, source, created_at, probe_status, description, description_format, content_status)
              VALUES (?, 'Described', 'web', NOW(), 'passed', ?, 'bbcode', 'approved')")
   ->execute([$hash, "[img]https://e.org/a.png[/img] https://www.youtube.com/watch?v=aqz-KE-bpKQ"]);
check('what a description has is one number: words, pictures and a video in one number', (indexDescFlags($db, [$hash], true)[$hash] ?? 0) === 7);

finish();
