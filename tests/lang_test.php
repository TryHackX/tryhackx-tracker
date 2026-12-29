<?php
require_once __DIR__ . '/_lib.php';
$root = dirname(__DIR__);

function relang(array $cfg, ?string $user = null): void {
    $GLOBALS['__lang']['current'] = null;
    langInvalidate();
    langInit($cfg, $user);
}

$avail = langAvailable();
check('both shipped languages are installed', isset($avail['en'], $avail['pl']), implode(',', array_keys($avail)));
check('English is first, because it is what everything falls back to', array_key_first($avail) === 'en');
check('the built-in list names exactly those two', LANG_BUILT_IN === ['en', 'pl']);
check('the fallback is one of them', in_array(LANG_FALLBACK, LANG_BUILT_IN, true));
foreach (LANG_BUILT_IN as $code) {
    check("$code: the file exists", is_file($root . '/lang/' . $code . '.php'));
    check("$code: it returns a non-empty flat map", count(langLoad($code)) > 50, (string)count(langLoad($code)));
}

$en = langLoad('en');
$pl = langLoad('pl');
check('English and Polish have the same keys',
      array_keys($en) === array_keys($pl),
      implode(',', array_slice(array_merge(array_diff(array_keys($en), array_keys($pl)),
                                           array_diff(array_keys($pl), array_keys($en))), 0, 6)));
$empty = array_filter($en, fn($v) => trim((string)$v) === '') + array_filter($pl, fn($v) => trim((string)$v) === '');
check('no string is blank in either language', $empty === [], implode(',', array_slice(array_keys($empty), 0, 5)));
$badKey = array_filter(array_keys($en), fn($k) => !preg_match('/^[a-z0-9_]+(\.[a-z0-9_]+)+$/', $k));
check('every key is a flat dotted identifier', $badKey === [], implode(',', array_slice($badKey, 0, 5)));
$mismatch = [];
foreach ($en as $k => $v) {
    preg_match_all('/:[a-z_]+/', $v, $a);
    preg_match_all('/:[a-z_]+/', $pl[$k] ?? '', $b);
    sort($a[0]); sort($b[0]);
    if ($a[0] !== $b[0]) $mismatch[] = $k;
}
check('placeholders match between the two languages', $mismatch === [], implode(',', array_slice($mismatch, 0, 5)));

relang(['default_language' => 'en']);
check('a key resolves in English', __('nav.home') === 'Home', __('nav.home'));
relang(['default_language' => 'pl']);
check('… and in Polish', __('nav.home') === 'Strona główna', __('nav.home'));
check('a key nobody translated comes back as the key, not as nothing',
      __('no.such.key.at.all') === 'no.such.key.at.all');
check('langHas() tells them apart', langHas('nav.home') && !langHas('no.such.key.at.all'));
check('placeholders are substituted', __('notfound.body', ['site' => 'X']) === 'Ta strona nie istnieje na X.',
      __('notfound.body', ['site' => 'X']));
check('_h() escapes what __() does not',
      _h('notfound.body', ['site' => '<b>']) === 'Ta strona nie istnieje na &lt;b&gt;.',
      _h('notfound.body', ['site' => '<b>']));
check('langFor() reads another language without changing this one',
      langFor('en', 'nav.home') === 'Home' && __('nav.home') === 'Strona główna');
check('langFor() with an unknown language falls back to English',
      langFor('zz', 'nav.home') === 'Home');
check('langAll() carries the English fallback under the active language',
      count(langAll()) >= count($en));

$GLOBALS['__lang']['loaded']['xx'] = ['nav.home' => 'Startseite'];
$GLOBALS['__lang']['current'] = 'xx';
$GLOBALS['__lang']['strings'] = $GLOBALS['__lang']['loaded']['xx'];
$GLOBALS['__lang']['fallback'] = $en;
check('a translated key uses the translation', __('nav.home') === 'Startseite');
check('an untranslated key falls back to English rather than to a blank',
      __('nav.info') === 'Info' && __('report.h1') === 'Abuse Report Form', __('report.h1'));

unset($_GET['lang'], $_COOKIE['lang'], $_SERVER['HTTP_ACCEPT_LANGUAGE']);
relang([]);
check('with nothing configured the site is English', langCurrent() === 'en');
relang(['default_language' => 'pl']);
check('the site default is used', langCurrent() === 'pl');
relang(['default_language' => 'pl'], 'en');
check('a signed-in user outranks the site default', langCurrent() === 'en');
$_COOKIE['lang'] = 'pl';
relang(['default_language' => 'en']);
check('the cookie outranks the site default', langCurrent() === 'pl');
relang(['default_language' => 'en'], 'en');
check('… and the cookie (an explicit choice for this session) outranks the account', langCurrent() === 'pl');
$_GET['lang'] = 'pl';
relang(['default_language' => 'en'], 'en');
check('an explicit ?lang= outranks everything', langCurrent() === 'pl');
unset($_COOKIE['lang']);
$_GET['lang'] = 'zz';
relang(['default_language' => 'en'], null);
check('?lang= for a language that is not installed is ignored', langCurrent() === 'en');
unset($_GET['lang']);

