<?php
require_once __DIR__ . '/_lib.php';
$root = dirname(__DIR__);
langInit(['default_language' => 'en']);

$db = getDb();
$cfg = getSettings($db);

check('only the two pages it claims are editable', PAGECONTENT_PAGES === ['tos', 'info']);
check('the catalogue names a route and a template for each',
      count(array_filter(pageContentCatalog(), fn($m) => isset($m['route'], $m['template'], $m['label']))) === 2);
foreach (pageContentCatalog() as $k => $m) {
    check("$k: the template it claims to replace exists", is_file($root . '/' . $m['template']), $m['template']);
}
$GLOBALS['__lang']['current'] = null; langInvalidate(); langInit(['default_language' => 'pl']);
$plCat = pageContentCatalog();
$plHome = pageContentLabel('home:stats', $cfg);
$GLOBALS['__lang']['current'] = null; langInvalidate(); langInit(['default_language' => 'en']);
check('1.73.0: the pages are named in the reader\'s language — by their own headings (tos.h1, info.h1) — and a home section as "Home page — …"',
      $plCat['tos']['label'] === langFor('pl', 'tos.h1') && $plCat['info']['label'] === langFor('pl', 'info.h1') && $plCat['tos']['label'] !== 'Terms of Service'
      && $plHome === langFor('pl', 'a.pages.home_section', ['section' => langFor('pl', 'a.home.sec_name_stats')]),
      json_encode([$plCat['tos']['label'], $plCat['info']['label'], $plHome], JSON_UNESCAPED_UNICODE));
$wlCfg   = array_merge($cfg, ['tracker_mode' => 'whitelist', 'users_enabled' => '1', 'index_enabled' => '0']);
$openCfg = array_merge($cfg, ['tracker_mode' => 'blacklist', 'users_enabled' => '0', 'index_enabled' => '0']);

$resolved = fn(array $c, string $page, string $fmt = 'markdown') => pageContentResolveMarkers(pageContentDefault($c, $page, $fmt, '', 'en'), $c);
$rawTos = pageContentDefault($wlCfg, 'tos', 'markdown', '', 'en');
check('the default carries conditional markers rather than deciding in PHP',
      substr_count($rawTos, '[[if:') >= 4 && substr_count($rawTos, '[[/if]]') >= 4, (string)substr_count($rawTos, '[[if:'));
check('the raw default is the same text whatever the mode — the markers do the deciding',
      $rawTos === pageContentDefault($openCfg, 'tos', 'markdown', '', 'en'));
check('resolving leaves no marker behind', !str_contains($resolved($openCfg, 'tos'), '[['));
check('an unknown condition hides its block and is reported',
      pageContentResolveMarkers('a [[if:bogus]]X[[/if]] b', $cfg, null, $unk) === 'a  b' && $unk === ['bogus']);
check('[[ifnot:]] is the complement', pageContentResolveMarkers('[[ifnot:users]]NO[[/if]]', $openCfg, null) === 'NO'
      && pageContentResolveMarkers('[[ifnot:users]]NO[[/if]]', $wlCfg, null) === '');
check('one level of nesting resolves innermost first',
      pageContentResolveMarkers('[[if:users]]U[[if:whitelist]]W[[/if]][[/if]]', $wlCfg, null) === 'UW');
$tosWl = $resolved($wlCfg, 'tos');
$tosOpen = $resolved($openCfg, 'tos');
check('the whitelist clause is in the terms when the tracker is in whitelist mode',
      str_contains($tosWl, 'Registering a torrent is free'));
check('… and is absent when it is not', !str_contains($tosOpen, 'Registering a torrent is free'));
check('the account terms appear only when accounts are on',
      str_contains($tosWl, 'User accounts') && !str_contains($tosOpen, 'User accounts'));

