<?php
/**
 * Read-only setup environment probe (no auth).
 * Used by 0_START-HERE.html to verify PHP and writable directories.
 *
 * ?light=1 — skip mkdir/writable checks (fast poll while waiting for the server).
 */

header('Content-Type: application/json');
header('Cache-Control: no-store');

require_once __DIR__ . '/../core/birkly_paths.php';
require_once __DIR__ . '/../core/php_runtime_requirements.php';
require_once __DIR__ . '/../core/api_setup_gate.php';

if (birkly_api_has_admin_users()) {
    http_response_code(403);
    echo json_encode(['status' => 'error', 'message' => 'Forbidden']);
    exit;
}

$root = birkly_project_root();
$light = isset($_GET['light']) && (string) $_GET['light'] !== '0' && (string) $_GET['light'] !== '';
$writable = $light ? [] : birkly_ensure_runtime_dirs($root);

$loaded = birkly_php_extension_status();
$extensionsOk = birkly_php_missing_extensions() === [];

$langFile = $root . '/lang/en.json';

echo json_encode([
    'status' => 'ok',
    'data' => [
        'php_version' => PHP_VERSION,
        'php_ok' => version_compare(PHP_VERSION, '8.0.0', '>='),
        'sapi' => PHP_SAPI,
        'extensions' => $loaded,
        'extensions_ok' => $extensionsOk,
        'ca_bundle' => birkly_php_ca_bundle_path() !== null,
        'writable_dirs' => $writable,
        'light' => $light,
        'has_lang_en' => is_file($langFile),
        'has_server_router' => is_file($root . '/server-router.php'),
        'has_start_server' => is_file($root . '/start-server.sh') || is_file($root . '/start-server.ps1'),
        'has_check_php' => is_file($root . '/check-php.sh') || is_file($root . '/check-php.ps1'),
        'has_admin' => is_dir($root . '/admin'),
        'timestamp' => date('c'),
    ],
], JSON_PRETTY_PRINT);
