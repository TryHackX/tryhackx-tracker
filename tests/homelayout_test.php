<?php
require_once __DIR__ . '/_lib.php';
$root = dirname(__DIR__);
langInit(['default_language' => 'en']);

function cfgOf(array $stored): array { return ['home_layout' => json_encode($stored)]; }

$keys = homeSectionKeys();

check('the catalogue has the eight sections the page is built from', count($keys) === 8, implode(',', $keys));
check('no stored layout means the shipped order', homeLayoutOrder([]) === $keys);
check('… and nothing hidden', homeLayout([])['hidden'] === []);
check('… and it reports itself as the built-in layout', homeLayoutIsDefault([]));
check('unparseable JSON falls back to the shipped order rather than an empty page',
      homeLayoutOrder(['home_layout' => '{not json']) === $keys);
check('a layout that is valid JSON but the wrong shape does too',
      homeLayoutOrder(['home_layout' => '"a string"']) === $keys);
foreach (homeSectionCatalog() as $k => $m) {
    check("$k: the catalogue says what it is", ($m['about'] ?? '') !== '' && ($m['label'] ?? '') !== '');
}
$enD = include $root . '/lang/en.php';
$plD = include $root . '/lang/pl.php';
$secDrift = array_filter(array_keys(homeSectionCatalog()), fn($k) => array_filter([$enD, $plD], fn($d) => trim((string)($d['a.home.sec_name_' . $k] ?? '')) === '' || trim((string)($d['a.home.sec_line_' . $k] ?? '')) === ''));
check('every section has its name and line in both languages', $secDrift === [], implode(',', $secDrift));
$GLOBALS['__lang']['current'] = null; langInvalidate(); langInit(['default_language' => 'pl']);
$plCatH = homeSectionCatalog();
$plLabel = homeSectionLabel([], 'stats');
$plCustom = homeSectionLabel(cfgOf(['order' => array_merge($keys, ['custom_1']), 'custom' => [['key' => 'custom_1', 'label' => 'Moja sekcja']]]), 'custom_1');
$GLOBALS['__lang']['current'] = null; langInvalidate(); langInit(['default_language' => 'en']);
check('… said in the reader\'s language (Polish here), an operator\'s own section name as they wrote it',
      $plCatH['about']['label'] === $plD['a.home.sec_name_about'] && $plCatH['stats']['about'] === $plD['a.home.sec_line_stats']
      && $plLabel === $plD['a.home.sec_name_stats'] && $plCustom === 'Moja sekcja', json_encode([$plLabel, $plCustom]));
$hbSrc = (string)file_get_contents($root . '/includes/homeblocks.php');
$phMiss = [];
foreach (['block', 'site_name', 'site_url', 'announce_http', 'announce_udp', 'torrent_count', 'peer_count', 'seed_count',
          'whitelist_count', 'year', 'register_button', 'report_link', 'contact_email'] as $ph) {
    if (!isset($enD['a.home.ph_' . $ph], $plD['a.home.ph_' . $ph])) $phMiss[] = $ph;
}
check('… the page editor\'s placeholder lines are the dictionary\'s (a.home.ph_*), the names in braces never words',
      $phMiss === [] && str_contains($hbSrc, "\$out['block:' . \$key] = \$say('block', 'The built-in \":section\" section', ['section' => \$meta['label']]);")
      && str_contains($hbSrc, '$out[$k] = $say($k, $v);'), implode(',', $phMiss));
check('… and the home page\'s live-sync beacon says the dictionary\'s words (the ones the script writes when it takes the title over)',
      str_contains($hbSrc, "\$beaconTitle = \$isCacheFresh ? _h('home.beacon_live') : _h('home.beacon_syncing');")
      && !str_contains($hbSrc, "'Live Syncing'") && !str_contains($hbSrc, "'Syncing Swarms...'")
      && ($enD['home.beacon_live'] ?? '') === ($enD['js.app.live_syncing'] ?? '?') && ($plD['home.beacon_live'] ?? '') === ($plD['js.app.live_syncing'] ?? '?')
      && ($enD['home.beacon_syncing'] ?? '') === ($enD['js.app.syncing_swarms'] ?? '?') && ($plD['home.beacon_syncing'] ?? '') === ($plD['js.app.syncing_swarms'] ?? '?'));

