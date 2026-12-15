<?php
/**
 * Plugin-declared role permissions (C3-1): manifest role_permissions + role editor + checkPermission().
 *
 * Distinct from settings/plugin_permissions.json (plugin sandbox capabilities).
 */
declare(strict_types=1);

/** @var array<string, list<array{id: string, label: string, description: string, defaults: array<string, bool>}>>|null */
$GLOBALS['birkly_plugin_role_permissions_registry'] = null;

/** @var array<string, list<string>> */
$GLOBALS['birkly_plugin_role_permissions_warnings'] = [];

/** @var array<string, true> */
$GLOBALS['birkly_plugin_role_permissions_log_once'] = [];

/** @var array<string, array{allowed: bool, reason: string}>|null */
$GLOBALS['birkly_plugin_role_permission_check_cache'] = null;

function birkly_builtin_role_ids(): array
{
    return ['admin', 'editor', 'author', 'viewer'];
}

/**
 * Core flat permission ids that must not appear as plugin role permission ids.
 *
 * @return list<string>
 */
function birkly_core_flat_permission_ids(): array
{
    return [
        '*',
        'read',
        'write',
        'delete',
        'upload',
        'read_media',
        'manage_content',
        'manage_media',
        'manage_plugins',
        'manage_settings',
        'manage_users',
        'read_settings',
        'read_private_files',
        'manage_private_files',
        'list_users',
        'create_user',
        'update_user',
        'delete_user',
    ];
}

function birkly_plugin_role_permissions_reset_cache(): void
{
    $GLOBALS['birkly_plugin_role_permissions_registry'] = null;
    $GLOBALS['birkly_plugin_role_permissions_warnings'] = [];
    $GLOBALS['birkly_plugin_role_permission_check_cache'] = null;
}

function birkly_plugin_role_permissions_log_once(string $key, string $message): void
{
    if (!empty($GLOBALS['birkly_plugin_role_permissions_log_once'][$key])) {
        return;
    }
    $GLOBALS['birkly_plugin_role_permissions_log_once'][$key] = true;
    error_log($message);
}

/**
 * @param mixed $raw
 * @return array{entries: list<array{id: string, label: string, description: string, defaults: array<string, bool>}>, warnings: list<string>}
 */
function birkly_validate_plugin_role_permissions_manifest(string $pluginId, $raw): array
{
    $entries = [];
    $warnings = [];
    $seenIds = [];

    if ($raw === null || $raw === []) {
        return ['entries' => [], 'warnings' => []];
    }
    if (!is_array($raw)) {
        $warnings[] = "Invalid role_permissions in plugin {$pluginId} (expected array).";
        return ['entries' => [], 'warnings' => $warnings];
    }

    $pluginId = trim($pluginId);
    $pattern = '/^' . preg_quote($pluginId, '/') . '\.[a-z0-9_]+$/';
    $coreIds = array_flip(birkly_core_flat_permission_ids());
    $builtinRoles = array_flip(birkly_builtin_role_ids());

    foreach ($raw as $index => $entry) {
        if (!is_array($entry)) {
            $warnings[] = "Dropped role_permissions[{$index}] in plugin {$pluginId} (not an object).";
            continue;
        }
        $id = isset($entry['id']) ? trim((string) $entry['id']) : '';
        if ($id === '' || !preg_match($pattern, $id)) {
            $warnings[] = "Dropped invalid role permission id in plugin {$pluginId}.";
            continue;
        }
        $prefix = explode('.', $id, 2)[0];
        if ($prefix !== $pluginId) {
            $warnings[] = "Dropped role permission {$id} (wrong plugin prefix) in {$pluginId}.";
            continue;
        }
        if (isset($coreIds[$id]) || isset($coreIds[explode('.', $id, 2)[1] ?? ''])) {
            $warnings[] = "Dropped reserved role permission id {$id} in plugin {$pluginId}.";
            continue;
        }
        if (isset($seenIds[$id])) {
            $warnings[] = "Dropped duplicate role permission {$id} in plugin {$pluginId}.";
            continue;
        }
        $seenIds[$id] = true;

        $label = isset($entry['label']) ? (string) $entry['label'] : $id;
        $description = isset($entry['description']) ? (string) $entry['description'] : '';
        $defaultsRaw = $entry['defaults'] ?? [];
        if (!is_array($defaultsRaw)) {
            $warnings[] = "Dropped role permission {$id} in plugin {$pluginId} (invalid defaults).";
            continue;
        }
        $defaults = [];
        foreach ($defaultsRaw as $roleKey => $value) {
            $roleKey = (string) $roleKey;
            if (!isset($builtinRoles[$roleKey]) || !is_bool($value)) {
                continue;
            }
            $defaults[$roleKey] = $value;
        }

        $entries[] = [
            'id' => $id,
            'label' => $label,
            'description' => $description,
            'defaults' => $defaults,
        ];
    }

    return ['entries' => $entries, 'warnings' => $warnings];
}

