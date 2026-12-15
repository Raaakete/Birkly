<?php

declare(strict_types=1);

$root = dirname(__DIR__);
require_once $root . '/api/auth.php';
require_once $root . '/api/ai_helpers.php';
require_once $root . '/core/roles.php';
require_once $root . '/core/plugin_role_permissions.php';
require_once $root . '/core/plugin_role_permissions_legacy.php';
require_once $root . '/core/i18n.php';
I18n::init();
I18n::setLanguage('en');

function c32_assert(bool $ok, string $label): void
{
    if (!$ok) {
        fwrite(STDERR, "FAIL: {$label}\n");
        exit(1);
    }
    echo "OK: {$label}\n";
}

$legacyDir = $root . '/tests/fixtures/c3_legacy_fixture';
$legacyMeta = json_decode((string) file_get_contents($legacyDir . '/plugin.json'), true);

// Invalid legacy manifest
$invalid = birkly_validate_plugin_role_permissions_legacy_manifest(
    'c3_legacy_fixture',
    'not_a_real_permission',
    ['c3_legacy_fixture.view' => true],
    ['c3_legacy_fixture.view']
);
c32_assert($invalid['config'] === null, 'invalid legacy_permission dropped');
c32_assert($invalid['warnings'] !== [], 'invalid legacy warns');

$tmpdir = sys_get_temp_dir() . '/birkly-c32-' . bin2hex(random_bytes(4));
mkdir($tmpdir . '/settings', 0755, true);
mkdir($tmpdir . '/users', 0755, true);
$GLOBALS['__birkly_project_root'] = $tmpdir;

function c32_write_roles(array $roles): void
{
    global $tmpdir;
    file_put_contents($tmpdir . '/settings/roles.json', json_encode($roles, JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT));
}

function c32_read_roles(): array
{
    global $tmpdir;
    return json_decode((string) file_get_contents($tmpdir . '/settings/roles.json'), true);
}

function c32_bootstrap_plugins(array $extra = []): void
{
    global $legacyDir, $legacyMeta;
    $GLOBALS['haru_plugins_loaded'] = true;
    if (!function_exists('get_all_plugins')) {
        function get_all_plugins(): array
        {
            global $birkly_plugins;

            return is_array($birkly_plugins) ? $birkly_plugins : [];
        }
    }
    birkly_plugin_role_permissions_legacy_reset();
    $GLOBALS['birkly_plugins'] = array_merge([
        'c3_legacy_fixture' => [
            'id' => 'c3_legacy_fixture',
            'path' => $legacyDir,
            'name' => 'Legacy fixture',
            'version' => '1.0.0',
            'active' => true,
            'role_permissions' => $legacyMeta['role_permissions'],
            'legacy_permission' => $legacyMeta['legacy_permission'],
            'legacy_implied_plugin_permissions' => $legacyMeta['legacy_implied_plugin_permissions'],
        ],
    ], $extra);
}

$defaultRoles = birkly_default_roles();

// security log when log.php is not preloaded (before any migration runs in this process)
c32_assert(!function_exists('log_security_event'), 'log.php not preloaded in test harness');
$rolesLog = $defaultRoles;
$rolesLog[] = [
    'id' => 'custom-log',
    'name' => 'Custom log',
    'permissions' => ['collections' => ['view', 'edit', 'create', 'delete']],
];
c32_write_roles($rolesLog);
$rootLog = $root . '/logs/security.log';
$logBefore = is_file($rootLog) ? (string) file_get_contents($rootLog) : '';
c32_bootstrap_plugins();
c32_assert(birkly_plugin_role_permissions_run_legacy_migration_for_plugin('c3_legacy_fixture'), 'migration logs when log.php not preloaded');
c32_assert(function_exists('log_security_event'), 'migration loads log.php');
$logAfter = is_file($rootLog) ? (string) file_get_contents($rootLog) : '';
c32_assert(str_contains($logAfter, 'plugin_role_permissions_legacy_migrated'), 'security log entry written on migration');
c32_assert($logAfter !== $logBefore, 'security log grew after migration');
@unlink($tmpdir . '/settings/plugin_role_permissions_migrations.json');
@unlink($tmpdir . '/settings/plugin_role_permissions_review.json');
@unlink($tmpdir . '/settings/roles.json');

// (a) default roles without roles.json on disk — migration runs, builtin notice only, no roles file created
@unlink($tmpdir . '/settings/roles.json');
file_put_contents($tmpdir . '/users/' . md5('author@test.example') . '.json', json_encode([
    'email' => 'author@test.example',
    'password' => password_hash('x', PASSWORD_DEFAULT),
    'role' => 'author',
], JSON_THROW_ON_ERROR));

