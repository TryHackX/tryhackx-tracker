<?php
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
$root = dirname(__DIR__);
if (!file_exists($root . '/config/installed.lock')) { fwrite(STDERR, "not installed\n"); exit(1); }
require_once $root . '/includes/bootstrap.php';
siteLoad();

$usage = "usage: php tools/iconpack.php import <zip|dir> | list | activate <id> [--styles=a,b] [--style=NAME]"
    . " | styles <id> [<file|key>,…] [--style=NAME] | verify <id> | reindex <id>|--all | delete <id>";
[$args, $opts] = cliArguments($argv, ['--styles', '--style', '--all'], 3, $usage);
$cmd = $args[0] ?? '';
if (isset($args[2]) && $cmd !== 'styles') { fwrite(STDERR, 'not understood: ' . $args[2] . "\n" . $usage . "\n"); exit(2); }

$db  = getDb();
$cfg = getSettings($db);
ensureSchema($db, $cfg);
$GLOBALS['db'] = $db; $GLOBALS['cfg'] = $cfg;

$user = function_exists('posix_getpwuid') && function_exists('posix_geteuid') ? (string)(posix_getpwuid(posix_geteuid())['name'] ?? get_current_user()) : get_current_user();
$actor = ['type' => 'system', 'id' => null, 'name' => mb_substr('cli:' . $user, 0, 64)];
if (function_exists('posix_geteuid') && is_dir($root . '/config') && @fileowner($root . '/config') !== posix_geteuid()
    && in_array($cmd, ['import', 'delete'], true)) {
    $owner = function_exists('posix_getpwuid') ? (string)(posix_getpwuid((int)fileowner($root . '/config'))['name'] ?? '?') : '?';
    fwrite(STDERR, "warning: config/ belongs to $owner, this runs as $user — run it as the web user: sudo -u $owner php tools/iconpack.php …\n");
}

$out = fn(string $s) => print($s . "\n");
$fail = function (string $s) { fwrite(STDERR, $s . "\n"); exit(1); };
$bytes = fn(int $n) => $n >= 1048576 ? sprintf('%.1f MB', $n / 1048576) : ($n >= 1024 ? sprintf('%.1f KB', $n / 1024) : $n . ' B');

$state = function () use ($db, $out) {
    $c = getSettings($db, true);
    $s = iconSetup($c);
    $what = $s['source'] === 'pack' ? 'package ' . $s['id'] : ($s['source'] === 'cdn7' ? 'Free 7.3.1 (jsDelivr)' : 'Free 6.7.2 (jsDelivr)');
    $out('icon library: ' . iconLibrary($c) . ' | Font Awesome source: ' . $what . ($s['fallback'] ? ' (stored choice unusable: ' . $s['fallback'] . ')' : '')
        . ' | style: ' . $s['style'] . ' | loaded: ' . implode(', ', array_keys($s['styles'])));
    if (iconLibrary($c) !== 'fontawesome') $out('note: the site draws Bootstrap Icons until Settings → Site → Icon library is Font Awesome.');
};