$_SERVER['HTTP_ACCEPT_LANGUAGE'] = 'pl-PL,pl;q=0.9,en;q=0.8';
relang(['default_language' => 'en']);
check('the browser is not asked while the site has a language of its own', langCurrent() === 'en');
relang(['default_language' => 'auto']);
check('"auto" as the site default hands the choice to the browser', langCurrent() === 'pl');
$_SERVER['HTTP_ACCEPT_LANGUAGE'] = 'en;q=0.4,pl;q=0.9';
relang(['default_language' => 'auto']);
check('q weights are honoured, not header order', langCurrent() === 'pl');
$_SERVER['HTTP_ACCEPT_LANGUAGE'] = 'pl;q=0';
relang(['default_language' => 'auto']);
check('q=0 means "not this one"', langCurrent() === 'en');
$_SERVER['HTTP_ACCEPT_LANGUAGE'] = 'de,fr;q=0.9';
relang(['default_language' => 'auto']);
check('a browser asking for nothing we have gets English', langCurrent() === 'en');
$_SERVER['HTTP_ACCEPT_LANGUAGE'] = 'pl';
relang(['default_language' => 'auto', 'user_languages' => 'en']);
check('automatic matching cannot pick a language kept out of "for accounts"', langCurrent() === 'en');
unset($_SERVER['HTTP_ACCEPT_LANGUAGE']);

langInvalidate();
check('an empty setting means every installed language', array_keys(langEnabled([])) === array_keys($avail));
langInvalidate();
check('a list narrows what is offered', array_keys(langEnabled(['enabled_languages' => 'en'])) === ['en', 'pl'],
      implode(',', array_keys(langEnabled(['enabled_languages' => 'en']))));
langInvalidate();
check('the shipped languages are always in the enabled list',
      isset(langEnabled(['enabled_languages' => 'xx'])['en'], langEnabled(['enabled_languages' => 'xx'])['pl']));
langInvalidate();
check('a list of nothing but stale codes falls back to everything, never to nothing',
      langForSwitcher(['switcher_languages' => 'zz,yy']) === langEnabled([]));
langInvalidate();
check('the switcher list can hide a language the site still offers',
      array_keys(langForSwitcher(['switcher_languages' => 'en'])) === ['en']);
langInvalidate();
check('… and the account list is separate from it',
      array_keys(langForUsers(['switcher_languages' => 'en'])) === ['en', 'pl']);
langInvalidate();
check('a language hidden from the switcher is still supported by ?lang=',
      langSupported(['switcher_languages' => 'en'], 'pl'));
langInvalidate();

$cov = langCoverage('pl');
check('a complete translation measures 100 %', $cov['percent'] === 100, json_encode($cov));
check('… with nothing missing', $cov['missing'] === 0);
$cov = langCoverage('en');
check('English measures itself at 100 %', $cov['percent'] === 100);
check('coverage of something that is not installed is 0, not an error', langCoverage('zz')['percent'] === 0);

$hostile = json_decode('{"h.img": "<img src=x onerror=alert(1)>",'
                     . ' "h.js": "<a href=\"javascript:alert(1)\">x</a>",'
                     . ' "h.ok": "<a href=\"https://ok\">x</a>",'
                     . ' "h.strong": "<strong>bold</strong>"}', true);
