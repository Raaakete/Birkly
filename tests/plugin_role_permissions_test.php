<?php

declare(strict_types=1);

$root = dirname(__DIR__);
require_once $root . '/api/auth.php';
require_once $root . '/api/ai_helpers.php';
require_once $root . '/core/roles.php';
require_once $root . '/core/plugin_role_permissions.php';

function c3_assert(bool $ok, string $label): void
{
    if (!$ok) {
        fwrite(STDERR, "FAIL: {$label}\n");
        exit(1);
    }
    echo "OK: {$label}\n";
}

$fixtureDir = $root . '/tests/fixtures/c3_fixture';

// --- Manifest validation ---
$good = birkly_validate_plugin_role_permissions_manifest('c3_fixture', [
    [
        'id' => 'c3_fixture.view',
        'label' => 'View',
        'defaults' => ['editor' => true, 'author' => false, 'junk' => true, 'viewer' => 'no'],
    ],
]);
c3_assert(count($good['entries']) === 1, 'manifest accepts valid id');
c3_assert($good['entries'][0]['defaults'] === ['editor' => true, 'author' => false], 'manifest defaults booleans and builtin roles only');

$badPrefix = birkly_validate_plugin_role_permissions_manifest('c3_fixture', [
    ['id' => 'other.view', 'label' => 'x', 'defaults' => []],
]);
c3_assert($badPrefix['entries'] === [], 'manifest drops wrong prefix');
c3_assert($badPrefix['warnings'] !== [], 'manifest warns wrong prefix');

$coreName = birkly_validate_plugin_role_permissions_manifest('c3_fixture', [
    ['id' => 'c3_fixture.manage_settings', 'label' => 'x', 'defaults' => []],
]);
c3_assert($coreName['entries'] === [], 'manifest drops reserved core suffix');

$dup = birkly_validate_plugin_role_permissions_manifest('c3_fixture', [
    ['id' => 'c3_fixture.view', 'label' => 'a', 'defaults' => []],
    ['id' => 'c3_fixture.view', 'label' => 'b', 'defaults' => []],
]);
c3_assert(count($dup['entries']) === 1, 'manifest drops duplicate id');

$junk = birkly_validate_plugin_role_permissions_manifest('c3_fixture', 'not-array');
c3_assert($junk['entries'] === [], 'manifest rejects junk type');

// --- Bootstrap fixture plugin registry ---
birkly_plugin_role_permissions_reset_cache();
$GLOBALS['birkly_plugins'] = [
    'c3_fixture' => [
        'id' => 'c3_fixture',
        'path' => $fixtureDir,
        'name' => 'C3 fixture',
        'active' => true,
        'role_permissions' => json_decode(
            (string) file_get_contents($fixtureDir . '/plugin.json'),
            true
        )['role_permissions'],
    ],
    'c3_inactive' => [
        'id' => 'c3_inactive',
        'path' => $fixtureDir,
        'name' => 'Inactive',
        'active' => false,
        'role_permissions' => [
            ['id' => 'c3_inactive.view', 'label' => 'Inactive view', 'defaults' => ['editor' => true]],
        ],
    ],
];

$registry = birkly_plugin_role_permissions_registry();
c3_assert(isset($registry['c3_fixture']) && count($registry['c3_fixture']) === 2, 'registry loads fixture caps');

