<?php
/**
 * C3-2: one-time legacy compat migration for custom roles + admin review notice.
 */
declare(strict_types=1);

require_once __DIR__ . '/plugin_role_permissions.php';
require_once __DIR__ . '/roles.php';

/** @var array<string, array{legacy_permission: string, implied: array<string, bool>}>|null */
$GLOBALS['birkly_plugin_role_permissions_legacy_registry'] = null;

function birkly_plugin_role_permissions_migrations_path(): string
{
    return birkly_project_root() . '/settings/plugin_role_permissions_migrations.json';
}

function birkly_plugin_role_permissions_review_path(): string
{
    return birkly_project_root() . '/settings/plugin_role_permissions_review.json';
}

function birkly_plugin_role_permissions_legacy_reset(): void
{
    $GLOBALS['birkly_plugin_role_permissions_legacy_registry'] = null;
    birkly_plugin_role_permissions_reset_cache();
}

function birkly_role_is_builtin(string $roleId): bool
{
    return in_array($roleId, birkly_builtin_role_ids(), true);
}

/**
 * @param mixed $legacyPermission
 * @param mixed $impliedRaw
 * @param list<string> $declaredCapIds
 * @return array{config: ?array{legacy_permission: string, implied: array<string, bool>}, warnings: list<string>}
 */
function birkly_validate_plugin_role_permissions_legacy_manifest(
    string $pluginId,
    $legacyPermission,
    $impliedRaw,
    array $declaredCapIds
): array {
    $warnings = [];
    if ($legacyPermission === null && ($impliedRaw === null || $impliedRaw === [])) {
        return ['config' => null, 'warnings' => []];
    }

    $coreIds = array_flip(birkly_core_flat_permission_ids());
    $legacy = is_string($legacyPermission) ? trim($legacyPermission) : '';
    if ($legacy === '' || !isset($coreIds[$legacy]) || $legacy === '*') {
        $warnings[] = "Dropped invalid legacy_permission in plugin {$pluginId}.";
        return ['config' => null, 'warnings' => $warnings];
    }

    if (!is_array($impliedRaw) || $impliedRaw === []) {
        $warnings[] = "Dropped legacy_implied_plugin_permissions in plugin {$pluginId} (empty or invalid).";
        return ['config' => null, 'warnings' => $warnings];
    }

    $declared = array_flip($declaredCapIds);
    $pattern = '/^' . preg_quote($pluginId, '/') . '\.[a-z0-9_]+$/';
    $implied = [];
    foreach ($impliedRaw as $capId => $value) {
        if (!is_string($capId) || !preg_match($pattern, $capId)) {
            $warnings[] = "Dropped invalid implied cap id in plugin {$pluginId}.";
            continue;
        }
        if (!is_bool($value) || $value !== true) {
            continue;
        }
        if (!isset($declared[$capId])) {
            $warnings[] = "Dropped undeclared implied cap {$capId} in plugin {$pluginId}.";
            continue;
        }
        $implied[$capId] = true;
    }

    if ($implied === []) {
        $warnings[] = "No valid legacy implied caps in plugin {$pluginId}.";
        return ['config' => null, 'warnings' => $warnings];
    }

    return [
        'config' => ['legacy_permission' => $legacy, 'implied' => $implied],
        'warnings' => $warnings,
    ];
}

/**
 * @return array<string, array{legacy_permission: string, implied: array<string, bool>}>
 */
function birkly_plugin_role_permissions_legacy_registry(): array
{
    if (is_array($GLOBALS['birkly_plugin_role_permissions_legacy_registry'])) {
        return $GLOBALS['birkly_plugin_role_permissions_legacy_registry'];
    }

    $registry = [];
    $roleRegistry = birkly_plugin_role_permissions_registry();
    foreach (birkly_plugin_role_permissions_plugins_map() as $pluginId => $plugin) {
        $pluginId = (string) $pluginId;
        $declaredIds = array_map(
            static fn (array $entry): string => (string) ($entry['id'] ?? ''),
            $roleRegistry[$pluginId] ?? []
        );
        $validated = birkly_validate_plugin_role_permissions_legacy_manifest(
            $pluginId,
            $plugin['legacy_permission'] ?? null,
            $plugin['legacy_implied_plugin_permissions'] ?? null,
            $declaredIds
        );
        foreach ($validated['warnings'] as $warning) {
            birkly_plugin_role_permissions_log_once($pluginId . ':legacy:' . md5($warning), $warning);
        }
        if ($validated['config'] !== null) {
            $registry[$pluginId] = $validated['config'];
        }
    }

    $GLOBALS['birkly_plugin_role_permissions_legacy_registry'] = $registry;

    return $registry;
}

