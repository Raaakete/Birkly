<?php
require_once __DIR__ . '/../core/admin.php';
require_once __DIR__ . '/../core/csrf.php';
require_once __DIR__ . '/../core/roles.php';
require_once __DIR__ . '/../core/plugin_role_permissions.php';
require_once __DIR__ . '/../core/plugin_role_permissions_legacy.php';
require_once __DIR__ . '/../core/rights_cap_hooks.php';
require_once __DIR__ . '/auth.php';
require_once __DIR__ . '/storage.php';
require_once __DIR__ . '/log.php';

// Only set headers if this file is being called directly (not included)
// When included via admin/index.php, headers are already sent, so skip
if (!headers_sent() && !isset($GLOBALS['__HARU_INTERNAL_CALL'])) {
    header('Content-Type: application/json');
}

$action = $_REQUEST['action'] ?? '';
$storage = new Storage(__DIR__ . '/../');
$rolesFile = 'settings/roles.json';

function requireAuthRole($perm) {
    requireAuth($perm);
}

if ($action === 'list_roles') {
    requireAuthRole('manage_users');
    $roles = birkly_ensure_default_roles();
    echo json_encode(['status' => 'ok', 'roles' => $roles]);
    exit;
}

if ($action === 'list_role_plugins') {
    requireAuthRole('manage_users');
    if (!function_exists('get_all_plugins')) {
        require_once __DIR__ . '/../core/plugins.php';
    }
    $plugins = [];
    foreach (get_all_plugins() as $id => $plugin) {
        if (empty($plugin['active'])) {
            continue;
        }
        $plugins[] = [
            'id' => (string) $id,
            'name' => (string) ($plugin['name'] ?? $id),
        ];
    }
    echo json_encode(['status' => 'ok', 'plugins' => $plugins]);
    exit;
}

if ($action === 'list_role_plugin_permissions') {
    requireAuthRole('manage_users');
    if (!function_exists('get_all_plugins')) {
        require_once __DIR__ . '/../core/plugins.php';
    }
    $catalog = birkly_active_plugins_role_permissions_catalog();
    echo json_encode(['status' => 'ok', 'plugins' => $catalog]);
    exit;
}

if ($action === 'get_role') {
    requireAuthRole('manage_users');
    $id = $_REQUEST['id'] ?? '';
    $roles = $storage->read($rolesFile) ?: [];
    foreach ($roles as $role) {
        if ($role['id'] === $id) {
            echo json_encode(['status' => 'ok', 'role' => $role]);
            exit;
        }
    }
    echo json_encode(['status' => 'error', 'message' => 'Role not found']);
    exit;
}

if ($action === 'create_role') {
    requireAuthRole('manage_users');
    $input = json_decode(file_get_contents('php://input'), true);
    $csrf = $input['_csrf'] ?? '';
    if (!validate_csrf_token($csrf)) {
        echo json_encode(['status' => 'error', 'message' => 'Invalid CSRF token']);
        exit;
    }
    $roles = $storage->read($rolesFile) ?: [];
    $role = is_array($input['role'] ?? null) ? $input['role'] : [];
    $role = birkly_sanitize_role_for_save($role, null);
    $roles[] = $role;
    $storage->write($rolesFile, $roles);
    $roleId = (string) ($input['role']['id'] ?? '');
    log_security_event('role_created', [
        'role_id' => $roleId,
        'user' => $_SESSION['user']['email'] ?? 'unknown',
    ]);
    echo json_encode(['status' => 'ok']);
    exit;
}

if ($action === 'update_role') {
    requireAuthRole('manage_users');
    $input = json_decode(file_get_contents('php://input'), true);
    $csrf = $input['_csrf'] ?? '';
    if (!validate_csrf_token($csrf)) {
        echo json_encode(['status' => 'error', 'message' => 'Invalid CSRF token']);
        exit;
    }
    $roles = $storage->read($rolesFile) ?: [];
    $incoming = is_array($input['role'] ?? null) ? $input['role'] : [];
    $roleId = (string) ($incoming['id'] ?? '');
    $existingRole = null;
    foreach ($roles as $role) {
        if (($role['id'] ?? '') === $roleId) {
            $existingRole = $role;
            break;
        }
    }
    $incoming = birkly_sanitize_role_for_save($incoming, is_array($existingRole) ? $existingRole : null);
    foreach ($roles as &$role) {
        if ($role['id'] === $roleId) {
            $role = $incoming;
            break;
        }
    }
    unset($role);
    $roleContext = birkly_rights_cap_context_admin();
    if ($storage->write($rolesFile, $roles)) {
        birkly_rights_cap_after_role_saved(
            $roleId,
            is_array($existingRole) ? $existingRole : null,
            $incoming,
            $roleContext
        );
    }
    log_security_event('role_updated', [
        'role_id' => (string) ($input['role']['id'] ?? ''),
        'user' => $_SESSION['user']['email'] ?? 'unknown',
    ]);
    echo json_encode(['status' => 'ok']);
    exit;
}

if ($action === 'delete_role') {
    requireAuthRole('manage_users');
    $input = json_decode(file_get_contents('php://input'), true);
    $csrf = $input['_csrf'] ?? '';
    if (!validate_csrf_token($csrf)) {
        echo json_encode(['status' => 'error', 'message' => 'Invalid CSRF token']);
        exit;
    }
    $roles = $storage->read($rolesFile) ?: [];
    $deletedRole = null;
    foreach ($roles as $role) {
        if (($role['id'] ?? '') === ($input['id'] ?? '')) {
            $deletedRole = $role;
            break;
        }
    }
    $roleId = (string) ($input['id'] ?? '');
    $roles = array_filter($roles, function($role) use ($input) {
        return $role['id'] !== $input['id'];
    });
    $roleContext = birkly_rights_cap_context_admin();
    if ($storage->write($rolesFile, array_values($roles))) {
        birkly_rights_cap_after_role_saved($roleId, is_array($deletedRole) ? $deletedRole : null, null, $roleContext);
    }
    log_security_event('role_deleted', [
        'role_id' => (string) ($input['id'] ?? ''),
        'user' => $_SESSION['user']['email'] ?? 'unknown',
    ]);
    echo json_encode(['status' => 'ok']);
    exit;
}

if ($action === 'dismiss_role_permissions_review') {
    requireAuthRole('manage_users');
    $input = json_decode(file_get_contents('php://input'), true);
    $csrf = $input['_csrf'] ?? '';
    if (!validate_csrf_token($csrf)) {
        echo json_encode(['status' => 'error', 'message' => 'Invalid CSRF token']);
        exit;
    }
    if (!birkly_plugin_role_permissions_dismiss_review($_SESSION['user']['email'] ?? null)) {
        echo json_encode(['status' => 'error', 'message' => 'Nothing to dismiss']);
        exit;
    }
    echo json_encode(['status' => 'ok']);
    exit;
}

echo json_encode(['status' => 'error', 'message' => 'Unknown action']); 