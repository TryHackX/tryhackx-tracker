<?php
require_once __DIR__ . '/settings_registry.php';
require_once __DIR__ . '/meta_order.php';
require_once __DIR__ . '/roothelper.php';

const SETTINGS_COMMANDS = ['tracker_mode_switch_cmd', 'net_limit_cmd', 'backup_cmd', 'livesync_cmd', 'ot_perf_cmd', 'sysctl_cmd', 'dbmem_cmd', 'ot_cluster_cmd', 'tuner_python'];

const SETTINGS_PATTERNS = [
    'whitelist_scrape_url'  => ['#^https?://[^\s]+$#i', 'scrape_url_invalid'],
    'index_source_url'      => ['#^https?://[^\s]+$#i', 'index_source_url_invalid'],
    'announce_url'          => ['#^(udp|https?)://[^\s/]+(/\S*)?$#i', 'announce_url_invalid'],
    'announce_url_https'    => ['#^https?://[^\s/]+(/\S*)?$#i', 'http_url_invalid'],
    'tracker_stats_url'     => ['#^https?://[^\s/]+(/\S*)?$#i', 'http_url_invalid'],
    'auth_bridge_return_url' => ['#^https?://[^\s/]+(/\S*)?$#i', 'http_url_invalid'],
    'auth_bridge_login_url' => ['#^https?://[^\s/]+(/\S*)?$#i', 'http_url_invalid'],
    'backup_script_path'    => ['#^/[A-Za-z0-9 _./-]{1,255}$#', 'backup_script_path_invalid'],
    'backup_gpg_recipient'  => ['/^[A-Za-z0-9@._+-]{1,128}$/', 'backup_gpg_invalid'],
    'backup_db_name'        => ['/^[A-Za-z0-9_]{1,64}$/', 'backup_db_name_invalid'],
    'client_proto_header'   => ['/^[A-Za-z0-9-]{1,64}$/', 'proto_header_invalid'],
    'client_ip_header'      => ['/^[A-Za-z0-9-]{1,64}$/', 'proto_header_invalid'],
];

/** @return list<string> */
function settingWords(string $v, string $between = '/[\s,;]+/'): array {
    return array_values(array_unique(preg_split($between, $v, -1, PREG_SPLIT_NO_EMPTY) ?: []));
}

function settingLine(string $v): string {
    return trim((string)preg_replace('/[\x00-\x1f\x7f]+/u', ' ', $v));
}

/**
 * @param array<string, string> $data
 * @return array{0: array<string, string>, 1: list<string>}
 */
function settingsRules(PDO $db, array $cfg, array $data): array {
    $warnings = [];
    foreach (SETTINGS_PATTERNS as $k => [$shape, $said]) {
        if (($data[$k] ?? '') !== '' && !preg_match($shape, $data[$k])) settingRefuse($k, __('api.settings.' . $said, ['entry' => $data[$k]]));
    }
    foreach (SETTINGS_COMMANDS as $k) {
        if (($data[$k] ?? '') !== '' && !rootHelperCommandOk($data[$k])) settingRefuse($k, __('api.settings.command_invalid'));
    }
    foreach (settingsRegistry() as $k => $r) {
        if ($r[0] === 'zone' && ($data[$k] ?? '') !== '' && !tzValidName($data[$k])) settingRefuse($k, __('api.settings.site_tz_invalid'));
    }
    foreach (['footer_brand_url', 'footer_tracker_url', 'footer_tracker_author_url', 'footer_os_url', 'github_url'] as $k) {
        if (($data[$k] ?? '') !== '' && safeHttpUrl($data[$k]) === '') settingRefuse($k, __('api.settings.footer_url_invalid', ['entry' => $data[$k]]));
    }

    $data = settingsRulesOfSite($cfg, $data);
    $data = settingsRulesOfAccess($db, $cfg, $data, $warnings);
    $data = settingsRulesOfTracker($cfg, $data);
    $data = settingsRulesOfTexts($db, $cfg, $data);
    return [$data, $warnings];
}