/**
 * @return list<string>
 */
function birkly_plugin_role_permissions_legacy_warning_strings(string $pluginId): array
{
    birkly_plugin_role_permissions_legacy_registry();
    $warnings = [];
    $plugin = birkly_plugin_role_permissions_plugins_map()[$pluginId] ?? null;
    if (!is_array($plugin)) {
        return [];
    }
    $roleRegistry = birkly_plugin_role_permissions_registry();
    $declaredIds = array_map(
        static fn (array $entry): string => (string) ($entry['id'] ?? ''),
        $roleRegistry[$pluginId] ?? []
    );
    $validated = birkly_validate_plugin_role_permissions_legacy_manifest(
        $pluginId,
        $plugin['legacy_permission'] ?? null,
        $plugin['legacy_implied_plugin_permissions'] ?? null,
        $declaredIds
    );

    return $validated['warnings'];
}

function birkly_role_grants_flat_permission(string $roleId, string $permission): bool
{
    if (!function_exists('checkPermission')) {
        require_once dirname(__DIR__) . '/api/auth.php';
    }

    return checkPermission(['role' => $roleId], $permission);
}

/**
 * Flat core permission check from a role row (does not read or seed settings/roles.json).
 *
 * @param array<string, mixed> $role
 */
function birkly_role_row_grants_flat_permission(array $role, string $permission): bool
{
    if (!function_exists('convertRolePermissionsToFlatList')) {
        require_once dirname(__DIR__) . '/api/ai_helpers.php';
    }
    if (!function_exists('birkly_permission_granted')) {
        require_once dirname(__DIR__) . '/core/entry_permissions.php';
    }
    $perms = $role['permissions'] ?? null;
    if (!is_array($perms)) {
        return false;
    }

    return birkly_permission_granted(convertRolePermissionsToFlatList($perms), $permission);
}

/**
 * @return array{migrations: list<array<string, mixed>>}
 */
function birkly_plugin_role_permissions_read_migrations(): array
{
    $path = birkly_plugin_role_permissions_migrations_path();
    if (!is_file($path)) {
        return ['migrations' => []];
    }
    $decoded = json_decode((string) file_get_contents($path), true);

    return is_array($decoded) ? $decoded : ['migrations' => []];
}

/**
 * @param array{migrations: list<array<string, mixed>>} $data
 */
function birkly_plugin_role_permissions_write_migrations(array $data): bool
{
    $path = birkly_plugin_role_permissions_migrations_path();
    $dir = dirname($path);
    if (!is_dir($dir)) {
        mkdir($dir, 0755, true);
    }

    return file_put_contents(
        $path,
        json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE) . "\n",
        LOCK_EX
    ) !== false;
}

function birkly_plugin_role_permissions_migration_done(string $pluginId): bool
{
    $store = birkly_plugin_role_permissions_read_migrations();
    foreach ($store['migrations'] ?? [] as $row) {
        if (($row['plugin_id'] ?? '') === $pluginId) {
            return true;
        }
    }

    return false;
}

/**
 * @return array<string, mixed>
 */
function birkly_plugin_role_permissions_read_review(): array
{
    $path = birkly_plugin_role_permissions_review_path();
    if (!is_file($path)) {
        return ['dismissed' => false, 'plugins' => []];
    }
    $decoded = json_decode((string) file_get_contents($path), true);
    if (!is_array($decoded)) {
        return ['dismissed' => false, 'plugins' => []];
    }
    if (!isset($decoded['plugins']) || !is_array($decoded['plugins'])) {
        $decoded['plugins'] = [];
    }

    return $decoded;
}

/**
 * @param array<string, mixed> $data
 */
function birkly_plugin_role_permissions_write_review(array $data): bool
{
    $path = birkly_plugin_role_permissions_review_path();
    $dir = dirname($path);
    if (!is_dir($dir)) {
        mkdir($dir, 0755, true);
    }

    return file_put_contents(
        $path,
        json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE) . "\n",
        LOCK_EX
    ) !== false;
}

