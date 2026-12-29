<?php
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }

if (PHP_OS_FAMILY === 'Windows') {
    ini_set('SMTP', '0.0.0.0');
} elseif (!preg_match('/true|_mail\.php/', (string)ini_get('sendmail_path'))) {
    $again = proc_open(array_merge([PHP_BINARY, '-d', 'sendmail_path=true'], $_SERVER['argv']), [STDIN, STDOUT, STDERR], $unused);
    exit(is_resource($again) ? proc_close($again) : 1);
}

function testTally(int $checks = 0, int $failed = 0, int $skipped = 0): array {
    static $sum = [0, 0, 0];
    return $sum = [$sum[0] + $checks, $sum[1] + $failed, $sum[2] + $skipped];
}

function check(string $name, bool $ok, string $info = ''): void {
    testTally(1, $ok ? 0 : 1);
    echo ($ok ? 'PASS ' : 'FAIL ') . $name . ($ok || $info === '' ? '' : '  -> ' . substr($info, 0, 700)) . "\n";
}

function inOrder(string $text, string ...$parts): bool {
    $at = -1;
    foreach ($parts as $part) {
        $next = strpos($text, $part);
        if ($next === false || $next <= $at) return false;
        $at = $next;
    }
    return true;
}

function testSettingsPage(string $section = '', array $cfg = []): string {
    static $pages = [];
    $given = base64_encode((string)json_encode((object)$cfg));
    $page = $pages[$given] ??= (string)shell_exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg(__DIR__ . '/_settings_page.php') . ' ' . escapeshellarg($given));
    if ($section === '') return $page;
    $from = strpos($page, 'id="' . $section . '"');
    $to = $from === false ? false : strpos($page, 'class="settings-section"', $from);
    return $from === false ? '' : substr($page, $from, ($to === false ? strlen($page) : $to) - $from);
}

function skip(string $name, string $why = ''): void {
    testTally(0, 0, 1);
    echo 'SKIP ' . $name . ($why === '' ? '' : '  -> ' . $why) . "\n";
}

function finish(): never {
    [$checks, $failed, $skipped] = testTally();
    echo "\n$checks checks, $failed failed" . ($skipped ? ", $skipped skipped" : '') . "\n";
    exit($failed > 0 ? 1 : ($checks === 0 ? 77 : 0));
}

function stopSuite(int $code, string $why): never {
    fwrite(STDERR, $why . "\n");
    exit($code);
}

function testDatabaseName(string $name): bool {
    return preg_match('/(?:^|_)(?:test|lane)\d*(?:_|$)/', $name) === 1;
}

function testAccount(string $name, array $columns = [], string $password = 'Kwiat-Lampa-7!'): int {
    static $made = null;
    require_once dirname(__DIR__) . '/includes/users.php';
    $db = getDb();
    $cfg = getSettings($db);
    $find = $db->prepare('SELECT id FROM users WHERE username = ?');
    $find->execute([$name]);
    if ($old = (int)$find->fetchColumn()) userDeleteCascade($db, $old);
    $id = (int)(userCreate($db, $cfg, $name, $name . '@example.org', $password, '127.0.0.1')['user']['id'] ?? 0);
    if ($id < 1) throw new RuntimeException("the test account $name could not be made");
    $columns += ['email_verified' => 1];
    $db->prepare('UPDATE users SET ' . implode(', ', array_map(static fn(string $c): string => "`$c` = ?", array_keys($columns))) . ' WHERE id = ?')
       ->execute([...array_values($columns), $id]);
    userSyncVerifiedGroup($db, $id);
    userPermissionsForget($id);
    if ($made === null) {
        $made = [];
        register_shutdown_function(static function () use (&$made, $db): void { foreach ($made as $one) userDeleteCascade($db, $one); });
    }
    $made[] = $id;
    return $id;
}

function rateLimitForget(string $action, ?callable $match = null): int {
    $file = rateLimitFile($action);
    $n = 0;
    $lockH = @fopen($file . '.lock', 'c');
    if ($lockH) @flock($lockH, LOCK_EX);
    try {
        $d = rateLimitReadJson($file, true)['data'];
        $h = is_array($d['h'] ?? null) ? $d['h'] : [];
        if ($match === null) {
            $n = count($h);
            if (is_file($file)) @unlink($file);
        } else {
            foreach (array_keys($h) as $k) if ($match((string)$k)) { unset($h[$k]); $n++; }
            if ($n > 0) rateLimitWrite($file, ['a' => $action, 'g' => (string)($d['g'] ?? ''), 'h' => (object)$h]);
        }
    } finally {
        if ($lockH) { @flock($lockH, LOCK_UN); @fclose($lockH); }
    }
    if ($match === null) {
        $idx = rateLimitIndexFile();
        $ih = @fopen($idx . '.lock', 'c');
        if ($ih) @flock($ih, LOCK_EX);
        try {
            $map = rateLimitReadJson($idx, true)['data'];
            if (array_key_exists($action . '|*', $map)) { unset($map[$action . '|*']); rateLimitWrite($idx, $map); }
        } finally {
            if ($ih) { @flock($ih, LOCK_UN); @fclose($ih); }
        }
    }
    return $n;
}

