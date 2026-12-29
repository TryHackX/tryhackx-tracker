<?php
require_once __DIR__ . '/_lib.php';
$root = dirname(__DIR__);
require_once $root . '/includes/settings_catalog.php';

check('default sign-in path is admin', adminLoginPath([]) === 'admin');
check('empty falls back to admin', adminLoginPath(['admin_login_path' => '   ']) === 'admin');
check('custom path kept', adminLoginPath(['admin_login_path' => 'admin123yzxadminxxx']) === 'admin123yzxadminxxx');
check('path is lower-cased (index.php lower-cases the action too)', adminLoginPath(['admin_login_path' => 'SeCrEt_Panel']) === 'secret_panel');
check('junk characters stripped', adminLoginPath(['admin_login_path' => 'pa/../th?x=1']) === 'pathx1', adminLoginPath(['admin_login_path' => 'pa/../th?x=1']));
check('over-long path falls back', adminLoginPath(['admin_login_path' => str_repeat('a', 65)]) === 'admin');
check('reserved public route refused', adminLoginPath(['admin_login_path' => 'stats']) === 'admin');
check('reserved panel route refused', adminLoginPath(['admin_login_path' => 'settings']) === 'admin');
check('404 template route refused', adminLoginPath(['admin_login_path' => 'notfound']) === 'admin');
check('custom flag off by default', adminLoginPathCustom([]) === false);
check('custom flag on when moved', adminLoginPathCustom(['admin_login_path' => 'zzz']) === true);
foreach (adminPanelActions() as $a) {
    if ($a === 'admin') continue;
    check("panel action '$a' cannot be used as a sign-in path", adminLoginPath(['admin_login_path' => $a]) === 'admin');
}

check('hidden behaviour defaults to home', adminHiddenBehavior([]) === 'home');
check('hidden behaviour: login', adminHiddenBehavior(['admin_hidden_behavior' => 'login']) === 'login');
check('hidden behaviour: 404', adminHiddenBehavior(['admin_hidden_behavior' => '404']) === '404');
check('hidden behaviour: garbage falls back to home', adminHiddenBehavior(['admin_hidden_behavior' => 'whatever']) === 'home');

check('four providers known', captchaProviders() === ['recaptcha', 'recaptcha_v3', 'turnstile', 'hcaptcha']);
check('unknown provider falls back to reCAPTCHA v2', captchaProvider(['captcha_provider' => 'nope']) === 'recaptcha');
$keys = [
    'recaptcha'    => ['recaptcha_site_key', 'recaptcha_secret'],
    'recaptcha_v3' => ['recaptcha_v3_site_key', 'recaptcha_v3_secret'],
    'turnstile'    => ['turnstile_site_key', 'turnstile_secret'],
    'hcaptcha'     => ['hcaptcha_site_key', 'hcaptcha_secret'],
];
foreach ($keys as $provider => [$siteKey, $secretKey]) {
    $cfg = ['recaptcha_enabled' => '1', 'captcha_provider' => $provider, $siteKey => 'SITE', $secretKey => 'SECRET'];
    check("$provider: site key resolved", captchaSiteKey($cfg) === 'SITE');
    check("$provider: secret resolved", captchaSecret($cfg) === 'SECRET');
    check("$provider: configured", captchaConfigured($cfg) === true);
    check("$provider: not configured without a secret", captchaConfigured(['recaptcha_enabled' => '1', 'captcha_provider' => $provider, $siteKey => 'SITE']) === false);
    check("$provider: master switch off wins", captchaConfigured(['recaptcha_enabled' => '0'] + $cfg) === false);
    $tags = captchaHeadTags($cfg);
    check("$provider: head tags emitted", $tags !== '' && str_contains($tags, "CAPTCHA_PROVIDER = '$provider'"));
    if ($provider === 'recaptcha_v3') {
        check("$provider: no loader callback needed", !str_contains($tags, 'onCaptchaApiLoad'));
    } else {
        check("$provider: onCaptchaApiLoad defined before the loader",
            strpos($tags, 'window.onCaptchaApiLoad') !== false
            && inOrder($tags, 'window.onCaptchaApiLoad', '<script src=')
            && str_contains($tags, 'onload=onCaptchaApiLoad'));
    }
}
check('hcaptcha loads js.hcaptcha.com with explicit render', str_contains(captchaHeadTags(['recaptcha_enabled' => '1', 'captcha_provider' => 'hcaptcha', 'hcaptcha_site_key' => 'S', 'hcaptcha_secret' => 'X']), 'https://js.hcaptcha.com/1/api.js?onload=onCaptchaApiLoad&render=explicit'));
check('turnstile loads challenges.cloudflare.com', str_contains(captchaHeadTags(['recaptcha_enabled' => '1', 'captcha_provider' => 'turnstile', 'turnstile_site_key' => 'S', 'turnstile_secret' => 'X']), 'challenges.cloudflare.com/turnstile/v0/api.js'));
check('v3 binds the loader to the site key', str_contains(captchaHeadTags(['recaptcha_enabled' => '1', 'captcha_provider' => 'recaptcha_v3', 'recaptcha_v3_site_key' => 'S1', 'recaptcha_v3_secret' => 'X']), 'api.js?render=S1'));
check('no head tags when CAPTCHA is off', captchaHeadTags(['recaptcha_enabled' => '0']) === '');

$htaccess = (string)@file_get_contents($root . '/.htaccess');
check('.htaccess gives a policy to static drawings and pages, and to the pictures kept as files, only',
      preg_match_all('/Header\s+\S+\s+Content-Security-Policy/', $htaccess) === 2 && preg_match_all('/Header set Content-Security-Policy "default-src \'none\'"/', $htaccess) === 1
      && (bool)preg_match('/<FilesMatch "\\\\\.\(html\?\|svg\)\$">\s*Header set Content-Security-Policy "default-src \'none\'/', $htaccess));

check('token: generic name', captchaTokenFromInput(['captcha_token' => 'A']) === 'A');
check('token: reCAPTCHA field', captchaTokenFromInput(['g-recaptcha-response' => 'B']) === 'B');
check('token: Turnstile field', captchaTokenFromInput(['cf-turnstile-response' => 'C']) === 'C');
check('token: hCaptcha field', captchaTokenFromInput(['h-captcha-response' => 'D']) === 'D');
check('token: none', captchaTokenFromInput(['x' => 'y']) === '');
check('empty token never verifies', verifyCaptcha('', ['captcha_provider' => 'hcaptcha', 'hcaptcha_secret' => 'S']) === false);
check('hCaptcha fails closed without a secret', verifyHcaptcha('tok', []) === false);
check('v3 notice only for v3', captchaNoticeHtml(['recaptcha_enabled' => '1', 'captcha_provider' => 'recaptcha_v3', 'recaptcha_v3_site_key' => 'S', 'recaptcha_v3_secret' => 'X']) !== ''
    && captchaNoticeHtml(['recaptcha_enabled' => '1', 'captcha_provider' => 'hcaptcha', 'hcaptcha_site_key' => 'S', 'hcaptcha_secret' => 'X']) === '');