function birkly_site_has_assignees_with_role(string $roleId): bool
{
    require_once __DIR__ . '/birkly_users.php';

    foreach (birkly_users_search_dirs() as $dir) {
        foreach (glob($dir . '/*.json') ?: [] as $file) {
            if (!birkly_is_user_account_filename(basename($file))) {
                continue;
            }
            $user = json_decode((string) file_get_contents($file), true);
            if (!is_array($user)) {
                continue;
            }
            if (($user['role'] ?? '') === $roleId && birkly_is_human_user_record($user)) {
                return true;
            }
        }
    }

    if (function_exists('birkly_ai_agents_list')) {
        require_once __DIR__ . '/ai_agents.php';
        foreach (birkly_ai_agents_list() as $agent) {
            if (($agent['role'] ?? '') === $roleId) {
                return true;
            }
        }
    }

    return false;
}

/**
 * @param array{legacy_permission: string, implied: array<string, bool>} $legacyConfig
 * @param list<array<string, mixed>> $roles
 * @return array{roles: list<array<string, mixed>>, snapshot: array{custom_kept: list<array<string, mixed>>, builtin_lost: list<array<string, mixed>>}}
 */
function birkly_plugin_role_permissions_apply_legacy_migration(
    string $pluginId,
    string $pluginName,
    string $pluginVersion,
    array $legacyConfig,
    array $roles
): array {
    $legacyPerm = $legacyConfig['legacy_permission'];
    $implied = $legacyConfig['implied'];
    $customKept = [];
    $builtinLost = [];

    foreach ($roles as $index => $role) {
        $roleId = (string) ($role['id'] ?? '');
        if ($roleId === '' || $roleId === 'admin') {
            continue;
        }
        if (!birkly_role_row_plugin_allowed($role, $pluginId)) {
            continue;
        }

        $isBuiltin = birkly_role_is_builtin($roleId);
        $hasLegacy = birkly_role_row_grants_flat_permission($role, $legacyPerm);

        if ($isBuiltin) {
            if (!$hasLegacy) {
                continue;
            }
            $lostCaps = [];
            foreach ($implied as $capId => $_true) {
                $definition = birkly_plugin_role_permission_definition($capId);
                $default = $definition['defaults'][$roleId] ?? null;
                if ($default === false) {
                    $lostCaps[] = $capId;
                }
            }
            if ($lostCaps === []) {
                continue;
            }
            if (!birkly_site_has_assignees_with_role($roleId)) {
                continue;
            }
            $builtinLost[] = [
                'role_id' => $roleId,
                'role_name' => (string) ($role['name'] ?? $roleId),
                'plugin_id' => $pluginId,
                'plugin_name' => $pluginName,
            ];
            continue;
        }

        if (!$hasLegacy) {
            continue;
        }

        $grantedCaps = [];
        foreach ($implied as $capId => $_true) {
            $existing = $role['plugin_role_permissions'][$pluginId][$capId] ?? null;
            if (is_bool($existing)) {
                continue;
            }
            if (!isset($role['plugin_role_permissions']) || !is_array($role['plugin_role_permissions'])) {
                $role['plugin_role_permissions'] = [];
            }
            if (!isset($role['plugin_role_permissions'][$pluginId]) || !is_array($role['plugin_role_permissions'][$pluginId])) {
                $role['plugin_role_permissions'][$pluginId] = [];
            }
            $role['plugin_role_permissions'][$pluginId][$capId] = true;
            $grantedCaps[] = $capId;
        }

        if ($grantedCaps !== []) {
            $customKept[] = [
                'role_id' => $roleId,
                'role_name' => (string) ($role['name'] ?? $roleId),
                'caps' => $grantedCaps,
            ];
            $roles[$index] = $role;
        }
    }

    return [
        'roles' => $roles,
        'snapshot' => [
            'custom_kept' => $customKept,
            'builtin_lost' => $builtinLost,
        ],
    ];
}

function birkly_plugin_role_permissions_plugins_map(): array
{
    global $birkly_plugins;
    if (is_array($birkly_plugins) && $birkly_plugins !== []) {
        return $birkly_plugins;
    }
    if (!function_exists('get_all_plugins')) {
        require_once __DIR__ . '/plugins.php';
    }

    return get_all_plugins();
}

