<?php

declare(strict_types=1);

/**
 * Classify raw plugin health messages for Hub UI (owner-facing vs technical-only).
 *
 * @return 'info'|'attention'|'broken'
 */
function birkly_plugin_health_issue_level(string $message, bool $fromErrors = false, bool $pluginLoadFailed = false): string
{
    if ($message === '') {
        return 'info';
    }

    if (preg_match('/^Optional (service|plugin) /i', $message)) {
        return 'info';
    }
    if (str_contains($message, 'Granted capabilities not declared')) {
        return 'info';
    }
    if (preg_match('/Required PHP extension \'([^\']+)\' is not loaded/', $message)) {
        return $fromErrors ? 'broken' : 'info';
    }
    if (preg_match("/Plugin '([^']+)' version mismatch\./", $message)) {
        return $fromErrors ? 'broken' : 'info';
    }
    if (preg_match('/Birkly version mismatch|requires Birkly/i', $message)) {
        if ($fromErrors && $pluginLoadFailed) {
            return 'broken';
        }
        return 'info';
    }
    if (preg_match('/PHP version mismatch/i', $message)) {
        if ($fromErrors && $pluginLoadFailed) {
            return 'broken';
        }
        return 'info';
    }
    if (preg_match('/requires PHP/i', $message)) {
        return 'info';
    }
    if (preg_match('/Required (service|plugin) /', $message)) {
        return 'broken';
    }
    if (preg_match('/Plugin directory missing|plugin\.php|Plugin \'[^\']+\' not found|Invalid plugin\.json/i', $message)) {
        return 'broken';
    }
    if (preg_match('/Provider plugin \'[^\']+\' is not active/i', $message)) {
        return 'broken';
    }
    if (preg_match('/connection/i', $message) && preg_match('/not (configured|set up)|missing|required|unavailable/i', $message)) {
        return 'attention';
    }

    if ($fromErrors) {
        return 'broken';
    }

    return 'info';
}

function birkly_plugin_display_name(string $pluginId): string
{
    global $birkly_plugins;

    if ($pluginId === '') {
        return '';
    }
    $name = trim((string) ($birkly_plugins[$pluginId]['name'] ?? ''));
    if ($name !== '') {
        return $name;
    }

    return $pluginId;
}

/**
 * @param array<string, string|int> $params
 * @return array{key: string, params: array<string, string|int>, fallback: string}
 */
function birkly_plugin_health_summary_for_issue(string $message, string $pluginId = ''): array
{
    if (preg_match("/Required service '([^']+)' not available/", $message, $matches)) {
        return [
            'key' => 'hub_plugin_health_required_service',
            'params' => ['service' => $matches[1]],
            'fallback' => "Needs a plugin that provides '{$matches[1]}'. Open Details.",
        ];
    }
    if (preg_match("/Required plugin '([^']+)' not found/", $message, $matches)) {
        $dependencyId = $matches[1];
        return [
            'key' => 'hub_plugin_health_required_plugin_missing',
            'params' => ['dependency' => birkly_plugin_display_name($dependencyId)],
            'fallback' => 'Install ' . birkly_plugin_display_name($dependencyId) . ' from the Hub to use this plugin.',
        ];
    }
    if (preg_match("/Required plugin '([^']+)' is not active/", $message, $matches)) {
        $dependencyId = $matches[1];
        return [
            'key' => 'hub_plugin_health_required_plugin_inactive',
            'params' => ['dependency' => birkly_plugin_display_name($dependencyId)],
            'fallback' => 'Activate ' . birkly_plugin_display_name($dependencyId) . ' to use this plugin.',
        ];
    }
    if (preg_match("/Plugin '([^']+)' version mismatch\. Required: ([^,]+), Found: (.+)/", $message, $matches)) {
        $dependencyId = $matches[1];
        $required = trim($matches[2]);
        $required = ltrim($required, '>=^~');
        return [
            'key' => 'hub_plugin_health_dependency_version',
            'params' => [
                'dependency' => birkly_plugin_display_name($dependencyId),
                'version' => $required,
            ],
            'fallback' => 'Update ' . birkly_plugin_display_name($dependencyId) . ' to version ' . $required . ' or newer.',
        ];
    }
    if (preg_match("/Required PHP extension '([^']+)' is not loaded/", $message, $matches)) {
        return [
            'key' => 'hub_plugin_health_php_extension',
            'params' => ['extension' => $matches[1]],
            'fallback' => "Needs the PHP extension '{$matches[1]}'. Ask your host to enable it.",
        ];
    }
    if (str_contains($message, 'Plugin directory missing') || str_contains($message, 'plugin.php')) {
        return [
            'key' => 'hub_plugin_health_plugin_files_missing',
            'params' => [],
            'fallback' => "This plugin's files are missing. Reinstall it from the Hub or upload it again.",
        ];
    }
    if (preg_match('/connection/i', $message)) {
        return [
            'key' => 'hub_plugin_health_connection_setup',
            'params' => [],
            'fallback' => 'Needs attention — a connection is not set up yet. Open Settings → Connections.',
        ];
    }

    return [
        'key' => 'hub_plugin_health_generic_broken',
        'params' => ['plugin' => birkly_plugin_display_name($pluginId)],
        'fallback' => 'This plugin is not working. Open Details for technical information.',
    ];
}