<?php
/**
 * P18-M3 — Plugin health checks (activation smoke, deps, capability warnings).
 */

declare(strict_types=1);

require_once __DIR__ . '/dependencies.php';
require_once __DIR__ . '/capabilities.php';
require_once __DIR__ . '/health_messages.php';

/**
 * @return array{
 *   status:string,
 *   level:string,
 *   summary:?array{key:string,params:array<string,string|int>,fallback:string},
 *   warnings:array,
 *   errors:array,
 *   technical:array{errors:array,warnings:array,info:array},
 *   capabilities:array,
 *   declared_capability_names:array,
 *   undeclared_granted_capabilities:array,
 *   active:bool
 * }
 */
function birkly_plugin_health_check(string $pluginId): array
{
    global $birkly_plugins;

    if (!isset($birkly_plugins[$pluginId])) {
        return birkly_plugin_health_finalize('broken', [
            'key' => 'hub_plugin_health_plugin_missing',
            'params' => [],
            'fallback' => 'This plugin is not working because it is no longer installed.',
        ], [
            'errors' => ["Plugin '{$pluginId}' not found"],
            'warnings' => [],
            'info' => [],
        ], [], [], [], false);
    }

    $plugin = $birkly_plugins[$pluginId];
    $path = (string) ($plugin['path'] ?? '');
    $errors = [];
    $warnings = [];
    $info = [];

    if ($path === '' || !is_dir($path)) {
        $errors[] = 'Plugin directory missing';
    } else {
        $validationErrors = validate_plugin($path);
        if ($validationErrors !== []) {
            $errors = array_merge($errors, $validationErrors);
        }
    }

    $depErrors = check_plugin_dependencies($pluginId);
    if ($depErrors !== []) {
        $errors = array_merge($errors, $depErrors);
    }

    foreach (check_plugin_dependency_warnings($pluginId) as $warning) {
        $warnings[] = (string) $warning;
    }

    if (!function_exists('birkly_plugin_role_permission_manifest_warning_strings')) {
        require_once __DIR__ . '/../plugin_role_permissions.php';
    }
    foreach (birkly_plugin_role_permission_manifest_warning_strings($pluginId) as $warning) {
        $warnings[] = (string) $warning;
    }

    if (!function_exists('birkly_plugin_role_permissions_legacy_warning_strings')) {
        require_once __DIR__ . '/../plugin_role_permissions_legacy.php';
    }
    foreach (birkly_plugin_role_permissions_legacy_warning_strings($pluginId) as $warning) {
        $warnings[] = (string) $warning;
    }

    $declaredNames = get_plugin_declared_capability_names($pluginId);
    $declaredRaw = get_plugin_declared_capabilities($pluginId);
    $granted = get_plugin_granted_capabilities($pluginId);
    $undeclared = [];
    foreach ($granted as $scope => $caps) {
        if (!is_array($caps)) {
            continue;
        }
        foreach ($caps as $cap) {
            if (!in_array($cap, $declaredNames, true)) {
                $undeclared[] = (string) $cap;
            }
        }
    }
    $undeclared = array_values(array_unique($undeclared));
    if ($undeclared !== []) {
        $info[] = 'Granted capabilities not declared in plugin.json: ' . implode(', ', $undeclared);
    }

    if (!empty($plugin['active']) && $path !== '' && is_dir($path)) {
        $smoke = birkly_plugin_smoke_load($pluginId);
        if (!$smoke['ok'] && !empty($smoke['error'])) {
            $errors[] = 'plugin.php failed to load: ' . (string) $smoke['error'];
        }
    }

    if (!empty($plugin['active']) && function_exists('validate_plugin_activation')) {
        $activation = validate_plugin_activation($pluginId);
        foreach ($activation['errors'] ?? [] as $err) {
            $errors[] = (string) $err;
        }
    }

    $pluginLoadFailed = false;
    foreach ($errors as $message) {
        if (str_contains((string) $message, 'plugin.php failed to load')) {
            $pluginLoadFailed = true;
            break;
        }
    }

    $level = 'ok';
    $summary = null;
    foreach (array_unique($errors) as $message) {
        $bucket = birkly_plugin_health_issue_level((string) $message, true, $pluginLoadFailed);
        if ($bucket === 'broken') {
            $level = 'broken';
            $summary ??= birkly_plugin_health_summary_for_issue((string) $message, $pluginId);
        }
    }
    if ($level === 'ok') {
        foreach (array_unique($warnings) as $message) {
            $bucket = birkly_plugin_health_issue_level((string) $message, false, $pluginLoadFailed);
            if ($bucket === 'attention') {
                $level = 'attention';
                $summary ??= birkly_plugin_health_summary_for_issue((string) $message, $pluginId);
            }
        }
    }

    $technicalErrors = array_values(array_unique($errors));
    $technicalWarnings = array_values(array_unique($warnings));
    $technicalInfo = array_values(array_unique($info));

    return birkly_plugin_health_finalize(
        $level,
        $summary,
        [
            'errors' => $technicalErrors,
            'warnings' => $technicalWarnings,
            'info' => $technicalInfo,
        ],
        $declaredRaw,
        $declaredNames,
        $undeclared,
        !empty($plugin['active'])
    );
}

