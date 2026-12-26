<?php
require_once __DIR__ . '/homelayout.php';
require_once __DIR__ . '/pagecontent.php';

function homeBlocks(PDO $db, array $cfg, string $baseUrl, ?array $only = null): array {
    $homeBlocks = [];
    $wanted = static fn(string $key): bool => $only === null || in_array($key, $only, true);
    ob_start();
?>
<?php if ($wanted('header')): ob_start(); ?>
<h1><?= sanitize($cfg['site_name'] ?? 'BitTorrent Tracker') ?></h1>
<p><?= sanitize(homeTagline($cfg)) ?></p>
<?php $homeBlocks['header'] = ob_get_clean(); endif; ?>

<?php if ($wanted('stats')): ob_start(); ?>
<?php if (($cfg['tracker_stats_enabled'] ?? '0') === '1' && ($cfg['tracker_stats_show_home'] ?? '1') === '1' && userCan($db, $cfg, 'home.stats')): ?>
<?php
    $cacheData = readTrackerStatsCache();
    $hasCache = $cacheData !== null;
    $clock = trackerStatsClock($cfg, $cacheData, true);
    $isCacheFresh = !$clock['old'];
    $isSilent = $hasCache && trackerStatsFailed($cacheData);
    $peerLabelStyle = $cfg['tracker_stats_peer_label_style'] ?? 'percent';
?>
<?php $homeRenderedAt = $hasCache ? (int)($cacheData['fetched_at'] ?? 0) : 0; ?>
<div id="home-stats-widget" class="home-stats-widget card pos-relative"
     data-has-cache="<?= $hasCache ? '1' : '0' ?>" data-wait="<?= trackerStatsTimeout($cfg) + 35 ?>"
     data-cache-fresh="<?= $isCacheFresh ? '1' : '0' ?>"
     data-remaining-seconds="<?= $clock['left'] ?>" data-failed="<?= $isSilent ? '1' : '0' ?>"
     data-fetched-at="<?= $homeRenderedAt ?>">
    <div class="home-stats-skeleton <?= $hasCache ? 'hidden' : '' ?>">
        <span class="pulse-dot syncing"></span> <?= _h('home.stats_syncing') ?>
    </div>
    <div class="home-stats-content <?= $hasCache ? '' : 'hidden' ?>">
        <div class="home-stat-item">
            <span class="h-label"><?= _h('home.stat_torrents') ?></span>
            <strong class="h-value font-mono text-accent" id="home-val-torrents"><?= $hasCache ? langNumber((int)$cacheData['torrents']) : '—' ?></strong>
        </div>
        <div class="home-stat-divider"></div>
        <div class="home-stat-item">
            <span class="h-label"><?= _h('home.stat_seeds') ?></span>
            <strong class="h-value font-mono text-success" id="home-val-seeds"><?= $hasCache ? langNumber((int)$cacheData['seeds']) : '—' ?></strong>
        </div>
        <div class="home-stat-divider"></div>
        <?php if ($peerLabelStyle === 'peers_card'): ?>
        <div class="home-stat-item">
            <span class="h-label"><?= _h('home.stat_peers') ?></span>
            <strong class="h-value font-mono text-warning" id="home-val-peers"><?= $hasCache ? langNumber((int)$cacheData['peers']) : '—' ?></strong>
        </div>
        <?php else: ?>
        <div class="home-stat-item">
            <span class="h-label"><?= _h('home.stat_leechers') ?></span>
            <strong class="h-value font-mono text-warning" id="home-val-leechers"><?= $hasCache ? langNumber((int)$cacheData['leechers']) : '—' ?></strong>
        </div>
        <?php endif; ?>
        <div class="home-stat-divider"></div>
        <div class="home-stat-item">
            <span class="h-label"><?= _h('home.stat_completed') ?></span>
            <strong class="h-value font-mono text-info" id="home-val-completed"><?= $hasCache ? langNumber((int)$cacheData['completed']) : '—' ?></strong>
        </div>
        <div class="home-stat-divider"></div>
        <div class="home-stat-item">
            <span class="h-label"><?= _h('home.stat_uptime') ?></span>
            <strong class="h-value font-mono text-white" id="home-val-uptime"><?= $hasCache ? sanitize($cacheData['uptime_string']) : '—' ?></strong>
        </div>
        <?php
        $beaconClass = $isSilent ? 'warn' : ($isCacheFresh ? '' : 'syncing');
        $beaconTitle = $isCacheFresh ? _h('home.beacon_live') : _h('home.beacon_syncing');
        ?>
        <div class="home-stat-beacon <?= $beaconClass ?>" title="<?= $beaconTitle ?>">
            <span class="pulse-dot"></span>
        </div>
    </div>
    <small class="home-stats-note" id="home-stats-note" hidden></small>
</div>
<?php endif; ?>
<?php $homeBlocks['stats'] = ob_get_clean(); endif; ?>

<?php if ($wanted('shoutbox')): ob_start(); ?>
<?php if (shoutEnabled($cfg) && shoutPlacement($cfg) !== 'page' && shoutMayView($db, $cfg)): ?>
<?php
    $shoutLimit = shoutWidgetRows($cfg);
    $shoutOnPage = false;
    include __DIR__ . '/../templates/partials/shoutbox_widget.php';
?>
<?php endif; ?>
<?php $homeBlocks['shoutbox'] = ob_get_clean(); endif; ?>

<?php if ($wanted('announce')): ob_start(); ?>
<?php if (!empty($cfg['announce_url']) || !empty($cfg['announce_url_https'])): ?>
<?php
    $udpUrl = $cfg['announce_url'] ?? '';
    $httpUrl = $cfg['announce_url_https'] ?? '';
    $httpLabel = 'HTTP';
    if ($httpUrl && stripos($httpUrl, 'https://') === 0) $httpLabel = 'HTTPS';
    $udpLabel = 'UDP';
    $copyParts = [];
    if ($httpUrl) $copyParts[] = $httpUrl;
    if ($udpUrl) $copyParts[] = $udpUrl;
    $extraUrls = array_values(array_diff(announceUrls($cfg),
                                         array_filter([$udpUrl, $httpUrl])));
    foreach ($extraUrls as $eu) $copyParts[] = $eu;
?>
<div class="code-block pos-relative">
    <button type="button" class="copy-btn ic-btn" data-copy="announce-copy" aria-label="<?= _h('home.announce_copy') ?>" data-tip="<?= _h('home.announce_copy') ?>"><i class="bi bi-copy" aria-hidden="true"></i></button>
    <?php if (!empty($httpUrl)): ?>
    <div class="label"><?= $httpLabel ?></div><code><?= sanitize($httpUrl) ?></code>
    <?php endif; ?>
    <?php if (!empty($udpUrl)): ?>
    <div class="label label-top"><?= $udpLabel ?></div><code><?= sanitize($udpUrl) ?></code>
    <?php endif; ?>
    <?php foreach ($extraUrls as $eu): ?>
    <div class="label label-top">EXTRA</div><code><?= sanitize($eu) ?></code>
    <?php endforeach; ?>
    <?php if ($extraUrls): ?>
    <p class="announce-extra-note"><?= __('home.announce_extra') ?></p>
    <?php endif; ?>
    <span id="announce-copy" class="announce-hidden"><?= sanitize(implode("\n", $copyParts)) ?></span>
</div>
<?php endif; ?>
<?php $homeBlocks['announce'] = ob_get_clean(); endif; ?>

<?php if ($wanted('about')): ob_start(); ?>
<?php
$homeWhitelist = trackerMode($cfg) === 'whitelist';
$homeSched     = scheduleEnabled($cfg);
$homePublicReg = ($homeWhitelist || $homeSched) && ($cfg['whitelist_public_enabled'] ?? '1') === '1';
$homeSince = '';
if (($cfg['footer_os_enabled'] ?? '1') === '1' && !empty($cfg['footer_os_name'])) {
    $homeSince = __('home.about_since', [
        'os'   => sanitize((string)$cfg['footer_os_name']),
        'year' => (int)($cfg['footer_os_since_year'] ?? ($cfg['footer_start_year'] ?? date('Y'))),
    ]);
}
?>
<?php if ($homeSched): ?>
<p><?= __('home.about_sched', [
        'hours' => sanitize(pageContentScheduleText($cfg)),
        'mode'  => __($homeWhitelist ? 'home.mode_whitelist' : 'home.mode_open'),
        'reg'   => $homePublicReg ? __('home.reg_here', ['url' => sanitize($baseUrl . '?action=whitelist')]) : '',
        'since' => $homeSince,
     ]) ?></p>
<?php if ($homePublicReg): ?>
<p class="form-center"><a class="btn" href="<?= $baseUrl ?>?action=whitelist"><?= _h('home.register_btn') ?></a></p>
<?php endif; ?>
<?php elseif ($homeWhitelist): ?>
<p><?= __('home.about_wl', [
        'reg'   => $homePublicReg ? __('home.reg_here', ['url' => sanitize($baseUrl . '?action=whitelist')]) : '',
        'since' => $homeSince,
     ]) ?></p>
<?php if ($homePublicReg): ?>
<p class="form-center"><a class="btn" href="<?= $baseUrl ?>?action=whitelist"><?= _h('home.register_btn') ?></a></p>
<?php endif; ?>
<?php else: ?>
<p><?= __('home.about_open', ['since' => $homeSince]) ?></p>
<?php endif; ?>
<?php $homeBlocks['about'] = ob_get_clean(); endif; ?>

<?php if ($wanted('features')): ob_start(); ?>
<?php
$homeCond = pageContentConditions($cfg, $db);
$homeOn = fn(string $c): bool => !empty($homeCond[$c][0]);
$homeFeat = [
    'home.feat_no_host'      => true,
    'home.feat_sched'        => $homeOn('schedule'),
    'home.feat_wl'           => $homeOn('whitelist') && !$homeOn('schedule'),
    'home.feat_memory'       => true,
    'home.feat_ipv6'         => true,
    'home.feat_index'        => $homeOn('index'),
    'home.feat_search'       => $homeOn('search'),
    'home.feat_accounts'     => $homeOn('users'),
    'home.feat_twofa'        => $homeOn('twofa'),
    'home.feat_profiles'     => $homeOn('profiles'),
    'home.feat_saved'        => $homeOn('saved'),
    'home.feat_friends'      => $homeOn('friends'),
    'home.feat_messages'     => $homeOn('messages'),
    'home.feat_comments'     => $homeOn('comments'),
    'home.feat_descriptions' => $homeOn('descriptions'),
    'home.feat_ratings'      => $homeOn('ratings'),
    'home.feat_shoutbox'     => $homeOn('shoutbox'),
    'home.feat_antispam'     => $homeOn('antispam'),
    'home.feat_transparency' => $homeOn('transparency'),
    'home.feat_languages'    => $homeOn('languages'),
    'home.feat_free'         => true,
];
?>
<ul class="feature-list">
<?php foreach ($homeFeat as $homeKey => $homeShown): ?>
<?php if (!$homeShown) continue; ?>
    <li><?= _h($homeKey) ?></li>
<?php endforeach; ?>
    <li><?= __('home.feat_privacy', ['url' => sanitize($baseUrl . '?action=info')]) ?></li>
</ul>
<?php $homeBlocks['features'] = ob_get_clean(); endif; ?>

<?php if ($wanted('donations')): ob_start(); ?>
<?php if (($cfg['donations_enabled'] ?? '0') === '1'): ?>
<?php
    $donationFields = json_decode($cfg['donation_fields'] ?? '[]', true);
    if (!is_array($donationFields)) $donationFields = [];
?>
<?php foreach ($donationFields as $i => $df):
    $dfLabel = (string)($df['label'] ?? '');
    $dfValue = $df['value'] ?? '';
    $isUrl = preg_match('#^https?://#i', $dfValue);
?>
<?php if ($isUrl): ?>
<div class="card">
    <p><strong><?= sanitize($dfLabel) ?>:</strong></p>
    <a href="<?= sanitize($dfValue) ?>" target="_blank" rel="noopener noreferrer" class="donate-link"><?= sanitize($dfValue) ?></a>
</div>
<?php else: ?>
<div class="card pos-relative">
    <button type="button" class="copy-btn ic-btn" data-copy="copy-df-<?= $i ?>" aria-label="<?= _h('home.donate_copy', ['label' => $dfLabel]) ?>" data-tip="<?= _h('home.donate_copy', ['label' => $dfLabel]) ?>"><i class="bi bi-copy" aria-hidden="true"></i></button>
    <p><strong><?= sanitize($dfLabel) ?>:</strong></p><span class="donate-addr" id="copy-df-<?= $i ?>"><?= sanitize($dfValue) ?></span>
</div>
<?php endif; ?>
<?php endforeach; ?>
<?php endif; ?>
<?php $homeBlocks['donations'] = ob_get_clean(); endif; ?>

<?php if ($wanted('contact')): ob_start(); ?>
<?php if (($cfg['contact_visible'] ?? '1') === '1'): ?>
<div class="contact-report-cta">
    <?= __('home.contact_cta', ['url' => sanitize($baseUrl . '?action=report')]) ?>
</div>
<?php if (($homeMail = homeContactEmail($cfg)) !== ''): ?><p class="contact-disclaimer"><?= _h('home.contact_note_a') ?><?= $homeMail ?></p><?php endif; ?>
<?php endif; ?>
<?php $homeBlocks['contact'] = ob_get_clean(); endif; ?>
<?php
    ob_end_clean();
    return $homeBlocks;
}