function rateLimitForgetWhere(callable $match): int {
    $n = 0;
    foreach (glob(rateLimitDir() . '/*.json') ?: [] as $file) {
        if (str_starts_with(basename($file), '_')) continue;
        $d = rateLimitReadJson($file, false)['data'];
        $action = (string)($d['a'] ?? '');
        if ($action === '' || rateLimitFile($action) !== $file) continue;
        $n += rateLimitForget($action, fn(string $s): bool => (bool)$match($action, $s));
    }
    return $n;
}

function testCode(string ...$folders): array {
    $out = [];
    foreach ($folders as $folder) {
        foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator(dirname(__DIR__) . '/' . $folder, FilesystemIterator::SKIP_DOTS)) as $f) {
            if ($f->getExtension() === 'php') $out[] = str_replace('\\', '/', $f->getPathname());
        }
    }
    sort($out);
    return $out;
}

function schemaSource(): string {
    return implode('', array_map('file_get_contents', [dirname(__DIR__) . '/includes/schema.php', ...glob(dirname(__DIR__) . '/includes/schema/*.php')]));
}

function siteLoads(string ...$parts): bool {
    require_once dirname(__DIR__) . '/includes/bootstrap.php';
    return array_diff($parts, SITE_PARTS) === [];
}

function apiKnows(string ...$endpoints): bool {
    if (!defined('API_ENDPOINTS')) require_once dirname(__DIR__) . '/includes/endpoints.php';
    return $endpoints !== [] && array_diff($endpoints, array_keys(API_ENDPOINTS)) === [];
}

function twofaCodeAt(string $secret, int $at, int $digits = TWOFA_DIGITS): string {
    return twofaHotp(twofaBase32Decode($secret), intdiv($at, TWOFA_PERIOD), $digits);
}

