<?php

declare(strict_types=1);

/**
 * Plugin sidebar nav must respect shelf permission filtering (no legacy fallback).
 */

$root = dirname(__DIR__);
$errors = [];

function pasn_fail(string $message, array &$errors): void
{
    $errors[] = $message;
    fwrite(STDERR, "FAIL $message\n");
}

if (!function_exists('birkly_is_plugin_active')) {
    function birkly_is_plugin_active(string $pluginId): bool
    {
        return $pluginId === 'automation';
    }
}

if (!function_exists('birkly_user_plugin_allowed')) {
    function birkly_user_plugin_allowed(array $user, string $pluginId): bool
    {
        return true;
    }
}

if (!function_exists('checkPermission')) {
    function checkPermission($user, $permission): bool
    {
        $role = (string) (is_array($user) ? ($user['role'] ?? '') : '');
        if ($permission === 'automation.view') {
            return in_array($role, ['admin', 'editor'], true);
        }

        return $role === 'admin';
    }
}

require_once $root . '/core/plugins/admin_shelf.php';

global $birkly_plugin_admin_meta;
$birkly_plugin_admin_meta = [];

register_plugin_admin_meta('automation', [
    'title' => 'Automation',
    'root_page' => 'automation',
    'permission' => 'automation.view',
    'sidebar' => [
        'show' => true,
        'icon' => 'robot',
        'order' => 10,
        'label' => 'Automatisierung',
    ],
]);

/**
 * @param list<array<string, mixed>>|null $nav
 */
function pasn_has_automation(?array $nav): bool
{
    if ($nav === null) {
        return false;
    }
    foreach ($nav as $item) {
        if (($item['id'] ?? '') === 'automation') {
            return true;
        }
    }

    return false;
}

$_SESSION['user'] = ['role' => 'viewer', 'email' => 'viewer@test', 'permissions' => ['read']];
$viewerNav = birkly_plugin_admin_sidebar_navigation_resolved();
if ($viewerNav === null) {
    pasn_fail('viewer: shelf meta registered but navigation resolved to legacy (null)', $errors);
} elseif (pasn_has_automation($viewerNav)) {
    pasn_fail('viewer must not see automation in plugin sidebar', $errors);
}

$_SESSION['user'] = ['role' => 'author', 'email' => 'author@test', 'permissions' => ['manage_content']];
$authorNav = birkly_plugin_admin_sidebar_navigation_resolved();
if ($authorNav === null) {
    pasn_fail('author: shelf meta registered but navigation resolved to legacy (null)', $errors);
} elseif (pasn_has_automation($authorNav)) {
    pasn_fail('author must not see automation in plugin sidebar', $errors);
}

$_SESSION['user'] = ['role' => 'editor', 'email' => 'editor@test', 'permissions' => ['manage_plugins']];
$editorNav = birkly_plugin_admin_sidebar_navigation_resolved();
if ($editorNav === null || !pasn_has_automation($editorNav)) {
    pasn_fail('editor must see automation in plugin sidebar', $errors);
}

if ($errors !== []) {
    fwrite(STDERR, count($errors) . " failure(s)\n");
    exit(1);
}

echo "plugin_admin_sidebar_navigation_test ok\n";