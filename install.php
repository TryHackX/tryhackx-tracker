<?php
require_once __DIR__ . '/includes/functions.php';
require_once __DIR__ . '/includes/passwords.php';
session_start(sessionCookieParams([]));

define('TRACKER_SCHEMA_FORCE_HEAVY', 1);

$installed = file_exists(__DIR__ . '/config/installed.lock');

const INSTALL_NEEDS = ['pdo_mysql' => 'the database', 'mbstring' => 'every text', 'curl' => 'the index, the address lists', 'gd' => 'pictures', 'simplexml' => 'the tracker\'s statistics',
                       'dom' => 'the cleaning of HTML', 'json' => 'every answer', 'openssl' => 'secrets'];
const INSTALL_NICE = ['zip' => 'icon packages', 'intl' => 'comparing texts written in different ways', 'exif' => 'turning photos upright'];

function installMissing(): array {
    $missing = array_filter(INSTALL_NEEDS, static fn(string $ext): bool => !extension_loaded($ext), ARRAY_FILTER_USE_KEY);
    if (!isset($missing['gd']) && empty(gd_info()['WebP Support'])) $missing['gd with WebP'] = INSTALL_NEEDS['gd'];
    if (version_compare(PHP_VERSION, '8.0.0', '<')) $missing['PHP 8.0'] = 'all of it';
    if (!is_writable(__DIR__ . '/config/')) $missing['a writable config/'] = 'the files this installer makes';
    return $missing;
}