function testScratch(bool $tables = true): PDO {
    $main = getDb();
    $id = bin2hex(random_bytes(4));
    $main->exec("CREATE DATABASE tracker_test_$id CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
    register_shutdown_function(static function () use ($main, $id): void { $main->exec("DROP DATABASE IF EXISTS tracker_test_$id"); });
    $own = $main->query('SELECT DATABASE()')->fetchColumn();
    eval('?>' . str_replace(["dbname=$own;", 'function getDb('], ["dbname=tracker_test_$id;", "function getDb$id("], (string)file_get_contents(dirname(__DIR__) . '/config/database.php')));
    $db = "getDb$id"();
    if ($db->query('SELECT DATABASE()')->fetchColumn() !== "tracker_test_$id") stopSuite(1, 'config/database.php names its database in a way testScratch() does not know');
    if (!$tables) return $db;
    $db->exec('CREATE TABLE settings (`key` VARCHAR(64) NOT NULL PRIMARY KEY, `value` TEXT, updated_at DATETIME NULL) ENGINE=InnoDB DEFAULT CHARSET=utf8mb4 COLLATE=utf8mb4_unicode_ci');
    foreach (trackerSchemaStatements() as $sql) $db->exec($sql);
    return $db;
}

function testCatalogue(PDO $db): void {
    indexStateUpdate(static function (array &$s): bool { $s['catalog_cursor'] = ''; return true; });
    indexCatalogWalk($db, 60.0, PHP_INT_MAX);
}

function testRouteStart(string $endpoint, array $given = []): array {
    $now = time();
    $session = ['csrf_token' => 'test-token'];
    if (!empty($given['as'])) $session += ['user_id' => $given['as'], 'user_login_time' => $now];
    if (!empty($given['panel'])) $session += ['loggedin' => true, 'login_time' => $now, 'last_activity' => $now] + ($given['panel'] === true ? [] : ['admin_via_user' => $given['panel']]);
    $ask = (string)tempnam(sys_get_temp_dir(), 'ask');
    file_put_contents($ask, json_encode([
        'endpoint' => $endpoint, 'method' => $given['method'] ?? (isset($given['body']) ? 'POST' : 'GET'), 'get' => $given['get'] ?? [],
        'body' => isset($given['body']) ? $given['body'] + ['csrf_token' => 'test-token'] : [], 'cfg' => (object)($given['cfg'] ?? []),
        'session' => ($given['session'] ?? []) + $session, 'server' => $given['server'] ?? [], 'ip' => $given['ip'] ?? '127.0.0.1', 'lang' => array_key_exists('lang', $given) ? $given['lang'] : 'en',
        'page' => $given['page'] ?? '',
    ]));
    return [proc_open([PHP_BINARY, '-d', 'display_errors=0', __DIR__ . '/_route.php', $ask], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes), $pipes];
}

function testRouteEnd(array $run): array {
    [$process, $pipes] = $run;
    [$out, $said] = [(string)stream_get_contents($pipes[1]), (string)stream_get_contents($pipes[2])];
    foreach ($pipes as $pipe) fclose($pipe);
    proc_close($process);
    $at = strrpos($out, "\n@@");
    if ($at === false) return ['code' => 0, 'json' => null, 'text' => $out, 'fatal' => trim("$out $said")];
    $text = trim(substr($out, 0, $at));
    return ['json' => json_decode($text, true), 'text' => $text] + (array)json_decode(substr($out, $at + 3), true);
}

function testRoute(string $endpoint, array $given = []): array { return testRouteEnd(testRouteStart($endpoint, $given)); }

function testFields(array $answer): array {
    return ($answer['json'] ?? ['__raw' => substr($answer['text'] . ' ' . $answer['fatal'], 0, 600)]) + ['__status' => $answer['code']];
}

function testBash(): ?string {
    static $found = false;
    if ($found !== false) return $found;
    foreach (['bash', '/bin/bash', 'C:\\Program Files\\Git\\bin\\bash.exe', 'C:\\Program Files\\Git\\usr\\bin\\bash.exe'] as $one) {
        $one = str_contains($one, ' ') ? '"' . $one . '"' : $one;
        $out = []; $rc = null;
        @exec($one . ' -c "echo ok" 2>&1', $out, $rc);
        if ($rc === 0 && trim(implode('', $out)) === 'ok') return $found = $one;
    }
    return $found = null;
}

function testPosix(string $path): string {
    $path = strtr($path, '\\', '/');
    return preg_match('#^([A-Za-z]):/(.*)$#', $path, $m) ? '/' . strtolower($m[1]) . '/' . $m[2] : $path;
}

function testSite(): string {
    static $site = null;
    if ($site !== null) return $site;
    $given = (string)getenv('SMOKE_BASE');
    if ($given !== '') return $site = rtrim($given, '/') . '/';
    $socket = stream_socket_server('tcp://127.0.0.1:0');
    $port = (int)substr(strrchr((string)stream_socket_get_name($socket, false), ':'), 1);
    fclose($socket);
    $log = tempnam(sys_get_temp_dir(), 'site');
    $server = proc_open([PHP_BINARY, '-d', 'display_errors=1', '-S', "127.0.0.1:$port", '-t', dirname(__DIR__)],
                        [1 => ['file', $log, 'w'], 2 => ['file', $log, 'a']], $pipes, dirname(__DIR__));
    register_shutdown_function(static function () use ($server, $log): void { proc_terminate($server); proc_close($server); @unlink($log); });
    for ($i = 0; $i < 100; $i++) {
        if (@file_get_contents("http://127.0.0.1:$port/robots.txt", false, stream_context_create(['http' => ['ignore_errors' => true, 'timeout' => 2]])) !== false) break;
        usleep(100000);
    }
    return $site = "http://127.0.0.1:$port/";
}

function testGuard(): void {
    $config = dirname(__DIR__) . '/config/database.php';
    if (!is_file($config)) stopSuite(77, 'SKIP no config/database.php here: python tests/run.py makes a copy of the site with a database of its own');
    require_once $config;
    try {
        $name = (string)getDb()->query('SELECT DATABASE()')->fetchColumn();
    } catch (\Throwable $e) {
        stopSuite(77, 'SKIP the database does not answer: ' . $e->getMessage());
    }
    if (!testDatabaseName($name)) stopSuite(2, "The database \"$name\" is not a test database (its name needs test or lane in it), so nothing runs here.");
}

function testStart(): array {
    testGuard();
    $db = getDb();
    $cfg = getSettings($db);
    ensureSchema($db, $cfg);
    langInit([], 'en');
    return [$db, getSettings($db, true)];
}

(static function (): void {
    $own = (string)@file_get_contents((string)($_SERVER['SCRIPT_FILENAME'] ?? ''));
    if (preg_match('~getDb\(|testStart\(|config/database|\'database\.php\'~', $own) && !str_contains($own, 'function getDb(')) testGuard();
})();

if (is_file(dirname(__DIR__) . '/config/database.php') && !defined('LOADS_ITSELF')) {
    require_once dirname(__DIR__) . '/includes/bootstrap.php';
    if (function_exists('sendEmail')) {
        $rest = preg_replace_callback('/^function (\w+)\([^\n]*\}\n|^function (\w+)\(.*?^\}\n/ms', static fn(array $m): string => function_exists($m[2] ?? $m[1]) ? '' : $m[0],
                                      (string)file_get_contents(dirname(__DIR__) . '/includes/mail.php'));
        file_put_contents($copy = (string)tempnam(sys_get_temp_dir(), 'mail'), str_replace('__DIR__', var_export(dirname(__DIR__) . '/includes', true), $rest));
        foreach (['config/app', 'config/database', ...array_map(static fn(string $f): string => 'includes/' . $f, array_diff(SITE_PARTS, ['mail']))] as $f) require_once dirname(__DIR__) . "/$f.php";
        require $copy;
        unlink($copy);
        unset($rest, $copy, $f);
    } else siteLoad();
}

function testScripts(string ...$begins): string {
    $all = array_merge(...array_map(fn($one) => glob(dirname(__DIR__) . "/assets/js/$one*.js") ?: [], $begins));
    return implode("\n", array_map('file_get_contents', array_unique($all)));
}
