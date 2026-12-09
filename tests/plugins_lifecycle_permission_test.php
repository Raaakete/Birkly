<?php

declare(strict_types=1);

$root = dirname(__DIR__);
$errors = [];

require_once $root . '/api/auth.php';
require_once $root . '/api/ai_helpers.php';
require_once $root . '/core/plugin_lifecycle_guard.php';

function plc_assert(bool $cond, string $label, array &$errors): void
{
    if (!$cond) {
        $errors[] = $label;
    }
}

plc_assert(
    birkly_plugin_action_requires_manage_settings('activate'),
    'activate requires manage_settings gate',
    $errors
);
plc_assert(
    birkly_marketplace_action_requires_manage_settings('install'),
    'marketplace install requires manage_settings gate',
    $errors
);

$editor = ['role' => 'editor', 'email' => 'editor@example.com'];
$admin = ['role' => 'admin', 'email' => 'admin@example.com'];

plc_assert(checkPermission($editor, 'manage_plugins'), 'editor can use plugins hub (manage_plugins)', $errors);
plc_assert(!checkPermission($editor, 'manage_settings'), 'editor cannot manage plugin lifecycle', $errors);
plc_assert(checkPermission($admin, 'manage_settings'), 'admin can manage plugin lifecycle', $errors);

require_once $root . '/core/cms_mcp_admin.php';
$installPerm = cms_mcp_admin_action_meta()['marketplace.install']['permission'] ?? '';
plc_assert($installPerm === 'manage_settings', 'MCP marketplace.install uses manage_settings', $errors);

if ($errors !== []) {
    fwrite(STDERR, implode("\n", $errors) . "\n");
    exit(1);
}

echo "plugins_lifecycle_permission_test ok\n";