function homeContactEmail(array $cfg): string {
    $mail = sanitize((string)($cfg['site_email'] ?? ''));
    if ($mail === '') return '';
    return ($cfg['contact_obfuscate'] ?? '1') === '1' ? '<a href="#" class="obf-email" data-reveal-email>' . _h('home.contact_reveal') . '</a>'
                                                      : '<a href="mailto:' . $mail . '">' . $mail . '</a>';
}

function homePlaceholders(PDO $db, array $cfg, string $baseUrl, string $texts): array {
    preg_match_all('/\{\{block:([a-z_]+)\}\}/', $texts, $named);
    $blocks = homeBlocks($db, $cfg, $baseUrl, $named[1]);
    $n = fn($v) => $v === null ? '—' : langNumber((int)$v);
    $cache = readTrackerStatsCache() ?? [];
    $wl = whitelistStateRead();
    $regOpen = (trackerMode($cfg) === 'whitelist' || scheduleEnabled($cfg)) && ($cfg['whitelist_public_enabled'] ?? '1') === '1';

    $html = [];
    foreach (array_keys(homeSectionCatalog()) as $key) $html['block:' . $key] = $blocks[$key] ?? '';
    return [
        'text' => array_map(static fn(string $v): string => str_replace(['[', ']'], '', $v), [
            'site_url'        => (string)($cfg['site_url'] ?? ''),
            'announce_http'   => (string)($cfg['announce_url_https'] ?? ''),
            'announce_udp'    => (string)($cfg['announce_url'] ?? ''),
            'torrent_count'   => $n($cache['torrents'] ?? null),
            'peer_count'      => $n($cache['peers'] ?? null),
            'seed_count'      => $n($cache['seeds'] ?? null),
            'whitelist_count' => $n(!empty($wl['generated_at']) ? ($wl['count'] ?? 0) : null),
            'year'            => date('Y'),
        ]),
        'html' => $html + [
            'site_name'       => sanitize((string)($cfg['site_name'] ?? '')),
            'register_button' => $regOpen ? '<p class="form-center"><a class="btn" href="' . sanitize($baseUrl) . '?action=whitelist">' . _h('home.register_btn') . '</a></p>' : '',
            'report_link'     => '<a href="' . sanitize($baseUrl) . '?action=report" class="report-link">' . _h('nav.report') . '</a>',
            'contact_email'   => homeContactEmail($cfg),
        ],
    ];
}

