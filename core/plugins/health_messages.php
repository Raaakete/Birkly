<?php

declare(strict_types=1);

/**
 * Classify raw plugin health messages for Hub UI (owner-facing vs technical-only).
 *
 * @return 'info'|'attention'|'broken'
 */
function birkly_plugin_health_issue_level(string $message): string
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
    if (preg_match('/Birkly version mismatch|requires Birkly|requires PHP|PHP extension/i', $message)) {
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

    return 'info';
}

/**
 * @param array<string, string|int> $params
 * @return array{key: string, params: array<string, string|int>, fallback: string}
 */
function birkly_plugin_health_summary_for_issue(string $message): array
{
    if (preg_match("/Required service '([^']+)' not available/", $message, $matches)) {
        return [
            'key' => 'hub_plugin_health_required_service',
            'params' => ['service' => $matches[1]],
            'fallback' => 'This plugin is not working because a required service is missing.',
        ];
    }
    if (preg_match("/Required plugin '([^']+)' not found/", $message, $matches)) {
        return [
            'key' => 'hub_plugin_health_required_plugin_missing',
            'params' => ['plugin' => $matches[1]],
            'fallback' => 'This plugin is not working because a required plugin is not installed.',
        ];
    }
    if (preg_match("/Required plugin '([^']+)' is not active/", $message, $matches)) {
        return [
            'key' => 'hub_plugin_health_required_plugin_inactive',
            'params' => ['plugin' => $matches[1]],
            'fallback' => 'This plugin is not working because a required plugin is installed but not active.',
        ];
    }
    if (str_contains($message, 'Plugin directory missing') || str_contains($message, 'plugin.php')) {
        return [
            'key' => 'hub_plugin_health_plugin_files_missing',
            'params' => [],
            'fallback' => 'This plugin is not working because its files are missing or incomplete.',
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
        'params' => [],
        'fallback' => 'This plugin is not working. Open Details for technical information.',
    ];
}