/** @param array{host: string, name: string, user: string, pass: string} $at */
function installConnect(array $at, bool $create = false): PDO {
    $pdo = new PDO('mysql:host=' . $at['host'] . ($create ? '' : ';dbname=' . $at['name']) . ';charset=utf8mb4', $at['user'], $at['pass'], [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    $server = (string)$pdo->query('SELECT VERSION()')->fetchColumn();
    if (stripos($server, 'mariadb') === false || version_compare($server, '10.6', '<')) {
        throw new PDOException("this server is $server, and the site needs MariaDB 10.6 or newer (MySQL is not supported)");
    }
    if ($create) {
        $pdo->exec("CREATE DATABASE IF NOT EXISTS `{$at['name']}` DEFAULT CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci");
        $pdo->exec("USE `{$at['name']}`");
    }
    $pdo->exec("SET time_zone = '" . date('P') . "'");
    return $pdo;
}

function installFound(PDO $pdo): array {
    if (!$pdo->query("SHOW TABLES LIKE 'settings'")->fetchColumn()) return [];
    $s = $pdo->query('SELECT `key`, `value` FROM settings')->fetchAll(PDO::FETCH_KEY_PAIR);
    return (int)($s['schema_version'] ?? 0) > 0 ? $s : [];
}

function installWrite(string $name, string $content): void {
    $path = __DIR__ . '/config/' . $name;
    $mask = umask(0077);
    $ok = @file_put_contents($path, $content, LOCK_EX) === strlen($content);
    @chmod($path, 0600);
    umask($mask);
    if (!$ok) throw new Exception("config/$name could not be written. The folder config/ has to belong to the account PHP runs as.");
}

function installWriteDatabase(array $db): void {
    $dsn = 'mysql:host=' . $db['host'] . ';dbname=' . $db['name'] . ';charset=utf8mb4';
    $dbConfig = "<?php\n\nfunction getDb(): PDO {\n    static \$pdo = null;\n    if (\$pdo === null) {\n        \$pdo = new PDO(\n            " . var_export($dsn, true) . ",\n            " . var_export($db['user'], true) . ",\n            " . var_export($db['pass'], true) . ",\n            [\n                PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,\n                PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,\n                PDO::ATTR_EMULATE_PREPARES => false,\n                PDO::ATTR_TIMEOUT => 3,\n            ]\n        );\n        // keep MySQL's session clock in the SAME zone as PHP so NOW()/CURRENT_TIMESTAMP\n        // and PHP date() agree (date filters, samplers and DEFAULT columns mix both)\n        \$pdo->exec(\"SET time_zone = '\" . date('P') . \"'\");\n    }\n    return \$pdo;\n}\n";
    installWrite('database.php', $dbConfig);
}

function installPasswordProblem(string $pass, string $again, string $name): string {
    return passwordProblem(passwordIssues($pass, [], [$name], true), [], true) ?: ($pass === $again ? '' : __('password.mismatch') . '.');
}

function installFinish(PDO $pdo, ?string $hash): void {
    require_once __DIR__ . '/includes/bootstrap.php';
    siteLoad();
    $cfg = getSettings($pdo, true);
    ensureSchema($pdo, $cfg);
    if ((int)$cfg['schema_version'] < TRACKER_SCHEMA_VERSION) {
        throw new Exception('the database schema stopped at version ' . (int)$cfg['schema_version'] . ' of ' . TRACKER_SCHEMA_VERSION
            . ': ' . (schemaRetryState()['error'] ?? 'see the PHP error log') . '. Correct that and send this page again.');
    }
    if ($hash !== null) {
        $owner = ownerAccountEnsure($pdo, $cfg, $hash, 'install');
        $pdo->prepare("UPDATE users SET pass_hash = ?, sessions_valid_from = ? WHERE id = ?")->execute([$hash, time(), $owner]);
    }
    installWrite('installed.lock', date('Y-m-d H:i:s'));
    $_SESSION = ['install_done' => 1];
    session_regenerate_id(true);
    header('Location: install.php?step=4');
    exit;
}

header("Content-Security-Policy: default-src 'self'; script-src 'self' 'unsafe-inline'; style-src 'self' 'unsafe-inline' https://cdn.jsdelivr.net; font-src 'self' https://cdn.jsdelivr.net; img-src 'self' data:; object-src 'none'; base-uri 'none'; form-action 'self'; frame-ancestors 'none'");

if (isset($_GET['test_blacklist']) && $_SERVER['REQUEST_METHOD'] === 'POST') {
    header('Content-Type: application/json; charset=utf-8');
    if ($installed) {
        echo json_encode(['ok' => false, 'msg' => 'Installer is locked (already installed). Delete install.php.']);
        exit;
    }
    $path = trim($_POST['path'] ?? '');
    $isWin = PHP_OS_FAMILY === 'Windows';
    $phpUser = function_exists('posix_getpwuid') ? posix_getpwuid(posix_geteuid())['name'] : get_current_user();

    if (empty($path)) {
        echo json_encode(['ok' => false, 'msg' => 'Path is empty.']);
        exit;
    }
    $dir = dirname($path);
    if (!is_dir($dir)) {
        $hint = $isWin ? 'Create the directory manually.' : "Create it: sudo mkdir -p $dir && sudo chown www-data:www-data $dir";
        echo json_encode(['ok' => false, 'msg' => "Directory does not exist: $dir", 'hint' => $hint, 'user' => $phpUser]);
        exit;
    }
    if (file_exists($path)) {
        $readable = is_readable($path);
        $writable = is_writable($path);
        if ($readable && $writable) {
            echo json_encode(['ok' => true, 'msg' => 'Path is accessible and writable.', 'user' => $phpUser]);
        } else {
            $errs = [];
            if (!$readable) $errs[] = 'not readable';
            if (!$writable) $errs[] = 'not writable';
            echo json_encode(['ok' => false, 'msg' => 'File exists but is ' . implode(' and ', $errs) . '.', 'user' => $phpUser]);
        }
    } else {
        if (is_writable($dir)) {
            echo json_encode(['ok' => true, 'msg' => "File does not exist yet, but the directory is writable. File will be created automatically.", 'user' => $phpUser]);
        } else {
            $hint = $isWin ? 'Ensure the Apache/WAMP user has write permission on the directory.' : "Fix: sudo chown www-data:www-data $dir";
            echo json_encode(['ok' => false, 'msg' => "Directory exists but is not writable: $dir", 'hint' => $hint, 'user' => $phpUser]);
        }
    }
    exit;
}

$left = false;
if (isset($_GET['cleanup']) && $_SERVER['REQUEST_METHOD'] === 'POST' && $installed && !empty($_SESSION['install_done'])) {
    @unlink(__FILE__);
    clearstatcache();
    if (!is_file(__FILE__)) { header('Location: ./'); exit; }
    $left = true;
}

$step = max(1, min(4, (int)($_GET['step'] ?? 1)));
$error = '';

if ($installed && !($step === 4 && !empty($_SESSION['install_done']))) {
    die('<!DOCTYPE html><html><head><meta charset="UTF-8"><title>Already Installed</title>
    <style>body{background:#0a0a1a;color:#e0e0e0;font-family:monospace;display:flex;align-items:center;justify-content:center;min-height:100vh;}
    .box{background:#111;border:1px solid #333;padding:2rem;border-radius:8px;text-align:center;max-width:400px;}
    h2{color:#f44336;margin-bottom:1rem;}a{color:#4a9eff;}</style></head>
    <body><div class="box"><h2>Already Installed</h2><p>The tracker is already configured. Delete <code>install.php</code> for security.</p>
    <p><a href="./">Go to site</a></p></div></body></html>');
}

if (!$installed && $step !== 1) {
    $to = installMissing() || $step === 4 ? 1 : ($step === 3 && empty($_SESSION['install_db']) ? 2 : 0);
    if ($to > 0) { header("Location: install.php?step=$to"); exit; }
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && $step === 2) {
    $dbHost = trim($_POST['db_host'] ?? 'localhost');
    $dbName = trim($_POST['db_name'] ?? '');
    $dbUser = trim($_POST['db_user'] ?? '');
    $dbPass = $_POST['db_pass'] ?? '';

    try {
        if (!preg_match('/^[A-Za-z0-9_]+$/', $dbName)) {
            throw new PDOException('Database name may only contain letters, numbers and underscores.');
        }
        $at = ['host' => $dbHost, 'name' => $dbName, 'user' => $dbUser, 'pass' => $dbPass];
        $pdo = installConnect($at, true);
        if (installFound($pdo)) {
            $_SESSION['install_db'] = $at;
            header('Location: install.php?step=3');
            exit;
        }

        require_once __DIR__ . '/includes/schema.php';
        foreach (trackerSchemaStatements() as $sql) {
            $pdo->exec($sql);
        }

        $_SESSION['install_db'] = $at;
        header('Location: install.php?step=3');
        exit;
    } catch (PDOException $e) {
        $error = 'Database error: ' . $e->getMessage();
        $step = 2;
    }
}

$found = [];
if ($step === 3) {
    try {
        $found = installFound(installConnect($_SESSION['install_db']));
    } catch (PDOException $e) {
        $error = 'Database error: ' . $e->getMessage();
        $step = 2;
    }
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && $step === 3 && $found) {
    $adminPass = (string)($_POST['admin_pass'] ?? '');
    $keep = $adminPass === '' && is_file(__DIR__ . '/config/hash.txt');
    $error = $keep ? '' : installPasswordProblem($adminPass, (string)($_POST['admin_pass2'] ?? ''), (string)($found['admin_username'] ?? 'admin'));
    if ($error === '') {
        try {
            $hash = $keep ? null : password_hash($adminPass, PASSWORD_BCRYPT);
            if ($hash !== null) installWrite('hash.txt', $hash);
            installWriteDatabase($_SESSION['install_db']);
            installFinish(installConnect($_SESSION['install_db']), $hash);
        } catch (Exception $e) {
            $error = 'Setup error: ' . $e->getMessage();
        }
    }
}

if ($_SERVER['REQUEST_METHOD'] === 'POST' && $step === 3 && !$found) {
    $adminUser = trim($_POST['admin_user'] ?? '');
    $adminPass = $_POST['admin_pass'] ?? '';
    $adminPass2 = $_POST['admin_pass2'] ?? '';
    $siteUrl = rtrim(trim($_POST['site_url'] ?? ''), '/');
    $siteEmail = trim($_POST['site_email'] ?? '');
    $mailFrom = trim($_POST['mail_from_email'] ?? '');
    $siteName = trim($_POST['site_name'] ?? 'My Tracker');
    $announceUrl = trim($_POST['announce_url'] ?? '');
    $announceUrlHttps = trim($_POST['announce_url_https'] ?? '');
    $captchaProviders = ['recaptcha', 'recaptcha_v3', 'turnstile', 'hcaptcha'];
    $captchaProvider = in_array($_POST['captcha_provider'] ?? '', $captchaProviders, true) ? $_POST['captcha_provider'] : 'recaptcha';
    $captchaSiteKey = trim($_POST['captcha_site_key'] ?? '');
    $captchaSecret = trim($_POST['captcha_secret'] ?? '');
    $captchaKeys = [
        'recaptcha'    => ['recaptcha_site_key', 'recaptcha_secret'],
        'recaptcha_v3' => ['recaptcha_v3_site_key', 'recaptcha_v3_secret'],
        'turnstile'    => ['turnstile_site_key', 'turnstile_secret'],
        'hcaptcha'     => ['hcaptcha_site_key', 'hcaptcha_secret'],
    ][$captchaProvider];
    $blacklistPath = trim($_POST['blacklist_path'] ?? '/home/tracker/accesslist/blacklist');

    require_once __DIR__ . '/includes/users.php';
    if (!userValidUsername($adminUser)) { $error = 'The username takes 3 to 32 letters, digits, dots, dashes or underscores.'; }
    elseif (($problem = installPasswordProblem($adminPass, $adminPass2, $adminUser)) !== '') { $error = $problem; }
    elseif (!$siteUrl) { $error = 'Site URL is required.'; }
    elseif (!$siteEmail) { $error = 'Contact email is required.'; }
    elseif ($mailFrom !== '' && !filter_var($mailFrom, FILTER_VALIDATE_EMAIL)) { $error = 'Sender (From) address is not a valid email.'; }
    elseif ($mailFrom !== '' && ($mfHost = strtolower((string)parse_url($siteUrl, PHP_URL_HOST))) !== '' && !filter_var($mfHost, FILTER_VALIDATE_IP)
            && !in_array(strtolower(substr(strrchr($mailFrom, '@'), 1)),
                         (function ($h) { $l = explode('.', $h); $o = []; for ($i = 0; count($l) - $i >= 2; $i++) $o[] = implode('.', array_slice($l, $i)); return $o; })($mfHost), true)) {
        $error = 'Sender (From) domain must match the Site URL domain or its parent (e.g. noreply@' . $mfHost . ').';
    }
    else {
        try {
            $pdo = installConnect($_SESSION['install_db']);
            $hash = password_hash($adminPass, PASSWORD_BCRYPT);
            installWrite('hash.txt', $hash);
            installWriteDatabase($_SESSION['install_db']);

            $answers = [
                'site_name' => $siteName,
                'site_email' => $siteEmail,
                'mail_from_email' => $mailFrom,
                'site_url' => $siteUrl,
                'admin_username' => $adminUser,
                'announce_url' => $announceUrl,
                'announce_url_https' => $announceUrlHttps,
                'blacklist_path' => $blacklistPath,
                'footer_brand_name' => $siteName,
                'footer_brand_url' => $siteUrl,
                'captcha_provider' => $captchaProvider,
                $captchaKeys[0] => $captchaSiteKey,
                $captchaKeys[1] => $captchaSecret,
                'recaptcha_enabled' => ($captchaSiteKey !== '' && $captchaSecret !== '') ? '1' : '0',
            ];
            require_once __DIR__ . '/includes/schema.php';
            $defaults = ['hmac_secret' => bin2hex(random_bytes(32)), 'schema_version' => '0'] + settingsFresh();

            $put = $pdo->prepare("INSERT INTO settings (`key`, `value`) VALUES (?, ?) ON DUPLICATE KEY UPDATE `value` = VALUES(`value`)");
            foreach ($answers as $k => $v) $put->execute([$k, $v]);
            $add = $pdo->prepare("INSERT IGNORE INTO settings (`key`, `value`) VALUES (?, ?)");
            foreach ($defaults as $k => $v) $add->execute([$k, $v]);
            installFinish($pdo, $hash);
        } catch (Exception $e) {
            $error = 'Setup error: ' . $e->getMessage();
        }
    }
    $step = 3;
}
?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="UTF-8">
    <meta name="viewport" content="width=device-width, initial-scale=1.0">
    <title>Install - TryHackX Tracker</title>
    <?= iconFontTag([]) ?>
    <link rel="stylesheet" href="assets/css/shared.css<?= assetVer('assets/css/shared.css') ?>">
    <style>
        :root { --bg: #0a0a1a; --bg-code: #161b22; --text: #e0e0e0; --text-muted: #8b949e; --accent: #4a9eff; --success: #4caf50; --warning: #ff9800; --error: #f44336; }
        * { box-sizing: border-box; margin: 0; padding: 0; }
        body { background: #0a0a1a; color: #e0e0e0; font-family: 'Courier New', monospace; min-height: 100vh; display: flex; align-items: center; justify-content: center; padding: 2rem; }
        .installer { background: #111; border: 1px solid #333; border-radius: 8px; padding: 2rem; max-width: 600px; width: 100%; }
        h1 { color: #4a9eff; margin-bottom: 0.5rem; font-size: 1.4rem; }
        h2 { color: #BAD7FF; margin-bottom: 1rem; font-size: 1.1rem; }
        .steps { display: flex; flex-wrap: wrap; gap: 0.5rem; margin-bottom: 1.5rem; }
        .step { padding: 0.3rem 0.8rem; border-radius: 4px; font-size: 0.8rem; background: #222; color: #9aa0a6; }
        .step.active { background: #4a9eff; color: #000; }
        .step.done { background: #2a4a2a; color: #4caf50; }
        .form-group { margin-bottom: 1rem; }
        label { display: block; color: #bbb; margin-bottom: 0.3rem; font-size: 0.85rem; }
        label small { color: #9aa0a6; }
        input[type="text"], input[type="password"], input[type="email"], input[type="url"], input[type="number"], select {
            width: 100%; padding: 0.5rem 0.7rem; background: #1a1a2e; border: 1px solid #333; border-radius: 4px;
            color: #e0e0e0; font-family: inherit; font-size: 0.85rem;
        }
        :is(input, select):focus { outline: none; border-color: #4a9eff; }
        .btn { padding: 0.6rem 1.5rem; background: #4a9eff; color: #000; border: none; border-radius: 4px; cursor: pointer; font-family: inherit; font-size: 0.9rem; }
        .btn:hover { opacity: 0.85; }
        .error { background: rgba(244,67,54,0.15); border: 1px solid #f44336; color: #f44336; padding: 0.5rem; border-radius: 4px; margin-bottom: 1rem; font-size: 0.85rem; }
        .success { background: rgba(76,175,80,0.15); border: 1px solid #4caf50; color: #4caf50; padding: 0.5rem; border-radius: 4px; margin-bottom: 1rem; font-size: 0.85rem; }
        .info { background: rgba(74,158,255,0.1); border: 1px solid #4a9eff33; color: #8ab4f8; padding: 0.5rem; border-radius: 4px; margin-bottom: 1rem; font-size: 0.8rem; }
        hr { border: none; border-top: 1px solid #333; margin: 1.25rem 0; }
        .checks { list-style: none; margin-bottom: 1rem; font-size: 0.85rem; line-height: 1.7; }
        .checks small { color: #888; }
        .checks .ok i { color: #4caf50; }
        .checks .bad, .checks .bad i { color: #f44336; }
        .checks .nice i { color: #ff9800; }
        code { overflow-wrap: anywhere; }
        .actions { display: flex; flex-wrap: wrap; gap: 0.75rem 1rem; align-items: center; }
        a { color: #4a9eff; }
        .two-col { display: grid; grid-template-columns: 1fr 1fr; gap: 1rem; }
        .pw-check { margin: -0.4rem 0 1rem; }
        @media (max-width: 500px) { .two-col { grid-template-columns: 1fr; } }
    </style>
</head>
<body>
<div class="installer">
    <h1>TryHackX Tracker</h1>
    <div class="steps">
        <span class="step <?= $step === 1 ? 'active' : ($step > 1 ? 'done' : '') ?>">1. Welcome</span>
        <span class="step <?= $step === 2 ? 'active' : ($step > 2 ? 'done' : '') ?>">2. Database</span>
        <span class="step <?= $step === 3 ? 'active' : ($step > 3 ? 'done' : '') ?>">3. Settings</span>
        <span class="step <?= $step === 4 ? 'active' : '' ?>">4. Done</span>
    </div>

    <?php if ($error): ?><div class="error"><?= htmlspecialchars($error) ?></div><?php endif; ?>

    <?php if ($step === 1): ?>
        <h2>Installation Wizard</h2>
        <p style="margin-bottom:1rem;color:#aaa;">This wizard will configure your BitTorrent tracker information and reporting system.</p>
        <?php $missing = installMissing(); ?>
        <div class="info">
            <strong>What the site needs:</strong> PHP 8.0 or newer (here <?= PHP_VERSION ?>) with the extensions below, MariaDB 10.6 or newer (MySQL is not supported), Apache with mod_rewrite or nginx.
        </div>
        <ul class="checks">
            <?php foreach (INSTALL_NEEDS as $ext => $for): $ok = !isset($missing[$ext]) && !($ext === 'gd' && isset($missing['gd with WebP'])); ?>
            <li class="<?= $ok ? 'ok' : 'bad' ?>"><i class="bi <?= $ok ? 'bi-check-lg' : 'bi-x-lg' ?>" aria-hidden="true"></i> <?= $ext === 'gd' ? 'gd with WebP' : $ext ?> <small><?= $for ?></small></li>
            <?php endforeach; ?>
            <li class="<?= isset($missing['a writable config/']) ? 'bad' : 'ok' ?>"><i class="bi <?= isset($missing['a writable config/']) ? 'bi-x-lg' : 'bi-check-lg' ?>" aria-hidden="true"></i> config/ can be written</li>
            <?php foreach (INSTALL_NICE as $ext => $for): $ok = extension_loaded($ext); ?>
            <li class="<?= $ok ? 'ok' : 'nice' ?>"><i class="bi <?= $ok ? 'bi-check-lg' : 'bi-dash-lg' ?>" aria-hidden="true"></i> <?= $ext ?> <small><?= $for ?>, not required</small></li>
            <?php endforeach; ?>
        </ul>
        <?php if ($missing): ?>
        <div class="error">Missing: <?= htmlspecialchars(implode(', ', array_keys($missing))) ?>. On Debian: <code>sudo apt install php-mysql php-mbstring php-curl php-gd php-xml php-zip php-intl</code>, restart php-fpm, then open this page again.</div>
        <a href="install.php" class="btn">Check again</a>
        <?php else: ?>
        <a href="install.php?step=2" class="btn">Start Installation</a>
        <?php endif; ?>

    <?php elseif ($step === 2): ?>
        <h2>Database Configuration</h2>
        <form method="post" action="install.php?step=2">
            <div class="form-group">
                <label for="db_host">Database Host</label>
                <input id="db_host" type="text" name="db_host" value="<?= htmlspecialchars($_POST['db_host'] ?? 'localhost') ?>" required>
            </div>
            <div class="form-group">
                <label for="db_name">Database Name <small>(will be created if missing)</small></label>
                <input id="db_name" type="text" name="db_name" value="<?= htmlspecialchars($_POST['db_name'] ?? 'tracker') ?>" required>
            </div>
            <div class="two-col">
                <div class="form-group">
                    <label for="db_user">Database User</label>
                    <input id="db_user" type="text" name="db_user" value="<?= htmlspecialchars($_POST['db_user'] ?? 'root') ?>" required>
                </div>
                <div class="form-group">
                    <label for="db_pass">Database Password</label>
                    <span class="pw-field"><input id="db_pass" type="password" name="db_pass" value=""><?= passwordEye() ?></span>
                </div>
            </div>
            <button type="submit" class="btn">Test &amp; Create Database</button>
        </form>

    <?php elseif ($step === 3 && $found): ?>
        <h2>This database already holds a tracker</h2>
        <div class="info">
            <strong><?= htmlspecialchars((string)($found['site_name'] ?? 'Tracker')) ?></strong>, schema <?= (int)$found['schema_version'] ?>, in the database <strong><?= htmlspecialchars($_SESSION['install_db']['name']) ?></strong>.
            Nothing in it is going to be changed except an upgrade to this version of the site.
        </div>
        <form method="post" action="install.php?step=3">
            <p style="margin-bottom:1rem;color:#aaa;">Only the files of <code>config/</code> are written again: the connection to the database and the password of the panel. You sign in as <strong><?= htmlspecialchars((string)($found['admin_username'] ?? 'admin')) ?></strong>.</p>
            <div class="two-col">
                <div class="form-group">
                    <label for="admin_pass">New Panel Password</label>
                    <span class="pw-field"><input type="password" name="admin_pass" id="admin_pass" minlength="10" autocomplete="new-password"<?= is_file(__DIR__ . '/config/hash.txt') ? '' : ' required' ?>><?= passwordEye() ?></span>
                </div>
                <div class="form-group">
                    <label for="admin_pass2">Confirm Password</label>
                    <span class="pw-field"><input type="password" name="admin_pass2" id="admin_pass2" minlength="10" autocomplete="new-password"<?= is_file(__DIR__ . '/config/hash.txt') ? '' : ' required' ?>><?= passwordEye() ?></span>
                    <?= passwordMatch('admin_pass', 'admin_pass2') ?>
                </div>
            </div>
            <?= passwordChecklist([], 'admin_pass', ['panel' => true, 'names' => [(string)($found['admin_username'] ?? 'admin')]]) ?>
            <?php if (is_file(__DIR__ . '/config/hash.txt')): ?><p style="margin-bottom:1rem;color:#aaa;font-size:0.8rem;">Leave both empty to keep the password that is in config/hash.txt.</p><?php endif; ?>
            <div class="actions">
                <button type="submit" class="btn">Write the files of config/</button>
                <a href="install.php?step=2">Use another database</a>
            </div>
        </form>

    <?php elseif ($step === 3): ?>
        <h2>Site &amp; Admin Settings</h2>
        <form method="post" action="install.php?step=3">
            <h3 style="color:#4a9eff;margin-bottom:0.5rem;font-size:0.95rem;">Admin Account</h3>
            <div class="form-group">
                <label for="admin_user">Admin Username</label>
                <input type="text" name="admin_user" id="admin_user" value="<?= htmlspecialchars($_POST['admin_user'] ?? 'admin') ?>" minlength="3" maxlength="32" pattern="[A-Za-z0-9_.\-]{3,32}" required>
            </div>
            <div class="two-col">
                <div class="form-group">
                    <label for="admin_pass">Password</label>
                    <span class="pw-field"><input type="password" name="admin_pass" id="admin_pass" minlength="10" required><?= passwordEye() ?></span>
                </div>
                <div class="form-group">
                    <label for="admin_pass2">Confirm Password</label>
                    <span class="pw-field"><input type="password" name="admin_pass2" id="admin_pass2" minlength="10" required><?= passwordEye() ?></span>
                    <?= passwordMatch('admin_pass', 'admin_pass2') ?>
                </div>
            </div>
            <?= passwordChecklist([], 'admin_pass', ['panel' => true, 'fields' => ['admin_user']]) ?>

            <hr>
            <h3 style="color:#4a9eff;margin-bottom:0.5rem;font-size:0.95rem;">Site Configuration</h3>
            <div class="form-group">
                <label for="site_name">Site Name</label>
                <input id="site_name" type="text" name="site_name" value="<?= htmlspecialchars($_POST['site_name'] ?? 'My Tracker') ?>" required>
            </div>
            <div class="two-col">
                <div class="form-group">
                    <label for="site_url">Site URL <small>(no trailing slash)</small></label>
                    <input id="site_url" type="url" name="site_url" value="<?= htmlspecialchars($_POST['site_url'] ?? '') ?>" placeholder="https://tracker.example.com" required>
                </div>
                <div class="form-group">
                    <label for="site_email">Contact Email</label>
                    <input id="site_email" type="email" name="site_email" value="<?= htmlspecialchars($_POST['site_email'] ?? '') ?>" placeholder="tracker@example.com" required>
                </div>
            </div>
            <div class="form-group">
                <label for="mail_from_email">Sender (From) Email <small>(optional — mails are sent FROM this address, replies go to the contact email; must be on the Site URL domain or its parent, e.g. noreply@example.com)</small></label>
                <input id="mail_from_email" type="email" name="mail_from_email" value="<?= htmlspecialchars($_POST['mail_from_email'] ?? '') ?>" placeholder="noreply@example.com">
            </div>

            <hr>
            <h3 style="color:#4a9eff;margin-bottom:0.5rem;font-size:0.95rem;">Tracker Announce URLs</h3>
            <div class="two-col">
                <div class="form-group">
                    <label for="announce_url_https">Announce URL (HTTP/S)</label>
                    <input id="announce_url_https" type="text" name="announce_url_https" value="<?= htmlspecialchars($_POST['announce_url_https'] ?? '') ?>" placeholder="https://tracker.example.com:6969/announce">
                </div>
                <div class="form-group">
                    <label for="announce_url">Announce URL (UDP)</label>
                    <input id="announce_url" type="text" name="announce_url" value="<?= htmlspecialchars($_POST['announce_url'] ?? '') ?>" placeholder="udp://tracker.example.com:6969/announce">
                </div>
            </div>

            <hr>
            <?php $cpSel = $_POST['captcha_provider'] ?? 'recaptcha'; ?>
            <h3 style="color:#4a9eff;margin-bottom:0.5rem;font-size:0.95rem;">CAPTCHA <small style="color:#9aa0a6;">(optional &mdash; switched on only when both keys are given)</small></h3>
            <div class="form-group">
                <label for="captcha_provider">Provider</label>
                <select id="captcha_provider" name="captcha_provider">
                    <option value="recaptcha" <?= $cpSel === 'recaptcha' ? 'selected' : '' ?>>Google reCAPTCHA v2 (checkbox)</option>
                    <option value="recaptcha_v3" <?= $cpSel === 'recaptcha_v3' ? 'selected' : '' ?>>Google reCAPTCHA v3 (invisible, score)</option>
                    <option value="turnstile" <?= $cpSel === 'turnstile' ? 'selected' : '' ?>>Cloudflare Turnstile</option>
                    <option value="hcaptcha" <?= $cpSel === 'hcaptcha' ? 'selected' : '' ?>>hCaptcha</option>
                </select>
            </div>
            <div class="two-col">
                <div class="form-group">
                    <label for="captcha_site_key">Site Key</label>
                    <input id="captcha_site_key" type="text" name="captcha_site_key" value="<?= htmlspecialchars($_POST['captcha_site_key'] ?? '') ?>">
                </div>
                <div class="form-group">
                    <label for="captcha_secret">Secret Key</label>
                    <span class="pw-field"><input id="captcha_secret" type="password" name="captcha_secret" value="<?= htmlspecialchars($_POST['captcha_secret'] ?? '') ?>" autocomplete="off"><?= passwordEye() ?></span>
                </div>
            </div>
            <p style="color:#9aa0a6;font-size:0.8rem;margin:-0.4rem 0 0;">Leave both keys empty to keep the CAPTCHA off and set it up later; with both given it is on and guards the abuse-report form (the other forms' switches are in Admin &rarr; Settings &rarr; CAPTCHA). The keys of the other providers can be added there too. If your site sits behind a strict Content-Security-Policy of your own, remember to allow the provider's script host.</p>

            <hr>
            <h3 style="color:#4a9eff;margin-bottom:0.5rem;font-size:0.95rem;">Blacklist File <small style="color:#9aa0a6;">(newline-separated hash list)</small></h3>
            <div class="form-group">
                <label for="blacklist_path">Blacklist File Path</label>
                <div style="display:flex;gap:0.5rem;">
                    <input type="text" name="blacklist_path" id="blacklist_path" value="<?= htmlspecialchars($_POST['blacklist_path'] ?? '/home/tracker/accesslist/blacklist') ?>" style="flex:1;">
                    <button type="button" class="btn" style="background:#333;color:#4a9eff;padding:0.5rem 1rem;font-size:0.8rem;white-space:nowrap;" onclick="testBlacklist()">Test</button>
                </div>
                <div id="bl-result" style="margin-top:0.4rem;font-size:0.8rem;"></div>
            </div>

            <button type="submit" class="btn">Complete Installation</button>
        </form>

    <?php elseif ($step === 4): ?>
        <h2>Installation Complete!</h2>
        <div class="success">Your tracker has been configured successfully.</div>
        <div class="info" style="margin-top:1rem;">
            <strong>Important:</strong> Delete the installer file from your server for security!
        </div>
        <?php if ($left): ?>
        <div class="error">PHP may not delete this file here. Do it on the server: <code>sudo rm <?= htmlspecialchars(__FILE__) ?></code></div>
        <?php endif; ?>
        <div style="margin:1.25rem 0;display:flex;flex-wrap:wrap;gap:0.75rem;align-items:center;">
            <a href="./" class="btn">Open Tracker</a>
            <a href="./?action=admin" style="color:#aaa;">Go to Admin Panel</a>
        </div>
        <hr>
        <form method="post" action="install.php?step=4&cleanup=1" style="margin-top:1rem;" id="cleanup-form">
            <p style="color:#ff9800;font-size:0.85rem;margin-bottom:0.75rem;"><strong><i class="bi bi-exclamation-triangle" aria-hidden="true"></i> Security Cleanup</strong> — This will permanently delete the installer file so it cannot be accessed by anyone.</p>
            <button type="submit" class="btn" style="background:#f44336;color:#fff;" onclick="return confirm('Are you sure? This will permanently delete the install file.')">
                <i class="bi bi-trash" aria-hidden="true"></i> Delete install.php
            </button>
        </form>
    <?php endif; ?>
</div>
<script src="assets/js/passwords.js<?= assetVer('assets/js/passwords.js') ?>"></script>
<script>
async function testBlacklist() {
    const el = document.getElementById('bl-result');
    const path = document.getElementById('blacklist_path');
    if (!path) return;
    el.innerHTML = '<span style="color:#4a9eff;">Testing...</span>';
    try {
        const form = new FormData();
        form.append('path', path.value);
        const res = await fetch('install.php?test_blacklist=1', { method: 'POST', body: form });
        const json = await res.json();
        if (json.ok) {
            el.innerHTML = '<span style="color:#4caf50;"><i class="bi bi-check-lg" aria-hidden="true"></i> ' + json.msg + '</span>' +
                (json.user ? '<br><small style="color:#a0a0b0;">PHP user: ' + json.user + '</small>' : '');
        } else {
            el.innerHTML = '<span style="color:#f44336;"><i class="bi bi-x-lg" aria-hidden="true"></i> ' + json.msg + '</span>' +
                (json.hint ? '<br><small style="color:#ff9800;">' + json.hint + '</small>' : '') +
                (json.user ? '<br><small style="color:#a0a0b0;">PHP user: ' + json.user + '</small>' : '');
        }
    } catch {
        el.innerHTML = '<span style="color:#f44336;">Network error</span>';
    }
}
</script>
</body>
</html>