check('the hostile fixture parsed', is_array($hostile) && count($hostile) === 4);
$kept = []; $dropped = [];
foreach ($hostile as $k => $v) { if (langSanitizeValue($v) === null) $dropped[] = $k; else $kept[$k] = $v; }
check('<img onerror> is dropped', in_array('h.img', $dropped, true));
check('<a href="javascript:…"> is dropped', in_array('h.js', $dropped, true));
check('<a href="https://…"> is kept verbatim', ($kept['h.ok'] ?? null) === $hostile['h.ok']);
check('<strong> is kept verbatim', ($kept['h.strong'] ?? null) === $hostile['h.strong']);
check('… and nothing else was touched', $dropped === ['h.img', 'h.js'], implode(',', $dropped));
foreach ([
    'an event handler on an allowed tag'   => '<strong onclick=alert(1)>x</strong>',
    'a payload on a closing tag'           => '<a href="https://x">x</a onclick=alert(1)>',
    'an entity-encoded javascript: href'   => '<a href="&#106;avascript:alert(1)">x</a>',
    'a tab inside the scheme'              => "<a href=\"java\tscript:alert(1)\">x</a>",
    'a leading space before the scheme'    => '<a href=" javascript:alert(1)">x</a>',
    'a data: href'                         => '<a href="data:text/html,x">x</a>',
    'a protocol-relative href'             => '<a href="//evil.example">x</a>',
    'a backslash where the second slash goes' => '<a href="/\\evil.example">x</a>',
    'a numeric entity with no semicolon'   => '<a href="&#106avascript:alert(1)">x</a>',
    'a hex entity with no semicolon'       => '<a href="j&#x61vascript:alert(1)">x</a>',
    'any attribute but href on an <a>'     => '<a href="https://x" target="_blank">x</a>',
    'an unterminated tag'                  => '<a href="https://x',
    'a comment'                            => '<!-- x -->',
    'a tag not in the list'                => '<u>x</u>',
    '<svg>'                                => '<svg onload=alert(1)>',
    '<script> in any case'                 => '<SCRIPT>1</SCRIPT>',
    'a control character'                  => "x\0y",
] as $what => $v) {
    check("refused: $what", langSanitizeValue($v) === null, $v);
}
foreach ([
    'plain text with a placeholder'        => 'Ta strona nie istnieje na :site.',
    'a bare < in prose'                    => 'a < b and 3 <4',
    'every allowed tag'                    => 'Use <code>?lang=</code>, <kbd>Ctrl</kbd><sup>1</sup> <small>x</small> <span>y</span> <em>z</em> <b>1</b> <i>2</i>',
    '<br> in both spellings'               => 'one<br>two<br/>three<br />four',
    'a relative href'                      => '<a href="/terms">x</a>',
    'a placeholder href, as the shipped strings use' => '<a href=":url">x</a>',
    'a terminated entity in an href'       => '<a href="https://x/?a=1&amp;b=&#50;">x</a>',
    'an upper-case tag and scheme'         => '<A HREF="HTTPS://X">x</A>',
    'the word "metadata:" in prose'        => 'the metadata: name and size',
] as $what => $v) {
    check("kept verbatim: $what", langSanitizeValue($v) === $v, $v);
}
$enAll = langLoad('en');
$shipped = [];
foreach ($enAll as $k => $v) if (langSanitizeValue($v, $v) !== $v) $shipped[] = "en $k";
foreach (langLoad('pl') as $k => $v) if (langSanitizeValue($v, $enAll[$k] ?? null) !== $v) $shipped[] = "pl $k";
check('every text the program ships with passes beside its English original', $shipped === [], implode(', ', array_slice($shipped, 0, 8)));
$own = '<a href=":url" id="reg-terms-link":target>terms</a>';
check('a tag of the original is taken as it stands, and nothing like it', langSanitizeValue('<a href=":url" id="reg-terms-link":target>Bedingungen</a>', $own) !== null
      && langSanitizeValue('<a href=":url" id="reg-terms-link":target onclick=alert(1)>x</a>', $own) === null && langSanitizeValue('<a href=":url" id="other">x</a>', $own) === null);
foreach (['inside another tag' => '<a href=":url" id="reg-terms-link":target <a href=":url" id="reg-terms-link":target>x>', 'between two halves of one' => '<scr<a href=":url" id="reg-terms-link":target>ipt>alert(1)</script>',
          'before a stranger\'s' => '<a href=":url" id="reg-terms-link":target>x</a><img src=x onerror=alert(1)>', 'in an address' => '<a href="<a href=":url" id="reg-terms-link":target>javascript:alert(1)">x</a>'] as $what => $v) {
    check("… used to smuggle ($what) it is refused", langSanitizeValue($v, $own) === null, $v);
}
check('the limit is far above what the program says today', count($enAll) < 0.5 * LANG_MAX_STRINGS && langWriteFile('zz', array_fill_keys(array_map(fn($i) => "k$i", range(0, LANG_MAX_STRINGS)), 'x'), 'x') === 'too_many');

$ep = (string)file_get_contents($root . '/api/admin/languages.php');
check('the upload path runs every value through it',
      preg_match('/op === \'upload\'.*langSanitizeValue\(\$v, \$english\[\$k\] \?\? null\)/s', $ep) === 1);
check('… and so does the duplicate path',
      preg_match('/op === \'duplicate\'.*langSanitizeValue\(\$v, \$english\[\$k\] \?\? null\).*op === \'upload\'/s', $ep) === 1);
check('a dropped key is named in the reply, not just counted', str_contains($ep, "'dropped' => \$dropped"));
check('the sentence that names them is translated', langHas('settings.lang_upload_dropped'));