$specItems = function (array $c, string $page): array {
    $conds = pageContentConditions($c, null);
    $shown = fn($x): bool => !is_array($x) || ((!isset($x['if']) || !empty($conds[$x['if']][0]))
                                             && (!isset($x['ifnot']) || empty($conds[$x['ifnot']][0])));
    $lists = 0; $items = 0;
    $walk = function (array $b) use (&$walk, $shown, &$lists, &$items): void {
        if (!$shown($b)) return;
        if ($b[0] === 'group') { foreach (pageContentItems($b) as $i) $walk($i); return; }
        if ($b[0] !== 'ol' && $b[0] !== 'ul') return;
        $n = count(array_filter(pageContentItems($b), $shown));
        if ($n) { $lists++; $items += $n; }
    };
    foreach (pageContentSpec($page) as $b) $walk($b);
    return [$lists, $items];
};
foreach (['whitelist' => $wlCfg, 'open' => $openCfg] as $label => $c) {
    foreach (['tos', 'info'] as $page) {
        [$lists, $items] = $specItems($c, $page);
        $md = richtextRender($resolved($c, $page), 'markdown', $cfg, true);
        $html = pageContentHtml(null, $c, $page, '/');
        $mdLists = substr_count($md, '<ol') + substr_count($md, '<ul');
        $htmlLists = substr_count($html, '<ol') + substr_count($html, '<ul');
        check("$label/$page: the default text has every item the spec shows, in as many lists (no list split in two)",
              substr_count($md, '<li') === $items && $mdLists === $lists, substr_count($md, '<li') . "/$items items, $mdLists/$lists lists");
        check("$label/$page: … and so has the page the template prints",
              substr_count($html, '<li') === $items && $htmlLists === $lists, substr_count($html, '<li') . "/$items items, $htmlLists/$lists lists");
        check("$label/$page: no empty item, no marker, no untranslated key",
              !preg_match('/<li[^>]*>\s*<\/li>/', $md . $html) && !str_contains($md . $html, '[[')
              && !preg_match('/\b(?:info|tos)\.[a-z0-9_]+\b/', strip_tags($html)));
    }
}
$split = pageContentResolveMarkers("1. a\n[[if:bogus]]\n2. b\n[[/if]]\n3. c\n", $openCfg, null);
check('a hidden item takes its line break with it — the list stays one list', $split === "1. a\n3. c\n", json_encode($split));
check('… a shown one keeps its line', pageContentResolveMarkers("1. a\n[[ifnot:bogus]]\n2. b\n[[/if]]\n3. c\n", $openCfg, null) === "1. a\n2. b\n3. c\n");
check('… a marker inside a sentence still only removes itself',
      pageContentResolveMarkers("A[[if:bogus]] B[[/if]] C.\nD", $openCfg, null) === "A C.\nD");
check('… and a shown block with nothing left in it goes like a hidden one',
      pageContentResolveMarkers("x\n[[ifnot:bogus]]\n[[if:bogus]]\ny\n[[/if]]\n[[/if]]\nz", $openCfg, null) === "x\nz");
$long = [];
foreach ([25000, 59000] as $size) {
    $words = str_repeat('słowo [x] ', intdiv($size, 10));
    $got = pageContentResolveMarkers("A\n[[if:bogus]]\n{$words}\n[[/if]]\nB", $openCfg, null);
    if ($got !== "A\nB") $long[] = "$size hidden: " . strlen($got);
    if (pageContentResolveMarkers("A\n[[ifnot:bogus]]\n{$words}\n[[/if]]\nB", $openCfg, null) !== "A\n{$words}\nB") $long[] = "$size shown";
}
check('a block of any length is hidden while its condition is not true, and whole while it is', $long === [], implode(', ', $long));
check('a value marker reads the setting when the page is shown — a number of days with its noun',
      ($v12 = pageContentResolveMarkers('wait [[value:email_change_days]]', ['users_email_change_cooldown_days' => '12'] + $openCfg, null)) === 'wait 12 days', $v12);
