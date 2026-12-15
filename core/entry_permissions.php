<?php
/**
 * Role permission checks for core entry save (no session / HTTP).
 */
declare(strict_types=1);

require_once __DIR__ . '/plugin_role_permissions.php';

function birkly_permission_granted(array $permissions, string $permission): bool
{
    if (in_array('*', $permissions, true) || in_array($permission, $permissions, true)) {
        return true;
    }

    $impliedBy = [
        'read_media' => ['manage_media'],
        'read_private_files' => ['manage_private_files'],
        'read_settings' => ['manage_settings'],
        'list_users' => ['manage_users'],
    ];

    foreach ($impliedBy[$permission] ?? [] as $parent) {
        if (in_array($parent, $permissions, true)) {
            return true;
        }
    }

    return false;
}

/**
 * @param array<string, mixed> $user
 */
function birkly_check_permission(array $user, string $permission): bool
{
    if (!isset($user['role'])) {
        return false;
    }

    if (birkly_is_plugin_role_permission($permission)) {
        return birkly_check_plugin_role_permission($user, $permission);
    }

    if (isset($user['permissions']) && is_array($user['permissions'])) {
        if (birkly_permission_granted($user['permissions'], $permission)) {
            return true;
        }
    }

    if (function_exists('getPermissionsForRole')) {
        $userPermissions = getPermissionsForRole($user['role']);
    } else {
        $roles = [
            'admin' => ['*'],
            'editor' => ['manage_content', 'manage_media', 'manage_plugins', 'read', 'write', 'delete', 'upload', 'read_media'],
            'author' => ['manage_content', 'manage_media', 'read', 'write', 'upload', 'read_media'],
            'viewer' => ['read', 'read_media'],
        ];
        $userPermissions = $roles[$user['role']] ?? [];
    }

    return birkly_permission_granted($userPermissions, $permission);
}