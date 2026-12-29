<?php
require_once __DIR__ . '/failure.php';

const SITE_PARTS = ['settings', 'functions', 'schema', 'jobs', 'whitelist', 'richtext', 'content', 'reputation', 'wlmaint', 'wlprobe', 'schedule', 'stats_timeline', 'index', 'auth', 'twofa',
    'mail', 'bulkmail', 'digest', 'users', 'user2fa', 'favourites', 'sounds', 'shout', 'usermedia', 'images', 'facts', 'tags', 'wlrequests', 'thumbs', 'profilebio', 'profilevotes', 'profiledescs',
    'profileimages', 'comments', 'reports', 'queues', 'antispam', 'lists', 'who', 'people', 'api_auth', 'authbridge', 'audit', 'panelrights', 'pagescripts', 'federation', 'pagecontent',
    'homelayout', 'netlimit', 'trackerping', 'iplist', 'backup', 'opentracker', 'sysctl', 'dbmem', 'livesync', 'cluster', 'tuner'];

function siteInstalled(): bool { return is_file(dirname(__DIR__) . '/config/installed.lock'); }

function siteLoad(): void {
    foreach (['app', 'database'] as $f) require_once dirname(__DIR__) . '/config/' . $f . '.php';
    foreach (SITE_PARTS as $f) require_once __DIR__ . '/' . $f . '.php';
}

/** @return array{PDO, array<string, string>} */
function siteStart(callable $closed): array {
    siteLoad();
    $gate = backupGate();
    try {
        $db = $gate === null ? getDb() : null;
    } catch (PDOException $e) {
        error_log('[tracker] database unavailable: ' . $e->getMessage());
        $db = null;
    }
    if ($db === null) {
        $restoring = $gate === null ? null : backupGateProgress($gate);
        http_response_code(503);
        header('Retry-After: ' . ($restoring === null ? 60 : 15));
        $closed($restoring);
        exit;
    }
    $GLOBALS['db'] = $db;
    if (PHP_SAPI !== 'cli') {
        try { $db->exec('SET SESSION max_statement_time = 20'); } catch (\Throwable $e) {}
    }
    $GLOBALS['cfg'] = getSettings($db);
    ensureSchema($db, $GLOBALS['cfg']);
    return [$db, $GLOBALS['cfg']];
}