check('a bad code is refused before anything is written', langWriteFile('BAD!', ['a.b' => 'c'], 'x') === 'failed');
check('a non-string value is refused', langWriteFile('zz', ['a.b' => ['nested']], 'x') === 'failed');
check('a built-in cannot be deleted', !langDeleteFile('en') && !langDeleteFile('pl'));
check('… and the file is still there', is_file($root . '/lang/en.php'));
if (is_writable($root . '/lang')) {
    check('a language can be written', langWriteFile('zz', ['nav.home' => 'Home-zz'], 'test') === '');
    langInvalidate();
    $GLOBALS['__lang']['loaded'] = $GLOBALS['__lang']['read'] = [];
    check('… and read back', langLoad('zz') === ['nav.home' => 'Home-zz'], json_encode(langLoad('zz')));
    check('… and shows as installed', langInstalled('zz'));
    langWriteFile('zz', ['js.wl.delete' => 'Weg', 'js.app.saved' => 'Alt', 'js.common.saved' => 'Neu'], 'test'); $GLOBALS['__lang']['loaded'] = $GLOBALS['__lang']['read'] = [];
    check('a translation made when a word stood in many places keeps it under its one key of today, and a newer text of its own goes first',
          (langLoad('zz')['js.common.delete'] ?? '') === 'Weg' && langLoad('zz')['js.common.saved'] === 'Neu');
    langWriteFile('zz', ['nav.home' => 'Home-zz'], 'test'); $GLOBALS['__lang']['loaded'] = $GLOBALS['__lang']['read'] = [];
    $raw = (string)file_get_contents($root . '/lang/zz.php');
    check('… as a literal array, with no code from the caller in it',
          str_starts_with($raw, '<?php') && str_contains($raw, "return array (") && !str_contains($raw, '$'));
    check('the version before is kept, and the two change places', langKeepPrevious('zz') && langWriteFile('zz', ['nav.home' => 'Second'], 'x') === '' && (langPrevious('zz')['strings'] ?? 0) === 1
          && langRestorePrevious('zz') === '' && langLoad('zz') === ['nav.home' => 'Home-zz'] && (langPrevious('zz')['texts'] ?? []) === ['nav.home' => 'Second']);
    file_put_contents($root . '/lang/zz.php', "<?php\nreturn ['nav.home' => 'x' 'nav.info' => 'y'];\n");
    $GLOBALS['__lang']['loaded'] = $GLOBALS['__lang']['read'] = [];
    $was = ini_set('error_log', PHP_OS_FAMILY === 'Windows' ? 'NUL' : '/dev/null');
    check('a file that does not parse is a language with nothing in it, not the end of the page', langLoad('zz') === [] && langBroken('zz') && !langBroken('pl'));
    langInit(['default_language' => 'zz', 'enabled_languages' => 'en,pl,zz']);
    check('… and the page speaks English', langCurrent() === 'en' && __('nav.home') === $enAll['nav.home']);
    ini_set('error_log', (string)$was);
    @unlink(LANG_PREV_DIR . '/zz.php');
    @rmdir(LANG_PREV_DIR);
    check('a non-built-in can be deleted', langDeleteFile('zz'));
    langInvalidate();
    check('… and is gone', !is_file($root . '/lang/zz.php'));
} else {
    echo "SKIP lang/ is not writable here — the write path is untested\n";
}

$api = (string)file_get_contents($root . '/api.php');
check('the admin endpoint is routed', apiKnows('admin/languages'));
check('the user endpoint is routed', apiKnows('user_language'));
check('installing a language is owner-only (no permission entry)',
      adminEndpointPermission('admin/languages') === null);
check('the API resolves a language too', str_contains($api, 'langInit($cfg,'));
$idx = (string)file_get_contents($root . '/index.php');
check('the page resolves it before anything is rendered', str_contains($idx, 'langInit($cfg,'));
$nav = (string)file_get_contents($root . '/templates/nav.php');
check('the switcher is in the nav', str_contains($nav, 'lang-switch'));
check('… and only when there is more than one language', str_contains($nav, 'count($langOpts) > 1'));
check('… and it keeps you on the page you were reading', str_contains($nav, '$langQuery = $_GET;'));
$layout = (string)file_get_contents($root . '/templates/layout.php');
check('the html lang attribute follows the language', str_starts_with(langHtmlAttrs('info', 0), 'lang="' . langCurrent() . '" data-page="info" data-user="0"') && str_contains($layout, '<html <?= langHtmlAttrs('));
$css = (string)file_get_contents($root . '/assets/css/style.css');
check('the switcher has styling', str_contains($css, '.lang-opt'));
$tpl = testSettingsPage();
check('the settings section exists', str_contains($tpl, 'id="section-languages"'));
check('both modals exist', str_contains($tpl, 'id="langUploadModal"') && str_contains($tpl, 'id="langDupModal"'));
check('the script is loaded after admin-common.js, which it needs',
      inOrder($tpl, 'admin-common.js', 'admin-languages.js'));
$cat = (string)file_get_contents($root . '/includes/settings_catalog.php');
check('Languages is its own settings group', str_contains($cat, "'id' => 'languages'"));
check('language changes are audited', auditEndpointAction('admin/languages') === 'language.manage');
$schema = schemaSource();
check('users.language exists in the schema', str_contains($schema, "`language` VARCHAR(3) DEFAULT NULL"));
check('… and is added to older installs too', str_contains($schema, "schemaColumnExists(\$db, 'users', 'language')"));
require_once $root . '/includes/settings_registry.php';
foreach (['enabled_languages', 'switcher_languages', 'user_languages'] as $k) check("$k is not among the settings a save takes", !isset(settingsRegistry()[$k]));

$templates = testCode('templates');
check('every template is looked at', count($templates) > 45, (string)count($templates));
$badLang = [];
foreach ($templates as $f) {
    $src = (string)@file_get_contents($f);
    if (!preg_match('/<html[^>]*\blang="([^"]*)"/i', $src, $m)) continue;
    if (str_contains($m[1], 'langCurrent()')) continue;
    if (basename($f) === 'maintenance.php') continue;
    $badLang[] = basename($f) . ' -> ' . $m[1];
}
check('every template takes <html lang> from langCurrent()', $badLang === [], implode(', ', $badLang));