function homePlaceholderList(): array {
    $say = static function (string $key, string $en, array $vars = []): string {
        $said = __('a.home.ph_' . $key, $vars);
        if ($said !== 'a.home.ph_' . $key) return $said;
        foreach ($vars as $k => $v) $en = str_replace(':' . $k, (string)$v, $en);
        return $en;
    };
    $out = [];
    foreach (homeSectionCatalog() as $key => $meta) $out['block:' . $key] = $say('block', 'The built-in ":section" section', ['section' => $meta['label']]);
    foreach (['site_name' => 'The site name', 'site_url' => 'The site URL', 'announce_http' => 'The HTTP(S) announce URL',
              'announce_udp' => 'The UDP announce URL', 'torrent_count' => 'Torrents tracked right now',
              'peer_count' => 'Peers right now', 'seed_count' => 'Seeds right now',
              'whitelist_count' => 'Registered torrents', 'year' => 'The current year',
              'register_button' => 'The register button (only while registration is open)',
              'report_link' => 'A link to the report form', 'contact_email' => 'The site email, as a link'] as $k => $v) {
        $out[$k] = $say($k, $v);
    }
    return $out;
}

function homeTextHtml(string $text, string $format, array $cfg, bool $signedIn, array $map, ?array &$unknown = null, ?array &$misplaced = null): string {
    $one = '/\{\{([a-z_]+(?::[a-z_]+)?)\}\}/';
    $text = preg_replace_callback($one, static fn($m) => $map['text'][$m[1]] ?? $m[0], $text) ?? $text;
    $html = richtextRender($text, $format, $cfg, $signedIn);
    $unknown = $misplaced = [];
    $html = preg_replace('/<p>\s*(\{\{block:[a-z_]+\}\})\s*<\/p>/', '$1', $html) ?? $html;
    $parts = preg_split('/(<[^>]*>)/', $html, -1, PREG_SPLIT_DELIM_CAPTURE) ?: [$html];
    foreach ($parts as $i => $part) {
        if (!str_contains($part, '{{')) continue;
        $parts[$i] = preg_replace_callback($one, function ($m) use ($map, $i, &$unknown, &$misplaced) {
            $piece = $map['html'][$m[1]] ?? null;
            if ($piece === null) $unknown[] = $m[1];
            elseif ($i % 2 === 1 && str_contains($piece, '<')) $misplaced[] = $m[1];
            else return $piece;
            return '';
        }, $part) ?? $part;
    }
    $unknown = array_values(array_unique($unknown));
    $misplaced = array_values(array_unique($misplaced));
    return implode('', $parts);
}
