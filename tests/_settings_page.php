<?php
if (PHP_SAPI !== 'cli') { http_response_code(404); exit; }
chdir(dirname(__DIR__));
$_SERVER = ['REQUEST_METHOD' => 'GET', 'HTTP_HOST' => 'localhost', 'REMOTE_ADDR' => '127.0.0.1', 'SCRIPT_NAME' => '/index.php', 'REQUEST_URI' => '/?action=settings'] + $_SERVER;
$_GET['action'] = 'settings';
require_once 'includes/bootstrap.php';
siteLoad();
$db = getDb();
$cfg = (array)json_decode((string)base64_decode($argv[1] ?? ''), true) + getSettings($db);
$action = 'settings';
$baseUrl = '/';
$csrfToken = '';
ob_start();
include 'templates/admin/settings.php';
echo ob_get_clean();
