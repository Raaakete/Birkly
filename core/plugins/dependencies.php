<?php
/**
 * Plugin Dependency Management for Birkly
 * 
 * Handles plugin dependencies, version checking, and service dependencies.
 */

require_once __DIR__ . '/services.php';
require_once __DIR__ . '/version_constraints.php';

/**
 * @param array<string, mixed> $metadata
 * @return array{errors: list<string>, warnings: list<string>}
 */
function birkly_evaluate_plugin_dependency_metadata(array $metadata): array
{
    global $birkly_plugins, $haru_plugin_services;

    $errors = [];
    $warnings = [];
    $dependencies = $metadata['dependencies'] ?? [];

    foreach ($dependencies['plugins'] ?? [] as $dep) {
        $dep_id = is_array($dep) ? ($dep['id'] ?? '') : $dep;
        $required_version = is_array($dep) ? ($dep['version'] ?? '*') : '*';
        $required = is_array($dep) ? ($dep['required'] ?? true) : true;

        if ($dep_id === '') {
            continue;
        }

        $dep_plugin = $birkly_plugins[$dep_id] ?? null;

        if (!$dep_plugin) {
            if ($required) {
                $errors[] = "Required plugin '{$dep_id}' not found";
            }
            continue;
        }

        if ($required_version !== '*') {
            $dep_version = $dep_plugin['version'] ?? '0.0.0';
            if (!birkly_version_satisfies_constraint($dep_version, birkly_minimum_version_constraint((string) $required_version))) {
                $errors[] = "Plugin '{$dep_id}' version mismatch. Required: {$required_version}, Found: {$dep_version}";
            }
        }

        if ($required && !($dep_plugin['active'] ?? false)) {
            $errors[] = "Required plugin '{$dep_id}' is not active";
        }
    }

    foreach ($dependencies['services'] ?? [] as $service) {
        $service_id = is_array($service) ? ($service['id'] ?? '') : $service;
        $required_version = is_array($service) ? ($service['version'] ?? '*') : '*';
        $provided_by = is_array($service) ? ($service['provided_by'] ?? null) : null;
        $required = is_array($service) ? ($service['required'] ?? true) : true;

        if ($service_id === '') {
            continue;
        }

        if (!isset($haru_plugin_services[$service_id])) {
            if ($required) {
                $errors[] = "Required service '{$service_id}' not available";
            } else {
                $warnings[] = "Optional service '{$service_id}' is not available";
            }
            continue;
        }

        $service_info = $haru_plugin_services[$service_id];
        if (!is_array($service_info)) {
            continue;
        }

        if ($required_version !== '*' && isset($service_info['version'])) {
            if (!birkly_version_satisfies_constraint((string) $service_info['version'], birkly_minimum_version_constraint((string) $required_version))) {
                $message = "Service '{$service_id}' version mismatch. Required: {$required_version}, Found: {$service_info['version']}";
                if ($required) {
                    $errors[] = $message;
                } else {
                    $warnings[] = $message;
                }
            }
        }

        if ($provided_by && isset($service_info['plugin_id'])) {
            if ($service_info['plugin_id'] !== $provided_by) {
                $message = "Service '{$service_id}' must be provided by '{$provided_by}', but is provided by '{$service_info['plugin_id']}'";
                if ($required) {
                    $errors[] = $message;
                } else {
                    $warnings[] = $message;
                }
            }
        }

        $provider_plugin_id = $service_info['plugin_id'] ?? null;
        if ($provider_plugin_id && isset($birkly_plugins[$provider_plugin_id]) && !($birkly_plugins[$provider_plugin_id]['active'] ?? false)) {
            $message = "Service '{$service_id}' provider plugin '{$provider_plugin_id}' is not active";
            if ($required) {
                $errors[] = $message;
            } else {
                $warnings[] = $message;
            }
        }
    }

    foreach ($dependencies['php_extensions'] ?? [] as $ext) {
        if (!extension_loaded($ext)) {
            $errors[] = "Required PHP extension '{$ext}' is not loaded";
        }
    }

    foreach (birkly_plugin_compat_errors_from_metadata($metadata) as $compatError) {
        $errors[] = $compatError;
    }

    return ['errors' => $errors, 'warnings' => $warnings];
}

/**
 * @param array<string, mixed> $metadata
 * @return list<string>
 */
function birkly_plugin_required_dependency_errors_from_metadata(array $metadata): array
{
    return birkly_evaluate_plugin_dependency_metadata($metadata)['errors'];
}

/**
 * Check plugin dependencies
 * 
 * @param string $plugin_id Plugin ID to check
 * @return array Array of errors (empty if all dependencies met)
 */
function check_plugin_dependencies($plugin_id) {
    global $birkly_plugins;
    
    $plugin = $birkly_plugins[$plugin_id] ?? null;
    if (!$plugin) {
        return ["Plugin '{$plugin_id}' not found"];
    }
    
    $metadata = load_plugin_metadata($plugin['path'] ?? '');

    return birkly_evaluate_plugin_dependency_metadata($metadata)['errors'];
}

/**
 * Missing optional dependencies and other non-blocking dependency notices.
 *
 * @return list<string>
 */
function check_plugin_dependency_warnings(string $plugin_id): array
{
    global $birkly_plugins;

    $plugin = $birkly_plugins[$plugin_id] ?? null;
    if (!$plugin) {
        return [];
    }

    $metadata = load_plugin_metadata($plugin['path'] ?? '');

    return birkly_evaluate_plugin_dependency_metadata($metadata)['warnings'];
}

/**
 * Get Birkly version
 * 
 * @return string Version string
 */
function get_birkly_version() {
    require_once __DIR__ . '/../version.php';
    return BirklyVersion::getCurrentVersion();
}

/**
 * Validate plugin can be activated
 * 
 * @param string $plugin_id Plugin ID
 * @return array Array with 'valid' (bool) and 'errors' (array)
 */
function validate_plugin_activation($plugin_id) {
    $errors = check_plugin_dependencies($plugin_id);
    
    return [
        'valid' => empty($errors),
        'errors' => $errors
    ];
}