check('… and the noun agrees with the number: one day is "1 day"',
      ($v1 = pageContentResolveMarkers('wait [[value:email_change_days]]', ['users_email_change_cooldown_days' => '1'] + $openCfg, null)) === 'wait 1 day', $v1);
check('… in Polish: 1 dzień, 2 dni, 5 dni, 22 dni; in English 1 day, 30 days',
      pageContentDays(1, 'pl') === '1 dzień' && pageContentDays(2, 'pl') === '2 dni' && pageContentDays(5, 'pl') === '5 dni'
      && pageContentDays(22, 'pl') === '22 dni' && pageContentDays(1, 'en') === '1 day' && pageContentDays(30, 'en') === '30 days',
      implode('|', [pageContentDays(1, 'pl'), pageContentDays(2, 'pl'), pageContentDays(1, 'en'), pageContentDays(30, 'en')]));
check('… a count that is not days stays a bare number',
      pageContentResolveMarkers('[[value:shout_keep_rows]]', $openCfg, null) === (string)pageContentValues($openCfg, null)['shout_keep_rows'][0]);
$dayVals = array_keys(array_filter(pageContentValues($wlCfg, null), fn($v) => ($v[2] ?? '') === 'days'));
$doubled = [];
foreach (['tos', 'info'] as $page) {
    $walkV = function ($x) use (&$walkV, &$doubled, $dayVals): void {
        if (!is_array($x)) return;
        if (isset($x[0]) && in_array($x[0], ['h1', 'h2', 'h3', 'p', 'ol', 'ul', 'faq', 'group'], true)) {
            foreach (pageContentItems($x) as $i) $walkV($i);
            return;
        }
        foreach (($x['vals'] ?? []) as $param => $name) {
            if (!in_array($name, $dayVals, true)) continue;
            foreach (['en', 'pl'] as $l) {
                $s = langFor($l, (string)$x[0]);
                if (preg_match('/:' . preg_quote((string)$param, '/') . '\s+(?:days?|dni|dnia|dniach|dzień)\b/u', $s)) $doubled[] = "$l:{$x[0]}";
            }
        }
    };
    foreach (pageContentSpec($page) as $b) $walkV($b);
}
check('no shipped sentence writes "days"/"dni" after a value that carries its noun', !$doubled, implode(',', $doubled));
check('… an unknown value is removed and reported',
      pageContentResolveMarkers('a [[value:bogus]] b', $openCfg, null, $unkV) === 'a  b' && $unkV === ['value:bogus']);
$schedCfg = ['tracker_schedule_enabled' => '1', 'tracker_schedule_tz' => 'Europe/Warsaw', 'tracker_mode' => 'whitelist',
             'tracker_schedule' => json_encode(['mon' => ['from' => '10:00', 'to' => '02:30'], 'tue' => ['from' => '10:00', 'to' => '02:30'],
                                                'wed' => ['from' => '10:00', 'to' => '02:30'], 'thu' => ['from' => '10:00', 'to' => '02:30'],
                                                'fri' => ['from' => '10:00', 'to' => '02:30'], 'sat' => 'all', 'sun' => 'all'])];
check('the whitelist hours in English, grouped as the panel groups them',
      ($sEn = pageContentScheduleText($schedCfg)) === 'Mon–Fri 10:00–02:30 the next day, Sat–Sun all day, Europe/Warsaw time', $sEn);
check('… and the value marker carries the same words', pageContentResolveMarkers('[[value:schedule_hours]]', $schedCfg, null) === $sEn);
check('… with no parenthesis of their own', !str_contains($sEn, '(') && !str_contains($sEn, ')'));
check('… while the panel\'s scheduleDescribe() is untouched',
      scheduleDescribe($schedCfg) === 'Mon–Fri 10:00–02:30 (next day), Sat–Sun all day (Europe/Warsaw)', scheduleDescribe($schedCfg));
check('… and in Polish the same week is Polish words',
      ($sPl = pageContentScheduleText($schedCfg, 'pl')) === 'pon–pt 10:00–02:30 następnego dnia, sob–niedz cały dzień, czas Europe/Warsaw', $sPl);