$tmpRoot = sys_get_temp_dir() . '/birkly-c3-' . bin2hex(random_bytes(4));
mkdir($tmpRoot . '/settings', 0755, true);
$roles = [
    [
        'id' => 'editor',
        'name' => 'Editor',
        'permissions' => ['collections' => ['view', 'edit', 'create', 'delete']],
        'plugin_access' => ['mode' => 'all_except', 'deny' => ['c3_fixture']],
    ],
    [
        'id' => 'author',
        'name' => 'Author',
        'permissions' => ['collections' => ['view', 'edit', 'create']],
        'plugin_role_permissions' => [
            'c3_fixture' => ['c3_fixture.edit' => true],
        ],
    ],
    [
        'id' => 'viewer',
        'name' => 'Viewer',
        'permissions' => ['collections' => ['view']],
        'plugin_role_permissions' => [
            'c3_fixture' => ['c3_fixture.view' => false],
        ],
    ],
    [
        'id' => 'custom_no_defaults',
        'name' => 'Custom',
        'permissions' => ['collections' => ['view']],
    ],
    [
        'id' => 'admin',
        'name' => 'Admin',
        'permissions' => ['*' => ['view', 'edit', 'create', 'delete']],
        'plugin_role_permissions' => [
            'c3_fixture' => ['c3_fixture.view' => false],
        ],
    ],
];
file_put_contents($tmpRoot . '/settings/roles.json', json_encode($roles, JSON_THROW_ON_ERROR));
$GLOBALS['__birkly_project_root'] = $tmpRoot;

// Resolution order
c3_assert(checkPermission(['role' => 'admin'], 'c3_fixture.view'), 'admin is all-access for plugin caps');
c3_assert(checkPermission(['role' => 'editor'], 'c3_fixture.view') === false, 'plugin_access deny blocks capability');
c3_assert(checkPermission(['role' => 'author'], 'c3_fixture.edit'), 'explicit true on author');
c3_assert(checkPermission(['role' => 'author'], 'c3_fixture.view') === false, 'author default false for view');
c3_assert(checkPermission(['role' => 'viewer'], 'c3_fixture.view') === false, 'viewer explicit false for view');
c3_assert(checkPermission(['role' => 'editor'], 'c3_fixture.undeclared') === false, 'undeclared cap is false');
$GLOBALS['birkly_plugins']['c3_fixture']['active'] = false;
birkly_plugin_role_permissions_reset_cache();
c3_assert(checkPermission(['role' => 'author'], 'c3_fixture.edit') === false, 'inactive plugin denies caps');
$GLOBALS['birkly_plugins']['c3_fixture']['active'] = true;
birkly_plugin_role_permissions_reset_cache();

c3_assert(checkPermission(['role' => 'custom_no_defaults'], 'c3_fixture.view') === false, 'custom role without explicit/default');

// AI user uses effective role + authorizer permissions for core, role id for plugin caps
$aiViewer = ['role' => 'viewer', 'permissions' => getPermissionsForRole('admin')];
c3_assert(checkPermission($aiViewer, 'manage_users') === true, 'AI explicit perms still work for core');
c3_assert(checkPermission($aiViewer, 'c3_fixture.view') === false, 'AI plugin cap uses role not elevated core perms');

// Role sanitization: preserve inactive + drop unknown
$existing = [
    'id' => 'editor',
    'permissions' => ['collections' => ['view']],
    'plugin_role_permissions' => [
        'c3_inactive' => ['c3_inactive.view' => false],
        'c3_fixture' => ['c3_fixture.view' => true, 'c3_fixture.edit' => true],
    ],
];
$incoming = [
    'id' => 'editor',
    'permissions' => ['collections' => ['view']],
    'plugin_role_permissions' => [
        'c3_fixture' => [
            'c3_fixture.view' => true,
            'c3_fixture.edit' => false,
            'c3_fixture.unknown_new' => true,
        ],
    ],
];
$sanitized = birkly_sanitize_role_for_save($incoming, $existing);
c3_assert(
    ($sanitized['plugin_role_permissions']['c3_inactive']['c3_inactive.view'] ?? null) === false,
    'sanitize keeps inactive plugin stored cap'
);
c3_assert(
    ($sanitized['plugin_role_permissions']['c3_fixture']['c3_fixture.edit'] ?? null) === false,
    'sanitize accepts explicit false'
);
c3_assert(!isset($sanitized['plugin_role_permissions']['c3_fixture']['c3_fixture.unknown_new']), 'sanitize drops unknown new cap');

$adminSan = birkly_sanitize_role_for_save([
    'id' => 'admin',
    'plugin_role_permissions' => ['c3_fixture' => ['c3_fixture.view' => false]],
], $existing);
c3_assert(($adminSan['plugin_role_permissions']['c3_fixture']['c3_fixture.view'] ?? null) === true, 'admin cannot be denied plugin cap');