c32_bootstrap_plugins();
c32_assert(!is_file($tmpdir . '/settings/roles.json'), 'scenario a starts without roles.json');
c32_assert(birkly_plugin_role_permissions_run_legacy_migration_for_plugin('c3_legacy_fixture'), 'migration runs first time');
c32_assert(!is_file($tmpdir . '/settings/roles.json'), 'scenario a does not create roles.json when only builtin notice');
c32_write_roles($defaultRoles);
$review = birkly_plugin_role_permissions_read_review();
c32_assert(!empty($review['plugins']['c3_legacy_fixture']), 'review snapshot stored');
c32_assert(!empty($review['plugins']['c3_legacy_fixture']['builtin_lost']), 'author lost-access line when user exists');
$notice = birkly_plugin_role_permissions_review_notice_for_admin();
c32_assert($notice !== null && !empty($notice['builtin_lost']), 'notice includes builtin lost');
$lostLine = birkly_plugin_role_permissions_review_builtin_lost_line($notice['builtin_lost'][0]);
c32_assert(str_contains($lostLine, 'Author') && str_contains($lostLine, 'Legacy fixture'), 'builtin lost line built from lang data');
c32_assert(checkPermission(['role' => 'author'], 'c3_legacy_fixture.view') === false, 'author effective false after migration');

// second run idempotent
$rolesBefore = c32_read_roles();
$migrationsBefore = file_get_contents($tmpdir . '/settings/plugin_role_permissions_migrations.json');
c32_assert(!birkly_plugin_role_permissions_run_legacy_migration_for_plugin('c3_legacy_fixture'), 'second run skips');
c32_assert(c32_read_roles() === $rolesBefore, 'second run does not change roles');
c32_assert(file_get_contents($tmpdir . '/settings/plugin_role_permissions_migrations.json') === $migrationsBefore, 'migrations unchanged');

// (b) editor/viewer deny plugin
@unlink($tmpdir . '/settings/plugin_role_permissions_migrations.json');
@unlink($tmpdir . '/settings/plugin_role_permissions_review.json');
$rolesB = $defaultRoles;
foreach ($rolesB as $i => $role) {
    if (($role['id'] ?? '') === 'editor' || ($role['id'] ?? '') === 'viewer') {
        $rolesB[$i]['plugin_access'] = ['mode' => 'all_except', 'deny' => ['c3_legacy_fixture']];
    }
}
c32_write_roles($rolesB);
c32_bootstrap_plugins();
birkly_plugin_role_permissions_migration_done('c3_legacy_fixture'); // reset internal - delete migrations file already
c32_assert(!birkly_plugin_role_permissions_migration_done('c3_legacy_fixture'), 'migrations reset for scenario b');
c32_assert(birkly_plugin_role_permissions_run_legacy_migration_for_plugin('c3_legacy_fixture'), 'migration b runs');
$noticeB = birkly_plugin_role_permissions_read_review();
$builtinLostB = $noticeB['plugins']['c3_legacy_fixture']['builtin_lost'] ?? [];
foreach ($builtinLostB as $row) {
    c32_assert(($row['role_id'] ?? '') !== 'editor', 'editor hidden plugin not in lost list');
    c32_assert(($row['role_id'] ?? '') !== 'viewer', 'viewer hidden plugin not in lost list');
}
c32_assert(!checkPermission(['role' => 'editor'], 'c3_legacy_fixture.view'), 'editor deny still blocks');

