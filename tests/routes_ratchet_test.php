<?php
require_once __DIR__ . '/_lib.php';
$root = dirname(__DIR__);

const PRE_AUTH = ['admin/login', 'admin/login_2fa'];

$routes = [];
foreach (API_ENDPOINTS as $k => $at) $routes[$k] = apiFile($k);
$missing = array_keys(array_filter($routes, fn($f) => !is_file($root . '/' . $f)));
check('every address has its file', count($routes) > 150 && $missing === [], implode(', ', $missing));
$files = array_map(fn($f) => str_replace([$root . '/', '\\'], ['', '/'], $f), array_merge(glob($root . '/api/*.php') ?: [], glob($root . '/api/*/*.php') ?: []));
$nowhere = array_values(array_diff($files, $routes));
check('… and every file of api/ an address', $nowhere === [], implode(', ', $nowhere));
$words = ['method' => ['GET', 'POST'], 'quiet' => [true], 'log_refusals' => [true], 'keeps_session' => [true], 'frees_session' => [true]];
$odd = [];
foreach (API_ENDPOINTS as $k => $at) foreach ($at as $word => $value) {
    if (!in_array($word, ['right', 'log'], true) && !in_array($value, $words[$word] ?? [], true)) $odd[] = "$k: $word";
}
check('the table says nothing that nobody reads', $odd === [], implode(', ', $odd));
$rights = userPermissionList();
$undecided = [];
foreach (API_ENDPOINTS as $k => $at) {
    if (str_starts_with($k, 'admin/') && !in_array($k, PRE_AUTH, true) && ($at['right'] ?? '') !== 'owner' && !isset($rights[$at['right'] ?? ''])) $undecided[] = $k;
}
$open = [];
foreach ($routes as $k => $f) {
    $body = (string)file_get_contents($root . '/' . $f);
    if (!isset(API_ENDPOINTS[$k]['method']) && preg_match('/readJsonBody\(|requireCsrf\(|readRawBody\(/', $body) && !preg_match('/REQUEST_METHOD|requirePost\(/', $body)) $open[] = $k;
}
check('every address that takes something says how, in the table or in its file', $open === [], implode(', ', $open));
check('every address of the panel says whose it is: a right of a group, or the owner\'s', $undecided === [], implode(', ', $undecided));

$site = testSite();
$probe = @file_get_contents($site . '?action=tos', false, stream_context_create(['http' => ['ignore_errors' => true, 'timeout' => 10]]));
if ($probe === false || !function_exists('curl_init')) {
    skip('the refusals over HTTP', 'the local site does not answer at ' . $site);
} else {
    $call = function (string $endpoint, string $method = 'GET', ?array $json = null, array $headers = []) use ($site): array {
        $c = curl_init($site . 'api.php?endpoint=' . $endpoint);
        curl_setopt_array($c, [CURLOPT_RETURNTRANSFER => true, CURLOPT_TIMEOUT => 30, CURLOPT_FOLLOWLOCATION => false]);
        if ($method === 'POST') {
            curl_setopt($c, CURLOPT_POST, true);
            curl_setopt($c, CURLOPT_POSTFIELDS, json_encode($json ?? []));
            $headers[] = 'Content-Type: application/json';
        }
        if ($headers) curl_setopt($c, CURLOPT_HTTPHEADER, $headers);
        $body = (string)curl_exec($c);
        $code = (int)curl_getinfo($c, CURLINFO_RESPONSE_CODE);
        return ['code' => $code, 'json' => json_decode($body, true), 'body' => substr($body, 0, 200)];
    };
    $r = $call('admin/fetch_users');
    check('a panel route without a session: 401 (the router asks before the endpoint\'s file is read)', $r['code'] === 401, $r['code'] . ' ' . $r['body']);
    $r = $call('admin/save_settings', 'POST', ['site_name' => 'x']);
    check('… a panel write without one too: 401, nothing saved', $r['code'] === 401, $r['code'] . ' ' . $r['body']);
    $r = $call('v1/whitelist/ping');
    check('a partner route without a key: refused (401 without a key, or 503 while the API is off) — never 200',
          in_array($r['code'], [401, 403, 503], true), $r['code'] . ' ' . $r['body']);
    $r = $call('user_register', 'POST', ['username' => 'nobody_here', 'password' => 'x']);
    check('a public form without its CSRF token: 403', $r['code'] === 403, $r['code'] . ' ' . $r['body']);
    $r = $call('user_login');
    check('a form asked for as if it were a page: 405', $r['code'] === 405, $r['code'] . ' ' . $r['body']);
    $r = $call('user_votes', 'POST');
    check('… and a list that is only read does not take one', $r['code'] === 405, $r['code'] . ' ' . $r['body']);
    $r = $call('no_such_route_' . bin2hex(random_bytes(3)));
    check('an unknown name: 404 "Unknown endpoint"', $r['code'] === 404 && ($r['json']['error'] ?? '') === 'Unknown endpoint', $r['code'] . ' ' . $r['body']);
}

finish();