$entities = [];
$markup = '~<[a-z/]|&(?:[a-zA-Z][a-zA-Z0-9]{1,10}|#\d{2,5}|#x[0-9a-fA-F]{2,6});~i';
$aboutHtml = ['js.backups.restore_text', 'js.rich.hint_html'];
foreach (['en', 'pl'] as $code) {
    $dict = require "$root/lang/$code.php";
    foreach ($templates as $f) {
        preg_match_all("/_h\(\s*'([A-Za-z0-9_.]+)'/", (string)file_get_contents($f), $mk);
        foreach (array_unique($mk[1]) as $k) if (preg_match($markup, (string)($dict[$k] ?? ''))) $entities[] = "$code " . basename($f) . ' -> ' . $k;
    }
    foreach ($dict as $k => $v) if (str_starts_with($k, 'js.') && !in_array($k, $aboutHtml, true) && preg_match($markup, $v)) $entities[] = "$code $k";
}
check('no escaped label is written as HTML entities', $entities === [], implode(', ', $entities));

relang(['lang_swap_enabled' => '1']);
$bridgeMeta = static fn(): array => preg_match('~id="i18n-data" type="application/json">(.*?)</script>~s', langJsBridge('/', ['js.common.']), $m) ? (array)json_decode($m[1], true) : [];
$bundleOn = $bridgeMeta();
check('the bundle carries the swap flag when it is on', ($bundleOn['swap'] ?? null) === true, var_export($bundleOn['swap'] ?? null, true));
relang(['lang_swap_enabled' => '0']);
$bundleOff = $bridgeMeta();
check('… and false when it is off', ($bundleOff['swap'] ?? null) === false, var_export($bundleOff['swap'] ?? null, true));
relang([]);
check('… and true when the setting has never been written (the schema\'s default, one reader: langSwapEnabled())',
    ($bridgeMeta()['swap'] ?? null) === true && langSwapEnabled([]) === true && langSwapEnabled(['lang_swap_enabled' => '0']) === false);
check('the flag is a real boolean, so JSON.parse hands the script a boolean',
    $bridgeMeta()['swap'] === true);

relang(['lang_swap_enabled' => '0']);
$bridgeOff = langJsBridge('/');
check('the bridge loads lang-swap.js with the swap off', str_contains($bridgeOff, 'assets/js/lang-swap.js'), $bridgeOff);
relang(['lang_swap_enabled' => '1']);
check('… and with it on', str_contains(langJsBridge('/'), 'assets/js/lang-swap.js'));
check('lang-swap.js comes after i18n.js, which defines the t() it calls',
    inOrder($bridgeOff, 'i18n.js', 'lang-swap.js'));
check('the file it names exists', is_file($root . '/assets/js/lang-swap.js'));

$enAll = langLoad('en');
$carried = str_contains((string)@file_get_contents($root . '/templates/layout.php'), "\$action === 'status' ? ['status.b_'] : []") ? ['app-reports.js' => ['status.b_']] : [];
foreach (glob($root . '/templates/admin/*.php') as $page) {
    $html = (string)file_get_contents($page);
    if (!preg_match('/langJsBridge\(\$baseUrl, \[(.*?)\]\)/s', $html, $asked)) continue;
    preg_match_all("/'([^']+)'/", $asked[1], $words);
    preg_match_all('~assets/js/([\w-]+\.js)<~', $html, $scripts);
    foreach ($scripts[1] as $one) $carried[$one] = isset($carried[$one]) ? array_values(array_intersect($carried[$one], $words[1])) : $words[1];
}
foreach (glob($root . '/assets/js/*.js') as $jsPath) {
    $src = (string)@file_get_contents($jsPath);
    $jsName = basename($jsPath);
    preg_match_all("/\bt(?:\.key|\.node|\.html)?\(\s*'([A-Za-z0-9_.]+)'|\bt\.text\([^,()]+,\s*'([A-Za-z0-9_.]+)'|\bt\.attr\([^,()]+,\s*'[a-z-]+',\s*'([A-Za-z0-9_.]+)'|\bt\.ah\(\s*'[a-z-]+',\s*'([A-Za-z0-9_.]+)'/", $src, $mk);
    $mk[1] = array_values(array_filter(array_merge($mk[1], $mk[2], $mk[3], $mk[4])));
    $bad = [];
    $missing = [];
    foreach (array_unique($mk[1]) as $key) {
        if (str_ends_with($key, '.') || str_ends_with($key, '_')) continue;
        if (!array_filter($carried[$jsName] ?? ['js.'], fn($p) => str_starts_with($key, $p)) && !str_starts_with($key, 'js.')) { $bad[] = $key; continue; }
        if (!isset($enAll[$key])) $missing[] = $key;
    }
    check("$jsName asks only for js.* keys, or for the ones its page carries",
          $bad === [], implode(', ', array_slice($bad, 0, 6)));
    check("... and every one of them is in the dictionary",
          $missing === [], implode(', ', array_slice($missing, 0, 6)));
}

$i18nJs = (string)@file_get_contents($root . '/assets/js/i18n.js');
$swapJs = (string)@file_get_contents($root . '/assets/js/lang-swap.js');
check('i18n.js: t() is a plain string; t.key() is the word written into the page, which keeps its key there',
      str_contains($i18nJs, 'function t(key, params) { return words(key, params); }')
      && str_contains($i18nJs, 'class Keyed extends String') && str_contains($i18nJs, 'toString() { return words(this.key, this.params); }')
      && str_contains($i18nJs, 'toJSON() { return words(this.key, this.params); }')
      && str_contains($i18nJs, 't.key = function (key, params) { return new Keyed(key, params); };') && str_contains($i18nJs, 't.words = words;'));
