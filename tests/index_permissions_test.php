<?php
require_once __DIR__ . '/_lib.php';
require_once dirname(__DIR__) . '/includes/schema/steps.php';
[$db, $cfg] = testStart();
session_start();

setSettings($db, ['users_enabled' => '1', 'users_require_email_verify' => '1', 'index_enabled' => '1', 'index_search_enabled' => '1', 'fav_enabled' => '1', 'fav_who_enabled' => '1', 'fav_public_enabled' => '1',
                  'profiles_enabled' => '1', 'lists_enabled' => '1', 'saved_search_max' => '5', 'rep_enabled' => '1', 'comments_enabled' => '1']);
$cfg = getSettings($db, true);
$hash = sha1('a torrent to look at');
$db->prepare("INSERT INTO index_hashes (info_hash, name, last_seen, last_seeders, meta_status) VALUES (?, 'Quolbex', NOW(), 3, 'done')")->execute([$hash]);
testCatalogue($db);
$ann = testAccount('ip_ann');
$db->prepare("INSERT INTO user_lists (user_id, slug, name) VALUES (?, 'mine', 'Mine')")->execute([$ann]);
$list = (int)$db->lastInsertId();
$everything = array_keys(userPermissionList(true));
$rights = static function (array $may) use ($db): void {
    $db->prepare('UPDATE user_groups SET permissions = ?')->execute([json_encode(array_fill_keys(array_values(array_filter($may, static fn(string $p): bool => !str_starts_with($p, 'panel.'))), true))]);
};
$asks = [
    'the list' => ['index_search', []], 'the window of a torrent' => ['index_info', ['get' => ['hash' => $hash]]], 'its files' => ['index_files', ['get' => ['hash' => $hash]]],
    'its other versions' => ['index_versions', ['get' => ['hash' => $hash]]], 'the numbers of a magnet' => ['magnet_stats', ['get' => ['h' => $hash]]],
    'a favourite' => ['user_favourites', ['body' => ['op' => 'add', 'hash' => $hash]]], 'a row of a list' => ['user_list_items', ['body' => ['op' => 'add', 'list' => $list, 'hash' => $hash]]],
    'who has it' => ['hash_favourites', ['get' => ['hash' => $hash]]], 'who has it, by kind' => ['hash_who', ['get' => ['hash' => $hash, 'section' => 'fav']]],
    'its comments' => ['comment_list', ['get' => ['hash' => $hash]]], 'a rating' => ['rate_hash', ['body' => ['hash' => $hash, 'vote' => 1]]],
    'a search to keep' => ['saved_searches', ['body' => ['op' => 'add', 'query' => '?action=search&search=quolbex']]],
];
$codes = static function () use ($asks, $ann): array {
    $runs = array_map(static fn(array $ask): array => testRouteStart($ask[0], ['as' => $ann] + $ask[1]), $asks);
    return array_map(static function (array $run): array { $r = testRouteEnd($run); return [$r['code'], substr($r['text'], 0, 160)]; }, $runs);
};
$rights(array_diff($everything, ['index.browse']));
$let = array_filter($codes(), static fn(array $r): bool => !in_array($r[0], [403, 404], true));
check('without the right to browse no address tells anything of a torrent', $let === [], json_encode($let));
$rights($everything);
$refused = array_filter($codes(), static fn(array $r): bool => $r[0] !== 200);
check('… and with it each of them answers', $refused === [], json_encode($refused));

$rights(array_diff($everything, ['index.search']));
$typed = testRoute('index_search', ['as' => $ann, 'get' => ['search' => 'quolbex']]);
check('words to look for ask for a right of their own', $typed['code'] === 403 && ($typed['json']['code'] ?? '') === 'search_not_allowed' && testRoute('index_search', ['as' => $ann])['code'] === 200, $typed['text']);
$seen = testRoute('hash_check', ['as' => $ann, 'get' => ['hash' => $hash]])['json']['seen'] ?? null;
$rights(array_diff($everything, ['index.browse']));
$unseen = testRoute('hash_check', ['as' => $ann, 'get' => ['hash' => $hash]]);
check('the check of a hash says it was seen only to who may browse', $seen !== null && $unseen['code'] === 200 && $unseen['json']['seen'] === null, $unseen['text']);

$_SESSION = ['user_id' => $ann, 'user_login_time' => time()];
$page = static function (array $may) use ($db, $cfg, $rights, $ann, $everything): string {
    $rights([...array_diff($everything, ['index.view', 'index.browse', 'index.search']), ...$may]);
    userPermissionsForget();
    [$baseUrl, $csrfToken, $action, $__root] = ['/', 'x', 'search', dirname(__DIR__)];
    ob_start();
    include $__root . '/templates/pages/search.php';
    return (string)ob_get_clean();
};
$box = static fn(string $html): ?bool => preg_match('/<input type="text" id="search-input"[^>]*>/', $html, $m) ? !str_contains($m[0], ' disabled') : null;
$pages = [$page([]), $page(['index.view']), $page(['index.view', 'index.browse']), $page(['index.view', 'index.browse', 'index.search'])];
check('the page: nothing, a locked box, the list with a box that is off, the search', array_map($box, $pages) === [null, null, false, true]
      && array_map(static fn(string $h): bool => str_contains($h, 'search-locked'), $pages) === [false, true, false, false], json_encode(array_map($box, $pages)));

$perm = static fn(string $slug): array => json_decode((string)$db->query('SELECT permissions FROM user_groups WHERE slug = ' . $db->quote($slug))->fetchColumn(), true) ?: [];
$db->exec("UPDATE user_groups SET permissions = '{\"index.view\":true,\"index.search\":true}' WHERE slug = 'verified'");
$db->exec("UPDATE user_groups SET permissions = '{\"index.view\":true,\"stats.view\":true}' WHERE slug = 'member'");
schemaGrantBrowse($db);
check('on the way up from an older version a group that searches may browse, one that only looks may not', !empty($perm('verified')['index.browse']) && empty($perm('member')['index.browse']), json_encode([$perm('verified'), $perm('member')]));

session_destroy();
finish();