// No-change proof for core permissions (no production role_permissions manifests loaded)
birkly_plugin_role_permissions_reset_cache();
$GLOBALS['birkly_plugins'] = [];
$GLOBALS['__birkly_project_root'] = $tmpRoot;

$corePermissions = [
    'read', 'write', 'delete', 'upload', 'read_media', 'manage_content', 'manage_media',
    'manage_plugins', 'manage_settings', 'manage_users', 'read_private_files', 'manage_private_files',
];
$coreRoles = ['admin', 'editor', 'author', 'viewer'];
$tableBefore = [];
foreach ($coreRoles as $roleId) {
    foreach ($corePermissions as $perm) {
        $tableBefore[$roleId][$perm] = checkPermission(['role' => $roleId], $perm);
    }
}
// Simulate unchanged role save round-trip (editor without plugin_role_permissions key)
$editorRole = null;
foreach ($roles as $r) {
    if (($r['id'] ?? '') === 'editor') {
        $editorRole = $r;
        break;
    }
}
$roundTrip = birkly_sanitize_role_for_save([
    'id' => 'editor',
    'name' => 'Editor',
    'permissions' => $editorRole['permissions'],
    'plugin_access' => $editorRole['plugin_access'],
], $editorRole);
c3_assert(!isset($roundTrip['plugin_role_permissions']), 'unchanged editor save omits plugin_role_permissions');

$rolesAfter = json_decode((string) file_get_contents($tmpRoot . '/settings/roles.json'), true);
$editorAfter = null;
foreach ($rolesAfter as $r) {
    if (($r['id'] ?? '') === 'editor') {
        $editorAfter = $r;
        break;
    }
}
c3_assert(json_encode($editorAfter) === json_encode($editorRole), 'roles.json untouched by sanitize-only round-trip');

foreach ($coreRoles as $roleId) {
    foreach ($corePermissions as $perm) {
        $now = checkPermission(['role' => $roleId], $perm);
        c3_assert($now === $tableBefore[$roleId][$perm], "core permission unchanged {$roleId}/{$perm}");
    }
}

// plugin_access: inactive plugin deny survives save when not shown in the form
birkly_plugin_role_permissions_reset_cache();
$GLOBALS['birkly_plugins'] = [
    'commerce' => [
        'id' => 'commerce',
        'name' => 'Commerce',
        'active' => false,
        'path' => $fixtureDir,
    ],
    'c3_fixture' => [
        'id' => 'c3_fixture',
        'name' => 'C3 fixture',
        'active' => true,
        'path' => $fixtureDir,
        'role_permissions' => json_decode((string) file_get_contents($fixtureDir . '/plugin.json'), true)['role_permissions'],
    ],
];
$editorWithCommerceDeny = [
    'id' => 'editor',
    'permissions' => ['collections' => ['view']],
    'plugin_access' => ['mode' => 'all_except', 'deny' => ['commerce', 'c3_fixture']],
];
$uiAllAccess = birkly_sanitize_role_for_save([
    'id' => 'editor',
    'permissions' => ['collections' => ['view']],
    'plugin_access' => ['mode' => 'all'],
], $editorWithCommerceDeny);
c3_assert(
    in_array('commerce', $uiAllAccess['plugin_access']['deny'] ?? [], true),
    'sanitize preserves deny for inactive commerce when UI sends mode all'
);
c3_assert(
    !in_array('c3_fixture', $uiAllAccess['plugin_access']['deny'] ?? [], true),
    'active plugin deny may be cleared when UI allows all active plugins'
);
$uiEmptyDeny = birkly_sanitize_role_for_save([
    'id' => 'editor',
    'permissions' => ['collections' => ['view']],
    'plugin_access' => ['mode' => 'all_except', 'deny' => []],
], $editorWithCommerceDeny);
c3_assert(
    in_array('commerce', $uiEmptyDeny['plugin_access']['deny'] ?? [], true),
    'sanitize merges inactive commerce into empty deny list'
);

echo "plugin_role_permissions_test: PASS\n";