function birkly_plugin_role_permissions_run_legacy_migration_for_plugin(string $pluginId): bool
{
    $plugins = birkly_plugin_role_permissions_plugins_map();
    if (empty($plugins[$pluginId]['active'])) {
        return false;
    }

    $legacyRegistry = birkly_plugin_role_permissions_legacy_registry();
    if (!isset($legacyRegistry[$pluginId])) {
        return false;
    }
    if (empty(birkly_plugin_role_permissions_registry()[$pluginId])) {
        return false;
    }
    if (birkly_plugin_role_permissions_migration_done($pluginId)) {
        return false;
    }

    $path = birkly_plugin_role_permissions_migrations_path();
    $dir = dirname($path);
    if (!is_dir($dir)) {
        mkdir($dir, 0755, true);
    }

    $lockFile = $dir . '/plugin_role_permissions_migrations.lock';
    $lock = fopen($lockFile, 'c');
    if ($lock === false || !flock($lock, LOCK_EX)) {
        if ($lock !== false) {
            fclose($lock);
        }

        return false;
    }

    try {
        if (birkly_plugin_role_permissions_migration_done($pluginId)) {
            return false;
        }

        $plugin = $plugins[$pluginId];
        $pluginName = (string) ($plugin['name'] ?? $pluginId);
        $pluginVersion = (string) ($plugin['version'] ?? '1.0.0');
        $legacyConfig = $legacyRegistry[$pluginId];

        $rolesPath = birkly_roles_file_path();
        $rolesFileExists = is_file($rolesPath);
        if ($rolesFileExists) {
            $roles = json_decode((string) file_get_contents($rolesPath), true);
            if (!is_array($roles) || $roles === []) {
                $roles = birkly_default_roles();
            }
        } else {
            $roles = birkly_default_roles();
        }
        $rolesBeforeJson = json_encode($roles);

        $result = birkly_plugin_role_permissions_apply_legacy_migration(
            $pluginId,
            $pluginName,
            $pluginVersion,
            $legacyConfig,
            $roles
        );
        $roles = $result['roles'];
        $snapshot = $result['snapshot'];

        if (json_encode($roles) !== $rolesBeforeJson) {
            $rolesDir = dirname($rolesPath);
            if (!is_dir($rolesDir)) {
                mkdir($rolesDir, 0755, true);
            }
            file_put_contents($rolesPath, json_encode($roles, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE) . "\n", LOCK_EX);
        }

        $store = birkly_plugin_role_permissions_read_migrations();
        if (!isset($store['migrations']) || !is_array($store['migrations'])) {
            $store['migrations'] = [];
        }
        $store['migrations'][] = [
            'plugin_id' => $pluginId,
            'plugin_version' => $pluginVersion,
            'migrated_at' => date('c'),
        ];
        birkly_plugin_role_permissions_write_migrations($store);

        $review = birkly_plugin_role_permissions_read_review();
        if (!isset($review['plugins']) || !is_array($review['plugins'])) {
            $review['plugins'] = [];
        }
        $review['plugins'][$pluginId] = [
            'plugin_name' => $pluginName,
            'migrated_at' => date('c'),
            'custom_kept' => $snapshot['custom_kept'],
            'builtin_lost' => $snapshot['builtin_lost'],
        ];
        if (!isset($review['dismissed'])) {
            $review['dismissed'] = false;
        }
        birkly_plugin_role_permissions_write_review($review);

        birkly_plugin_role_permissions_reset_cache();

        if (!function_exists('log_security_event')) {
            require_once dirname(__DIR__) . '/api/log.php';
        }
        if (function_exists('log_security_event')) {
            log_security_event('plugin_role_permissions_legacy_migrated', [
                'plugin_id' => $pluginId,
                'plugin_version' => $pluginVersion,
                'custom_roles_updated' => count($snapshot['custom_kept']),
            ], 'system', ['omit_ip' => true]);
        }

        return true;
    } finally {
        flock($lock, LOCK_UN);
        fclose($lock);
    }
}

function birkly_plugin_role_permissions_maybe_run_legacy_migrations(): void
{
    $legacyRegistry = birkly_plugin_role_permissions_legacy_registry();
    foreach (array_keys($legacyRegistry) as $pluginId) {
        birkly_plugin_role_permissions_run_legacy_migration_for_plugin((string) $pluginId);
    }
}

