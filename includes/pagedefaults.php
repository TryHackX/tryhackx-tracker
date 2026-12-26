<?php
function pageContentFromHtml(string $html, bool $md): string {
    $out = $html;
    $out = preg_replace_callback('#<a\s+href="([^"]*)"[^>]*>(.*?)</a>#is',
        fn($m) => $md ? '[' . $m[2] . '](' . $m[1] . ')' : '[url=' . $m[1] . ']' . $m[2] . '[/url]',
        $out);
    $out = preg_replace('#<strong>(.*?)</strong>#is', $md ? '**$1**' : '[b]$1[/b]', $out);
    $out = preg_replace('#<b>(.*?)</b>#is',           $md ? '**$1**' : '[b]$1[/b]', $out);
    $out = preg_replace('#<em>(.*?)</em>#is',         $md ? '*$1*'   : '[i]$1[/i]', $out);
    $out = preg_replace('#<i>(.*?)</i>#is',           $md ? '*$1*'   : '[i]$1[/i]', $out);
    $out = preg_replace('#<code>(.*?)</code>#is',     $md ? '`$1`'   : '[code]$1[/code]', $out);
    $out = strip_tags($out);
    return html_entity_decode($out, ENT_QUOTES | ENT_HTML5, 'UTF-8');
}

function pageContentDefault(array $cfg, string $page, string $format, string $baseUrl = '', ?string $lang = null): string {
    $md    = $format !== 'bbcode';
    if (str_starts_with($page, 'home:')) {
        $key = substr($page, 5);
        if (homeSectionIsCustom($key)) return '';
        return '{{block:' . $key . '}}' . "\n";
    }
    $spec = pageContentSpec($page);
    if (!$spec) return '';
    $lang  = $lang && langInstalled($lang) ? $lang : langCurrent();
    if (!preg_match('#^https?://#i', $baseUrl) && trim((string)($cfg['site_url'] ?? '')) !== '') {
        $baseUrl = rtrim(trim((string)$cfg['site_url']), '/') . '/';
    }

    $part = function ($p) use ($lang, $md, $baseUrl): string {
        [$key, $params] = pageContentPartArgs($p, $baseUrl, fn(string $name): string => '[[value:' . $name . ']]', false);
        return pageContentFromHtml(langFor($lang, $key, $params), $md);
    };
    $wrap = function ($x, string $body, bool $inline = false): string {
        if (!is_array($x)) return $body;
        foreach (['ifnot', 'if'] as $m) {
            if (!isset($x[$m])) continue;
            $open = '[[' . $m . ':' . $x[$m] . ']]';
            $body = $inline ? $open . $body . '[[/if]]' : $open . "\n" . $body . "\n[[/if]]";
        }
        return $body;
    };
    $sentence = function (array $parts) use ($part, $wrap): string {
        $out = '';
        foreach (array_values($parts) as $i => $p) $out .= $wrap($p, ($i ? ' ' : '') . $part($p), true);
        return $out;
    };
    $heading = fn(int $level, string $x): string => $md
        ? str_repeat('#', $level) . ' ' . $x
        : '[size=' . [1 => 24, 2 => 19, 3 => 16][$level] . '][b]' . $x . '[/b][/size]';
    $block = function (array $b) use (&$block, $md, $part, $wrap, $sentence, $heading): string {
        $items = pageContentItems($b);
        switch ($b[0]) {
            case 'h1': case 'h2': case 'h3':
                $s = $heading((int)substr($b[0], 1), $part($items[0]));
                break;
            case 'p':
                $s = $sentence($items);
                break;
            case 'ol': case 'ul':
                $lines = [];
                foreach (array_values($items) as $n => $p) {
                    $bullet = $md ? ($b[0] === 'ol' ? ($n + 1) . '. ' : '- ') : '[*] ';
                    $lines[] = $wrap($p, $bullet . $part($p));
                }
                $s = implode("\n", $lines);
                if (!$md) $s = ($b[0] === 'ol' ? "[list=1]\n" : "[list]\n") . $s . "\n[/list]";
                break;
            case 'faq':
                $q = array_shift($items);
                $s = ($md ? '**' . $part($q) . '**' : '[b]' . $part($q) . '[/b]') . "\n\n" . $sentence($items);
                break;
            case 'group':
                $s = implode("\n\n", array_map($block, $items));
                break;
            default:
                $s = '';
        }
        return $wrap($b, $s);
    };
    return rtrim(implode("\n\n", array_map($block, $spec))) . "\n";
}

