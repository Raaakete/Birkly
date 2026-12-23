<?php

declare(strict_types=1);

/**
 * Admin panel entry: birkly_role_can_use_admin_panel + auth middleware gate.
 */

$root = dirname(__DIR__);
$errors = [];

function apra_fail(string $message, array &$errors): void
{
    $errors[] = $message;
    fwrite(STDERR, "FAIL $message\n");
}

require_once $root . '/core/roles.php';

$builtinExpect = [
    'admin' => true,
    'editor' => true,
    'author' => true,
    'viewer' => true,
    'superadmin' => true,
    'member' => false,
    'subscriber' => false,
    'premium' => false,
    'vip' => false,
];

foreach ($builtinExpect as $roleId => $expected) {
    $actual = birkly_role_can_use_admin_panel($roleId);
    if ($actual !== $expected) {
        apra_fail("birkly_role_can_use_admin_panel({$roleId}) expected " . ($expected ? 'true' : 'false'), $errors);
    }
}

$customProject = sys_get_temp_dir() . '/birkly-apra-roles-' . bin2hex(random_bytes(4));
mkdir($customProject . '/settings', 0755, true);
$customRoleId = 'apra-custom-reporter';
file_put_contents($customProject . '/settings/roles.json', json_encode([
    [
        'id' => $customRoleId,
        'name' => 'Custom reporter',
        'permissions' => ['read'],
    ],
], JSON_THROW_ON_ERROR));
$customRunner = tempnam(sys_get_temp_dir(), 'apra_custom');
$customScript = $customRunner . '.php';
rename($customRunner, $customScript);
file_put_contents($customScript, '<?php
$GLOBALS["__birkly_project_root"] = ' . var_export($customProject, true) . ';
require ' . var_export($root . '/core/roles.php', true) . ';
echo birkly_role_can_use_admin_panel(' . var_export($customRoleId, true) . ') ? "1" : "0";
');
$customOut = shell_exec(PHP_BINARY . ' ' . escapeshellarg($customScript));
@unlink($customScript);
if (trim((string) $customOut) !== '1') {
    apra_fail('custom CMS role from roles.json should allow admin panel', $errors);
}

// Middleware uses the same helper (see admin/auth_middleware.php).
$panelGateCases = ['author' => true, 'member' => false];
foreach ($panelGateCases as $roleId => $mayEnter) {
  if (birkly_role_can_use_admin_panel($roleId) !== $mayEnter) {
    apra_fail('admin panel gate mismatch for role ' . $roleId, $errors);
  }
}

if ($errors !== []) {
    fwrite(STDERR, count($errors) . " failure(s)\n");
    exit(1);
}

echo "admin_panel_role_access_test ok\n";