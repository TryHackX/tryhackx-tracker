<?php
require_once __DIR__ . '/lang.php';
require_once __DIR__ . '/csp.php';

function failureKind(\Throwable $e): array {
    for ($why = $e; $why !== null; $why = $why->getPrevious()) {
        $code = $why instanceof PDOException ? (int)($why->errorInfo[1] ?? 0) : 0;
        if (in_array($code, [1205, 1213, 1969], true)) return [503, 10];
        if (in_array($code, [1040, 1053, 1203, 2002, 2006, 2013], true)) return [503, 60];
    }
    return [500, 0];
}

function failureLine(\Throwable $e): string {
    $root = dirname(__DIR__) . DIRECTORY_SEPARATOR;
    $way = array_map(static fn($f) => str_replace($root, '', (string)($f['file'] ?? '?')) . ':' . ($f['line'] ?? 0), array_slice($e->getTrace(), 0, 6));
    array_unshift($way, str_replace($root, '', $e->getFile()) . ':' . $e->getLine());
    return get_class($e) . ': ' . $e->getMessage() . ' at ' . implode(' < ', $way);
}

function failureGuard(bool $page): void {
    if ($page) ob_start();
    set_exception_handler(static function (\Throwable $e) use ($page): void {
        $ref = bin2hex(random_bytes(3));
        error_log('[tracker] ' . $ref . ' ' . failureLine($e));
        failureAnswer($page, $ref, ...failureKind($e));
    });
    register_shutdown_function(static function () use ($page): void {
        $e = error_get_last();
        if ($e === null || !($e['type'] & (E_ERROR | E_PARSE | E_CORE_ERROR | E_COMPILE_ERROR))) return;
        @ini_set('memory_limit', (string)(memory_get_usage(true) + 64 * 1048576));
        $ref = bin2hex(random_bytes(3));
        error_log('[tracker] ' . $ref . ' the request ended in ' . $e['file'] . ':' . $e['line']);
        failureAnswer($page, $ref, 500, 0);
    });
}

function failureAnswer(bool $page, string $ref, int $code, int $wait): void {
    static $answered = false;
    if ($answered) return;
    $answered = true;
    try {
        if (($GLOBALS['db'] ?? null) instanceof PDO && $GLOBALS['db']->inTransaction()) $GLOBALS['db']->rollBack();
    } catch (\Throwable $e) {}
    if ($begun = headers_sent()) {
        if ($page) echo '<p>' . htmlspecialchars(langFor(langCurrent(), 'maintenance.failed', ['ref' => $ref]), ENT_QUOTES, 'UTF-8') . '</p>';
        exit;
    }
    if ($wait > 0) header('Retry-After: ' . $wait);
    if (!$page) {
        $endpoint = is_string($GLOBALS['endpoint'] ?? null) ? $GLOBALS['endpoint'] : '';
        $key = $code === 503 ? 'maintenance.busy' : (str_starts_with($endpoint, 'admin/') ? 'api.common.server_error_panel' : 'api.common.server_error');
        $said = isset($GLOBALS['__lang']['current']) ? __($key, ['ref' => $ref]) : langFor(LANG_FALLBACK, $key, ['ref' => $ref]);
        $answer = str_starts_with($endpoint, 'v1/') ? ['ok' => false, 'error' => 'server_error', 'ref' => $ref]
            : ['success' => false, 'error' => $said, 'code' => 'server_error', 'ref' => $ref];
        if ($wait > 0) $answer['retry_after'] = $wait;
        jsonResponse($answer, $code);
        http_response_code($code);
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode($answer, JSON_UNESCAPED_UNICODE);
        exit;
    }
    while (ob_get_level() > 0 && @ob_end_clean());
    http_response_code($code);
    header('Content-Type: text/html; charset=utf-8');
    header_remove('Content-Security-Policy-Report-Only');
    header('Content-Security-Policy: ' . CSP_MAINTENANCE);
    $notice = $code === 503 ? 'busy' : 'failed';
    include __DIR__ . '/../templates/maintenance.php';
    exit;
}
