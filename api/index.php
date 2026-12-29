<?php
declare(strict_types=1);

/**
 * Public API entry point for Apache/XAMPP.
 *
 * The real front controller lives OUTSIDE the web root (backend/ is never served directly).
 * By default the backend is found at ../../../campushub/backend relative to this file (XAMPP layout:
 * C:/xampp/htdocs/campushub/api -> C:/xampp/campushub/backend). Override with SetEnv CAMPUSHUB_BACKEND.
 * The request path is not changed: the router reads REQUEST_URI, so /api/... routes still match.
 */
// Default: the standard XAMPP layout, C:/xampp/htdocs/campushub/api -> C:/xampp/campushub/backend.
// Override with SetEnv CAMPUSHUB_BACKEND in the virtual host if the backend lives elsewhere.
$__cb = $_SERVER['CAMPUSHUB_BACKEND'] ?? getenv('CAMPUSHUB_BACKEND') ?: (is_file(dirname(__DIR__) . '/backend/api/index.php') ? dirname(__DIR__) . '/backend' : dirname(__DIR__, 3) . '/campushub/backend');
define('CAMPUSHUB_BACKEND', rtrim(str_replace('\\', '/', $__cb), '/'));

if (!is_file(CAMPUSHUB_BACKEND . '/api/index.php')) {
    http_response_code(500);
    header('Content-Type: application/json; charset=utf-8');
    echo '{"error":{"code":"CONFIG","message":"CAMPUSHUB_BACKEND in api/index.php is not set correctly."}}';
    exit;
}
require CAMPUSHUB_BACKEND . '/api/index.php';