check('a heading defaults to the wording that ships', homeHeading([], 'about') === 'About the Tracker');
check('the tagline defaults to the wording that ships',
      homeTagline([]) === 'Public BitTorrent tracker powered by OpenTracker');
check('the catalogue stores heading KEYS, not English', homeSectionCatalog()['about']['heading'] === 'home.about_head');
check('every heading key resolves to something other than itself',
      count(array_filter(homeSectionCatalog(), fn($m) => $m['heading'] !== null && __($m['heading']) === $m['heading'])) === 0);
$c = cfgOf(['order' => $keys, 'headings' => ['about' => 'O trackerze'], 'tagline' => 'Trzymamy roje']);
check('a stored heading is used', homeHeading($c, 'about') === 'O trackerze');
check('a stored tagline is used', homeTagline($c) === 'Trzymamy roje');
check('a section with no stored heading keeps the built-in one', homeHeading($c, 'contact') === 'Contact');
check('sections that have no heading at all report an empty one',
      homeHeading([], 'header') === '' && homeHeading([], 'stats') === '');

$older = array_values(array_diff($keys, ['features', 'contact']));
$c = cfgOf(['order' => $older]);
$got = homeLayoutOrder($c);
check('a section the stored order never heard of is still rendered',
      count($got) === count($keys) && !array_diff($keys, $got), implode(',', $got));
check('… and it lands where the catalogue puts it, not at the end',
      array_search('features', $got, true) < array_search('contact', $got, true)
      && array_search('contact', $got, true) === count($got) - 1, implode(',', $got));

$c = cfgOf(['order' => array_merge($keys, ['ghost', 'phantom'])]);
check('keys that are not sections are dropped', homeLayoutOrder($c) === $keys);

$c = cfgOf(['order' => ['about', 'about', 'about']]);
$got = homeLayoutOrder($c);
check('a key listed three times appears once', count($got) === count($keys) && count(array_unique($got)) === count($got),
      implode(',', $got));
check('… and everything else is still there', !array_diff($keys, $got));

$c = cfgOf(['order' => $keys, 'hidden' => ['ghost']]);
check('hiding something that is not a section hides nothing', homeLayout($c)['hidden'] === []);

$c = cfgOf(['order' => $keys, 'hidden' => ['header']]);
check('a stored layout cannot hide the page title however it got that way',
      !homeSectionHidden($c, 'header'), json_encode(homeLayout($c)['hidden']));
$r = homeLayoutValidate($keys, ['header'], [], '');
check('… and saving one is refused with a reason', isset($r['error']), json_encode($r));

$r = homeLayoutValidate($keys, [], [], '');
check('the shipped order validates', isset($r['ok']), json_encode($r));
check('… and stores as the built-in layout', homeLayoutIsDefault(['home_layout' => $r['json']]), $r['json']);

check('an order missing a section is refused',
      isset(homeLayoutValidate(array_slice($keys, 1), [], [], '')['error']));
check('an order with a duplicate is refused',
      isset(homeLayoutValidate(array_merge(array_slice($keys, 1), ['about']), [], [], '')['error']));
check('an order with an unknown key is refused',
      isset(homeLayoutValidate(array_merge(array_slice($keys, 1), ['ghost']), [], [], '')['error']));
check('a heading longer than the cap is refused',
      isset(homeLayoutValidate($keys, [], ['about' => str_repeat('x', HOME_HEADING_MAX + 1)], '')['error']));
check('a tagline longer than the cap is refused',
      isset(homeLayoutValidate($keys, [], [], str_repeat('x', HOME_HEADING_MAX + 1))['error']));

$r = homeLayoutValidate($keys, [], ['about' => 'About the Tracker'], 'Public BitTorrent tracker powered by OpenTracker');
check('re-typing the built-in wording stores nothing', homeLayoutIsDefault(['home_layout' => $r['json']]), $r['json']);
$r = homeLayoutValidate($keys, [], ['about' => '   '], '   ');
check('a blank heading means "use the built-in one"', homeLayoutIsDefault(['home_layout' => $r['json']]), $r['json']);
$r = homeLayoutValidate($keys, [], ['about' => "Two   \n  words"], '');
check('whitespace in a heading is collapsed',
      json_decode($r['json'], true)['headings']['about'] === 'Two words', $r['json']);
$r = homeLayoutValidate($keys, [], ['header' => 'nope', 'stats' => 'nope'], '');
check('a section with no heading cannot be given one',
      json_decode($r['json'], true)['headings'] === [], $r['json']);