require_once $root . '/includes/settings_rules.php';
$groups = settingsCatalogGroups();
$kw = settingsCatalogKeywords();
check('catalogue: groups have id/title/icon/keywords', (bool)$groups && count(array_filter($groups, fn($g) => !empty($g['id']) && !empty($g['title']) && !empty($g['icon']) && !empty($g['keywords']))) === count($groups));
$ids = array_column($groups, 'id');
check('catalogue: group ids unique', count($ids) === count(array_unique($ids)));
check('catalogue: keywords are non-empty strings', count(array_filter($kw, fn($v) => is_string($v) && trim($v) !== '')) === count($kw));
$tpl = testSettingsPage();
preg_match_all('/class="settings-section" id="[a-z-]+" data-group="([a-z-]+)"/', $tpl, $m);
$used = array_unique($m[1]);
check('catalogue: every section group exists', count($used) > 0 && !array_diff($used, $ids), implode(',', array_diff($used, $ids)));
check('catalogue: every group is used by a section', !array_diff($ids, $used), implode(',', array_diff($ids, $used)));
$runs = [];
foreach ($m[1] as $g) { if (!$runs || end($runs) !== $g) $runs[] = $g; }
check('catalogue: the page lays its sections out group by group, in the sub-menu\'s order', $runs === $ids, implode(' ', $runs));
preg_match_all('/class="settings-section" id="([a-z0-9-]+)" data-group="([a-z-]+)"/', $tpl, $mg);
$groupOf = array_combine($mg[1], $mg[2]);
foreach (['section-digest' => 'mail', 'section-favourites' => 'profiles', 'section-lists' => 'profiles',
          'section-profiles' => 'profiles', 'section-iplists' => 'network', 'section-public-pages' => 'maintenance',
          'section-health' => 'maintenance', 'section-audit' => 'maintenance', 'section-limits' => 'security',
          'section-reputation' => 'content', 'section-users' => 'users'] as $sec => $grp) {
    check("catalogue: $sec is under $grp", ($groupOf[$sec] ?? '') === $grp, (string)($groupOf[$sec] ?? 'missing'));
}
$wlFrom = (int)strpos($tpl, 'id="section-whitelist"');
$wlSec = $wlFrom > 0 ? substr($tpl, $wlFrom, (int)strpos($tpl, 'class="settings-section"', $wlFrom + 30) - $wlFrom) : '';
check('catalogue: the blacklist file path is beside the whitelist file path, in the accesslist section',
      str_contains($wlSec, 'name="whitelist_path"') && str_contains($wlSec, 'name="blacklist_path"') && str_contains($wlSec, 'id="btn-test-blacklist"')
      && substr_count($tpl, 'name="blacklist_path" value="') === 1);
$titles = array_column($groups, 'title', 'id');
check('catalogue: the two renamed groups say what they hold', ($titles['maintenance'] ?? '') === 'Backups & maintenance'
      && ($titles['content'] ?? '') === 'Descriptions, comments & ratings' && ($groupOf['section-comments'] ?? '') === 'content');
$byId = array_column($groups, null, 'id');
$gi = array_flip($ids);
check('catalogue: Emoji & emotes is a group of its own, right after Shoutbox, with its icon and its words (and Shoutbox\'s no longer claim the emotes)',
      ($titles['emoji'] ?? '') === 'Emoji & emotes' && ($byId['emoji']['icon'] ?? '') === 'bi-emoji-smile' && isset($gi['emoji'], $gi['shoutbox'])
      && $gi['emoji'] === $gi['shoutbox'] + 1 && str_contains((string)$byId['emoji']['keywords'], 'emotes') && str_contains((string)$byId['emoji']['keywords'], 'emotki')
      && !str_contains((string)$byId['shoutbox']['keywords'], 'emotes'));
check('catalogue: its two sections — the picker, then the emotes and stickers', ($groupOf['section-emoji'] ?? '') === 'emoji' && ($groupOf['section-emotes'] ?? '') === 'emoji'
      && array_keys(array_filter($groupOf, fn($g) => $g === 'emoji')) === ['section-emoji', 'section-emotes'] && ($groupOf['section-shout'] ?? '') === 'shoutbox');
$secText = function (string $id) use ($tpl): string {
    $from = (int)strpos($tpl, 'id="' . $id . '"');
    return $from > 0 ? substr($tpl, $from, (int)strpos($tpl, 'class="settings-section"', $from + 30) - $from) : '';
};
$emoteKeys = ['shout_emotes_enabled', 'emotes_everywhere', 'shout_stickers_enabled', 'shout_emote_approval', 'shout_emote_max_kb', 'shout_emote_max_px', 'shout_emote_per_user'];
$sEmoji = $secText('section-emoji'); $sEmotes = $secText('section-emotes'); $sShout = $secText('section-shout');
$misplaced = array_filter($emoteKeys, fn($k) => !str_contains($sEmotes, 'name="' . $k . '"') || str_contains($sShout, 'name="' . $k . '"'));
check('catalogue: every emote setting in its section of Emoji & emotes, none left in Shoutbox',
      $misplaced === [] && str_contains($sEmotes, 'id="admin-emotes"') && str_contains($sEmoji, 'id="admin-shout-emoji"') && str_contains($sEmotes, 'id="emote-matrix-wrap"')
      && str_contains($sShout, 'id="shout-matrix-wrap"'), implode(', ', $misplaced));
$asJs = (string)@file_get_contents($root . '/assets/js/admin-settings.js');
check('a link to any id inside a section (an old block\'s, a sub-heading) opens that section under its chip and scrolls to it; the toolbar\'s margin covers them',
      str_contains($asJs, "const sec = sections.find(s => s.el.id === id) || (target ? sections.find(s => s.el.contains(target)) : null);")
      && str_contains($asJs, '(target && target !== sec.el && sec.el.contains(target) ? target : sec.el).scrollIntoView({ block: \'start\' });')
      && str_contains((string)@file_get_contents($root . '/assets/css/admin.css'), '.settings-section, .settings-section [id] { scroll-margin-top: 5rem; }'));
preg_match_all('/(?:name|data-setting)="([a-z0-9_]+)"/', $tpl, $mn);
$dead = array_diff(array_keys($kw), array_keys(settingsRegistry()), $mn[1]);
check('catalogue: no words for a setting that is not there', $dead === [], implode(', ', $dead));

