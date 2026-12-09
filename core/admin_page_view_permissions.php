<?php

declare(strict_types=1);

/**
 * Admin SPA page → minimum permission (mirrors admin/index.php).
 *
 * @return array<string, string|null>
 */
function birkly_admin_page_view_permissions(): array
{
    return [
        'dashboard' => 'read',
        'help' => 'read',
        'feedback' => 'manage_settings',
        'activity' => 'read',
        'audit-log' => 'read',
        'content' => 'read',
        'entries' => 'read',
        'entry-detail' => 'read',
        'collection-editor' => 'manage_content',
        'entry-editor' => 'write',
        'media' => 'read_media',
        'ai-presence' => 'read',
        'agent-guide' => 'read',
        'discovery' => 'read',
        'settings' => 'read_settings',
        'redirects' => 'manage_settings',
        'webhooks' => 'read_settings',
        'updates' => 'manage_settings',
        'roles' => 'manage_settings',
        'users' => 'list_users',
        'site_users' => 'manage_users',
        'user_tiers' => 'manage_users',
        'user_groups' => 'manage_users',
        'plugins' => 'manage_plugins',
        'birch-kit' => 'manage_settings',
        'account' => null,
        'onboarding' => null,
        'templates' => 'manage_settings',
    ];
}

function birkly_admin_page_required_permission(string $page): ?string
{
    $map = birkly_admin_page_view_permissions();
    if (array_key_exists($page, $map)) {
        return $map[$page];
    }

    if (function_exists('birkly_plugin_admin_page_permission')) {
        $pluginPerm = birkly_plugin_admin_page_permission($page);
        if (is_string($pluginPerm) && $pluginPerm !== '') {
            return $pluginPerm;
        }
    }

    return 'read';
}