$order = ['header', 'announce', 'stats', 'shoutbox', 'features', 'about', 'contact', 'donations'];
$r = homeLayoutValidate($order, ['donations'], ['features' => 'What you get'], 'A tracker');
check('a rearranged layout validates', isset($r['ok']), json_encode($r));
$c = ['home_layout' => $r['json']];
check('… and reads back in the order it was saved', homeLayoutOrder($c) === $order, implode(',', homeLayoutOrder($c)));
check('… with the hidden section hidden', homeSectionHidden($c, 'donations') && !homeSectionHidden($c, 'about'));
check('… the renamed heading renamed', homeHeading($c, 'features') === 'What you get');
check('… the others untouched', homeHeading($c, 'about') === 'About the Tracker');
check('a saved heading is shown verbatim whatever the language',
      homeHeading(['home_layout' => json_encode(['order' => $keys, 'headings' => ['about' => 'Mine']])], 'about') === 'Mine');
check('… the tagline changed', homeTagline($c) === 'A tracker');
check('… and it no longer claims to be the built-in layout', !homeLayoutIsDefault($c));

$db = getDb();
setSettings($db, ['default_language' => 'en', 'home_layout' => json_encode(['order' => ['header', 'features', 'about', 'announce', 'stats', 'shoutbox', 'donations', 'contact'], 'hidden' => ['announce'],
                                                                             'headings' => ['features' => 'What you get'], 'tagline' => 'A tracker of mine'])]);
$page = (string)file_get_contents(testSite() . '?lang=en');
check('the front page is in the order of the layout, with its own heading and tagline', inOrder($page, 'A tracker of mine', '<h2>What you get</h2>', '<h2>About the Tracker</h2>') && !str_contains($page, '<h2>Features</h2>'), substr(strip_tags($page), 0, 600));
check('… and a hidden section is not in it', !str_contains($page, '<h2>Announce URL</h2>') && !str_contains($page, 'id="announce-copy"'));
setSettings($db, ['home_layout' => '']);
$page = (string)file_get_contents(testSite() . '?lang=en');
check('without a layout it is as shipped', inOrder($page, '<h2>Announce URL</h2>', '<h2>About the Tracker</h2>', '<h2>Features</h2>') && !str_contains($page, 'What you get'), substr(strip_tags($page), 0, 600));

$c = cfgOf(['order' => $keys, 'custom' => [['key' => 'custom_2', 'label' => 'How to connect']]]);
check('a custom section is part of the order', in_array('custom_2', homeLayoutOrder($c), true));
$ord = homeLayoutOrder($c);
check('… lands last when the order forgot it', end($ord) === 'custom_2');
check('… its label is its default heading', homeHeading($c, 'custom_2') === 'How to connect');
check('… and it is recognised as custom', homeSectionIsCustom('custom_2') && !homeSectionIsCustom('about'));
check('a custom section with a bad key is dropped', homeLayout(cfgOf(['custom' => [['key' => 'evil; drop', 'label' => 'x']]]))['custom'] === []);
$r = homeLayoutValidate(array_merge($keys, ['custom_1']), [], [], '', [['key' => 'custom_1', 'label' => 'Mine']]);
check('a layout with a custom section validates', isset($r['ok']), json_encode($r));
check('… and stores it', (json_decode($r['json'], true)['custom'][0]['label'] ?? '') === 'Mine');
check('… and is no longer the built-in layout', !homeLayoutIsDefault(['home_layout' => $r['json']]));
check('an order that forgets a custom section is refused',
      isset(homeLayoutValidate($keys, [], [], '', [['key' => 'custom_1', 'label' => 'Mine']])['error']));
check('a custom section without a label is refused',
      isset(homeLayoutValidate(array_merge($keys, ['custom_1']), [], [], '', [['key' => 'custom_1', 'label' => '  ']])['error']));
check('more than the cap is refused',
      isset(homeLayoutValidate(array_merge($keys, array_map(fn($i) => "custom_$i", range(1, 7))), [], [], '',
            array_map(fn($i) => ['key' => "custom_$i", 'label' => "s$i"], range(1, 7)))['error']));

require_once $root . '/includes/settings_registry.php';
check('home_layout is not among what a save of Settings takes', !isset(settingsRegistry()['home_layout']));

finish();