$sameDayCfg = ['tracker_schedule' => json_encode(['mon' => ['from' => '08:00', 'to' => '18:00'], 'tue' => 'none',
               'wed' => ['from' => '22:00', 'to' => '00:00'], 'thu' => 'none', 'fri' => 'none', 'sat' => 'none', 'sun' => 'none'])] + $schedCfg;
check('… single days, a same-day window and one past midnight',
      ($sOne = pageContentScheduleText($sameDayCfg)) === 'Mon 08:00–18:00, Wed 22:00–00:00 the next day, Europe/Warsaw time', $sOne);
check('… a week with no whitelist hours says so',
      str_starts_with(pageContentScheduleText(['tracker_schedule' => json_encode(array_fill_keys(SCHEDULE_DAYS, 'none'))] + $schedCfg), 'none'));
foreach (['tos', 'info'] as $page) {
    $names = pageContentSpecNames($page);
    $condsAll = pageContentConditions($wlCfg, null);
    $valsAll = pageContentValues($wlCfg, null);
    $badC = array_values(array_diff($names['conds'], array_keys($condsAll)));
    $badV = array_values(array_diff($names['vals'], array_keys($valsAll)));
    $badK = array_values(array_filter($names['keys'], fn($k) => !langHas($k) || !langFor('pl', $k) || langFor('pl', $k) === $k));
    check("$page: every condition the spec names exists", !$badC, implode(',', $badC));
    check("$page: every value the spec names exists", !$badV, implode(',', $badV));
    check("$page: every key the spec names exists in English and Polish", !$badK, implode(',', $badK));
}