function pageContentSpec(string $page): array {
    if ($page === 'tos') {
        return [
            ['h1', 'tos.h1'],
            ['p', 'tos.intro'],
            ['ol', 'tos.r1', 'tos.r2', 'tos.r3', 'tos.r4', 'tos.r5', 'tos.r6', ['tos.r7', 'url' => 'info'],
                   ['tos.r_wl', 'if' => 'whitelist_or_schedule'], ['tos.r_index', 'if' => 'index'],
                   ['tos.r_report', 'url' => 'report'], 'tos.r8', 'tos.r9'],
            ['group', ['h2', 'tos.acc_head'],
                      ['ol', 'tos.acc1', 'tos.acc_own', ['tos.acc_twofa', 'if' => 'twofa'], ['tos.acc2', 'url' => 'info'],
                             'tos.acc3', ['tos.acc3_api', 'if' => 'api'], 'tos.acc4',
                             ['tos.acc4_cooldown', 'if' => 'email_cooldown', 'vals' => ['days' => 'email_change_days']],
                             'tos.acc5', 'tos.acc_groups',
                             ['tos.acc_bridge', 'if' => 'bridge'], 'tos.acc6', ['tos.acc7', 'ifnot' => 'self_delete'], ['tos.acc7_self', 'if' => 'self_delete'], ['tos.acc8', 'if' => 'search']],
                      'if' => 'users'],
            ['group', ['h2', 'tos.w_head'],
                      ['ol', 'tos.w1', ['tos.w_comments', 'if' => 'comments'], ['tos.w_guests', 'if' => 'guest_comments'],
                             ['tos.w_descriptions', 'if' => 'descriptions'], ['tos.w_lists', 'if' => 'lists'],
                             ['tos.w_messages', 'if' => 'messages'], ['tos.w_shout', 'if' => 'shoutbox'],
                             ['tos.w_profile', 'if' => 'pictures']],
                      'if' => 'community'],
            ['group', ['h2', 'tos.m_head'],
                      ['ol', ['tos.m1', 'if' => 'report_words'], 'tos.m2', 'tos.m3', 'tos.m4', ['tos.m_auto', 'if' => 'auto_penalties'], 'tos.m5'],
                      'if' => 'community'],
            ['group', ['h2', 'tos.s_head'],
                      ['ol', 'tos.s1', ['tos.s1_new', 'if' => 'antispam_new', 'vals' => ['days' => 'antispam_new_days']], 'tos.s2'],
                      'if' => 'antispam'],
            ['group', ['h2', 'tos.lang_head'], ['p', 'tos.lang1'], 'if' => 'languages'],
        ];
    }
    if ($page !== 'info') return [];
    return [
        ['h1', 'info.h1'],
        ['h2', 'info.q_what'], ['p', 'info.a_what'],
        ['h2', 'info.q_ot'], ['p', 'info.a_ot'],
        ['h2', 'info.q_how'], ['p', 'info.a_how'], ['p', 'info.a_memory'],
        ['group', ['h2', 'info.q_wl'], ['p', 'info.a_wl'], 'if' => 'whitelist'],
        ['group', ['h2', 'info.q_sched'],
                  ['p', ['info.a_sched', 'vals' => ['hours' => 'schedule_hours']],
                        ['info.a_sched_wl', 'if' => 'whitelist'], ['info.a_sched_open', 'ifnot' => 'whitelist']],
                  'if' => 'schedule'],
        ['group', ['h2', 'info.q_reg'],
                  ['p', ['info.a_reg_public', 'url' => 'whitelist', 'ifnot' => 'registration_members'],
                        ['info.a_reg_members', 'url' => 'whitelist', 'if' => 'registration_members'],
                        ['info.a_reg_probe', 'if' => 'probe']],
                  'if' => 'registration'],
        ['p', 'info.a_wl_api', 'if' => 'whitelist_or_schedule', 'ifnot' => 'registration'],
        ['group', ['h2', 'info.q_index'],
                  ['p', 'info.a_index', ['info.a_index_fed', 'if' => 'federation']],
                  ['p', ['info.a_index_life', 'vals' => ['grace' => 'index_grace_days', 'protect' => 'index_protect_days']],
                        ['info.a_index_kept', 'if' => 'index_kept']],
                  ['p', ['info.a_index_search', 'url' => 'search'], 'if' => 'search'],
                  'if' => 'index'],
        ['group', ['h2', 'info.q_accounts'],
                  ['p', 'info.a_accounts', ['info.a_accounts_verify', 'if' => 'email_verify'],
                        ['info.a_accounts_email', 'ifnot' => 'email_verify'], ['info.a_accounts_twofa', 'if' => 'twofa']],
                  ['p', 'info.a_devices', ['info.a_devices_idle', 'if' => 'devices_idle', 'vals' => ['days' => 'devices_idle_days']]],
                  ['p', ['info.a_alerts', 'vals' => ['days' => 'account_alert_days']], 'if' => 'account_alerts'],
                  ['p', 'info.a_groups', ['info.a_groups_shop', 'if' => 'api']],
                  ['p', 'info.a_notify', ['info.a_sounds', 'if' => 'sounds']],
                  ['p', 'info.a_pictures', 'if' => 'pictures'],
                  ['p', 'info.a_bridge', 'if' => 'bridge'],
                  'if' => 'users'],
        ['group', ['h2', 'info.q_profiles'],
                  ['p', 'info.a_profiles', ['info.a_profiles_bio', 'if' => 'bio'], 'info.a_profiles_choice'],
                  'if' => 'profiles'],
        ['group', ['h2', 'info.q_saved'],
                  ['p', ['info.a_favourites', 'if' => 'favourites'], ['info.a_lists', 'if' => 'lists'],
                        ['info.a_lists_public', 'if' => 'lists_public'], ['info.a_lists_friends', 'if' => 'lists_friends']],
                  'if' => 'saved'],
        ['group', ['h2', 'info.q_people'],
                  ['p', 'info.a_friends', 'if' => 'friends'],
                  ['p', 'info.a_directory', 'if' => 'directory'],
                  ['p', 'info.a_messages', ['info.a_messages_hidden', 'if' => 'friends', 'vals' => ['days' => 'pm_hidden_days']], 'info.a_messages_archive',
                        ['info.a_messages_returns', 'if' => 'archive_returns'], ['info.a_messages_stays', 'ifnot' => 'archive_returns'],
                        ['info.a_messages_trash', 'if' => 'trash', 'vals' => ['days' => 'pm_trash_days']],
                        ['info.a_messages_now', 'ifnot' => 'trash'], 'info.a_messages_keep',
                        ['info.a_messages_copy', 'vals' => ['days' => 'pm_report_copy_days']],
                        ['info.a_messages_private', 'if' => 'trash'], ['info.a_messages_private_archive', 'ifnot' => 'trash'],
                        'if' => 'messages'],
                  'if' => 'people'],
        ['group', ['h2', 'info.q_words'],
                  ['p', 'info.a_comments', ['info.a_comments_guest', 'if' => 'guest_comments'], 'if' => 'comments'],
                  ['p', 'info.a_descriptions', 'if' => 'descriptions'],
                  ['p', 'info.a_ratings', 'if' => 'ratings'],
                  'if' => 'writing'],
        ['group', ['h2', 'info.q_shout'],
                  ['p', ['info.a_shout', 'vals' => ['days' => 'shout_keep_days', 'rows' => 'shout_keep_rows']]],
                  'if' => 'shoutbox'],
        ['h2', 'info.q_reports'],
        ['p', ['info.a_report', 'urls' => ['url' => 'report', 'status' => 'status']],
              ['info.a_report_transparency', 'if' => 'transparency', 'url' => 'transparency'],
              ['info.a_report_names', 'if' => 'report_names'], ['info.a_report_names_blocked', 'if' => 'report_names_blocked']],
        ['p', ['info.a_moderation', 'if' => 'reportable'], ['info.a_moderation_pm', 'if' => 'messages'],
              ['info.a_moderation_what', 'url' => 'tos'], 'if' => 'community'],
        ['group', ['h2', 'info.q_antispam'],
                  ['p', 'info.a_antispam', ['info.a_antispam_new', 'if' => 'antispam_new', 'vals' => ['days' => 'antispam_new_days']],
                        'info.a_antispam_keep'],
                  'if' => 'antispam'],
        ['h2', 'info.q_data'],
        ['p', 'info.a_data'],
        ['ul', 'info.d_tracker',
               ['info.d_stats', 'if' => 'stats'],
               ['info.d_index', 'if' => 'index'],
               ['info.d_registrations', 'if' => 'whitelist_or_schedule'],
               ['info.d_reports', 'if' => 'archives_kept', 'vals' => ['days' => 'archives_keep_days']],
               ['info.d_reports_ever', 'ifnot' => 'archives_kept'],
               ['info.d_account', 'if' => 'users'],
               ['info.d_twofa', 'if' => 'twofa'],
               ['info.d_devices', 'if' => 'users'],
               ['info.d_messages', 'if' => 'messages'],
               ['info.d_message_reports', 'if' => 'report_days', 'vals' => ['days' => 'pm_report_keep_days']],
               ['info.d_message_reports_kept', 'if' => 'messages', 'ifnot' => 'report_days'],
               ['info.d_comments', 'if' => 'comments'],
               ['info.d_descriptions', 'if' => 'descriptions'],
               ['info.d_votes', 'if' => 'ratings', 'vals' => ['days' => 'rep_ban_keep_days']],
               ['info.d_images', 'if' => 'users', 'vals' => ['hours' => 'images_unused_hours']],
               ['info.d_tags', 'if' => 'tags'],
               ['info.d_requests', 'if' => 'requests'],
               'info.d_magnets',
               ['info.d_forum', 'if' => 'api'],
               ['info.d_orders', 'if' => 'api'],
               ['info.d_shouts', 'if' => 'shoutbox', 'vals' => ['days' => 'shout_keep_days']],
               ['info.d_moderation', 'if' => 'community'],
               ['info.d_antispam', 'if' => 'antispam'],
               'info.d_limits',
               ['info.d_audit', 'if' => 'audit', 'ifnot' => 'users', 'vals' => ['days' => 'audit_keep_days']],
               ['info.d_audit_members', 'if' => 'audit_members', 'vals' => ['days' => 'audit_keep_days']],
               'info.d_panel',
               ['info.d_cleanups', 'if' => 'users', 'vals' => ['days' => 'cleanup_undo_days']],
               'info.d_mail',
               ['info.d_partners', 'if' => 'api'],
               ['info.d_api_bans', 'if' => 'api'],
               ['info.d_backups', 'if' => 'backup_days', 'vals' => ['days' => 'backup_keep_days']],
               ['info.d_backups_any', 'if' => 'backups', 'ifnot' => 'backup_days'],
               ['info.d_csp', 'if' => 'csp_reports'],
               'info.d_weblog'],
        ['p', ['info.a_delete', 'ifnot' => 'self_delete'], ['info.a_delete_self', 'if' => 'self_delete', 'vals' => ['days' => 'account_delete_days']], 'info.a_delete_what',
              ['info.a_export', 'if' => 'account_export'], 'if' => 'users'],
        ['h2', 'info.q_cookies'],
        ['ul', 'info.c_session',
               ['info.c_remember', 'if' => 'users'],
               'info.c_panel',
               ['info.c_lang', 'if' => 'languages'],
               'info.c_storage',
               ['info.c_cdn', 'if' => 'icons_cdn'],
               ['info.c_captcha', 'if' => 'captcha'],
               ['info.c_images', 'if' => 'images'],
               ['info.c_images_click', 'if' => 'images_click'],
               ['info.c_youtube', 'if' => 'youtube'],
               ['info.c_youtube_thumb', 'if' => 'youtube_thumb'],
               ['info.c_video', 'if' => 'video_files'],
               'info.c_none'],
        ['h2', 'info.faq_head'],
        ['faq', 'info.faq_q1', 'info.faq_a1', ['info.faq_a1_wl', 'if' => 'whitelist']],
        ['faq', 'info.faq_q2', 'info.faq_a2', ['info.faq_a2_index', 'if' => 'index']],
        ['faq', 'info.faq_q3', 'info.faq_a3'],
        ['faq', 'info.faq_q4', 'info.faq_a4'],
        ['faq', 'info.faq_q5', 'info.faq_a5'],
        ['faq', 'info.faq_q6', 'info.faq_a6', 'if' => 'languages'],
        ['faq', 'info.faq_q7', 'info.faq_a7', 'if' => 'users', 'ifnot' => 'self_delete'],
        ['faq', 'info.faq_q7', 'info.faq_a7_self', 'if' => 'self_delete'],
    ];
}