/**
 * @return array<string, list<array{id: string, label: string, description: string, defaults: array<string, bool>}>>
 */
function birkly_plugin_role_permissions_registry(): array
{
    if (is_array($GLOBALS['birkly_plugin_role_permissions_registry'])) {
        return $GLOBALS['birkly_plugin_role_permissions_registry'];
    }

    if (!function_exists('get_all_plugins')) {
        require_once __DIR__ . '/plugins.php';
    }

    $registry = [];
    $allWarnings = [];

    foreach (get_all_plugins() as $pluginId => $plugin) {
        $pluginId = (string) $pluginId;
        $raw = $plugin['role_permissions'] ?? [];
        $validated = birkly_validate_plugin_role_permissions_manifest($pluginId, $raw);
        if ($validated['entries'] !== []) {
            $registry[$pluginId] = $validated['entries'];
        }
        if ($validated['warnings'] !== []) {
            $allWarnings[$pluginId] = $validated['warnings'];
            foreach ($validated['warnings'] as $warning) {
                birkly_plugin_role_permissions_log_once($pluginId . ':' . md5($warning), $warning);
            }
        }
    }

    $GLOBALS['birkly_plugin_role_permissions_registry'] = $registry;
    $GLOBALS['birkly_plugin_role_permissions_warnings'] = $allWarnings;

    return $registry;
}

/**
 * @return list<string>
 */
function birkly_plugin_role_permission_manifest_warning_strings(string $pluginId): array
{
    birkly_plugin_role_permissions_registry();

    return $GLOBALS['birkly_plugin_role_permissions_warnings'][$pluginId] ?? [];
}

/**
 * @return array{id: string, label: string, description: string, defaults: array<string, bool>}|null
 */
function birkly_plugin_role_permission_definition(string $permissionId): ?array
{
    $parts = explode('.', $permissionId, 2);
    if (count($parts) !== 2) {
        return null;
    }
    $pluginId = $parts[0];
    $registry = birkly_plugin_role_permissions_registry();
    foreach ($registry[$pluginId] ?? [] as $entry) {
        if (($entry['id'] ?? '') === $permissionId) {
            return $entry;
        }
    }

    return null;
}

function birkly_is_plugin_role_permission(string $permission): bool
{
    return (bool) preg_match('/^[a-z0-9_]+\.[a-z0-9_]+$/', $permission);
}

function birkly_role_has_full_plugin_access(string $roleId): bool
{
    if ($roleId === 'admin') {
        return true;
    }
    if (function_exists('getPermissionsForRole')) {
        $flat = getPermissionsForRole($roleId);
        if (in_array('*', $flat, true)) {
            return true;
        }
    }

    return false;
}

/**
 * @param array<string, mixed> $user
 */
function birkly_check_plugin_role_permission(array $user, string $permission): bool
{
    if (!birkly_is_plugin_role_permission($permission)) {
        return false;
    }

    $roleId = (string) ($user['role'] ?? '');
    if ($roleId === '') {
        return false;
    }

    $cacheKey = $roleId . "\0" . $permission . "\0" . md5(json_encode($user['permissions'] ?? []));
    if (isset($GLOBALS['birkly_plugin_role_permission_check_cache'][$cacheKey])) {
        return (bool) $GLOBALS['birkly_plugin_role_permission_check_cache'][$cacheKey]['allowed'];
    }

    $allowed = birkly_resolve_plugin_role_permission($user, $roleId, $permission);
    if (!is_array($GLOBALS['birkly_plugin_role_permission_check_cache'])) {
        $GLOBALS['birkly_plugin_role_permission_check_cache'] = [];
    }
    $GLOBALS['birkly_plugin_role_permission_check_cache'][$cacheKey] = ['allowed' => $allowed, 'reason' => ''];

    return $allowed;
}

/**
 * @param array<string, mixed> $user
 */
function birkly_resolve_plugin_role_permission(array $user, string $roleId, string $permission): bool
{
    // Effective role only for plugin caps (AI users may carry broader core permissions).
    if (birkly_role_has_full_plugin_access($roleId)) {
        return true;
    }

    $pluginId = explode('.', $permission, 2)[0];
    if (!function_exists('birkly_role_plugin_allowed')) {
        require_once __DIR__ . '/roles.php';
    }
    if (!birkly_role_plugin_allowed($roleId, $pluginId)) {
        return false;
    }

    $definition = birkly_plugin_role_permission_definition($permission);
    if ($definition === null) {
        return false;
    }

    if (!function_exists('get_all_plugins')) {
        require_once __DIR__ . '/plugins.php';
    }
    $plugins = get_all_plugins();
    if (empty($plugins[$pluginId]['active'])) {
        return false;
    }

    $role = birkly_role_find($roleId);
    if ($role === null) {
        return false;
    }

    $stored = $role['plugin_role_permissions'][$pluginId][$permission] ?? null;
    if (is_bool($stored)) {
        return $stored;
    }

    // C3-2: custom-role legacy compat is a one-time migration to explicit plugin_role_permissions
    // (see core/plugin_role_permissions_legacy.php); not applied at check time.

    $defaults = $definition['defaults'] ?? [];
    if (isset($defaults[$roleId]) && is_bool($defaults[$roleId])) {
        return $defaults[$roleId];
    }

    return false;
}

