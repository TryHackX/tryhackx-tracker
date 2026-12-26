<?php
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
require_once __DIR__ . '/_lib.php';
$ask = json_decode((string)file_get_contents($argv[1]), true);
unlink($argv[1]);
chdir(dirname(__DIR__));
[$_GET, $_POST] = [$ask['get'], $ask['body']];
$_SERVER = $ask['server'] + ['REQUEST_METHOD' => $ask['method'], 'REMOTE_ADDR' => $ask['ip'], 'HTTP_HOST' => 'tracker.example.org'] + $_SERVER;
register_shutdown_function(static function (): void {
    $last = error_get_last();
    $died = $last && $last['type'] & (E_ERROR | E_CORE_ERROR | E_COMPILE_ERROR | E_USER_ERROR | E_RECOVERABLE_ERROR);
    $session = $_SESSION ?? [];
    if (session_status() === PHP_SESSION_ACTIVE) session_destroy();
    echo "\n@@", json_encode(['code' => $died ? 500 : (http_response_code() ?: 200), 'fatal' => $died ? $last['message'] : null, 'session' => $session], JSON_INVALID_UTF8_SUBSTITUTE);
});
require_once 'includes/bootstrap.php';
siteLoad();
$db = getDb();
$cfg = $ask['cfg'] + getSettings($db);
session_id('test' . bin2hex(random_bytes(12)));
session_start();
$_SESSION = $ask['session'];
langInit($cfg, $ask['lang']);
$endpoint = $__audit_endpoint = $ask['endpoint'];
if ($ask['page'] !== '') {
    [$baseUrl, $csrfToken, $action] = ['/', (string)$_SESSION['csrf_token'], (string)($_GET['action'] ?? '')];
    require $ask['page'];
    exit;
}
apiCheckMethod($endpoint);
require apiFile($endpoint);