$cidrCases = [
    ['10.0.0.5',              '10.0.0.0/8',           true],
    ['11.0.0.5',              '10.0.0.0/8',           false],
    ['173.245.48.77',         '173.245.48.0/20',      true],
    ['173.245.64.1',          '173.245.48.0/20',      false],
    ['192.168.1.130',         '192.168.1.128/25',     true],
    ['192.168.1.127',         '192.168.1.128/25',     false],
    ['1.2.3.4',               '1.2.3.4',              true],
    ['1.2.3.5',               '1.2.3.4',              false],
    ['1.2.3.4',               '1.2.3.4/32',           true],
    ['203.0.113.9',           '0.0.0.0/0',            true],
    ['::1',                   '0.0.0.0/0',            false],
    ['::1',                   '::/0',                 true],
    ['10.0.0.5',              '::/0',                 false],
    ['2400:cb00:1234::5',     '2400:cb00::/32',       true],
    ['2400:cb01::5',          '2400:cb00::/32',       false],
    ['2400:cb00::5',          '10.0.0.0/8',           false],
    ['10.0.0.5',              '2400:cb00::/32',       false],
    ['::ffff:173.245.48.77',  '173.245.48.0/20',      true],
    ['173.245.48.77',         '::ffff:173.245.48.77', true],
    ['10.0.0.5',              '10.0.0.0/33',          false],
    ['2400:cb00::5',          '2400:cb00::/129',      false],
    ['10.0.0.5',              '10.0.0.0/-1',          false],
    ['10.0.0.5',              '10.0.0.0/',            false],
    ['10.0.0.5',              '10.0.0.0/8a',          false],
    ['10.0.0.5',              'not-an-ip',            false],
    ['10.0.0.5',              '',                     false],
    ['not-an-ip',             '10.0.0.0/8',           false],
];
foreach ($cidrCases as [$ip, $entry, $want]) {
    check(sprintf('%-22s %s %s', $ip, $want ? 'is inside' : 'is NOT inside', $entry === '' ? '(empty)' : $entry),
          ipMatchesCidr($ip, $entry) === $want);
}
check('an out-of-range prefix is refused while parsing, so nothing reads past the address',
      ipCidrPack('10.0.0.0/33') === null && ipCidrValid('10.0.0.0/33') === false && ipCidrValid('10.0.0.0/8') === true);
check('an empty list trusts nothing', ipInCidrList('10.0.0.5', []) === false);
check('first match wins in a list', ipInCidrList('10.0.0.5', ['1.2.3.4', '10.0.0.0/8']) === true);

check('the list parser splits on commas, spaces, semicolons and new lines',
      ipParseList("10.0.0.1, 10.0.0.2\n10.0.0.3;10.0.0.4  10.0.0.5")
      === ['10.0.0.1', '10.0.0.2', '10.0.0.3', '10.0.0.4', '10.0.0.5']);
check('… and drops blanks and duplicates', ipParseList(' , 1.2.3.4 ,,1.2.3.4, ') === ['1.2.3.4']);
$many = [];
for ($i = 0; $i < 400; $i++) $many[] = '10.0.' . intdiv($i, 256) . '.' . ($i % 256);
check('… and is capped so one pasted file cannot make every request walk it',
      count(ipParseList(implode(',', $many), 5)) === 5);

check('an over-wide v4 entry is not honoured at run time', trustedProxyList(['trusted_proxy_ips' => '0.0.0.0/0']) === []);
check('… nor a /7', trustedProxyList(['trusted_proxy_ips' => '10.0.0.0/7']) === []);
check('… while a /8 is', trustedProxyList(['trusted_proxy_ips' => '10.0.0.0/8']) === ['10.0.0.0/8']);
check('an over-wide v6 entry is not honoured', trustedProxyList(['trusted_proxy_ips' => '::/0']) === []);
check('… nor a /15', trustedProxyList(['trusted_proxy_ips' => '2400:cb00::/15']) === []);
check('… while Cloudflare\'s widest v6 block is', trustedProxyList(['trusted_proxy_ips' => '2400:cb00::/32']) === ['2400:cb00::/32']);
check('a malformed entry is dropped rather than honoured', trustedProxyList(['trusted_proxy_ips' => 'nonsense, 1.2.3.4']) === ['1.2.3.4']);
check('and the panel can name what was dropped instead of dropping it in silence',
      trustedProxyRejected(['trusted_proxy_ips' => '0.0.0.0/0, 1.2.3.4, junk']) === ['0.0.0.0/0', 'junk']);

$srvSaved = $_SERVER;
$clientIp = function (array $server, array $proxyCfg): string {
    $_SERVER = $server;
    return getClientIp($proxyCfg);
};
$cfExact = ['trusted_proxy_ips' => '10.0.0.1', 'client_ip_header' => 'X-Forwarded-For'];
$cfRange = ['trusted_proxy_ips' => '173.245.48.0/20', 'client_ip_header' => 'X-Forwarded-For'];
$cfV6    = ['trusted_proxy_ips' => '2400:cb00::/32', 'client_ip_header' => 'X-Forwarded-For'];

check('an exact proxy address is still trusted, exactly as before',
      $clientIp(['REMOTE_ADDR' => '10.0.0.1', 'HTTP_X_FORWARDED_FOR' => '203.0.113.9'], $cfExact) === '203.0.113.9');
check('a proxy inside a trusted range is trusted now',
      $clientIp(['REMOTE_ADDR' => '173.245.48.77', 'HTTP_X_FORWARDED_FOR' => '203.0.113.9'], $cfRange) === '203.0.113.9');
check('a peer outside the range is the client, and its header is ignored',
      $clientIp(['REMOTE_ADDR' => '173.245.64.1', 'HTTP_X_FORWARDED_FOR' => '203.0.113.9'], $cfRange) === '173.245.64.1');
check('an IPv4-mapped peer matches the v4 range it is really in',
      $clientIp(['REMOTE_ADDR' => '::ffff:173.245.48.77', 'HTTP_X_FORWARDED_FOR' => '203.0.113.9'], $cfRange) === '203.0.113.9');
check('a v6 proxy range works too',
      $clientIp(['REMOTE_ADDR' => '2400:cb00:1234::5', 'HTTP_X_FORWARDED_FOR' => '203.0.113.9'], $cfV6) === '203.0.113.9');
check('a v4 entry never trusts a v6 peer',
      $clientIp(['REMOTE_ADDR' => '2400:cb00::5', 'HTTP_X_FORWARDED_FOR' => '203.0.113.9'], $cfRange) === '2400:cb00::5');
check('the right-to-left walk skips a hop inside a trusted RANGE',
      $clientIp(['REMOTE_ADDR' => '173.245.48.77', 'HTTP_X_FORWARDED_FOR' => '203.0.113.9, 173.245.48.5'], $cfRange) === '203.0.113.9');
check('an XFF whose every hop is trusted falls back to the peer',
      $clientIp(['REMOTE_ADDR' => '173.245.48.77', 'HTTP_X_FORWARDED_FOR' => '173.245.48.5, 173.245.48.6'], $cfRange) === '173.245.48.77');
check('a list written one per line works (explode on "," alone did not)',
      $clientIp(['REMOTE_ADDR' => '173.245.48.77', 'HTTP_X_FORWARDED_FOR' => '203.0.113.9'],
               ['trusted_proxy_ips' => "1.2.3.4\n173.245.48.0/20", 'client_ip_header' => 'X-Forwarded-For']) === '203.0.113.9');
check('garbage in the box never matches and never throws',
      $clientIp(['REMOTE_ADDR' => '10.0.0.5', 'HTTP_X_FORWARDED_FOR' => '203.0.113.9'],
               ['trusted_proxy_ips' => '10.0.0.0/33, 10.0.0.0/, not-an-ip', 'client_ip_header' => 'X-Forwarded-For']) === '10.0.0.5');
check('an empty trusted list ignores the header entirely',
      $clientIp(['REMOTE_ADDR' => '10.0.0.5', 'HTTP_X_FORWARDED_FOR' => '203.0.113.9'],
               ['trusted_proxy_ips' => '', 'client_ip_header' => 'X-Forwarded-For']) === '10.0.0.5');