function settingsRulesOfSite(array $cfg, array $data): array {
    if (isset($data['site_url']) && (!preg_match('#^https?://#i', $data['site_url']) || !richtextHostOk(parse_url($data['site_url'], PHP_URL_HOST)))) {
        settingRefuse('site_url', __('api.settings.site_url_invalid'));
    }
    if (($data['mail_from_email'] ?? '') !== '') {
        if (!filter_var($data['mail_from_email'], FILTER_VALIDATE_EMAIL)) settingRefuse('mail_from_email', __('api.settings.mail_from_invalid'));
        $hosts = mailFromAllowedHosts(['site_url' => $data['site_url'] ?? ($cfg['site_url'] ?? '')]);
        if ($hosts && !in_array(strtolower(substr(strrchr($data['mail_from_email'], '@'), 1)), $hosts, true)) {
            settingRefuse('mail_from_email', __('api.settings.mail_from_domain', ['hosts' => implode(', ', $hosts)]));
        }
    }
    if (isset($data['mail_sender_address'])) $data['mail_sender_address'] = settingLine($data['mail_sender_address']);
    if (isset($data['default_language']) && $data['default_language'] !== 'auto' && !langSupported($cfg, $data['default_language'])) {
        settingRefuse('default_language', __('api.lang.default_not_enabled'));
    }
    foreach (['password_rules' => null, 'stats_timeline_ranges' => implode(',', settingChoices('stats_timeline_ranges'))] + array_fill_keys(preg_grep('/^rt_formats_/', array_keys(settingsRegistry())), 'bbcode') as $k => $least) {
        if (($data[$k] ?? null) === '' && $least !== null) $data[$k] = $least;
    }

    $icons = iconSettingsNormalise($data, $cfg);
    if ($icons['error'] !== null) settingRefuse('fa_pack', __($icons['error'], $icons['vars']));
    $data = $icons['data'];
    if (($data['shout_emoji_fa_style'] ?? '') !== '') {
        $then = $data + $cfg;
        $loads = iconSetup(['icon_library' => 'fontawesome', 'fa_source' => (string)($then['fa_source'] ?? 'cdn6'), 'fa_pack' => (string)($then['fa_pack'] ?? ''),
                            'fa_pack_styles' => (string)($then['fa_pack_styles'] ?? '[]'), 'fa_style' => (string)($then['fa_style'] ?? 'solid')])['styles'];
        if ($data['shout_emoji_fa_style'] === 'brands' || !isset($loads[$data['shout_emoji_fa_style']])) $data['shout_emoji_fa_style'] = '';
    }

    if (isset($data['donation_fields'])) {
        $rows = json_decode($data['donation_fields'], true);
        $kept = [];
        foreach (array_slice(is_array($rows) ? $rows : [], 0, 15) as $r) {
            $label = trim((string)($r['label'] ?? ''));
            $value = trim((string)($r['value'] ?? ''));
            if ($label !== '' && $value !== '') $kept[] = ['label' => mb_substr($label, 0, 100), 'value' => mb_substr($value, 0, 500)];
        }
        $data['donation_fields'] = (string)json_encode($kept, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    }
    return $data;
}

function settingsRulesOfAccess(PDO $db, array $cfg, array $data, array &$warnings): array {
    if (captchaKeysMark($data + $cfg) !== captchaKeysMark($cfg)) {
        $then = $data + $cfg;
        if (captchaConfigured($cfg) && ($then['recaptcha_enabled'] ?? '0') === '1') {
            foreach (['_site_key' => captchaSiteKey($then), '_secret' => captchaSecret($then)] as $part => $given) {
                if ($given === '') settingRefuse(captchaProvider($then) . $part, __('api.settings.captcha_key_missing'));
            }
        }
        if (captchaConfigured($then)) {
            if (captchaSecretRefused($then)) settingRefuse(captchaProvider($then) . '_secret', __('api.settings.captcha_secret_wrong'));
            $warnings[] = __('api.settings.captcha_try_it');
        }
    }
    if (isset($data['admin_login_path'])) {
        $path = (string)preg_replace('/[^a-z0-9_-]/', '', strtolower($data['admin_login_path'])) ?: 'admin';
        if ($path !== 'admin' && in_array($path, siteReservedActions($data + $cfg, 'admin_login_path'), true)) settingRefuse('admin_login_path', __('api.settings.login_path_taken'));
        $data['admin_login_path'] = $path;
    }
    if (isset($data['shout_page_action'])) {
        $path = strtolower($data['shout_page_action']) ?: 'shoutbox';
        if (!preg_match('/^[a-z0-9_-]{2,32}$/', $path)) settingRefuse('shout_page_action', __('api.settings.shout_address_invalid'));
        if ($path !== 'shoutbox' && in_array($path, siteReservedActions($data + $cfg, 'shout_page_action'), true)) settingRefuse('shout_page_action', __('api.settings.shout_address_taken', ['name' => $path]));
        $data['shout_page_action'] = $path;
    }
    if (isset($data['csp_extra_hosts'])) {
        $hosts = settingWords($data['csp_extra_hosts']);
        if (count($hosts) > CSP_EXTRA_HOSTS_MAX) settingRefuse('csp_extra_hosts', __('api.settings.csp_hosts_too_many', ['max' => CSP_EXTRA_HOSTS_MAX]));
        foreach ($hosts as $h) if (!cspHostOk($h)) settingRefuse('csp_extra_hosts', __('api.settings.csp_host_invalid', ['entry' => $h]));
        $data['csp_extra_hosts'] = implode(' ', $hosts);
    }
    if (isset($data['trusted_proxy_ips'])) {
        $proxies = ipParseList($data['trusted_proxy_ips']);
        foreach ($proxies as $entry) {
            if (!ipCidrValid($entry)) settingRefuse('trusted_proxy_ips', __('api.settings.trusted_proxy_invalid', ['entry' => $entry]));
            if (!trustedProxyEntryOk($entry)) settingRefuse('trusted_proxy_ips', __('api.settings.trusted_proxy_too_wide', ['entry' => $entry, 'four' => TRUSTED_PROXY_MIN_BITS4, 'six' => TRUSTED_PROXY_MIN_BITS6]));
        }
        $data['trusted_proxy_ips'] = implode(', ', $proxies);
    }
    if (isset($data['api_ban_exempt_ips'])) {
        $data['api_ban_exempt_ips'] = implode(', ', array_filter(apiParseIpList($data['api_ban_exempt_ips']), static fn(string $e): bool => (bool)filter_var(explode('/', $e, 2)[0], FILTER_VALIDATE_IP)));
    }
    $then = $data + $cfg;
    $https = requestIsHttps($then);
    if (($data['cookie_secure_mode'] ?? '') === 'always' && !$https) settingRefuse('cookie_secure_mode', __('api.settings.cookie_secure_needs_https'));
    if (($data['hsts_enabled'] ?? '') === '1' && !$https) settingRefuse('hsts_enabled', __('api.settings.hsts_needs_https'));
    if (($data['hsts_preload'] ?? '') === '1'
        && ((string)($then['hsts_include_subdomains'] ?? '0') !== '1' || (int)($then['hsts_max_age'] ?? HSTS_MAX_AGE_DEFAULT) < HSTS_PRELOAD_MIN_AGE)) {
        settingRefuse('hsts_preload', __('api.settings.hsts_preload_requires', ['age' => HSTS_PRELOAD_MIN_AGE]));
    }
    if (($data['health_token'] ?? '') !== '' && strlen($data['health_token']) < HEALTH_TOKEN_MIN) settingRefuse('health_token', __('api.settings.health_token_short', ['min' => HEALTH_TOKEN_MIN]));

    foreach (['users_email_allow', 'users_email_deny'] as $k) {
        if (!isset($data[$k])) continue;
        $list = implode("\n", userEmailDomainList($data[$k]));
        if ($list === '' && $data[$k] !== '') settingRefuse($k, __('api.settings.email_domains_none'));
        $data[$k] = $list;
    }
    if (isset($data['users_reserved_names'])) $data['users_reserved_names'] = implode("\n", array_filter(settingWords(strtolower($data['users_reserved_names'])), 'userValidUsername'));
    if (isset($data['users_default_group'])) {
        $slug = strtolower($data['users_default_group']);
        $st = $db->prepare('SELECT * FROM user_groups WHERE slug = ?');
        $st->execute([$slug]);
        $group = $st->fetch(PDO::FETCH_ASSOC);
        if (!$group) settingRefuse('users_default_group', __('api.settings.default_group_missing'));
        if ($slug === 'guest' || userGroupOpensPanel($group)) settingRefuse('users_default_group', __('api.settings.default_group_' . ($slug === 'guest' ? 'guest' : 'panel'), ['group' => $group['name']]));
        $data['users_default_group'] = $slug;
    }
    return $data;
}

function settingsRulesOfTracker(array $cfg, array $data): array {
    foreach (['whitelist_path' => false, 'blacklist_path' => true] as $k => $linkOk) {
        if (!isset($data[$k]) || ($data[$k] = normalizeListPath($data[$k])) === '') continue;
        $v = validateListPath($data[$k], $linkOk);
        if (!$v['ok']) settingRefuse($k, $v['error']);
    }
    if (isset($data['whitelist_tracker_hosts'])) {
        $data['whitelist_tracker_hosts'] = implode(', ', array_filter(settingWords($data['whitelist_tracker_hosts']),
            static fn(string $h): bool => strlen($h) <= 253 && preg_match('#^([a-z]+://)?[A-Za-z0-9.:\[\]-]+(/.*)?$#', $h) === 1));
    }
    if (isset($data['tracker_schedule'])) {
        $schedule = scheduleParseJson($data['tracker_schedule']);
        if ($schedule === null) settingRefuse('tracker_schedule', __('api.settings.schedule_invalid'));
        $data['tracker_schedule'] = (string)json_encode($schedule);
    }
    if (($data['tracker_ping_address'] ?? '') !== '' && trackerPingParse($data['tracker_ping_address']) === null) settingRefuse('tracker_ping_address', __('api.settings.ping_address_invalid'));
    if (($data['opentracker_service_name'] ?? '') !== '' && !isServiceNameValid($data['opentracker_service_name'])) settingRefuse('opentracker_service_name', __('api.settings.service_name_invalid'));
    if (($data['ot_cpu_affinity'] ?? '') !== '' && !otValidAffinity($data['ot_cpu_affinity'])) settingRefuse('ot_cpu_affinity', __('api.settings.ot_cpu_affinity_invalid'));
    foreach (['livesync_bind_ip' => 'bind', 'livesync_peer_ip' => 'peer', 'livesync_group' => 'group'] as $k => $part) {
        if (($data[$k] ?? '') === '' || ($part === 'group' ? livesyncMulticast($data[$k]) : livesyncPrivateV4($data[$k]))) continue;
        $public = $part !== 'group' && filter_var($data[$k], FILTER_VALIDATE_IP, FILTER_FLAG_IPV4);
        settingRefuse($k, __('api.livesync.err_' . $part . ($public ? '_public' : ''), ['detail' => $data[$k]]));
    }

    if (($data['net_limit_ceiling'] ?? '0') !== '0') $data['net_limit_ceiling'] = (string)max(NET_PPS_MIN, (int)$data['net_limit_ceiling']);
    if (isset($data['net_auto_min']) || isset($data['net_auto_max'])) {
        $min = (int)($data['net_auto_min'] ?? netlimitAutoMin($cfg));
        $max = (int)($data['net_auto_max'] ?? netlimitAutoMax($cfg));
        if ($max < $min) settingRefuse('net_auto_max', __('api.settings.net_auto_band_inverted', ['max' => langNumber($max), 'min' => langNumber($min)]));
    }
    if (isset($data['tuner_loss_targets'])) {
        $targets = tunerParseTargets($data['tuner_loss_targets']);
        if ($targets['bad']) settingRefuse('tuner_loss_targets', __('api.settings.tuner_target_invalid', ['entry' => $targets['bad'][0]]));
        if ($targets['too_many']) settingRefuse('tuner_loss_targets', __('api.settings.tuner_targets_too_many', ['max' => TUNER_TARGETS_MAX]));
        $data['tuner_loss_targets'] = implode(' ', $targets['targets']);
    }

    if (($data['backup_dir'] ?? '') !== '') {
        $v = backupValidateDir($data['backup_dir']);
        if (!$v['ok']) settingRefuse('backup_dir', __('api.settings.backup_dir_rejected', ['error' => $v['error'], 'hint' => ($v['hint'] ? ' ' . $v['hint'] : '')]));
        $data['backup_dir'] = rtrim(settingLine($data['backup_dir']), '/');
    }
    if (isset($data['backup_items'])) $data['backup_items'] = backupSanitizeItems($data['backup_items']);
    if (($data['backup_schedule'] ?? '') !== '' && backupParseSchedule($data['backup_schedule']) === null) settingRefuse('backup_schedule', __('api.settings.backup_schedule_invalid'));

    if (preg_grep('/^meta_order_/', array_keys($data))) {
        $given = [];
        foreach (metaOrderMixKeys() as $k) $given[$k] = $data['meta_order_mix_' . $k] ?? $cfg['meta_order_mix_' . $k] ?? metaOrderDefaultMix()[$k];
        [$data['meta_order_mode'], $shares] = metaOrderNormalise((string)($data['meta_order_mode'] ?? $cfg['meta_order_mode'] ?? ''), $given);
        foreach ($shares as $k => $v) $data['meta_order_mix_' . $k] = (string)$v;
    }
    return $data;
}

function settingsRulesOfTexts(PDO $db, array $cfg, array $data): array {
    foreach (ANTISPAM_CONTEXTS as $c) {
        $k = 'antispam_' . $c . '_steps';
        if (isset($data[$k])) $data[$k] = implode(',', antispamParseSteps($data[$k]));
    }
    foreach (preg_grep('/^sound_default_/', array_keys($data)) as $k) {
        if ($data[$k] !== '' && !isset(soundLibrary($db)[$data[$k]])) $data[$k] = '';
    }
    if (isset($data['shout_rules'])) $data['shout_rules'] = trim((string)preg_replace('/[\x00-\x08\x0b\x0c\x0e-\x1f\x7f]+/u', ' ', $data['shout_rules']));
    if (isset($data['rt_image_hosts'])) $data['rt_image_hosts'] = implode(', ', array_filter(richtextDomains($data['rt_image_hosts']), 'richtextHostOk'));
    if (isset($data['index_files_skip_words'])) $data['index_files_skip_words'] = implode(' ', array_unique(indexWords($data['index_files_skip_words'])));
    foreach (['index_block_words', 'index_block_minor'] as $k) {
        if (isset($data[$k])) $data[$k] = implode("\n", array_filter(array_map('trim', explode("\n", $data[$k])), static fn(string $w): bool => $w !== '' && mb_strlen($w) <= 60));
    }
    if (isset($data['fed_node_name'])) $data['fed_node_name'] = trim((string)preg_replace('/[^\w .\-]/u', '', $data['fed_node_name']));
    return $data;
}
