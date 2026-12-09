<?php
/**
 * Public build stamp for deploy verification (no auth).
 */
header('Content-Type: application/json');
header('Cache-Control: no-store');

require_once __DIR__ . '/session.php';
require_once __DIR__ . '/auth.php';
haru_secure_session_start();
$loggedIn = isset($_SESSION['user']);

$versionFile = __DIR__ . '/../VERSION';
$version = is_file($versionFile) ? trim((string) file_get_contents($versionFile)) : 'unknown';

$payload = [
    'status' => 'ok',
    'version' => $version,
    'helpers' => is_file(__DIR__ . '/admin_content_helpers.php'),
];
if ($loggedIn) {
    $payload['php'] = PHP_VERSION;
}

echo json_encode($payload, JSON_UNESCAPED_SLASHES);