check('an empty header name ignores it too, whatever the list says',
      $clientIp(['REMOTE_ADDR' => '173.245.48.77', 'HTTP_X_FORWARDED_FOR' => '203.0.113.9'],
               ['trusted_proxy_ips' => '173.245.48.0/20', 'client_ip_header' => '']) === '173.245.48.77');
check('"0.0.0.0/0" in the box does NOT make everybody a trusted proxy',
      $clientIp(['REMOTE_ADDR' => '198.51.100.7', 'HTTP_X_FORWARDED_FOR' => '203.0.113.9'],
               ['trusted_proxy_ips' => '0.0.0.0/0', 'client_ip_header' => 'X-Forwarded-For']) === '198.51.100.7');

$isHttps = function (array $server, array $c = []): bool { $_SERVER = $server; return requestIsHttps($c); };
$signalOf = function (array $server, array $c = []): string { $_SERVER = $server; return requestHttpsSignal($c); };
$trustedProxy = ['trusted_proxy_ips' => '10.0.0.0/8', 'client_proto_header' => 'X-Forwarded-Proto'];

check('an empty $_SERVER is not HTTPS', $isHttps([]) === false);
check('HTTPS=on is', $isHttps(['HTTPS' => 'on']) === true);
check('HTTPS=off is not', $isHttps(['HTTPS' => 'off']) === false);
check('… whatever its case', $isHttps(['HTTPS' => 'OFF']) === false);
check('REQUEST_SCHEME=https is', $isHttps(['REQUEST_SCHEME' => 'https']) === true);
check('REQUEST_SCHEME=http is not', $isHttps(['REQUEST_SCHEME' => 'http']) === false);
check('SERVER_PORT 443 alone does NOT count as HTTPS', $isHttps(['SERVER_PORT' => '443']) === false);
check('a proto header from an UNTRUSTED peer is ignored',
      $isHttps(['REMOTE_ADDR' => '203.0.113.9', 'HTTP_X_FORWARDED_PROTO' => 'https'], $trustedProxy) === false);
check('… and from a trusted one it is honoured',
      $isHttps(['REMOTE_ADDR' => '10.1.2.3', 'HTTP_X_FORWARDED_PROTO' => 'https'], $trustedProxy) === true);
check('… reported as the proxy header rather than as local TLS',
      $signalOf(['REMOTE_ADDR' => '10.1.2.3', 'HTTP_X_FORWARDED_PROTO' => 'https'], $trustedProxy) === 'proxy_header');
check('a proto header can never DOWNGRADE a connection that really is TLS',
      $isHttps(['HTTPS' => 'on', 'REMOTE_ADDR' => '10.1.2.3', 'HTTP_X_FORWARDED_PROTO' => 'http'], $trustedProxy) === true);
check('a proto list is read left-most, like a scheme and unlike XFF',
      $isHttps(['REMOTE_ADDR' => '10.1.2.3', 'HTTP_X_FORWARDED_PROTO' => 'https,http'], $trustedProxy) === true
      && $isHttps(['REMOTE_ADDR' => '10.1.2.3', 'HTTP_X_FORWARDED_PROTO' => 'http,https'], $trustedProxy) === false);
check('X-Forwarded-SSL is honoured from a trusted peer only',
      $isHttps(['REMOTE_ADDR' => '10.1.2.3', 'HTTP_X_FORWARDED_SSL' => 'on'], $trustedProxy) === true
      && $isHttps(['REMOTE_ADDR' => '203.0.113.9', 'HTTP_X_FORWARDED_SSL' => 'on'], $trustedProxy) === false);
check('RFC 7239 Forwarded is read, first element only',
      $isHttps(['REMOTE_ADDR' => '10.1.2.3', 'HTTP_FORWARDED' => 'for=203.0.113.9;proto=https'], $trustedProxy) === true
      && $isHttps(['REMOTE_ADDR' => '10.1.2.3', 'HTTP_FORWARDED' => 'for=203.0.113.9;proto=http, for=10.1.2.3;proto=https'], $trustedProxy) === false);
check('an empty header name switches the whole proxy path off',
      $isHttps(['REMOTE_ADDR' => '10.1.2.3', 'HTTP_X_FORWARDED_PROTO' => 'https'],
               ['trusted_proxy_ips' => '10.0.0.0/8', 'client_proto_header' => '']) === false);
check('an over-wide trusted entry cannot enable the header path either',
      $isHttps(['REMOTE_ADDR' => '203.0.113.9', 'HTTP_X_FORWARDED_PROTO' => 'https'],
               ['trusted_proxy_ips' => '0.0.0.0/0', 'client_proto_header' => 'X-Forwarded-Proto']) === false);

foreach ([['TLS', ['HTTPS' => 'on'], true], ['plain', [], false]] as [$label, $srv, $secure]) {
    $_SERVER = $srv;
    $sess = sessionCookieParams([]);
    $rem  = cookieBaseParams([], ['expires' => 123]);
    $lng  = cookieBaseParams([], ['httponly' => false]);
    check("over $label transport the three cookies agree about Secure",
          $sess['cookie_secure'] === $secure && $rem['secure'] === $secure && $lng['secure'] === $secure);
}
$_SERVER = [];
check('mode "always" is Secure even over plain HTTP', cookieSecureFlag(['cookie_secure_mode' => 'always']) === true);
check('mode "never" is not, and a garbage mode falls back to auto',
      cookieSecureFlag(['cookie_secure_mode' => 'never']) === false
      && cookieSecureFlag(['cookie_secure_mode' => 'whatever']) === false
      && cookieSecureMode(['cookie_secure_mode' => 'whatever']) === 'auto');
$_SERVER = ['HTTPS' => 'on'];
check('… and "never" wins over a genuinely TLS request', cookieSecureFlag(['cookie_secure_mode' => 'never']) === false);
$lang = cookieBaseParams([], ['httponly' => false]);
check('the language cookie stays readable to the switcher and stays a session cookie',
      $lang['httponly'] === false && !array_key_exists('expires', $lang) && $lang['path'] === '/' && $lang['samesite'] === 'Lax');
$issue = cookieBaseParams([], ['expires' => 2000000000]);
$clear = cookieBaseParams([], ['expires' => 1]);
check('the remember-me DELETE carries the same attributes as the ISSUE, differing only in the expiry',
      array_diff_key($issue, ['expires' => 1]) === array_diff_key($clear, ['expires' => 1]) && $issue['expires'] !== $clear['expires']);

$hstsOn = ['hsts_enabled' => '1'];
$_SERVER = ['HTTPS' => 'on'];
check('nothing is sent while the switch is off', hstsHeaderValue([]) === '' && hstsHeaderValue(['hsts_enabled' => '0']) === '');
check('the shipped age is one day, not one year', hstsHeaderValue($hstsOn) === 'max-age=86400');
check('includeSubDomains is appended only when asked',
      hstsHeaderValue($hstsOn + ['hsts_include_subdomains' => '1']) === 'max-age=86400; includeSubDomains');
