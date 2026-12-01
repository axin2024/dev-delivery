<?php
declare(strict_types=1);

use DevDelivery\Http;

require dirname(__DIR__) . '/src/bootstrap.php';

$path = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH);
$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
if (PHP_SAPI === 'cli-server' && in_array($path, ['/workspace.js', '/testing.js', '/release.js', '/release-trains.js', '/deployments.js', '/signoffs.js', '/operations.js', '/incidents.js', '/status.js', '/workspace.css'], true)) {
    return false;
}
header('X-Content-Type-Options: nosniff');
header('Referrer-Policy: no-referrer');
header("Content-Security-Policy: default-src 'self'; object-src 'none'; base-uri 'none'; frame-ancestors 'none'; form-action 'self'");
if ($method === 'GET' && is_string($path) && preg_match('~^/status/[0-9a-f]{32}$~D',$path)) {
    header('Content-Type: text/html; charset=utf-8');
    header('Cache-Control: no-store');
    readfile(dirname(__DIR__) . '/resources/status.html');
    exit;
}
if ($method === 'GET' && $path === '/') {
    header('Content-Type: text/html; charset=utf-8');
    header('Cache-Control: no-store');
    readfile(dirname(__DIR__) . '/resources/workspace.html');
    exit;
}
if (is_string($path) && ($path === '/healthz' || str_starts_with($path, '/api/') || preg_match('~^/release-trains/[1-9][0-9]*/waves/[1-9][0-9]*/advance$~D',$path))) {
    (new Http())->handle($method, $path);
    exit;
}
http_response_code(404);
header('Content-Type: text/plain; charset=utf-8');
echo "Not found\n";
