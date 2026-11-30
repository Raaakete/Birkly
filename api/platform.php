<?php
/**
 * Platform / Ops telemetry settings (manage_settings).
 */

declare(strict_types=1);

error_reporting(E_ALL & ~E_NOTICE & ~E_WARNING);
ini_set('display_errors', '0');

if (!headers_sent() && !isset($GLOBALS['__HARU_INTERNAL_CALL'])) {
    header('Content-Type: application/json');
}

require_once __DIR__ . '/auth.php';
require_once __DIR__ . '/../core/csrf.php';
require_once __DIR__ . '/../core/platform.php';
require_once __DIR__ . '/../core/platform_ops.php';

requireAuth('manage_settings');

$rawInput = file_get_contents('php://input');
$input = [];
if ($rawInput !== '') {
    $decoded = json_decode($rawInput, true);
    if (json_last_error() === JSON_ERROR_NONE && is_array($decoded)) {
        $input = $decoded;
    }
}

$action = $_GET['action'] ?? $input['action'] ?? '';

if ($action === 'get') {
    echo json_encode([
        'status' => 'ok',
        'data' => [
            'ops_telemetry_enabled' => birkly_ops_telemetry_enabled(),
            'installation_id' => birkly_ops_registration_install_id(),
            'release_channel' => birkly_ops_release_channel(),
        ],
    ]);
    exit;
}

if ($action === 'save_telemetry') {
    $csrf = $input['_csrf'] ?? $_POST['_csrf'] ?? '';
    if (!validate_csrf_token($csrf)) {
        echo json_encode(['status' => 'error', 'message' => 'Invalid CSRF token']);
        exit;
    }
    $enabled = !empty($input['ops_telemetry_enabled']);
    birkly_platform_persist_config(['ops_telemetry_enabled' => $enabled]);
    echo json_encode([
        'status' => 'ok',
        'message' => $enabled ? 'Ops telemetry on' : 'Ops telemetry off',
        'data' => [
            'ops_telemetry_enabled' => birkly_ops_telemetry_enabled(),
            'installation_id' => birkly_ops_registration_install_id(),
        ],
    ]);
    exit;
}

echo json_encode(['status' => 'error', 'message' => 'Unknown action']);