check('preload needs BOTH subdomains and a full year, or the token is not printed',
      hstsHeaderValue($hstsOn + ['hsts_preload' => '1']) === 'max-age=86400'
      && hstsHeaderValue($hstsOn + ['hsts_preload' => '1', 'hsts_include_subdomains' => '1']) === 'max-age=86400; includeSubDomains'
      && hstsHeaderValue($hstsOn + ['hsts_preload' => '1', 'hsts_include_subdomains' => '1', 'hsts_max_age' => '31536000'])
         === 'max-age=31536000; includeSubDomains; preload');
check('max-age 0 is the RETRACTION and must survive, not read as "off"',
      hstsHeaderValue($hstsOn + ['hsts_max_age' => '0']) === 'max-age=0');
check('an absurd age falls back rather than being published',
      hstsHeaderValue($hstsOn + ['hsts_max_age' => '99999999999']) === 'max-age=86400');
$_SERVER = [];
check('NOTHING is sent over a plain-HTTP request, even with the row switched on',
      hstsHeaderValue($hstsOn + ['hsts_max_age' => '31536000', 'hsts_include_subdomains' => '1', 'hsts_preload' => '1']) === '');
$_SERVER = $srvSaved;

$apiAuthSrc = (string)file_get_contents($root . '/includes/api_auth.php');
check('the API never-ban list goes through the shared matcher now',
      str_contains($apiAuthSrc, 'ipInCidrList($ip, $list)') && !str_contains($apiAuthSrc, 'ord($bin[$bytes])'));
$srvSaved2 = $_SERVER;
$_SERVER['SERVER_ADDR'] = '127.0.0.1';
check('an empty never-ban list exempts nobody, not even the server itself',
      apiIpExempt('127.0.0.1', ['api_ban_exempt_ips' => '']) === false);
check('… and with a list, the server address is still exempt',
      apiIpExempt('127.0.0.1', ['api_ban_exempt_ips' => '10.9.9.9']) === true);
check('… and a listed range still matches',
      apiIpExempt('10.9.9.7', ['api_ban_exempt_ips' => '10.9.9.0/24']) === true);
check('… while an address outside it does not',
      apiIpExempt('10.9.8.7', ['api_ban_exempt_ips' => '10.9.9.0/24']) === false);
$_SERVER = $srvSaved2;
$fnSrc = (string)file_get_contents($root . '/includes/netaddr.php');
check('and getClientIp() parses the box with the shared parser rather than explode(",")',
      str_contains($fnSrc, '$trusted = trustedProxyList($cfg);')
      && !str_contains($fnSrc, "explode(',', \$cfg['trusted_proxy_ips']"));

$offenders = [];
foreach (array_merge(glob($root . '/api/*.php') ?: [], glob($root . '/api/*/*.php') ?: []) as $f) {
    if (preg_match('/password_verify[^;]*ADMIN_PASSWORD_HASH/', (string)file_get_contents($f))) {
        $offenders[] = str_replace($root . '/', '', $f);
    }
}
check('no endpoint checks the admin password on its own — they all go through adminReauth()',
      $offenders === [], implode(', ', $offenders));

$auth = (string)file_get_contents($root . '/includes/auth.php');
check('a wrong confirmation costs progressively more time, starting at the first one',
      str_contains($auth, 'function adminReauthDelayUs'));
check('… and enough of them destroy the session rather than just refusing the action',
      preg_match('/function adminReauth\(.*?logout\(\);/s', $auth) === 1);
check('… and they also count against the sign-in lockout, so this is not a way around it',
      preg_match('/function adminReauth\(.*?recordLoginFailure\(/s', $auth) === 1);
check('the one-line helper exits rather than returning a value a caller could ignore',
      preg_match('/function requireAdminReauth\(.*?jsonResponse\(/s', $auth) === 1);

$gated = 0;
foreach (glob($root . '/api/admin/*.php') ?: [] as $f) {
    if (str_contains((string)file_get_contents($f), 'dminReauth(')) $gated++;
}
check('and the gate is actually used by the dangerous endpoints', $gated >= 12, (string)$gated);

check('every setting that asks for the password is one there is', count(SETTINGS_REAUTH) > 50 && array_diff(SETTINGS_REAUTH, array_keys(settingsRegistry())) === [], implode(', ', array_diff(SETTINGS_REAUTH, array_keys(settingsRegistry()))));
$cmdKeys = [...SETTINGS_COMMANDS, ...preg_grep('/_cmd$/', array_keys(settingsRegistry()))];
check('… and every command that runs as root is among them', array_diff($cmdKeys, SETTINGS_REAUTH) === [], implode(', ', array_diff($cmdKeys, SETTINGS_REAUTH)));

$db = getDb();
$cfg = array_merge($cfg, getSettings($db, true));
ensureSchema($db, $cfg);

$allPerms = userPermissionList();
$panelIds = array_values(array_filter(array_keys($allPerms), 'userIsPanelPermission'));
check('panel permissions exist at all', count($panelIds) >= 10, count($panelIds) . ' found');

$mapped = adminEndpointPermission('');
check('the endpoint map has its entries', count($mapped) > 20, count($mapped) . ' entries');
$badIds = [];
foreach ($mapped as $ep => $perm) foreach ((array)$perm as $one) if (!isset($allPerms[$one])) $badIds[] = $ep . ' => ' . $one;
check('every permission the endpoint map names is registered', $badIds === [], implode(', ', $badIds));

$mustBeOwnerOnly = ['admin/save_settings', 'admin/change_password', 'admin/account_email', 'admin/twofa',
                    'admin/group_save', 'admin/group_delete', 'admin/group_recommended', 'admin/user_delete', 'admin/backup_action',
                    'admin/backup_download', 'admin/restart_tracker', 'admin/net_apply', 'admin/sysctl_apply',
                    'admin/ot_apply', 'admin/api_client_create', 'admin/bulk_send', 'admin/tracker_mode',
                    'admin/whitelist_regenerate', 'admin/delete_permanently'];
$leaked = array_values(array_intersect(array_keys($mapped), $mustBeOwnerOnly));
check('nothing that changes the machine or the owner credentials is grantable',
      $leaked === [], implode(', ', $leaked));

$leakedLegacy = array_values(array_filter($panelIds, 'userLegacyDefault'));
check('userLegacyDefault never grants a panel permission', $leakedLegacy === [], implode(', ', $leakedLegacy));

$_SESSION['loggedin'] = true;
unset($_SESSION['admin_via_user']);
check('the owner session passes every panel check',
      panelCan($db, $cfg, 'panel.access') && panelCan($db, $cfg, 'panel.users.groups')
      && panelCan($db, $cfg, 'panel.no.such.permission'));

$modGroup = userGroupBySlug($db, 'moderator');
check('the moderator group is seeded and is a system group',
      $modGroup !== null && (int)$modGroup['is_system'] === 1);
$modPerms = $modGroup ? userGroupPermissions($modGroup['permissions']) : [];
check('it can open the panel and work the report queue',
      isset($modPerms['panel.access'], $modPerms['panel.reports.status'], $modPerms['panel.whitelist.content']));
check('it cannot edit users, change groups or reach Traffic or Backups by default',
      !isset($modPerms['panel.users.edit']) && !isset($modPerms['panel.users.groups'])
      && !isset($modPerms['panel.traffic.view']) && !isset($modPerms['panel.backups.view']));