function birkly_plugin_role_permission_cap_display_label(string $capId): string
{
    $definition = birkly_plugin_role_permission_definition($capId);
    if ($definition === null) {
        return $capId;
    }
    $label = (string) ($definition['label'] ?? $capId);
    if (!function_exists('birkly_i18n_resolve_string') && file_exists(__DIR__ . '/plugins/admin_i18n_shelf.php')) {
        require_once __DIR__ . '/plugins/admin_i18n_shelf.php';
    }
    if (function_exists('birkly_i18n_resolve_string')) {
        $label = birkly_i18n_resolve_string($label);
    }

    return $label;
}

/**
 * @param array<string, mixed> $row
 */
function birkly_plugin_role_permissions_review_builtin_lost_line(array $row): string
{
    if (!function_exists('__')) {
        require_once __DIR__ . '/i18n.php';
    }

    return (string) __(
        'admin.plugin_role_permissions_review_builtin_lost_line',
        [
            'role_name' => (string) ($row['role_name'] ?? $row['role_id'] ?? ''),
            'plugin_name' => (string) ($row['plugin_name'] ?? $row['plugin_id'] ?? ''),
        ]
    );
}

/**
 * @param array<string, mixed> $row
 */
function birkly_plugin_role_permissions_review_custom_kept_line(array $row): string
{
    $capIds = is_array($row['caps'] ?? null) ? $row['caps'] : [];
    $labels = array_map('birkly_plugin_role_permission_cap_display_label', array_map('strval', $capIds));
    $roleName = (string) ($row['role_name'] ?? $row['role_id'] ?? 'Role');

    return $roleName . ' — ' . implode(', ', $labels);
}

/**
 * @return array{title: string, custom_kept: list<array<string, mixed>>, builtin_lost: list<array<string, mixed>>, extra_items: list<array<string, string>>, roles_url: string}|null
 */
function birkly_plugin_role_permissions_review_notice_for_admin(): ?array
{
    $review = birkly_plugin_role_permissions_read_review();
    if (!empty($review['dismissed'])) {
        return null;
    }
    $plugins = is_array($review['plugins'] ?? null) ? $review['plugins'] : [];
    if ($plugins === []) {
        return null;
    }

    $customKept = [];
    $builtinLost = [];
    foreach ($plugins as $pluginId => $block) {
        if (!is_array($block)) {
            continue;
        }
        foreach ($block['custom_kept'] ?? [] as $row) {
            if (is_array($row)) {
                $row['plugin_id'] = (string) $pluginId;
                $customKept[] = $row;
            }
        }
        foreach ($block['builtin_lost'] ?? [] as $row) {
            if (is_array($row)) {
                $builtinLost[] = $row;
            }
        }
    }

    $extraItems = [];
    if (function_exists('apply_filters')) {
        foreach ($plugins as $pluginId => $block) {
            if (!is_array($block)) {
                continue;
            }
            $extraItems = apply_filters(
                'plugin_role_permissions_review_notice_items',
                $extraItems,
                (string) $pluginId,
                $block
            );
        }
    }

    if ($customKept === [] && $builtinLost === [] && $extraItems === []) {
        return null;
    }

    require_once __DIR__ . '/birkly_paths.php';

    return [
        'title' => function_exists('__') ? __('admin.plugin_role_permissions_review_title') : 'Plugin permissions were updated',
        'custom_kept' => $customKept,
        'builtin_lost' => $builtinLost,
        'extra_items' => is_array($extraItems) ? $extraItems : [],
        'roles_url' => birkly_admin_url('settings', ['tab' => 'team-access']) . '#roles',
    ];
}

function birkly_plugin_role_permissions_dismiss_review(?string $userEmail = null): bool
{
    $review = birkly_plugin_role_permissions_read_review();
    $plugins = $review['plugins'] ?? [];
    if (!is_array($plugins) || $plugins === []) {
        return false;
    }
    $review['dismissed'] = true;
    $review['dismissed_at'] = date('c');
    $review['dismissed_by'] = $userEmail ?? ($_SESSION['user']['email'] ?? 'unknown');

    return birkly_plugin_role_permissions_write_review($review);
}