/**
 * @param array{errors:array,warnings:array,info:array} $technical
 * @param array<mixed> $declaredRaw
 * @param list<string> $declaredNames
 * @param list<string> $undeclared
 * @return array{
 *   status:string,
 *   level:string,
 *   summary:?array{key:string,params:array<string,string|int>,fallback:string},
 *   warnings:array,
 *   errors:array,
 *   technical:array{errors:array,warnings:array,info:array},
 *   capabilities:array,
 *   declared_capability_names:array,
 *   undeclared_granted_capabilities:array,
 *   active:bool
 * }
 */
function birkly_plugin_health_finalize(
    string $level,
    ?array $summary,
    array $technical,
    array $declaredRaw,
    array $declaredNames,
    array $undeclared,
    bool $active
): array {
    $status = match ($level) {
        'broken' => 'error',
        'attention' => 'warning',
        default => 'healthy',
    };

    return [
        'status' => $status,
        'level' => $level,
        'summary' => $summary,
        'warnings' => $technical['warnings'] ?? [],
        'errors' => $technical['errors'] ?? [],
        'technical' => [
            'errors' => $technical['errors'] ?? [],
            'warnings' => $technical['warnings'] ?? [],
            'info' => $technical['info'] ?? [],
        ],
        'capabilities' => $declaredRaw,
        'declared_capability_names' => $declaredNames,
        'undeclared_granted_capabilities' => $undeclared,
        'active' => $active,
    ];
}

/**
 * @return array<string, array{status:string,warnings:array,errors:array,capabilities:array,active:bool}>
 */
function birkly_plugin_health_all(): array
{
    $out = [];
    foreach (array_keys(get_all_plugins()) as $pluginId) {
        $out[$pluginId] = birkly_plugin_health_check((string) $pluginId);
    }
    return $out;
}

/**
 * Try loading a plugin's plugin.php (activation smoke test).
 *
 * @return array{ok:bool,error:?string}
 */
function birkly_plugin_smoke_load(string $pluginId): array
{
    global $birkly_plugins;

    if (!isset($birkly_plugins[$pluginId]) && function_exists('load_plugins')) {
        load_plugins();
    }

    $path = (string) ($birkly_plugins[$pluginId]['path'] ?? '');
    $pluginFile = $path !== '' ? $path . '/plugin.php' : '';
    if ($pluginFile === '' || !is_file($pluginFile)) {
        return ['ok' => false, 'error' => 'plugin.php not found'];
    }

    $loadedKey = '__birkly_plugin_smoke_loaded_' . $pluginId;
    if (!empty($GLOBALS[$loadedKey])) {
        return ['ok' => true, 'error' => null];
    }

    $previousActive = $birkly_plugins[$pluginId]['active'] ?? false;
    $birkly_plugins[$pluginId]['active'] = true;

    try {
        include_once $pluginFile;
        $GLOBALS[$loadedKey] = true;
        return ['ok' => true, 'error' => null];
    } catch (Throwable $e) {
        return ['ok' => false, 'error' => $e->getMessage()];
    } finally {
        $birkly_plugins[$pluginId]['active'] = $previousActive;
    }
}