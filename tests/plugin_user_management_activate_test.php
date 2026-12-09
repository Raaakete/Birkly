<?php

declare(strict_types=1);

$root = dirname(__DIR__);
require_once $root . '/core/plugins.php';
require_once $root . '/core/plugins/dependencies.php';

$errors = [];

$optionalMetadata = [
    'name' => 'User Management',
    'version' => '1.1.26',
    'dependencies' => [
        'services' => [
            ['id' => 'commerce_shelf', 'version' => '1.0.0', 'provided_by' => 'commerce', 'required' => false],
            ['id' => 'payment_shelf', 'version' => '1.0.0', 'provided_by' => 'commerce', 'required' => false],
        ],
    ],
];

$GLOBALS['birkly_plugins'] = [];
$GLOBALS['haru_plugin_services'] = [];

$evaluation = birkly_evaluate_plugin_dependency_metadata($optionalMetadata);
if ($evaluation['errors'] !== []) {
    $errors[] = 'User Management without Commerce should not error: ' . implode('; ', $evaluation['errors']);
}

$fixtureDir = sys_get_temp_dir() . '/birkly-user-activate-' . uniqid();
mkdir($fixtureDir, 0755, true);
file_put_contents($fixtureDir . '/plugin.json', json_encode($optionalMetadata, JSON_THROW_ON_ERROR));
file_put_contents($fixtureDir . '/plugin.php', "<?php\n");
$GLOBALS['birkly_plugins']['user_management'] = [
    'path' => $fixtureDir,
    'version' => '1.1.26',
    'active' => false,
];

$activation = validate_plugin_activation('user_management');
if (!($activation['valid'] ?? false)) {
    $errors[] = 'validate_plugin_activation should allow user_management without commerce: '
        . implode('; ', $activation['errors'] ?? []);
}

@unlink($fixtureDir . '/plugin.json');
@unlink($fixtureDir . '/plugin.php');
@rmdir($fixtureDir);

if ($errors !== []) {
    fwrite(STDERR, implode("\n", $errors) . "\n");
    exit(1);
}

echo "plugin_user_management_activate_test: OK\n";