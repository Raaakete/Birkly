<?php
/**
 * AI action permission enforcement (P3-M2).
 * Maps AI/MCP action types to flat permissions checked via checkPermission().
 */

require_once __DIR__ . '/../api/auth.php';

/**
 * Permission sets per AI action (any match grants access).
 *
 * @return array<string, string[]>
 */
function birkly_ai_action_permission_map(): array
{
    return [
        // Content reads
        'read_entry' => ['read'],
        'list_entries' => ['read'],
        'read_collection' => ['read'],
        'list_collections' => ['read'],
        'list_collection_groups' => ['read', 'manage_content'],

        // Media reads
        'list_media' => ['read', 'read_media', 'manage_media'],
        'read_media' => ['read', 'read_media', 'manage_media'],

        // User reads
        'list_users' => ['list_users', 'manage_users'],
        'read_user' => ['list_users', 'manage_users'],

        // Settings / roles reads
        'read_settings' => ['read_settings', 'manage_settings'],
        'list_roles' => ['read_settings', 'manage_settings'],
        'read_role' => ['read_settings', 'manage_settings'],

        // Pages / activity
        'list_pages' => ['read', 'manage_content'],
        'read_page' => ['read', 'manage_content'],
        'list_activity' => ['read', 'manage_content'],

        // Plugins read
        'list_plugins' => ['manage_plugins', 'read'],

        // Sub-entry reads
        'list_sub_entries' => ['read'],
        'read_sub_entry' => ['read'],

        // Sub-entry writes
        'create_sub_entry' => ['write', 'manage_content'],
        'update_sub_entry' => ['write', 'manage_content'],
        'delete_sub_entry' => ['delete', 'manage_content'],

        // Content writes
        'create_collection' => ['manage_content', 'write'],
        'update_collection' => ['manage_content', 'write'],
        'save_collection_groups' => ['manage_content', 'write'],
        'delete_collection' => ['delete', 'manage_content'],
        'create_entry' => ['write', 'manage_content'],
        'update_entry' => ['write', 'manage_content'],
        'delete_entry' => ['delete', 'manage_content'],

        // Media writes
        'upload_media' => ['upload', 'manage_media'],
        'delete_media' => ['manage_media', 'delete'],
        'update_media' => ['manage_media', 'write'],
        'create_media_folder' => ['manage_media'],
        'delete_media_folder' => ['manage_media'],
        'move_media' => ['manage_media'],

        // Settings / pages writes
        'update_settings' => ['manage_settings'],
        'create_page' => ['manage_content', 'write'],
        'update_page' => ['manage_content', 'write'],
        'delete_page' => ['delete', 'manage_content'],

        // User / role writes
        'update_user' => ['update_user', 'manage_users'],
        'delete_user' => ['delete_user', 'manage_users'],
        'create_role' => ['manage_settings'],
        'update_role' => ['manage_settings'],
        'delete_role' => ['manage_settings'],

        // Plugins writes
        'activate_plugin' => ['manage_settings'],
        'deactivate_plugin' => ['manage_settings'],

        // MCP tool aliases
        'get_collection' => ['read'],
        'get_system_context' => ['read'],
        'read_birkly_docs' => ['read'],

        // Public site (project/) — P38
        'list_project_files' => ['read', 'manage_project_site'],
        'read_project_file' => ['read', 'manage_project_site'],
        'get_project_info' => ['read', 'manage_project_site'],
        'get_site_delivery_status' => ['read', 'manage_settings'],
        'run_site_delivery_probe' => ['read', 'manage_settings'],
        'write_project_file' => ['manage_project_site'],
        'create_project_file' => ['manage_project_site'],
        'delete_project_file' => ['manage_project_site'],

        // Agent Guide public context (P47)
        'get_agent_guide_context' => ['read'],
        'list_agent_guide_products' => ['read'],
        'get_agent_guide_claim' => ['read'],
        'get_agent_guide_product' => ['read'],
        'get_brand_context' => ['read'],
        'list_brand_products' => ['read'],
        'get_brand_claim' => ['read'],
        'get_brand_product' => ['read'],

        // Phase 65 Connections tools (approval-gated; managed by manage_settings)
        'connections_health' => ['manage_settings'],
        'connections_configure' => ['manage_settings'],
        'connections_test' => ['manage_settings'],

        // CMS admin parity tools
        'cms_list_admin_actions' => ['read', 'manage_settings', 'manage_content', 'manage_plugins', 'manage_project_site', 'manage_users'],
        'cms_admin_action' => ['read', 'write', 'delete', 'manage_settings', 'manage_content', 'manage_plugins', 'manage_project_site', 'manage_users', 'list_users'],
        'cms_bulk_entry_action' => ['write', 'delete', 'manage_content'],
        'cms_list_connections' => ['manage_settings', 'read_settings', 'read'],
        'cms_read_connection' => ['manage_settings', 'read_settings'],
        'cms_create_user' => ['manage_users', 'list_users'],
        'cms_admin_search' => ['read', 'manage_content'],
    ];
}

/**
 * @return string[]|null Null when action is unknown (deny).
 */
function birkly_ai_permissions_for_action(string $actionType): ?array
{
    $map = birkly_ai_action_permission_map();
    if (isset($map[$actionType])) {
        return $map[$actionType];
    }

    if (!function_exists('birkly_plugin_mcp_permission_map')) {
        require_once __DIR__ . '/plugins/mcp_shelf.php';
    }
    $pluginMap = birkly_plugin_mcp_permission_map();
    return $pluginMap[$actionType] ?? null;
}

function birkly_ai_user_has_any_permission(array $user, array $permissions): bool
{
    foreach ($permissions as $permission) {
        if (checkPermission($user, $permission)) {
            return true;
        }
    }
    return false;
}

/**
 * @return bool True when the AI user may run the action.
 */
function birkly_ai_user_can_action(array $aiUser, string $actionType): bool
{
    $required = birkly_ai_permissions_for_action($actionType);
    if ($required === null) {
        return false;
    }
    return birkly_ai_user_has_any_permission($aiUser, $required);
}

/**
 * Enforce permission before executing an AI action.
 *
 * @return array{success: false, message: string}|null Null when allowed.
 */
function birkly_ai_enforce_action_permission(array $aiUser, string $actionType): ?array
{
    $required = birkly_ai_permissions_for_action($actionType);
    if ($required === null) {
        return [
            'success' => false,
            'message' => 'Unknown or unsupported AI action: ' . $actionType,
        ];
    }

    if (!birkly_ai_user_has_any_permission($aiUser, $required)) {
        $role = $aiUser['role'] ?? 'unknown';
        return [
            'success' => false,
            'message' => 'Permission denied for action ' . $actionType . ' (role: ' . $role . ')',
        ];
    }

    return null;
}