$keyedData = [];
foreach (glob($root . '/assets/js/*.js') as $f) {
    $src = (string)@file_get_contents($f);
    if (preg_match_all('~(\+\s*t\.key\(|(?:===|!==|==|!=)\s*t\.key\(|\+\s*\((?:[^()]|\([^()]*\))*?(?<![\w$.])t\.key\(|t\.key\((?:\'[^\']*\'|[^()\'])*(?:\((?:\'[^\']*\'|[^()\'])*\)(?:\'[^\']*\'|[^()\'])*)*\)\s*(?:\+|===|!==))~', $src, $mm)) {
        $keyedData[] = basename($f) . ' (' . count($mm[0]) . ')';
    }
}
check('… and no script compares a t.key() word or glues it into a longer string', $keyedData === [], implode(', ', $keyedData));
check('… with what markup and a server\'s answers need: t.html / t.esc (text), t.ah (attributes), t.find (a dictionary sentence by key)',
      str_contains($i18nJs, 't.html = function (key, params)') && str_contains($i18nJs, 't.esc = function (v)')
      && str_contains($i18nJs, 't.ah = function (name, key, params)') && str_contains($i18nJs, 't.find = function (text, prefix)'));
$escKeyed = [];
foreach (['assets/js/admin-common.js' => "    function esc(str) {\n        if (t.isKey(str)) return t.html(str);",
          'assets/js/app.js' => "    function escHtml(str) {\n        if (t.isKey(str)) return t.html(str);"] as $rel => $needle) {
    if (!str_contains(str_replace("\r\n", "\n", (string)@file_get_contents($root . '/' . $rel)), $needle)) $escKeyed[] = $rel;
}
check('… the templates\' escapers say a t() word as keyed markup', $escKeyed === [], implode(', ', $escKeyed));
$elOwn = [];
foreach (glob($root . '/assets/js/*.js') as $f) if (basename($f) !== 'ui.js' && preg_match('/createElement\((?:tag|name)\b/', (string)file_get_contents($f))) $elOwn[] = basename($f);
check('… and the one builder of elements (ui.js, Dom.el) hands a t() word over as a keyed <span> (t.child); no script has a builder of its own',
      str_contains((string)@file_get_contents($root . '/assets/js/ui.js'), 'node.appendChild(t.child(c))') && $elOwn === [], implode(', ', $elOwn));
check('… a sentence with people in it keeps its key round them (avatar.js\'s phrase → t.phraseMark, the people in their places)',
      str_contains($i18nJs, 't.phraseMark = function (node, word)') && str_contains($i18nJs, 'function sayPhrase(node, sentence)')
      && str_contains((string)@file_get_contents($root . '/assets/js/avatar.js'), "if (keyed) t.phraseMark(host, text);")
      && str_contains((string)@file_get_contents($root . '/assets/js/avatar.js'), "who.setAttribute('data-slot', part);"));
check('… a server\'s own sentences ride along where a script shows them (the anti-spam layer by key, ratings and sources by t.find)',
      in_array('api.antispam.', LANG_JS_PUBLIC, true) && in_array('api.rep.', LANG_JS_PUBLIC, true) && in_array('api.index.source_auto_', LANG_JS_PUBLIC, true)
      && str_contains((string)@file_get_contents($root . '/includes/antispam.php'), "'key' => \$key, 'vars' => (object)\$plain")
      && str_contains((string)@file_get_contents($root . '/assets/js/antispam.js'), 'function sentence(r, left)'));
check('… the browser\'s writers taught to keep it: textContent, title, placeholder, setAttribute, append and its kin',
      str_contains($i18nJs, "teachSetter(Node.prototype, 'textContent', 'text');") && str_contains($i18nJs, "teachSetter(HTMLElement.prototype, 'title', 'title');")
      && str_contains($i18nJs, 'Element.prototype.setAttribute = function (name, value)')
      && str_contains($i18nJs, "['append', 'prepend', 'replaceChildren', 'before', 'after']"));
check('… and the swap\'s two halves: which keyed words are still ours (t.ours) and saying them again (t.say)',
      str_contains($i18nJs, 't.ours = function (root)') && str_contains($i18nJs, 't.say = sayAll;'));
check('lang-swap.js walks only what the server wrote (marks), templates and their adopted copies, and says the keyed words',
      str_contains($swapJs, 'window.LangSwap = { mark: mark, adopt: adopt, isSwitch: isSwitch };') && str_contains($swapJs, 'isServer(n)) lk.push(n);')
      && str_contains($swapJs, "if (live.tagName === 'TEMPLATE') {") && str_contains($swapJs, 't.ours(document.body)')
      && str_contains($swapJs, 't.say(ours);'));
check('… a server button put back from a copy is the server\'s again; a sentence whose markup sits in another order is swapped whole',
      str_contains($swapJs, 'function regainButtons()') && str_contains($swapJs, 'if (marked) regainButtons();')
      && str_contains($swapJs, 'function planPhrase(live, fresh, out)') && str_contains($swapJs, 'if (planPhrase(live, fresh, out)) return;'));