$INFO_KEYS = [
    'info.d_account'         => ['users', 'user_group_members', 'user_friends', 'user_blocks', 'user_favourites', 'user_lists', 'saved_searches', 'user_media', 'user_notifications'],
    'info.d_twofa'           => ['user_twofa'],
    'info.d_devices'         => ['user_tokens'],
    'info.d_partners'        => ['user_identities', 'auth_handoffs'],
    'info.d_registrations'   => ['whitelist'],
    'info.d_reports'         => ['reports', 'archives', 'appeals', 'appeal_archives'],
    'info.d_messages'        => ['user_messages', 'message_threads', 'message_typing'],
    'info.d_message_reports' => ['message_reports'],
    'info.d_comments'        => ['hash_comments'],
    'info.d_descriptions'    => ['wl_content_edits', 'hash_content'],
    'info.d_votes'           => ['hash_votes'],
    'info.d_images'          => ['images', 'image_removals', 'image_uploads'],
    'info.d_tags'            => ['hash_tags', 'hash_tag_log', 'hash_tag_blocks', 'tags', 'tag_categories', 'tag_cat_suggestions', 'tag_favourites'],
    'info.d_requests'        => ['wl_requests', 'wl_request_votes'],
    'info.d_magnets'         => ['magnet_click_log'],
    'info.d_forum'           => ['forum_descs'],
    'info.d_orders'          => ['user_group_orders'],
    'info.d_shouts'          => ['shouts', 'shout_mentions', 'shout_emotes'],
    'info.d_moderation'      => ['content_reports', 'user_warnings'],
    'info.d_antispam'        => ['antispam_state'],
    'info.d_audit_members'   => ['audit_log'],
    'info.d_panel'           => ['panel_sessions'],
    'info.d_cleanups'        => ['cleanups'],
    'info.d_mail'            => ['mail_queue', 'sent_emails', 'email_preferences', 'unsubscribed_emails'],
    'info.d_api_bans'        => ['api_bans'],
];
$NOBODY = [
    'api_clients'  => 'the address of a partner\'s server',
    'page_content' => 'the name the owner signs in to the panel with, at the owner\'s own page',
    'system_events' => 'the panel name of whoever restarted the tracker or changed the limit, for the panel alone',
    'settings_history' => 'the panel name of the owner who saved the settings, for the owner alone',
];
$columns = $db->query("SELECT TABLE_NAME AS t, COLUMN_NAME AS c FROM information_schema.COLUMNS WHERE TABLE_SCHEMA = DATABASE()
                          AND COLUMN_NAME REGEXP '^(ip|ip_bucket|who|subject|email|voter_key|u_low|u_high|updated_by|added_by|created_by|decided_by|uploaded_by|blocked_by|removed_by|lifted_by|.*_(ip|user_id|email|mail)|(by|user|author|reporter|sender|submitter|friend|blocked|actor)_id)$'
                        ORDER BY 1, 2")->fetchAll(PDO::FETCH_KEY_PAIR | PDO::FETCH_GROUP);
$told = array_merge(...array_values($INFO_KEYS));
$silent = array_diff(array_keys($columns), $told, array_keys($NOBODY));
check('the Information page names every table that keeps something about a person', $silent === [], implode(', ', $silent));
check('… and names none that is gone', array_diff($told, array_keys($columns)) === [], implode(', ', array_diff($told, array_keys($columns))));
check('… each by a line that is on the page', array_diff(array_keys($INFO_KEYS), pageContentSpecNames('info')['keys']) === [],
      implode(', ', array_diff(array_keys($INFO_KEYS), pageContentSpecNames('info')['keys'])));

$infoWl = $resolved($wlCfg, 'info');
$infoOpen = $resolved($openCfg, 'info');
check('the info page gains its whitelist section in whitelist mode',
      str_contains($infoWl, '## Whitelist mode') && !str_contains($infoOpen, '## Whitelist mode'));
check('the FAQ answer changes with the mode',
      str_contains($infoWl, 'In whitelist mode a registration can also simply be removed')
      && !str_contains($infoOpen, 'In whitelist mode a registration')
      && str_contains($infoOpen, 'A hash can be banned'));

$md = pageContentDefault($wlCfg, 'tos', 'markdown', '', 'en');
$bb = pageContentDefault($wlCfg, 'tos', 'bbcode', '', 'en');
check('markdown uses real headings', str_starts_with($md, '# Terms of Service'));
check('bbcode has no heading tag, so it uses a large bold line instead',
      str_starts_with($bb, '[size=24][b]Terms of Service[/b][/size]'), substr($bb, 0, 60));
check('markdown numbers its list', str_contains($md, '1. The service is free'));
check('bbcode uses [list=1]', str_contains($bb, '[list=1]') && str_contains($bb, '[*] The service is free'));
check('an unknown format is treated as markdown rather than producing nothing',
      pageContentDefault($wlCfg, 'tos', 'nonsense', '', 'en') === $md);

$plMd = pageContentDefault($wlCfg, 'tos', 'markdown', '', 'pl');
check('the default is generated in the language asked for', str_starts_with($plMd, '# Regulamin'), substr($plMd, 0, 40));
check('… and is not the English one', $plMd !== $md);
check('the generator has no English text of its own left in it',
      !str_contains((string)file_get_contents($root . '/includes/pagedefaults.php'),
                    'The service is free for personal use'));
check('HTML in a string becomes markdown', str_contains($md, '**Connecting to the tracker'), '');
check('… and bbcode', str_contains($bb, '[b]Connecting to the tracker'), '');
check('no HTML tag survives into the page source', !preg_match('/<(strong|em|a |code)/', $md . $bb));

$mdInfo = pageContentDefault($wlCfg, 'info', 'markdown', '', 'en');
check('the Info default passes the page validator too', pageContentValidate($mdInfo, 'markdown', $cfg) === null,
      (string)pageContentValidate($mdInfo, 'markdown', $cfg));
check('… and is longer than a description may be — the case this validator exists for', mb_strlen($mdInfo) > 4000);
check('a page still keeps the image limit author text has',
      pageContentValidate(str_repeat("[img]https://example.com/a.png[/img]\n", 200), 'bbcode', $cfg) !== null);
foreach (['markdown' => $md, 'bbcode' => $bb] as $fmt => $body) {
    check("$fmt: the default passes the validator a page is saved through",
          pageContentValidate($body, $fmt, $cfg) === null, (string)pageContentValidate($body, $fmt, $cfg));
    $html = richtextRender($body, $fmt, $cfg, true);
    check("$fmt: it renders to something with the terms in it",
          str_contains($html, 'Commercial organizations require written permission'));
    check("$fmt: and with a list", substr_count($html, '<li') >= 9, (string)substr_count($html, '<li'));
}
$mdHtml = richtextRender($md, 'markdown', $cfg, true);
check('markdown produces a heading element', (bool)preg_match('/<h[1-6]/', $mdHtml));
$absCfg = ['site_url' => 'https://tracker.example.org'] + $wlCfg;
$absMd = pageContentDefault($absCfg, 'tos', 'markdown', '/', 'en');
check('the default links to the site\'s own pages with absolute addresses',
      str_contains($absMd, '](https://tracker.example.org/?action=info)'), substr($absMd, 0, 200));
check('… which the renderer keeps as links',
      str_contains(richtextRender(pageContentResolveMarkers($absMd, $absCfg), 'markdown', $absCfg, true), 'href="https://tracker.example.org/?action=info"'));

$db->exec("DELETE FROM page_content WHERE page IN ('tos','info')");
check('nothing stored means nothing active', pageContentActive($db, 'tos', $cfg, 'en') === null);

$r = pageContentSave($db, $cfg, 'tos', 'en', 'markdown', "# Mine\n\nJust this.", false, 'test');
check('a draft saves', empty($r['error']), json_encode($r));
check('… and a draft is NOT what visitors get', pageContentActive($db, 'tos', $cfg, 'en') === null);
check('… but the panel can see it', (pageContentGet($db, 'tos', 'en')['draft_body'] ?? '') === "# Mine\n\nJust this.");

$r = pageContentSave($db, $cfg, 'tos', 'en', 'markdown', "# Mine\n\nJust this.", true, 'test');
check('publishing makes it active', empty($r['error']) && pageContentActive($db, 'tos', $cfg, 'en') !== null);
check('… and the active row carries its format', (pageContentActive($db, 'tos', $cfg, 'en')['format'] ?? '') === 'markdown');

$db->exec("DELETE FROM page_content WHERE page IN ('tos','info')");
pageContentSave($db, $cfg, 'tos', 'pl', 'markdown', "# Moj regulamin", true, 'test');
check('a visitor in that language gets that version', (pageContentActive($db, 'tos', $cfg, 'pl')['lang'] ?? '') === 'pl');
check('a visitor in ANOTHER language gets it too rather than the built-in page',
      (pageContentActive($db, 'tos', $cfg, 'en')['lang'] ?? '') === 'pl');
pageContentSave($db, $cfg, 'tos', 'en', 'markdown', "# My terms", true, 'test');
check('… until that language has its own', (pageContentActive($db, 'tos', $cfg, 'en')['lang'] ?? '') === 'en');
check('… and the first one is untouched', (pageContentActive($db, 'tos', $cfg, 'pl')['lang'] ?? '') === 'pl');
check('the site default outranks English in the chain',
      pageContentLangChain(['default_language' => 'pl'], 'de') === ['de', 'pl', 'en'],
      implode(',', pageContentLangChain(['default_language' => 'pl'], 'de')));
check('"auto" is not a language and never enters the chain',
      !in_array('auto', pageContentLangChain(['default_language' => 'auto'], 'pl'), true));
pageContentReset($db, 'tos', 'pl');
check('restoring one language leaves the others alone',
      pageContentGet($db, 'tos', 'pl') === null && pageContentGet($db, 'tos', 'en') !== null);
check('… and that language now falls back to the one that is left',
      (pageContentActive($db, 'tos', $cfg, 'pl')['lang'] ?? '') === 'en');
check('a language that is not installed cannot be saved for',
      isset(pageContentSave($db, $cfg, 'tos', 'zz', 'markdown', 'x', true, 'test')['error']));
$db->exec("DELETE FROM page_content WHERE page IN ('tos','info')");
pageContentSave($db, $cfg, 'tos', 'en', 'markdown', "# Mine\n\nJust this.", true, 'test');

check('an empty page cannot be published',
      isset(pageContentSave($db, $cfg, 'tos', 'en', 'markdown', "   ", true, 'test')['error']));
check('an empty page CAN be saved as a draft',
      empty(pageContentSave($db, $cfg, 'tos', 'en', 'markdown', "", false, 'test')['error']));
check('a page that is not in the catalogue is refused',
      isset(pageContentSave($db, $cfg, 'home', 'en', 'markdown', 'x', true, 'test')['error']));
check('an unknown format is refused rather than guessed at',
      isset(pageContentSave($db, $cfg, 'tos', 'en', 'html', 'x', true, 'test')['error']));
check('something longer than the cap is refused',
      isset(pageContentSave($db, $cfg, 'tos', 'en', 'markdown', str_repeat('a', PAGECONTENT_MAX + 1), true, 'test')['error']));
$bad = str_repeat("[img]https://example.com/a.png[/img]\n", 200);
check('text the renderer would refuse elsewhere is refused here too',
      isset(pageContentSave($db, $cfg, 'tos', 'en', 'bbcode', $bad, true, 'test')['error']),
      json_encode(pageContentSave($db, $cfg, 'tos', 'en', 'bbcode', $bad, true, 'test')));

pageContentSave($db, $cfg, 'tos', 'en', 'markdown', "# Mine", true, 'test');
check('restore removes the row', pageContentReset($db, 'tos', 'en') && pageContentGet($db, 'tos', 'en') === null);
check('… and nothing is active afterwards', pageContentActive($db, 'tos', $cfg, 'en') === null);
$db->exec("DELETE FROM page_content WHERE page IN ('tos','info')");

$schema = schemaSource();
check('the table is created', str_contains($schema, 'CREATE TABLE IF NOT EXISTS `page_content`'));
check('the table is keyed by page AND language', str_contains($schema, 'PRIMARY KEY (`page`, `lang`)'));
check('… and an older install is migrated to it',
      str_contains($schema, "schemaColumnExists(\$db, 'page_content', 'lang')"));
check('the endpoint is routed', apiKnows('admin/page_content'));
check('changing a public page is owner-only (no permission entry)',
      adminEndpointPermission('admin/page_content') === null);
check('edits are audited', auditEndpointAction('admin/page_content') === 'page.edit');
check('… under the settings group', auditGroupOf('page.edit') === 'settings');
$idx = (string)file_get_contents($root . '/index.php');
check('the router consults the override', str_contains($idx, 'pageContentActive($db, $action, $cfg)'));
check('… and only for the pages in the catalogue', str_contains($idx, 'in_array($action, PAGECONTENT_PAGES, true)'));
$tpl = testSettingsPage();
check('the settings section exists', str_contains($tpl, 'id="section-pages"'));
check('the editor modal exists', str_contains($tpl, 'id="pageEditModal"'));
check('the language rail exists', str_contains($tpl, 'id="pc-langs"'));
$js = (string)file_get_contents($root . '/assets/js/admin-pagecontent.js');
check('the editor reaches its endpoint (& not ?, or the endpoint name is wrong)',
      str_contains($js, "admin/page_content&page=") && !str_contains($js, "admin/page_content?"));
check('no browser confirm() is used — the panel has its own dialog',
      !str_contains($js, 'window.confirm'));
check('the editor script is loaded after admin-common.js, which it needs',
      inOrder($tpl, 'admin-common.js', 'admin-pagecontent.js'));

finish();
