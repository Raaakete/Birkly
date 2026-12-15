<?php
error_reporting(E_ALL & ~E_NOTICE & ~E_WARNING);
ini_set('display_errors', 0);
ini_set('log_errors', 1);
ini_set('error_log', __DIR__ . '/../logs/php_errors.log');
// auth.php: Session authentication and permission helpers for Birkly

require_once 'storage.php';
require_once 'session.php';
// Load ai_helpers for getPermissionsForRole if available
if (file_exists(__DIR__ . '/ai_helpers.php')) {
    require_once __DIR__ . '/ai_helpers.php';
}

function get_security_settings() {
    static $settings = null;
    if ($settings !== null) {
        return $settings;
    }

    $settingsStorage = new Storage(__DIR__ . '/../settings');
    $file = $settingsStorage->read('security.json') ?? [];

    $settings = array_merge([
        'session_timeout' => 3600,
        'password_min_length' => 8,
        'require_strong_password' => true,
        'max_login_attempts' => 5,
        'lockout_time' => 900,
        'enable_csrf' => true,
    ], $file);

    return $settings;
}

function getSessionTimeout() {
    $security = get_security_settings();
    return (int) ($security['session_timeout'] ?? 3600);
}

/**
 * End the session when the account's session_version no longer matches
 * (password reset / password change on another device).
 */
function birkly_enforce_session_version(): bool
{
    if (!isset($_SESSION['user']) || !is_array($_SESSION['user'])) {
        return false;
    }

    if (!function_exists('birkly_load_user_account_for_session')) {
        require_once __DIR__ . '/../core/birkly_users.php';
    }

    $account = birkly_load_user_account_for_session($_SESSION['user']);
    if ($account === null) {
        // Ephemeral sessions (tests / non-file actors) have nothing to compare.
        // Real password resets bump session_version on the account file.
        return true;
    }

    $expected = function_exists('birkly_user_session_version')
        ? birkly_user_session_version($account)
        : (int) ($account['session_version'] ?? 0);
    $have = (int) ($_SESSION['session_version'] ?? 0);

    return $have === $expected;
}

function requireAuth($permission = null) {
    // Core CMS API auth is for the admin panel, not public site users.
    haru_secure_session_start();
    if (!isset($_SESSION['user'])) {
        http_response_code(401);
        echo json_encode(['status' => 'error', 'message' => 'Unauthorized']);
        exit;
    }
    // Session timeout check
    $timeout = getSessionTimeout();
    $now = time();
    if (isset($_SESSION['last_activity']) && ($now - $_SESSION['last_activity']) > $timeout) {
        session_unset();
        session_destroy();
        http_response_code(401);
        echo json_encode(['status' => 'error', 'message' => 'Session expired']);
        exit;
    }
    if (!birkly_enforce_session_version()) {
        session_unset();
        session_destroy();
        http_response_code(401);
        echo json_encode(['status' => 'error', 'message' => 'Session expired']);
        exit;
    }
    $_SESSION['last_activity'] = $now;
    // Permission check
    if ($permission && !checkPermission($_SESSION['user'], $permission)) {
        http_response_code(403);
        echo json_encode(['status' => 'error', 'message' => 'Forbidden']);
        exit;
    }
}

require_once dirname(__DIR__) . '/core/entry_permissions.php';

function permissionGranted(array $permissions, string $permission): bool
{
    return birkly_permission_granted($permissions, $permission);
}

function checkPermission($user, $permission)
{
    return birkly_check_permission(is_array($user) ? $user : [], $permission);
}