check('… whatever node of it a script borrowed; one lent while the language changes is given back in the new language',
      str_contains($swapJs, 'if (html === undefined || b.innerHTML !== html || wholeServer(b)) return;')
      && str_contains($swapJs, 'function giveBack()') && str_contains($swapJs, 'counterpart.set(live, fresh);')
      && str_contains($i18nJs, 'function bare(node)') && str_contains($i18nJs, "this.removeAttribute(TEXT); bare(this);"));
check('… an error page swaps like any other page (its own status comes back)',
      str_contains($swapJs, "getAttribute('data-status')") && str_contains($layout, "data-status=\""));
check('the public layout marks the page before its first script',
      ($mk = strpos($layout, 'LangSwap.mark()')) !== false && $mk < (int)strpos($layout, 'pageScriptTags('));
$unmarked = [];
foreach (['audit', 'backups', 'dashboard', 'index_page', 'settings', 'traffic', 'users', 'whitelist'] as $pg) {
    $src = (string)@file_get_contents($root . '/templates/admin/' . $pg . '.php');
    $firstModule = preg_match('~<script src="[^"]*assets/js/admin[a-z-]*\.js|pageScriptTags\(~', $src, $mm, PREG_OFFSET_CAPTURE) ? $mm[0][1] : -1;
    $at = strpos($src, 'LangSwap.mark()');
    if ($at === false || $firstModule < 0 || $at > $firstModule) $unmarked[] = $pg;
}
check('every panel page marks itself before its own scripts', $unmarked === [], implode(', ', $unmarked));
$frozen = [];
foreach (testCode('templates') as $f) {
    $src = (string)@file_get_contents($f);
    if (!preg_match_all('~<script(?![^>]*application/json)[^>]*>(.*?)</script>~s', $src, $blocks)) continue;
    foreach ($blocks[1] as $b) if (preg_match('~(json_encode\(\s*__\(|_h\(|\b__\()~', $b)) { $frozen[] = basename(dirname($f)) . '/' . basename($f); break; }
}
check('no template freezes a translated word into an inline script', $frozen === [], implode(', ', $frozen));
check('… the Settings page\'s own script reads its words from its bundle (the page\'s bridge carries them)',
      preg_match('/<script src="[^"]*i18n\.php\?[^"]*[=,]settings\.js_[,&"]/', urldecode(html_entity_decode(testSettingsPage()))) === 1);
check('… and the admin sign-in and unsubscribe pages\' scripts read theirs from theirs',
      str_contains($layout, "'adminlogin.'") && str_contains($layout, "'unsub.'"));

$tzRegions = ['Other'];
foreach (DateTimeZone::listIdentifiers() as $tzId) if (($tzCut = strpos($tzId, '/')) !== false) $tzRegions[] = substr($tzId, 0, $tzCut);
$tzRegions = array_values(array_unique($tzRegions));
$tzMiss = array_values(array_filter($tzRegions, fn($r) => ($en['tz.region_' . strtolower($r)] ?? null) !== $r || !isset($pl['tz.region_' . strtolower($r)])));
check('every time-zone region PHP knows has its words in both languages (the English IANA\'s own region word)',
      $tzMiss === [] && count($tzRegions) >= 10, implode(',', $tzMiss));
relang(['default_language' => 'pl']);
$tzPl = [tzRegionLabel('Europe'), tzRegionLabel('Other'), tzRegionLabel('Mars'), tzRegionLabel('<b>')];
relang([]);
check('… tzRegionLabel() says them in the reader\'s language; a region it does not know as it is',
      $tzPl === [$pl['tz.region_europe'], $pl['tz.region_other'], 'Mars', '<b>'] && tzRegionLabel('Europe') === 'Europe', json_encode($tzPl, JSON_UNESCAPED_UNICODE));
relang(['default_language' => 'pl']);
check('… and the lists of zones print it on their groups', str_contains(tzOptions(''), '<optgroup label="' . $pl['tz.region_europe'] . '">'));
relang([]);

$nbsp = "\u{00A0}";
$numCases = [0, 7, 999, 1000, 1234, 9999, 10000, 12345, 2251367, -1234, -12345, 1234.5, '2251367'];
$wantEn = ['0', '7', '999', '1,000', '1,234', '9,999', '10,000', '12,345', '2,251,367', '-1,234', '-12,345', '1,235', '2,251,367'];
$wantPl = ['0', '7', '999', '1000', '1234', '9999', "10{$nbsp}000", "12{$nbsp}345", "2{$nbsp}251{$nbsp}367", '-1234', "-12{$nbsp}345", '1235', "2{$nbsp}251{$nbsp}367"];
$gotEn = array_map(fn($v) => langNumber($v, 'en'), $numCases);
$gotPl = array_map(fn($v) => langNumber($v, 'pl'), $numCases);
check('langNumber(): English groups with a comma from four digits on — Intl.NumberFormat("en")', $gotEn === $wantEn, json_encode($gotEn));
check('langNumber(): Polish leaves four digits whole and groups with a NO-BREAK space — Intl.NumberFormat("pl")',
      $gotPl === $wantPl, json_encode($gotPl, JSON_UNESCAPED_UNICODE));
