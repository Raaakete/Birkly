<?php

declare(strict_types=1);

require_once __DIR__ . '/api_mutation_guard.php';

/**
 * Plugin on/off, install, uninstall, and Hub update actions (admin-only).
 *
 * @return list<string>
 */
function birkly_plugin_lifecycle_manage_settings_actions(): array
{
    return ['activate', 'deactivate', 'delete', 'update'];
}

/**
 * @return list<string>
 */
function birkly_marketplace_lifecycle_manage_settings_actions(): array
{
    return [
        'install',
        'upgrade',
        'install_template_pack_zip',
        'replace_all_template_pack',
        'reset_template_pack_file',
    ];
}

function birkly_plugin_action_requires_manage_settings(string $action): bool
{
    return in_array($action, birkly_plugin_lifecycle_manage_settings_actions(), true);
}

function birkly_marketplace_action_requires_manage_settings(string $action): bool
{
    return in_array($action, birkly_marketplace_lifecycle_manage_settings_actions(), true);
}

function birkly_api_require_plugin_lifecycle_manage_settings(): void
{
    birkly_api_require_manage_settings();
}