function pageContentItems(array $b): array {
    $out = [];
    foreach ($b as $k => $v) if (is_int($k) && $k > 0) $out[] = $v;
    return $out;
}

/** @return array{conds: string[], vals: string[], keys: string[]} */
function pageContentSpecNames(string $page): array {
    $conds = []; $vals = []; $keys = [];
    $walk = function ($x) use (&$walk, &$conds, &$vals, &$keys): void {
        if (!is_array($x)) { $keys[] = (string)$x; return; }
        foreach (['if', 'ifnot'] as $m) if (isset($x[$m])) $conds[] = (string)$x[$m];
        foreach (($x['vals'] ?? []) as $name) $vals[] = (string)$name;
        if (isset($x[0]) && in_array($x[0], ['h1', 'h2', 'h3', 'p', 'ol', 'ul', 'faq', 'group'], true)) {
            foreach (pageContentItems($x) as $i) $walk($i);
        } else {
            $keys[] = (string)$x[0];
        }
    };
    foreach (pageContentSpec($page) as $b) $walk($b);
    return ['conds' => array_values(array_unique($conds)), 'vals' => array_values(array_unique($vals)),
            'keys' => array_values(array_unique($keys))];
}

function pageContentPartArgs($p, string $baseUrl, callable $value, bool $html): array {
    if (!is_array($p)) return [(string)$p, []];
    $params = [];
    $routes = $p['urls'] ?? [];
    if (isset($p['url'])) $routes['url'] = $p['url'];
    foreach ($routes as $param => $route) {
        $u = $baseUrl . '?action=' . $route;
        $params[$param] = $html ? htmlspecialchars($u, ENT_QUOTES, 'UTF-8') : $u;
    }
    foreach (($p['vals'] ?? []) as $param => $name) $params[$param] = $value((string)$name);
    return [(string)$p[0], $params];
}

