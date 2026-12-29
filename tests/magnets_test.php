<?php
require_once __DIR__ . '/_lib.php';
[$db, $cfg] = testStart();
$base = ['desc_allow_bbcode' => '1', 'desc_allow_markdown' => '1', 'desc_allow_flarum' => '1', 'desc_max_chars' => '4000', 'desc_max_images' => '3', 'desc_max_links' => '10',
         'site_url' => 'https://tracker.test/', 'link_trusted_domains' => ''];
$hash = '0123456789abcdef0123456789abcdef01234567';
$mag = 'magnet:?xt=urn:btih:0123456789ABCDEF0123456789abcdef01234567&dn=Big.Buck_Bunny.2008&xl=1363148800'
     . '&tr=udp%3A%2F%2Ftracker.example.org%3A6969%2Fannounce&tr=javascript%3Aalert(1)';

$p = richtextMagnetParse($mag);
check('magnet: a btih is read in either case, dn and xl kept, a javascript: tracker dropped',
      $p !== null && $p['hash'] === '0123456789abcdef0123456789abcdef01234567' && $p['size'] === 1363148800
      && str_contains($p['uri'], 'tr=udp%3A%2F%2Ftracker.example.org') && !str_contains($p['uri'], 'javascript'), json_encode($p));
check('magnet: a base32 hash is turned into hex', (richtextMagnetParse('magnet:?xt=urn:btih:AERUKZ4JVPG66AJDIVSYVK3PPMRUNXXX')['hash'] ?? '') !== ''
      && strlen(richtextMagnetParse('magnet:?xt=urn:btih:AERUKZ4JVPG66AJDIVSYVK3PPMRUNXXX')['hash']) === 40);
check('magnet: no btih, a short hash, a hash with a newline after it, and a 12 001-character link are no magnet',
      richtextMagnetParse('magnet:?dn=x') === null && richtextMagnetParse('magnet:?xt=urn:btih:abc') === null
      && richtextMagnetParse('magnet:?xt=urn:btih:0123456789abcdef0123456789abcdef01234567%0A') === null
      && richtextMagnetParse('magnet:?xt=urn:btih:0123456789abcdef0123456789abcdef01234567&dn=' . str_repeat('a', 12000)) === null);
$can = richtextRender("[magnet]{$mag}[/magnet]", 'bbcode', ['rt_magnet_uri' => '1'] + $base, true);
check('magnet: a permitted reader gets the card — the name from dn, the size, one link to open, a copy button, the hash for the swarm numbers',
      str_contains($can, 'class="rt-magnet"') && str_contains($can, '>Big Buck Bunny 2008<') && str_contains($can, '1.27 GiB')
      && substr_count($can, '<a ') === 1 && str_contains($can, 'href="magnet:?xt=urn:btih:0123456789abcdef0123456789abcdef01234567')
      && str_contains($can, 'class="rt-magnet-copy"') && str_contains($can, 'data-mh="0123456789abcdef0123456789abcdef01234567"'), $can);
$locked = richtextRender("[magnet=Alt]{$mag}[/magnet]", 'bbcode', ['rt_magnet_uri' => '0'] + $base, true);
check('magnet: a reader without index.magnet gets the name and the size, and no link, no hash, no copy button',
      str_contains($locked, 'rt-magnet-locked') && str_contains($locked, '>Alt<') && !str_contains($locked, 'magnet:')
      && !str_contains($locked, '0123456789abcdef') && !str_contains($locked, '<a ') && !str_contains($locked, 'rt-magnet-copy'), $locked);
check('magnet: the torrent\'s own magnet is left out of its own description',
      !str_contains(richtextRender("a\n[magnet]{$mag}[/magnet]\nb", 'bbcode',
          ['rt_magnet_uri' => '1', 'rt_magnet_self' => '0123456789abcdef0123456789abcdef01234567'] + $base, true), 'rt-magnet'));
check('magnet: the shoutbox gets the one-line card', str_contains(shoutBodyHtml("x [magnet]{$mag}[/magnet] y", 'bbcode', ['rt_magnet_uri' => '1'] + $base, []),
      'class="rt-magnet rt-magnet-sm"'));