/**
 * @return array<string, list<array{id: string, label: string, description: string, defaults: array<string, bool>, effective: array<string, bool>}>>
 */
function birkly_active_plugins_role_permissions_catalog(): array
{
    if (!function_exists('get_all_plugins')) {
        require_once __DIR__ . '/plugins.php';
    }
    if (!function_exists('birkly_i18n_resolve_string') && file_exists(__DIR__ . '/plugins/admin_i18n_shelf.php')) {
        require_once __DIR__ . '/plugins/admin_i18n_shelf.php';
    }

    $registry = birkly_plugin_role_permissions_registry();
    $catalog = [];
    foreach (get_all_plugins() as $pluginId => $plugin) {
        if (empty($plugin['active'])) {
            continue;
        }
        $pluginId = (string) $pluginId;
        if (empty($registry[$pluginId])) {
            continue;
        }
        $perms = [];
        foreach ($registry[$pluginId] as $entry) {
            $label = $entry['label'];
            $description = $entry['description'];
            if (function_exists('birkly_i18n_resolve_string')) {
                $label = birkly_i18n_resolve_string($label);
                $description = birkly_i18n_resolve_string($description);
            }
            $perms[] = [
                'id' => $entry['id'],
                'label' => $label,
                'description' => $description,
                'defaults' => $entry['defaults'],
            ];
        }
        if ($perms !== []) {
            $catalog[$pluginId] = [
                'id' => $pluginId,
                'name' => (string) ($plugin['name'] ?? $pluginId),
                'permissions' => $perms,
            ];
        }
    }

    return array_values($catalog);
}

/**
 * @param array<string, mixed> $role
 * @param array<string, mixed>|null $existing
 * @return array<string, mixed>
 */
function birkly_sanitize_role_for_save(array $role, ?array $existing = null): array
{
    $roleId = (string) ($role['id'] ?? '');
    $incoming = is_array($role['plugin_role_permissions'] ?? null) ? $role['plugin_role_permissions'] : [];
    $existingStored = is_array($existing['plugin_role_permissions'] ?? null)
        ? $existing['plugin_role_permissions']
        : [];

    $registry = birkly_plugin_role_permissions_registry();
    if (!function_exists('get_all_plugins')) {
        require_once __DIR__ . '/plugins.php';
    }
    $plugins = get_all_plugins();

    $sanitized = [];

    foreach ($incoming as $pluginId => $caps) {
        $pluginId = (string) $pluginId;
        if ($pluginId === '' || !is_array($caps)) {
            continue;
        }
        foreach ($caps as $capId => $value) {
            if (!is_bool($value)) {
                continue;
            }
            $capId = (string) $capId;
            $declared = birkly_plugin_role_permission_definition($capId);
            $wasStored = isset($existingStored[$pluginId][$capId]) && is_bool($existingStored[$pluginId][$capId]);
            if ($declared === null && !$wasStored) {
                continue;
            }
            if ($declared !== null && explode('.', $capId, 2)[0] !== $pluginId) {
                continue;
            }
            if ($roleId === 'admin') {
                $value = true;
            }
            $sanitized[$pluginId][$capId] = $value;
        }
    }

    foreach ($existingStored as $pluginId => $caps) {
        if (!is_array($caps)) {
            continue;
        }
        $pluginId = (string) $pluginId;
        $inactive = empty($plugins[$pluginId]['active']);
        foreach ($caps as $capId => $value) {
            if (!is_bool($value)) {
                continue;
            }
            $capId = (string) $capId;
            if (isset($sanitized[$pluginId][$capId])) {
                continue;
            }
            $declared = birkly_plugin_role_permission_definition($capId);
            if ($declared === null && !$inactive) {
                continue;
            }
            $sanitized[$pluginId][$capId] = $roleId === 'admin' ? true : $value;
        }
    }

    if ($sanitized !== []) {
        ksort($sanitized);
        foreach ($sanitized as $pluginId => $caps) {
            if (is_array($caps)) {
                ksort($caps);
                $sanitized[$pluginId] = $caps;
            }
        }
        $role['plugin_role_permissions'] = $sanitized;
    } else {
        unset($role['plugin_role_permissions']);
    }

    if (array_key_exists('plugin_access', $role)) {
        $incomingAccess = is_array($role['plugin_access']) ? $role['plugin_access'] : ['mode' => 'all'];
        $existingAccess = is_array($existing['plugin_access'] ?? null) ? $existing['plugin_access'] : null;
        $role['plugin_access'] = birkly_merge_role_plugin_access($incomingAccess, $existingAccess);
    } elseif (is_array($existing['plugin_access'] ?? null)) {
        $role['plugin_access'] = $existing['plugin_access'];
    }

    return $role;
}