// (c) custom roles
@unlink($tmpdir . '/settings/plugin_role_permissions_migrations.json');
@unlink($tmpdir . '/settings/plugin_role_permissions_review.json');
$rolesC = [
    $defaultRoles[0],
    $defaultRoles[1],
    $defaultRoles[2],
    $defaultRoles[3],
    [
        'id' => 'custom-with-content',
        'name' => 'Custom content',
        'permissions' => ['collections' => ['view', 'edit', 'create', 'delete'], 'media' => ['view', 'edit', 'create']],
    ],
    [
        'id' => 'custom-no-content',
        'name' => 'Custom read',
        'permissions' => ['collections' => ['view']],
    ],
    [
        'id' => 'custom-hidden',
        'name' => 'Custom hidden',
        'permissions' => ['collections' => ['view', 'edit', 'create', 'delete']],
        'plugin_access' => ['mode' => 'all_except', 'deny' => ['c3_legacy_fixture']],
    ],
    [
        'id' => 'custom-explicit-off',
        'name' => 'Custom explicit',
        'permissions' => ['collections' => ['view', 'edit', 'create', 'delete']],
        'plugin_role_permissions' => [
            'c3_legacy_fixture' => ['c3_legacy_fixture.view' => false],
        ],
    ],
];
c32_write_roles($rolesC);
c32_bootstrap_plugins();
c32_assert(birkly_plugin_role_permissions_run_legacy_migration_for_plugin('c3_legacy_fixture'), 'migration c runs');
$rolesAfterC = c32_read_roles();
$byId = [];
foreach ($rolesAfterC as $role) {
    $byId[$role['id']] = $role;
}
c32_assert(
    ($byId['custom-with-content']['plugin_role_permissions']['c3_legacy_fixture']['c3_legacy_fixture.view'] ?? null) === true,
    'custom with manage_content gets implied view'
);
c32_assert(
    isset($byId['custom-with-content']['plugin_role_permissions']['c3_legacy_fixture']['c3_legacy_fixture.edit_powerful']) === false,
    'edit_powerful not implied'
);
c32_assert(
    !isset($byId['custom-no-content']['plugin_role_permissions']['c3_legacy_fixture']),
    'custom without manage_content gets nothing'
);
c32_assert(
    !isset($byId['custom-hidden']['plugin_role_permissions']['c3_legacy_fixture']),
    'custom hidden plugin gets nothing'
);
c32_assert(
    ($byId['custom-explicit-off']['plugin_role_permissions']['c3_legacy_fixture']['c3_legacy_fixture.view'] ?? null) === false,
    'explicit false preserved'
);
c32_assert(
    checkPermission(['role' => 'custom-with-content'], 'c3_legacy_fixture.publish'),
    'custom effective check publish'
);
$keptLine = birkly_plugin_role_permissions_review_custom_kept_line([
    'role_name' => 'Custom content',
    'caps' => ['c3_legacy_fixture.view', 'c3_legacy_fixture.edit'],
]);
c32_assert(str_contains($keptLine, 'View') && str_contains($keptLine, 'Edit'), 'custom kept line uses cap labels not ids');
c32_assert(!str_contains($keptLine, 'c3_legacy_fixture.view'), 'custom kept line hides raw cap ids');

// custom role created after migration
@unlink($tmpdir . '/settings/plugin_role_permissions_migrations.json');
@unlink($tmpdir . '/settings/plugin_role_permissions_review.json');
c32_write_roles($rolesC);
c32_bootstrap_plugins();
birkly_plugin_role_permissions_run_legacy_migration_for_plugin('c3_legacy_fixture');
$rolesAfterFirst = c32_read_roles();
$rolesAfterFirst[] = [
    'id' => 'custom-late',
    'name' => 'Late custom',
    'permissions' => ['collections' => ['view', 'edit', 'create', 'delete']],
];
c32_write_roles($rolesAfterFirst);
c32_assert(!birkly_plugin_role_permissions_run_legacy_migration_for_plugin('c3_legacy_fixture'), 'no second migration for late role');
$lateRole = null;
foreach (c32_read_roles() as $r) {
    if (($r['id'] ?? '') === 'custom-late') {
        $lateRole = $r;
        break;
    }
}
c32_assert($lateRole !== null && !isset($lateRole['plugin_role_permissions']['c3_legacy_fixture']), 'late custom role not backfilled');

// dismiss notice
c32_assert(birkly_plugin_role_permissions_dismiss_review('admin@test'), 'dismiss review');
c32_assert(birkly_plugin_role_permissions_review_notice_for_admin() === null, 'notice hidden after dismiss');

// no-change proof without legacy manifest
birkly_plugin_role_permissions_legacy_reset();
$GLOBALS['birkly_plugins'] = [
    'c3_fixture' => [
        'id' => 'c3_fixture',
        'path' => $root . '/tests/fixtures/c3_fixture',
        'active' => true,
        'role_permissions' => json_decode(
            (string) file_get_contents($root . '/tests/fixtures/c3_fixture/plugin.json'),
            true
        )['role_permissions'],
    ],
];
@unlink($tmpdir . '/settings/plugin_role_permissions_migrations.json');
@unlink($tmpdir . '/settings/plugin_role_permissions_review.json');
$corePerms = ['read', 'write', 'manage_content', 'manage_users', 'manage_plugins'];
$coreRoles = ['admin', 'editor', 'author', 'viewer'];
$table = [];
foreach ($coreRoles as $roleId) {
    foreach ($corePerms as $perm) {
        $table[$roleId][$perm] = checkPermission(['role' => $roleId], $perm);
    }
}
c32_assert(birkly_plugin_role_permissions_legacy_registry() === [], 'no legacy registry without manifest fields');
$rolesSnapshot = c32_read_roles();
c32_assert(!is_file($tmpdir . '/settings/plugin_role_permissions_migrations.json'), 'no migrations file without legacy');
foreach ($coreRoles as $roleId) {
    foreach ($corePerms as $perm) {
        c32_assert(
            checkPermission(['role' => $roleId], $perm) === $table[$roleId][$perm],
            "no-change core {$roleId}/{$perm}"
        );
    }
}
c32_assert(c32_read_roles() === $rolesSnapshot, 'roles unchanged without legacy migration');

echo "plugin_role_permissions_legacy_test: PASS\n";