relang(['default_language' => 'pl']);
$numPagePl = langNumber(2251367);
relang([]);
check('… and with no language named it writes the page\'s (langCurrent())',
      $numPagePl === "2{$nbsp}251{$nbsp}367" && langNumber(2251367) === '2,251,367', json_encode([$numPagePl, langNumber(2251367)], JSON_UNESCAPED_UNICODE));
$icuOk = class_exists('NumberFormatter')
    ? (langNumber(1234, 'de') === '1.234' && langNumber(2251367, 'de') === '2.251.367' && langNumber(1234, 'es') === '1234' && langNumber(12345, 'es') === '12.345')
    : (langNumber(1234, 'de') === '1,234');
check('… another language through ICU, with the four-digit rule CLDR gives it (es) — the English rule without intl', $icuOk,
      json_encode([langNumber(1234, 'de'), langNumber(1234, 'es'), langNumber(12345, 'es')], JSON_UNESCAPED_UNICODE));
$i18nJs = str_replace("\r\n", "\n", (string)@file_get_contents($root . '/assets/js/i18n.js'));
check('i18n.js: t.num() — Intl.NumberFormat of the page\'s language, whole numbers, a keyed number the live switch says again',
      str_contains($i18nJs, 't.num = function (n, style) {') && str_contains($i18nJs, "maximumFractionDigits: dec ? how.d : 0")
      && str_contains($i18nJs, "if (key === NUM) return fmtNum(params ? params['#'] : null, lang, params || {});")
      && str_contains($i18nJs, 'return new Keyed(NUM, p);'));
$favJs = str_replace("\r\n", "\n", testScripts('favourites', 'profile-tables', 'who', 'list'));
check('… t.num(n, \'compact\'): a million or more in Intl\'s compact notation, two decimals; a row\'s swarm uses it, its exact pair in the title',
      str_contains($i18nJs, "var big = how.c && Math.abs(v) >= 1e6") && str_contains($i18nJs, "{ notation: 'compact', maximumFractionDigits: 2 }")
      && str_contains($favJs, "t.num(r.seeders, 'compact')") && str_contains($favJs, "t.key('js.fav.sl_exact'"));
$statsTpl = (string)@file_get_contents($root . '/templates/pages/stats.php');
check('the Stats page renders the countdown and the heat map\'s tooltip with the script\'s own sentences (one wording each)',
      str_contains($statsTpl, "_h('js.app.next_update_in', ['n' => \$remainingSeconds])")
      && str_contains($statsTpl, "_h('js.app.interval_tooltip', ['interval' => \$rawLabel, 'count' => \$countFormatted])")
      && !isset($en['stats.next_update']) && !isset($en['stats.heat_tip']));
$numLeft = [];
$numFiles = array_merge(glob($root . '/assets/js/*.js') ?: [], testCode('templates'));
foreach ($numFiles as $f) {
    $src = (string)@file_get_contents($f);
    $all = substr_count($src, '.toLocaleString(');
    $dates = preg_match_all('~new Date\([^;]*?\)\.toLocaleString\(|\bd\.toLocaleString\(undefined, \{ year~', $src);
    if ($all > $dates) $numLeft[] = basename($f) . ' (' . ($all - $dates) . ')';
}
check('… and no script groups a number with toLocaleString() any more (the browser\'s language) — only dates use it',
      $numLeft === [], implode(', ', $numLeft));
$numPhp = [];
foreach (testCode('templates', 'includes', 'api') as $f) {
    if (basename($f) === 'lang.php') continue;
    foreach (preg_split('/\R/', (string)@file_get_contents($f)) as $ln => $line) {
        $at = 0;
        if (preg_match('~^\s*(//|\*|/\*|#)~', $line)) continue;
        while (($p = strpos($line, 'number_format(', $at)) !== false) {
            $at = $p + 14;
            if (preg_match('/pps (reaching|is comfortably)|already at the (floor|ceiling)/', $line)) continue;
            $depth = 1; $comma = false;
            for ($i = $at, $len = strlen($line); $i < $len && $depth > 0; $i++) {
                $c = $line[$i];
                if ($c === '(') $depth++;
                elseif ($c === ')') $depth--;
                elseif ($c === ',' && $depth === 1) $comma = true;
            }
            if (!$comma) $numPhp[] = basename($f) . ':' . ($ln + 1);
        }
    }
}
check('… and no page or answer writes a count with number_format()\'s English default — langNumber() does',
      $numPhp === [], implode(', ', array_slice($numPhp, 0, 12)));

$py = '';
foreach (['python3', 'python'] as $cand) {
    if (preg_match('/^Python 3/', trim((string)@shell_exec($cand . ' --version 2>&1')))) { $py = $cand; break; }
}
if ($py === '') {
    echo "SKIP the generated dictionaries match their sources  -> no python 3 on PATH\n";
} else {
    $out = []; $rc = 1;
    @exec($py . ' ' . escapeshellarg($root . '/tools/lang_src.py') . ' --check ' . escapeshellarg($root) . ' 2>&1', $out, $rc);
    check('the generated dictionaries match their sources (tools/lang_src.py --check)', $rc === 0,
          implode(' | ', array_slice($out, 0, 4)));
}

finish();