check('no permission exists for Settings at all, so it cannot be granted',
      !array_key_exists('panel.settings', $allPerms)
      && !count(array_filter(array_keys($allPerms), fn($k) => str_contains($k, 'settings'))));

$db->prepare("INSERT INTO users (username, email, pass_hash, status, email_verified)
              VALUES ('modprobe', 'modprobe@example.org', ?, 'active', 1)
              ON DUPLICATE KEY UPDATE status = 'active'")->execute([password_hash('x', PASSWORD_DEFAULT)]);
$modUid = (int)$db->query("SELECT id FROM users WHERE username = 'modprobe'")->fetchColumn();
$db->prepare("INSERT IGNORE INTO user_group_members (user_id, group_id, granted_by, note) VALUES (?, ?, 'test', 'boundary')")
   ->execute([$modUid, (int)$modGroup['id']]);
$_SESSION['admin_via_user'] = $modUid;
check('a moderator session may open the panel', panelCan($db, $cfg, 'panel.access'));
check('… and may act on reports', panelCan($db, $cfg, 'panel.reports.status'));
check('… but may NOT reach an ungranted area', !panelCan($db, $cfg, 'panel.users.edit'));
check('… and may NOT pass a check for a permission that does not exist',
      !panelCan($db, $cfg, 'panel.owner.__never__'));
check('… so Settings is closed to them', !adminPageAllowed($db, $cfg, 'settings'));
check('… while Reports is open', adminPageAllowed($db, $cfg, 'admin'));
check('the nav shows only what they may open',
      count(adminNavItemsFor($db, $cfg)) > 0
      && count(adminNavItemsFor($db, $cfg)) < count(adminNavItems()));

$db->prepare("DELETE FROM user_group_members WHERE user_id = ?")->execute([$modUid]);
$db->prepare("DELETE FROM users WHERE id = ?")->execute([$modUid]);
unset($_SESSION['admin_via_user']);

check('a javascript: URL is refused by the validator the report form now uses',
      richtextSafeUrl('javascript://x/%0aalert(1)') === null);
check('… and so is one with a control character in the scheme',
      richtextSafeUrl("java\tscript:alert(1)") === null);
check('an ordinary https link still passes',
      richtextSafeUrl('https://example.org/torrent/1') === 'https://example.org/torrent/1');
$sr = (string)file_get_contents($root . '/api/submit_report.php');
check('the report form validates the link rather than merely parsing it',
      str_contains($sr, 'richtextSafeUrl($link)'));
check('… and no longer trusts FILTER_VALIDATE_URL for it',
      !str_contains($sr, 'filter_var($link, FILTER_VALIDATE_URL)'));
$aj = testScripts('admin-rp-');
$common = (string)file_get_contents($root . '/assets/js/admin-common.js');
check('the panel never puts the link in an attribute through esc() (it leaves quotes alone)',
      !str_contains($aj, 'href="${esc(r.link)}"') && !str_contains($aj, "href=\"' + esc(r.link)"));
check('… the window of a report draws it through linkHtml(), and nothing else touches r.link in markup',
      substr_count($aj, 'linkHtml(r.link)') === 1 && substr_count($aj, 'r.link') === 1,
      'linkHtml(r.link) x' . substr_count($aj, 'linkHtml(r.link)') . ', r.link x' . substr_count($aj, 'r.link'));
$jsFn = static function (string $src, string $name): string {
    $p = strpos($src, "\n    function " . $name . '(');
    $e = $p === false ? false : strpos($src, "\n    }\n", $p);
    return $e === false ? '' : substr($src, $p + 1, $e - $p + 6);
};
$ajN = str_replace("\r\n", "\n", $aj);
$linkSrc = $jsFn($ajN, 'linkHtml') . $jsFn(str_replace("\r\n", "\n", $common), 'esc') . $jsFn($ajN, 'escAttr');
check('linkHtml(), esc() and escAttr() can be read out of the scripts',
      str_contains($linkSrc, 'function linkHtml(') && str_contains($linkSrc, 'function esc(') && str_contains($linkSrc, 'function escAttr('));
$linkCases = [
    0 => 'https://example.org/torrent/1',
    1 => 'HTTP://EXAMPLE.ORG/Up',
    2 => 'https://e.example/x" onmouseover="alert(1)',
    3 => "https://e.example/x'><img src=x onerror=alert(1)>",
    4 => 'javascript://x/%0aalert(1)',
    5 => "java\tscript:alert(1)",
    6 => 'data:text/html;base64,PHNjcmlwdD5hbGVydCgxKTwvc2NyaXB0Pg==',
    7 => '//e.example/protocol-relative',
    8 => '<script>alert(1)</script>',
    9 => '',
];
$tmp = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'lnk_' . bin2hex(random_bytes(4));
file_put_contents($tmp . '.js',
    "const t = { isKey: () => false, html: (s) => String(s) };\n"
    . "const document = { createElement: () => { let v = ''; return { set textContent(x) { v = String(x); }, "
    . "get innerHTML() { return v.replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;'); } }; } };\n"
    . $linkSrc . "\nconst urls = JSON.parse(require('fs').readFileSync(process.argv[2], 'utf8'));\n"
    . "process.stdout.write(JSON.stringify(urls.map((u) => linkHtml(u))));\n");
file_put_contents($tmp . '.json', json_encode($linkCases, JSON_UNESCAPED_UNICODE));
$raw = (string)@shell_exec('node ' . escapeshellarg($tmp . '.js') . ' ' . escapeshellarg($tmp . '.json') . ' 2>&1');
@unlink($tmp . '.js'); @unlink($tmp . '.json');
$drawn = json_decode($raw, true);
if (!is_array($drawn) || count($drawn) !== count($linkCases)) {
    check('node ran linkHtml() on every address', false, substr($raw, 0, 600));
} else {
    $anchor = '~^<a href="([^"]*)" rel="noopener noreferrer" target="_blank" class="text-info" data-external>([^<]*)</a>$~';
    $link = [];
    foreach ($linkCases as $i => $u) $link[$i] = preg_match($anchor, $drawn[$i], $mm) === 1 ? $mm : null;
    check('an ordinary https address is a link whose href is the address (any case of the scheme)',
          $link[0] !== null && $link[0][1] === $linkCases[0] && $link[1] !== null && $link[1][1] === $linkCases[1],
          json_encode([$drawn[0], $drawn[1]]));
    check('… a quote inside an https address cannot leave the attribute: it comes out as &quot; and the tag keeps exactly its own attributes',
          $link[2] !== null && $link[2][1] === str_replace('"', '&quot;', $linkCases[2]), (string)$drawn[2]);
    check('… nor can a bracket or a handler: the markup in the address is text (&lt; &gt;) in the anchor and in the href',
          $link[3] !== null && !str_contains($drawn[3], '<img') && str_contains($link[3][1], '&lt;img')
          && str_contains($link[3][2], '&lt;img'), (string)$drawn[3]);
    $notLinks = [];
    foreach ([4, 5, 6, 7, 8] as $i) {
        if (str_contains($drawn[$i], '<') || str_contains($drawn[$i], 'href=')) $notLinks[] = $drawn[$i];
    }
    check('javascript:, data:, a control character in the scheme, a protocol-relative address and markup are shown as text, never a link',
          $notLinks === [] && $drawn[4] === $linkCases[4] && $drawn[7] === $linkCases[7]
          && $drawn[8] === '&lt;script&gt;alert(1)&lt;/script&gt;', json_encode($notLinks));
    check('… and an empty address draws nothing', $drawn[9] === '');
}
$pj = testScripts('app');
check('the public status page escapes the quote too', str_contains($pj, 'replace(/"/g,'));

function srcNoComments(string $file): string {
    $out = '';
    foreach (token_get_all((string)file_get_contents($file)) as $tok) {
        if (!is_array($tok)) { $out .= $tok; continue; }
        $out .= in_array($tok[0], [T_COMMENT, T_DOC_COMMENT], true)
            ? str_repeat("\n", substr_count($tok[1], "\n"))
            : $tok[1];
    }
    return $out;
}

$sent = static fn(string $mode, string $scope = 'public', array $more = []): array => cspHeaders(['csp_mode' => $mode] + $more, $scope);
check('enforce: the strict policy alone', array_keys($sent('enforce')) === ['Content-Security-Policy']
      && str_contains($sent('enforce')['Content-Security-Policy'], "'nonce-") && !str_contains(explode(';', $sent('enforce')['Content-Security-Policy'])[1], "'unsafe-inline'"));
check('report: the mild one in force, the strict one on record',
      array_keys($sent('report')) === ['Content-Security-Policy', 'Content-Security-Policy-Report-Only']
      && !str_contains($sent('report')['Content-Security-Policy'], "'nonce-") && $sent('report')['Content-Security-Policy-Report-Only'] === cspPolicy([], 'public'));
check('off: the mild one alone, never nothing', array_keys($sent('off')) === ['Content-Security-Policy']
      && $sent('off') === ['Content-Security-Policy' => $sent('report')['Content-Security-Policy']]);
check('the API gets the strictest one in every mode', $sent('off', 'api') === $sent('enforce', 'api') && $sent('report', 'api') === $sent('enforce', 'api')
      && str_starts_with($sent('off', 'api')['Content-Security-Policy'], "default-src 'none'"));
$both = ['csp_extra_hosts' => 'cdn.example.org', 'rt_video_files' => '1', 'recaptcha_enabled' => '1', 'captcha_provider' => 'recaptcha', 'recaptcha_site_key' => 'S', 'recaptcha_secret' => 'X'];
$hosts = static function (string $policy): array {
    $out = [];
    foreach (explode('; ', $policy) as $part) {
        [$name, $list] = explode(' ', $part, 2) + [1 => ''];
        $out[$name] = array_filter(explode(' ', $list), static fn($x) => $x !== '' && $x !== "'none'" && !str_starts_with($x, "'nonce-"));
    }
    return $out;
};
$mild = $hosts(cspPolicy($both, 'public', true));
$less = [];
foreach (['public', 'panel'] as $scope) {
    foreach ($hosts(cspPolicy($both, $scope)) as $name => $list) if ($gone = array_diff($list, $mild[$name] ?? [])) $less[$scope . ' ' . $name] = $gone;
}
check('whatever the strict policy allows, the mild one allows as well', $less === [], json_encode($less));
check('an unknown mode reads as report, never as enforce', cspMode(['csp_mode' => 'whatever']) === 'report');

$pub = cspPolicy([], 'public');
$pan = cspPolicy([], 'panel');
$apiPol = cspPolicy([], 'api');
check('the nonce is in script-src', str_contains($pub, "'nonce-" . cspNonce() . "'"));
check('one nonce per request, not one per call', substr_count($pub . $pan, "'nonce-" . cspNonce() . "'") === 2);
check('script-src carries neither unsafe-inline nor unsafe-eval',
      !preg_match("/script-src[^;]*'unsafe-inline'/", $pub) && !str_contains($pub, "'unsafe-eval'"));
check('style-src keeps unsafe-inline (richtext builds style="" from author text)',
      (bool)preg_match("/style-src[^;]*'unsafe-inline'/", $pub));
check('img-src keeps https: (images in descriptions)', (bool)preg_match('/img-src[^;]*https:/', $pub));
check('no directive is ever printed with an empty source list',
      !preg_match('/(^|;\s*)[a-z-]+-src\s*(;|$)/', $pub) && !preg_match('/(^|;\s*)[a-z-]+-src\s*(;|$)/', $pan));
check('the panel may not be framed by anything', str_contains($pan, "frame-ancestors 'none'"));
check('a public page may still be framed by itself', str_contains($pub, "frame-ancestors 'self'"));
check('jsDelivr may run scripts in the panel', (bool)preg_match('/script-src[^;]*cdn\.jsdelivr\.net/', $pan));
check('… and may not on a public page', !preg_match('/script-src[^;]*cdn\.jsdelivr\.net/', $pub));
check('… but still serves styles and fonts there',
      (bool)preg_match('/style-src[^;]*cdn\.jsdelivr\.net/', $pub)
      && (bool)preg_match('/font-src[^;]*cdn\.jsdelivr\.net/', $pub));
check('a JSON response gets default-src none', str_starts_with($apiPol, "default-src 'none'"));
check('a YouTube player may be framed only while the setting asks for one — on a public page and in the review queue alike',
      !str_contains($pub, 'youtube') && str_contains(cspPolicy(['rt_youtube' => 'thumb'], 'public'), 'frame-src https://www.youtube-nocookie.com')
      && str_contains(cspPolicy(['rt_youtube' => 'click'], 'public'), 'https://www.youtube-nocookie.com')
      && str_contains(cspPolicy(['rt_youtube' => 'thumb'], 'panel'), 'https://www.youtube-nocookie.com')
      && !str_contains(cspPolicy(['rt_youtube' => 'link'], 'panel'), 'youtube') && !str_contains(cspPolicy(['rt_youtube' => 'link'], 'public'), 'youtube'));

$capCfgs = [
    'recaptcha'    => ['recaptcha_enabled' => '1', 'captcha_provider' => 'recaptcha',    'recaptcha_site_key' => 'S',    'recaptcha_secret' => 'X'],
    'recaptcha_v3' => ['recaptcha_enabled' => '1', 'captcha_provider' => 'recaptcha_v3', 'recaptcha_v3_site_key' => 'S', 'recaptcha_v3_secret' => 'X'],
    'turnstile'    => ['recaptcha_enabled' => '1', 'captcha_provider' => 'turnstile',    'turnstile_site_key' => 'S',    'turnstile_secret' => 'X'],
    'hcaptcha'     => ['recaptcha_enabled' => '1', 'captcha_provider' => 'hcaptcha',     'hcaptcha_site_key' => 'S',     'hcaptcha_secret' => 'X'],
];
foreach ($capCfgs as $prov => $capCfg) {
    $policy = cspPolicy($capCfg, 'public');
    preg_match('#<script src="(https://[^/"]+)#', captchaHeadTags($capCfg), $mLoader);
    check("$prov: the loader host is allowed by script-src",
          $mLoader && (bool)preg_match('/script-src[^;]*' . preg_quote($mLoader[1], '/') . '/', $policy),
          $mLoader[1] ?? 'no loader host found');
    foreach (captchaCspHosts($capCfg)['frame'] as $h) {
        check("$prov: frame-src allows $h", (bool)preg_match('/frame-src[^;]*' . preg_quote($h, '/') . '/', $policy));
    }
    foreach (captchaCspHosts($capCfg)['connect'] as $h) {
        check("$prov: connect-src allows $h", (bool)preg_match('/connect-src[^;]*' . preg_quote($h, '/') . '/', $policy));
    }
}
check('a Turnstile install does not also allow hCaptcha and Google',
      !str_contains(cspPolicy($capCfgs['turnstile'], 'public'), 'hcaptcha')
      && !str_contains(cspPolicy($capCfgs['turnstile'], 'public'), 'google.com'));
check('no CAPTCHA configured means no provider host in the policy at all',
      !str_contains($pub, 'google.com') && !str_contains($pub, 'hcaptcha') && !str_contains($pub, 'cloudflare'));

check('a plain host, a wildcard and a port are accepted',
      cspHostOk('cdn.example.org') && cspHostOk('https://*.example.net') && cspHostOk('example.org:8443'));
foreach (["'unsafe-inline'", '*', '*.', 'a*', 'localhost', 'data:', 'example.org/path',
          'example.org; script-src *', "ok.example.org\nX-Evil: 1", 'exa mple.org', '"x"', ''] as $badHost) {
    check('host expression refused: ' . str_replace("\n", '\n', $badHost === '' ? '(empty)' : $badHost), !cspHostOk($badHost));
}
$extraCfg = ['csp_extra_hosts' => 'cdn.example.org, https://*.example.net oops!!bad'];
check('extra hosts: the good ones reach the policy',
      (bool)preg_match('/script-src[^;]*cdn\.example\.org/', cspPolicy($extraCfg, 'public'))
      && (bool)preg_match('/connect-src[^;]*\*\.example\.net/', cspPolicy($extraCfg, 'public')));
check('extra hosts: a bad one is dropped rather than printed', !str_contains(cspPolicy($extraCfg, 'public'), 'oops'));
check('extra hosts: the page can name what was dropped', cspExtraHostsRejected($extraCfg) === ['oops!!bad']);
check('extra hosts: never more than the cap',
      count(cspExtraHosts(['csp_extra_hosts' => implode(' ', array_map(fn($i) => "h$i.example.org", range(1, 20)))])) === CSP_EXTRA_HOSTS_MAX);
check('no control character can reach the header',
      !preg_match('/[\x00-\x1F\x7F]/', cspPolicy(['csp_extra_hosts' => "ok.example.org\r\nX-Evil: 1"], 'public')));

check('no report-uri while collecting is off', !str_contains($pub, 'report-uri'));
check('report-uri appears when collecting is on',
      str_contains(cspPolicy(['csp_report_enabled' => '1'], 'public'), 'report-uri'));
check('the mild policy reports nothing: the strict one beside it already does',
      !str_contains(implode(' ', $sent('off', 'public', ['csp_report_enabled' => '1'])) . $sent('report', 'public', ['csp_report_enabled' => '1'])['Content-Security-Policy'], 'report-uri'));
check('the two scopes report separately', cspReportUri('panel') !== cspReportUri('public'));
check('report-uri names the file the deploy actually ships', str_contains(cspReportUri('public'), 'csp-report.php'));
check('the report endpoint exists where report-uri points', is_file($root . '/csp-report.php'));
$repSrc = srcNoComments($root . '/csp-report.php');
check('the report endpoint starts no session and runs no janitor or migration',
      !str_contains($repSrc, 'session_start') && !str_contains($repSrc, 'ensureSchema')
      && !str_contains($repSrc, "includes/functions.php"));
check('the report endpoint refuses anything but POST', str_contains($repSrc, "!== 'POST'"));

$ffRep = ['csp-report' => ['effective-directive' => 'script-src-elem',
                           'blocked-uri'  => 'https://evil.example/x.js?tok=SECRET',
                           'document-uri' => 'https://t.example/?action=whitelist&q=private']];
$crRep = [['type' => 'csp-violation', 'body' => ['effectiveDirective' => 'script-src-elem',
                           'blockedURL'  => 'https://evil.example/x.js?tok=SECRET',
                           'documentURL' => 'https://t.example/?action=whitelist&q=private']]];
check('both browser shapes normalise to the same triple', cspReportNormalise($ffRep) === cspReportNormalise($crRep));
$oneRep = cspReportNormalise($ffRep);
check('a blocked URL is reduced to its origin — path and token dropped', $oneRep['blocked'] === 'https://evil.example');
check('the page is reduced to its action — the visitor’s query is not stored', cspDocAction($oneRep['doc']) === 'whitelist');
check('a document with no action reads as home', cspDocAction('https://t.example/') === 'home');
check('violated-directive keeps only the directive name',
      cspReportNormalise(['csp-report' => ['violated-directive' => "script-src 'self' 'nonce-abc'", 'blocked-uri' => 'inline']])['directive'] === 'script-src');
check('the spec literals are kept as they are',
      cspReportNormalise(['csp-report' => ['effective-directive' => 'script-src-attr', 'blocked-uri' => 'inline']])['blocked'] === 'inline');
foreach (['chrome-extension://abcdef/x.js', 'moz-extension://abcdef/x.js', 'about:blank', 'data:text/html,x'] as $noise) {
    check('extension/scheme noise is dropped: ' . $noise,
          cspReportNormalise(['csp-report' => ['effective-directive' => 'script-src', 'blocked-uri' => $noise]]) === null);
}
check('a report about somebody else’s site is not ours',
      !cspDocIsOurs('https://elsewhere.example/x', 't.example')
      && cspDocIsOurs('https://t.example/x', 't.example:8443'));
check('keep-rows is clamped both ways',
      cspReportKeepRows(['csp_report_keep_rows' => '99999']) === CSP_ROWS_MAX
      && cspReportKeepRows(['csp_report_keep_rows' => '-5']) === 0
      && cspReportKeepRows([]) === CSP_ROWS_DEFAULT);
check('collecting is off unless BOTH the switch and a mode say so',
      !cspReportingOn([]) && !cspReportingOn(['csp_mode' => 'off', 'csp_report_enabled' => '1'])
      && cspReportingOn(['csp_report_enabled' => '1']));

$nonceMisses = [];
foreach (testCode('templates', 'includes') as $f) {
    if (preg_match_all('/<script\b([^>]*)>/i', srcNoComments($f), $tags, PREG_SET_ORDER)) {
        foreach ($tags as $tag) {
            if (stripos($tag[1], 'src=') !== false) continue;
            if (stripos($tag[1], 'nonceAttr') !== false) continue;
            $nonceMisses[] = basename($f) . ': ' . trim($tag[0]);
        }
    }
}
check('every inline <script> in shipped PHP carries the nonce', empty($nonceMisses), implode(' | ', $nonceMisses));
$handlers = [];
foreach ($scriptFiles as $f) {
    if (preg_match_all('/\son[a-z]{3,12}\s*=\s*["\']/i', srcNoComments($f), $hm)) {
        $handlers[] = basename($f) . ': ' . implode(',', array_map('trim', $hm[0]));
    }
}
check('no inline on*= handler survives in a template (a nonce cannot save one)', empty($handlers), implode(' | ', $handlers));

finish();