switch ($cmd) {
    case 'import':
        $src = $args[1] ?? '';
        if ($src === '') { fwrite(STDERR, "usage: php tools/iconpack.php import <zip|dir>\n"); exit(2); }
        $real = realpath($src);
        if ($real === false) $fail('not found: ' . $src);
        $r = iconpackImport($real, ['kind' => 'cli', 'name' => $real, 'by' => $actor['name']]);
        foreach (iconpackReportLines($r) as $line) $out($line);
        if (!$r['ok']) {
            auditLog($db, 'iconpack.install', ['actor' => $actor, 'ok' => false, 'target_type' => 'iconpack', 'target_id' => basename($real), 'summary' => (string)$r['error'], 'detail' => ['source' => $real, 'error' => $r['error'], 'detail' => $r['detail']]]);
            exit(1);
        }
        if (!$r['already']) {
            auditLog($db, 'iconpack.install', ['actor' => $actor, 'target_type' => 'iconpack', 'target_id' => $r['id'],
                'say' => ['iconpack.install', 'from_shell'], 'with' => ['title' => 'Font Awesome ' . ucfirst((string)$r['edition']) . ' ' . $r['version']],
                'detail' => ['source' => $real, 'root' => $r['root'], 'styles' => $r['styles'], 'bytes' => $r['bytes']]]);
        }
        exit(0);

    case 'list':
        $c = getSettings($db, true);
        $list = iconpackList();
        if (!$list) { $out('no packages installed in ' . iconpackDir()); $state(); exit(0); }
        foreach ($list as $p) {
            if (!empty($p['broken'])) { $out(sprintf('  %-26s BROKEN (no readable manifest) — delete it and import it again', $p['id'])); continue; }
            $out(sprintf('%s %-26s %-4s %-7s %2d styles (%d outside all.css)  %9s  %4d icons  installed %s by %s%s%s',
                iconpackIsActive($p['id'], $c) ? '*' : ' ', $p['id'], $p['edition'], $p['version'], $p['styles'], $p['outside_all'],
                $bytes((int)$p['bytes']), $p['icons'], $p['installed_at'], $p['installed_by'], $p['metadata'] !== 'none' ? '  metadata: ' . $p['metadata'] : '',
                !empty($p['catalog']) ? '  catalogue: ' . $p['catalog']['icons'] . ' icons, ' . $p['catalog']['categories'] . ' categories'
                    : (!empty($p['index']) ? '  catalogue: not built yet (reindex)' : '')));
            if ($p['problem']) $out('    NOT SAFE: ' . implode(': ', $p['problem']) . ' - an import would refuse it today');
        }
        $state();
        exit(0);

    case 'activate':
    case 'styles':
        $id = $args[1] ?? '';
        $m = iconpackValidId($id) ? iconpackManifest($id) : null;
        if ($m === null) $fail('no such package: ' . $id . ' (php tools/iconpack.php list)');
        $c = getSettings($db, true);
        if ($cmd === 'styles' && !iconpackIsActive($id, $c)) $fail('styles apply to the active package; activate ' . $id . ' first');
        $list = $cmd === 'styles' ? ($args[2] ?? null) : ($opts['styles'] ?? null);
        if ($cmd === 'styles' && $list === null && !isset($opts['style'])) {
            $setup = iconSetup($c);
            foreach ($m['styles'] as $st) {
                $fixed = iconpackStyleFixed($m, $st);
                $out(sprintf('  %-24s %-26s %s%s', $st['key'], $st['label'] . ' (' . $st['weight'] . ')',
                    $fixed ? (($m['core']['kind'] ?? 'all') === 'all' ? 'in all.css' : 'always, with fontawesome.css') : ($st['file'] ?? '—'),
                    isset($setup['styles'][$st['key']]) ? '  [loaded]' : ''));
            }
            $state();
            exit(0);
        }
        $data = ['fa_source' => 'pack', 'fa_pack' => $id];
        if ($list !== null && $list !== true) {
            $keys = [];
            foreach (preg_split('/[\s,]+/', (string)$list) ?: [] as $k) {
                $k = (string)preg_replace('/(\.min)?\.css$/', '', basename(trim($k)));
                if ($k === '') continue;
                if (!in_array($k, array_column($m['styles'], 'key'), true)) $fail('the package has no style ' . $k);
                $keys[] = $k;
            }
            $data['fa_pack_styles'] = json_encode($keys);
        }
        if (isset($opts['style']) && $opts['style'] !== true) $data['fa_style'] = (string)$opts['style'];
        $r = iconSettingsApply($db, $c, $data);
        if ($r['error'] !== null) $fail(__($r['error'], $r['vars']));
        $after = getSettings($db, true);
        auditLog($db, $cmd === 'activate' ? 'iconpack.activate' : 'iconpack.styles', ['actor' => $actor, 'target_type' => 'iconpack', 'target_id' => $id,
            'say' => ['iconpack.' . $cmd, 'from_shell'], 'with' => ['title' => iconpackTitle($m, $id)], 'detail' => $r['diff'] ?: ['style' => $after['fa_style'] ?? 'solid']]);
        if ($list === null && ($moved = iconStylesMoved($c, $after)) !== '') $out(trim($moved));
        if (isset($opts['style']) && $opts['style'] !== true && (string)$after['fa_style'] !== (string)$opts['style']) {
            $out('note: style ' . $opts['style'] . ' does not load with these files; the site uses ' . $after['fa_style']);
        }
        $state();
        exit(0);

    case 'reindex':
        $ids = !empty($opts['all']) ? iconpackInstalledIds() : [$args[1] ?? ''];
        if ($ids === [''] || (!empty($opts['all']) && !$ids)) {
            if (!empty($opts['all'])) { $out('no packages installed in ' . iconpackDir()); exit(0); }
            fwrite(STDERR, "usage: php tools/iconpack.php reindex <id>|--all\n");
            exit(2);
        }
        $bad = 0;
        foreach ($ids as $id) {
            $r = iconpackReindex((string)$id);
            if (empty($r['ok'])) {
                $bad++;
                fwrite(STDERR, $id . ': ' . iconpackReindexLine((string)$id, $r) . "\n");
                continue;
            }
            $out(iconpackReindexLine((string)$id, $r) . (empty($r['written']) ? ' — NOT written: the web user must own ' . iconpackDir() : ''));
            if (empty($r['written'])) $bad++;
            auditLog($db, 'iconpack.reindex', ['actor' => $actor, 'ok' => !empty($r['written']), 'target_type' => 'iconpack', 'target_id' => (string)$id,
                'say' => ['iconpack.reindex', 'from_shell'], 'with' => ['title' => iconpackTitle(iconpackManifest((string)$id), (string)$id)],
                'detail' => ['icons' => count((array)($r['catalog']['icons'] ?? [])), 'categories' => count((array)($r['catalog']['cats'] ?? [])), 'bytes' => (int)($r['bytes'] ?? 0)]]);
        }
        exit($bad ? 1 : 0);

    case 'verify':
        $id = $args[1] ?? '';
        $v = iconpackVerify($id);
        if (!empty($v['error'])) $fail($v['error'] . ': ' . $id);
        $out(($v['ok'] ? 'ok' : 'FAILED') . ': ' . $v['files'] . ' files, hash ' . ($v['hash_ok'] ? 'matches' : 'DIFFERS'));
        foreach (['missing', 'changed', 'extra'] as $k) foreach ($v[$k] as $f) $out('  ' . $k . ': ' . $f);
        if ($v['problem']) $out('  an import would refuse it today: ' . implode(': ', $v['problem']));
        exit($v['ok'] ? 0 : 1);

    case 'delete':
        $id = $args[1] ?? '';
        $c = getSettings($db, true);
        $m = iconpackManifest($id);
        $r = iconpackDelete($id, $c);
        if (!$r['ok']) {
            $msg = $r['error'] === 'active_package' ? $id . ' is the active package — choose another source first (Settings → Site, or activate another)' : $r['error'] . ': ' . $id;
            auditLog($db, 'iconpack.delete', ['actor' => $actor, 'ok' => false, 'target_type' => 'iconpack', 'target_id' => $id, 'summary' => (string)$r['error']]);
            $fail($msg);
        }
        auditLog($db, 'iconpack.delete', ['actor' => $actor, 'target_type' => 'iconpack', 'target_id' => $id,
            'say' => ['iconpack.delete', 'from_shell'], 'with' => ['title' => iconpackTitle($m, $id)]]);
        $out('deleted ' . $id);
        exit(0);

    default:
        fwrite(STDERR, $usage . "\n");
        exit(2);
}
