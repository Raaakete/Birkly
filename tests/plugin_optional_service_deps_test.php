<?php

declare(strict_types=1);

$root = dirname(__DIR__);
require_once $root . '/core/plugins/dependencies.php';
require_once $root . '/core/plugins.php';
require_once $root . '/core/plugins/health.php';

$errors = [];

$metadata = [
    'name' => 'Optional services fixture',
    'version' => '1.0.0',
    'dependencies' => [
        'services' => [
            ['id' => 'commerce_shelf', 'version' => '1.0.0', 'provided_by' => 'commerce', 'required' => false],
            ['id' => 'payment_shelf', 'version' => '1.0.0', 'provided_by' => 'commerce', 'required' => false],
        ],
    ],
];

$GLOBALS['birkly_plugins'] = [];
$GLOBALS['haru_plugin_services'] = [];

$result = birkly_evaluate_plugin_dependency_metadata($metadata);
if ($result['errors'] !== []) {
    $errors[] = 'optional missing services should not error: ' . implode('; ', $result['errors']);
}
if ($result['warnings'] === []) {
    $errors[] = 'optional missing services should produce warnings';
}

$requiredMetadata = [
    'name' => 'Required service fixture',
    'version' => '1.0.0',
    'dependencies' => [
        'services' => [
            ['id' => 'commerce_shelf', 'version' => '1.0.0', 'required' => true],
        ],
    ],
];
$requiredResult = birkly_evaluate_plugin_dependency_metadata($requiredMetadata);
if ($requiredResult['errors'] === []) {
    $errors[] = 'required missing service should error';
}

$fixtureDir = sys_get_temp_dir() . '/birkly-dep-preflight-' . uniqid();
mkdir($fixtureDir, 0755, true);
file_put_contents(
    $fixtureDir . '/plugin.json',
    json_encode([
        'name' => 'Hub preflight',
        'version' => '2.0.0',
        'dependencies' => [
            'services' => [
                ['id' => 'missing_required_shelf', 'version' => '1.0.0', 'required' => true],
            ],
        ],
    ], JSON_THROW_ON_ERROR)
);

$preflightErrors = birkly_plugin_required_dependency_errors_from_metadata(
    json_decode((string) file_get_contents($fixtureDir . '/plugin.json'), true)
);
if ($preflightErrors === []) {
    $errors[] = 'preflight should catch required missing service from metadata';
}

$existingPluginDir = sys_get_temp_dir() . '/birkly-user-mgmt-health-' . uniqid();
mkdir($existingPluginDir, 0755, true);
file_put_contents(
    $existingPluginDir . '/plugin.json',
    json_encode($metadata, JSON_THROW_ON_ERROR)
);
file_put_contents($existingPluginDir . '/plugin.php', "<?php\n");
$GLOBALS['birkly_plugins'] = [
    'user_management' => [
        'path' => $existingPluginDir,
        'version' => '1.0.0',
        'active' => true,
    ],
];

$health = birkly_plugin_health_check('user_management');
if (($health['status'] ?? '') === 'error') {
    $errors[] = 'user_management without commerce should not be error status';
}
if (!in_array($health['status'] ?? '', ['healthy', 'warning'], true)) {
    $errors[] = 'unexpected health status: ' . ($health['status'] ?? '');
}

@unlink($fixtureDir . '/plugin.json');
@rmdir($fixtureDir);
@unlink($existingPluginDir . '/plugin.json');
@unlink($existingPluginDir . '/plugin.php');
@rmdir($existingPluginDir);

if ($errors !== []) {
    fwrite(STDERR, implode("\n", $errors) . "\n");
    exit(1);
}

echo "plugin_optional_service_deps_test: OK\n";