check('magnet: the forum format draws it instead of cutting it out, and Markdown too',
      str_contains(richtextRender("[magnet]{$mag}[/magnet]", 'flarum', ['rt_magnet_uri' => '1'] + $base, true), 'rt-magnet')
      && str_contains(richtextRender("[magnet]{$mag}[/magnet]", 'markdown', ['rt_magnet_uri' => '1'] + $base, true), 'rt-magnet'));
check('magnet: the card is one link in the description\'s count, whoever counts',
      richtextCount("[magnet]{$mag}[/magnet]", 'bbcode', ['rt_magnet_uri' => '0'] + $base) === ['images' => 0, 'links' => 1]);
check('magnet: an excerpt says [magnet] and a mail carries no link',
      richtextExcerpt("Hi [magnet]{$mag}[/magnet] bye") === 'Hi [magnet] bye'
      && !str_contains(richtextRenderForEmail("[magnet]{$mag}[/magnet]", 'bbcode', $base), 'magnet:'));
$evil = 'magnet:?xt=urn:btih:0123456789abcdef0123456789abcdef01234567&dn=%3Cscript%3Ealert(1)%3C%2Fscript%3E%22%20onmouseover%3D%22x';
$ev = richtextRender("[magnet=\"<img src=x onerror=alert(1)>\"]{$evil}[/magnet][magnet]{$evil}[/magnet]", 'bbcode', ['rt_magnet_uri' => '1'] + $base, true);
$dom = new DOMDocument();
@$dom->loadHTML('<?xml encoding="UTF-8"><div>' . $ev . '</div>', LIBXML_NOERROR | LIBXML_NOWARNING);
$bad = [];
foreach ((new DOMXPath($dom))->query('//*') as $node) {
    if (in_array($node->nodeName, ['script', 'img', 'iframe'], true)) $bad[] = $node->nodeName;
    foreach ($node->attributes as $at) if (str_starts_with(strtolower($at->name), 'on')) $bad[] = $node->nodeName . '@' . $at->name;
}
check('magnet: a name or a label made of markup stays words', $bad === [] && str_contains($ev, '&lt;script&gt;'), implode(',', $bad));
$cm = commentParse("Alt [magnet=4K]{$mag}[/magnet]", ['rt_magnet_uri' => '1'] + $base, true);
check('comments: a member\'s [magnet] is a card and one link', str_contains($cm['html'], 'rt-magnet') && $cm['links'] === 1 && $cm['chars'] === 6, json_encode($cm));
check('comments: a guest may not, four are too many, a broken one is a bad link',
      (commentProblem("[magnet]{$mag}[/magnet]", $base, false)['code'] ?? '') === 'no_links'
      && (commentProblem(str_repeat("[magnet]{$mag}[/magnet]", 4), $base, true)['code'] ?? '') === 'too_many_links'
      && (commentProblem('[magnet]magnet:?xt=urn:btih:zz[/magnet]', $base, true)['code'] ?? '') === 'bad_link');
check('lists: a magnet is no visible text in a list\'s description, in every format',
      trim(listDescStrip("[magnet]{$mag}[/magnet]", 'bbcode')) === '' && trim(listDescStrip("[magnet]{$mag}[/magnet]", 'markdown')) === '');

$card = richtextRender("[magnet]{$mag}[/magnet]", 'bbcode', ['rt_magnet_uri' => '1'] + $base, true);
check('the card has the whole hash, after the size and the numbers of the swarm', str_contains($card, "<span class=\"rt-magnet-hash\" title=\"$hash\">$hash</span>")
      && inOrder($card, 'rt-magnet-sl', 'rt-magnet-hash') && inOrder($card, 'rt-magnet-clicks', 'rt-magnet-hash'), $card);
$small = richtextRender("[magnet]{$mag}[/magnet]", 'bbcode', ['rt_magnet_uri' => '1', 'rt_magnet_compact' => '1'] + $base, true);
check('… the one-line card carries the hash only on what counts a click', str_contains($small, 'class="rt-magnet-open" data-h="' . $hash . '"')
      && str_contains($small, 'data-h="' . $hash . '" data-magnet='), $small);
check('… and a reader without index.magnet still gets no hash', !str_contains(richtextRender("[magnet]{$mag}[/magnet]", 'bbcode', ['rt_magnet_uri' => '0'] + $base, true), substr($hash, 0, 16)));