function pageContentHtml(?PDO $db, array $cfg, string $page, string $baseUrl): string {
    $spec = pageContentSpec($page);
    if (!$spec) return '';
    $conds = pageContentConditions($cfg, $db);
    $vals  = pageContentValues($cfg, $db);
    $shown = fn($x): bool => !is_array($x)
        || ((!isset($x['if']) || !empty($conds[$x['if']][0])) && (!isset($x['ifnot']) || empty($conds[$x['ifnot']][0])));
    $part = function ($p) use ($baseUrl, $vals): string {
        [$key, $params] = pageContentPartArgs($p, $baseUrl,
            fn(string $name): string => htmlspecialchars(pageContentValueText($vals[$name][0] ?? '', $vals[$name][2] ?? ''), ENT_QUOTES, 'UTF-8'), true);
        $s = __($key, $params);
        return preg_match('/<(?:a|strong|em|b|i|code|kbd|br|span|small|sup)\b/i', $s) ? $s : htmlspecialchars($s, ENT_QUOTES, 'UTF-8');
    };
    $sentence = function (array $parts) use ($part, $shown): string {
        $out = [];
        foreach ($parts as $p) if ($shown($p)) $out[] = $part($p);
        return implode(' ', $out);
    };
    $block = function (array $b) use (&$block, $part, $shown, $sentence): string {
        if (!$shown($b)) return '';
        $items = pageContentItems($b);
        switch ($b[0]) {
            case 'h1': case 'h2': case 'h3':
                return '<' . $b[0] . '>' . $part($items[0]) . '</' . $b[0] . ">\n";
            case 'p':
                $s = $sentence($items);
                return $s === '' ? '' : '<p>' . $s . "</p>\n";
            case 'ol': case 'ul':
                $li = '';
                foreach ($items as $p) if ($shown($p)) $li .= '    <li>' . $part($p) . "</li>\n";
                if ($li === '') return '';
                return $b[0] === 'ol' ? "<ol class=\"tos-list\">\n" . $li . "</ol>\n" : "<ul class=\"feature-list\">\n" . $li . "</ul>\n";
            case 'faq':
                $q = array_shift($items);
                $a = $sentence($items);
                if ($a === '') return '';
                return '<div class="faq-item"><div class="faq-q">' . $part($q) . '</div><div class="faq-a">' . $a . "</div></div>\n";
            case 'group':
                return implode('', array_map($block, $items));
        }
        return '';
    };
    return implode('', array_map($block, $spec));
}
