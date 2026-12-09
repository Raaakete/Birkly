<?php

declare(strict_types=1);

$root = dirname(__DIR__);
require_once $root . '/core/plugins.php';
require_once $root . '/core/plugins/capabilities.php';
require_once $root . '/core/plugins/health.php';

$errors = [];

$mapped = birkly_normalize_plugin_capability_names([
    'access_commerce_shelf' => ['description' => 'Commerce shelf'],
    'access_payment_shelf' => ['description' => 'Payments'],
]);
if ($mapped !== ['access_commerce_shelf', 'access_payment_shelf']) {
    $errors[] = 'capability map keys should normalize to names';
}

$list = birkly_normalize_plugin_capability_names(['read_entries', 'write_entries']);
if ($list !== ['read_entries', 'write_entries']) {
    $errors[] = 'capability list should pass through';
}

$settingsDir = sys_get_temp_dir() . '/birkly-health-settings-' . uniqid();
mkdir($settingsDir, 0755, true);
$GLOBALS['__birkly_plugin_settings_dir'] = $settingsDir;
require_once $root . '/core/plugins/permissions.php';

$fixtureDir = sys_get_temp_dir() . '/birkly-health-ux-' . uniqid();
mkdir($fixtureDir, 0755, true);
$metadata = [
    'name' => 'Capability fixture',
    'version' => '1.0.0',
    'capabilities' => [
        'access_commerce_shelf' => ['description' => 'Shelf'],
        'access_payment_shelf' => ['description' => 'Pay'],
    ],
    'dependencies' => [
        'services' => [
            ['id' => 'commerce_shelf', 'required' => false],
        ],
    ],
];
file_put_contents($fixtureDir . '/plugin.json', json_encode($metadata, JSON_THROW_ON_ERROR));
file_put_contents($fixtureDir . '/plugin.php', "<?php\n");
$GLOBALS['birkly_plugins'] = [
    'user_management' => [
        'path' => $fixtureDir,
        'version' => '1.0.0',
        'active' => true,
        'capabilities' => $metadata['capabilities'],
    ],
];
$GLOBALS['haru_plugin_services'] = [];
set_plugin_permissions('user_management', [
    'global' => ['access_commerce_shelf', 'access_payment_shelf'],
]);

$health = birkly_plugin_health_check('user_management');
if (($health['level'] ?? '') !== 'ok') {
    $errors[] = 'declared keyed capabilities with grants should be healthy, got level ' . ($health['level'] ?? '');
}
if (($health['status'] ?? '') !== 'healthy') {
    $errors[] = 'expected healthy status';
}
if (!empty($health['summary'])) {
    $errors[] = 'healthy plugin should not have summary';
}

$undeclaredDir = sys_get_temp_dir() . '/birkly-health-undeclared-' . uniqid();
mkdir($undeclaredDir, 0755, true);
file_put_contents($undeclaredDir . '/plugin.json', json_encode([
    'name' => 'Undeclared cap',
    'version' => '1.0.0',
    'capabilities' => [],
], JSON_THROW_ON_ERROR));
file_put_contents($undeclaredDir . '/plugin.php', "<?php\n");
$GLOBALS['birkly_plugins']['undeclared_cap'] = [
    'path' => $undeclaredDir,
    'version' => '1.0.0',
    'active' => true,
    'capabilities' => [],
];
set_plugin_permissions('undeclared_cap', ['global' => ['secret_capability']]);

$undeclaredHealth = birkly_plugin_health_check('undeclared_cap');
if (($undeclaredHealth['level'] ?? '') !== 'ok') {
    $errors[] = 'undeclared granted capability should not surface owner tag';
}
if (($undeclaredHealth['undeclared_granted_capabilities'] ?? []) === []) {
    $errors[] = 'undeclared capability should appear in technical payload';
}

$GLOBALS['birkly_plugins']['events_fixture'] = [
    'path' => $fixtureDir,
    'version' => '1.0.0',
    'active' => true,
    'capabilities' => $metadata['capabilities'],
];
$GLOBALS['haru_plugin_services'] = [];
$optionalHealth = birkly_plugin_health_check('events_fixture');
if (($optionalHealth['level'] ?? '') !== 'ok') {
    $errors[] = 'optional missing service should not show tag: ' . implode('; ', $optionalHealth['technical']['warnings'] ?? []);
}

$brokenDir = sys_get_temp_dir() . '/birkly-health-broken-' . uniqid();
mkdir($brokenDir, 0755, true);
file_put_contents($brokenDir . '/plugin.php', "<?php\n");
$GLOBALS['birkly_plugins']['broken_required'] = [
    'path' => $brokenDir,
    'version' => '1.0.0',
    'active' => true,
    'capabilities' => [],
];
file_put_contents($brokenDir . '/plugin.json', json_encode([
    'name' => 'Broken',
    'version' => '1.0.0',
    'dependencies' => [
        'services' => [
            ['id' => 'missing_required_shelf', 'required' => true],
        ],
    ],
], JSON_THROW_ON_ERROR));
$broken = birkly_plugin_health_check('broken_required');
if (($broken['level'] ?? '') !== 'broken') {
    $errors[] = 'required missing service should be broken';
}
if (empty($broken['summary']['key'])) {
    $errors[] = 'broken plugin should include plain summary';
}

$GLOBALS['birkly_plugins']['missing_files'] = [
    'path' => $fixtureDir . '-missing',
    'version' => '1.0.0',
    'active' => true,
    'capabilities' => [],
];
$missing = birkly_plugin_health_check('missing_files');
if (($missing['level'] ?? '') !== 'broken') {
    $errors[] = 'missing plugin directory should be broken';
}

@unlink($fixtureDir . '/plugin.json');
@unlink($fixtureDir . '/plugin.php');
@rmdir($fixtureDir);
@unlink($undeclaredDir . '/plugin.json');
@unlink($undeclaredDir . '/plugin.php');
@rmdir($undeclaredDir);
@unlink($brokenDir . '/plugin.json');
@unlink($brokenDir . '/plugin.php');
@rmdir($brokenDir);

$js = (string) file_get_contents($root . '/admin/js/plugins-page.js');
if (strpos($js, 'hideHealth: true') === false) {
    $errors[] = 'Updates tab should pass hideHealth';
}
if (strpos($js, 'plugin-health-summary') === false) {
    $errors[] = 'installed row should render visible health summary line';
}
if (preg_match('/plugin-health-tag[^`]*title\s*=/s', $js)) {
    $errors[] = 'health tag should not rely on title tooltip';
}

if ($errors !== []) {
    fwrite(STDERR, implode("\n", $errors) . "\n");
    exit(1);
}

echo "plugin_health_ux_test: OK\n";