$tr = implode('&', array_map(fn($i) => 'tr=' . rawurlencode('udp://tracker' . $i . '.example.org:6969/announce'), range(1, 120)));
$long = 'magnet:?xt=urn:btih:' . str_repeat('ab', 20) . '&dn=Long&' . $tr;
check('a magnet of ' . strlen($long) . ' characters is a link', strlen($long) > 4000 && richtextMagnetParse($long) !== null);
check('… one past 12 000 is not', richtextMagnetParse($long . str_repeat('&tr=' . rawurlencode('udp://x.example.org:1/a'), 400)) === null);

$mh = str_repeat('f7', 20);
$m = richtextMagnetParse('magnet:?xt=urn:btih:' . $mh . '&dn=Quolbex');
check('a torrent\'s own magnet in its description: hidden by default, shown when the setting says so, any other one always',
      $m !== null && richtextMagnetCard($m, ['rt_magnet_self' => $mh] + $cfg) === ''
      && richtextMagnetCard($m, ['rt_magnet_self' => $mh, 'rt_magnet_self_show' => '1'] + $cfg) !== ''
      && richtextMagnetCard($m, ['rt_magnet_self' => str_repeat('f6', 20)] + $cfg) !== '');

setSettings($db, ['users_enabled' => '1', 'index_enabled' => '1', 'index_search_enabled' => '1', 'index_search_include_whitelist' => '1', 'search_allow_sl_refresh' => '1']);
$rights = static fn(array $may) => $db->prepare('UPDATE user_groups SET permissions = ?')->execute([json_encode(array_fill_keys($may, true))]);
$all = ['index.view', 'index.browse', 'index.magnet', 'whitelist.view'];
$rights($all);
[$ann, $bob] = [testAccount('mg_ann'), testAccount('mg_bob')];
$banned = str_repeat('b', 40);
$db->prepare("INSERT INTO index_hashes (info_hash, name, meta_status, last_seeders, last_leechers) VALUES (?, 'Seen', 'done', 7, 3)")->execute([$hash]);
$db->prepare("INSERT INTO whitelist (info_hash, name, source, banned, scrape_seeders) VALUES (?, 'Banned', 'admin', 1, 9)")->execute([$banned]);
$click = static fn(int $who, string $h): array => testRoute('magnet_click', ['as' => $who, 'body' => ['h' => $h]]);
$clicks = array_map(static fn(array $r): ?int => $r['json']['clicks'] ?? null, [$click($ann, $hash), $click($ann, $hash), $click($bob, $hash), $click($ann, str_repeat('c', 40))]);
check('an opened magnet is counted once a day for each person, and only for a torrent of ours', $clicks === [1, 1, 2, 0], json_encode($clicks));
$who = (string)$db->query('SELECT GROUP_CONCAT(who) FROM magnet_click_log')->fetchColumn();
check('… and who it was is not kept: only a mark made with the secret of the site', preg_match('/^[0-9a-f]{64},[0-9a-f]{64}$/', $who) === 1 && !str_contains($who, hash('sha256', "u$ann")), $who);
$stats = testRoute('magnet_stats', ['as' => $ann, 'get' => ['h' => "$hash,$banned"]]);
check('the card is told the swarm, the clicks and whether one may ask again, and nothing of a banned torrent', $stats['json'] === ['success' => true, 'items' => [$hash => ['s' => 7, 'l' => 3, 'c' => 0]], 'clicks' => [$hash => 2], 'refresh' => true], $stats['text']);
$many = implode(',', array_map(static fn(int $i): string => sha1("m$i"), range(1, 50))) . ",$hash";
check('… for fifty of them at once at most', testRoute('magnet_stats', ['as' => $ann, 'get' => ['h' => $many]])['json']['items'] === []);
$rights(array_diff($all, ['index.magnet']));
check('without the right to magnets there are neither', [testRoute('magnet_stats', ['as' => $ann, 'get' => ['h' => $hash]])['code'], $click($ann, $hash)['code']] === [403, 403]);
$db->exec("INSERT INTO magnet_click_log (info_hash, who, day) VALUES ('$hash', 'x', UTC_DATE() - INTERVAL 5 DAY)");
check('what was clicked two days ago is no longer kept by person', richtextMagnetClicksPrune($db, $cfg) === 1 && (int)$db->query('SELECT COUNT(*) FROM magnet_click_log')->fetchColumn() === 2);

finish();
