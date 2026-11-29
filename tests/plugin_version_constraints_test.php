<?php
/**
 * Plugin Birkly version constraints (alpha/beta + requires_birkly).
 */

declare(strict_types=1);

$root = dirname(__DIR__);
require_once $root . '/core/plugins/version_constraints.php';
require_once $root . '/core/plugins/dependencies.php';
require_once $root . '/core/platform_ops.php';

$errors = [];

if (!birkly_version_satisfies_constraint('8.2.0', '>=8.1')) {
    $errors[] = 'PHP-style >= constraint should pass';
}
if (birkly_version_satisfies_constraint('8.0.1', '>=8.1')) {
    $errors[] = 'PHP-style >= constraint should fail below minimum';
}
if (!birkly_version_satisfies_constraint('1.0.1-p86.2', '>=1.0.0')) {
    $errors[] = 'Pre-release CMS tag should satisfy >=1.0.0';
}

foreach ([
    '1.0.0' => '>=1.0.0',
    ' 1.2 ' => '>=1.2',
    '^1.0.0' => '^1.0.0',
    '=1.0.0' => '=1.0.0',
    '>=2.0' => '>=2.0',
    '*' => '*',
    '' => '',
] as $in => $want) {
    $got = birkly_minimum_version_constraint((string) $in);
    if ($got !== $want) {
        $errors[] = 'minimum constraint for ' . var_export($in, true) . ' should be ' . $want . ', got ' . $got;
    }
}

$commerceMetaPath = $root . '/plugins/commerce/plugin.json';
if (!is_file($commerceMetaPath)) {
    echo "SKIP commerce fixture: plugins/commerce/plugin.json not present (optional alongside clone).\n";
} else {
    $commerceMeta = json_decode((string) file_get_contents($commerceMetaPath), true);
    if (!is_array($commerceMeta)) {
        $errors[] = 'commerce plugin.json invalid';
    } else {
        $constraint = birkly_plugin_birkly_constraint_from_metadata($commerceMeta);
        if ($constraint !== '>=0.1.0') {
            $errors[] = 'commerce should use requires_birkly (>=0.1.0), got ' . var_export($constraint, true);
        }
        if (!birkly_version_satisfies_constraint('1.0.0', $constraint ?? '')) {
            $errors[] = '1.0.0 should satisfy commerce requires_birkly';
        }
    }
}

$versionFile = $root . '/VERSION';
$originalVersion = is_file($versionFile) ? (string) file_get_contents($versionFile) : null;
file_put_contents($versionFile, "0.0.1\n");
$GLOBALS['__birkly_platform_config'] = ['release_channel' => 'alpha'];

$compat = birkly_cms_version_for_plugin_compat();
if ($compat !== '1.1.0') {
    $errors[] = '0.0.1 dev/alpha label should floor compat version to 1.1.0, got ' . $compat;
}

file_put_contents($versionFile, "0.0.2\n");
$compat002 = birkly_cms_version_for_plugin_compat();
if ($compat002 !== '1.1.0') {
    $errors[] = '0.0.2 distribution label should floor compat version to 1.1.0 for Hub updates, got ' . $compat002;
}

$GLOBALS['__birkly_platform_config'] = ['release_channel' => 'stable'];
file_put_contents($versionFile, "0.0.1\n");
$compatStable = birkly_cms_version_for_plugin_compat();
if ($compatStable !== '1.1.0') {
    $errors[] = 'stable 0.0.1 sentinel should use 1.1.0 for plugin compat, got ' . $compatStable;
}

file_put_contents($versionFile, "0.0.9\n");
$GLOBALS['__birkly_platform_config'] = ['release_channel' => 'alpha'];
$compatPre = birkly_cms_version_for_plugin_compat();
if ($compatPre !== '1.0.0') {
    $errors[] = 'alpha 0.0.9 should floor compat version to 1.0.0, got ' . $compatPre;
}

if ($originalVersion !== null) {
    file_put_contents($versionFile, $originalVersion);
} else {
    @unlink($versionFile);
}
unset($GLOBALS['__birkly_platform_config']);

require_once $root . '/core/plugins.php';
load_plugins();

$fixtureDir = sys_get_temp_dir() . '/birkly-dep-fixture-' . getmypid();
@mkdir($fixtureDir, 0755, true);
file_put_contents($fixtureDir . '/plugin.json', json_encode([
    'name' => 'Dependency fixture',
    'version' => '1.0.0',
    'dependencies' => ['plugins' => [
        ['id' => 'fixture_dep_minimum', 'version' => '1.0.0', 'required' => false],
        ['id' => 'fixture_dep_exact', 'version' => '=1.0.0', 'required' => false],
    ]],
]));
$savedRegistry = $GLOBALS['birkly_plugins'] ?? null;
$GLOBALS['birkly_plugins'] = [
    'fixture_consumer' => ['path' => $fixtureDir, 'version' => '1.0.0', 'active' => true],
    'fixture_dep_minimum' => ['version' => '1.0.109', 'active' => true],
    'fixture_dep_exact' => ['version' => '1.0.109', 'active' => true],
];
$fixtureErrors = check_plugin_dependencies('fixture_consumer');
if (array_filter($fixtureErrors, static fn ($m) => str_contains($m, 'fixture_dep_minimum')) !== []) {
    $errors[] = 'bare dependency version 1.0.0 should accept 1.0.109: ' . implode('; ', $fixtureErrors);
}
if (array_filter($fixtureErrors, static fn ($m) => str_contains($m, 'fixture_dep_exact')) === []) {
    $errors[] = 'explicit =1.0.0 dependency should reject 1.0.109';
}
$GLOBALS['birkly_plugins'] = $savedRegistry;
@unlink($fixtureDir . '/plugin.json');
@rmdir($fixtureDir);

$GLOBALS['__birkly_platform_config'] = ['release_channel' => 'alpha'];
file_put_contents($versionFile, "0.0.1\n");

$depErrors = check_plugin_dependencies('commerce');
foreach ($depErrors as $msg) {
    if (str_contains($msg, 'Birkly version mismatch')) {
        $errors[] = 'commerce on alpha 0.0.1 should not fail Birkly version: ' . $msg;
        break;
    }
}

if ($originalVersion !== null) {
    file_put_contents($versionFile, $originalVersion);
} else {
    @unlink($versionFile);
}
unset($GLOBALS['__birkly_platform_config']);

if ($errors !== []) {
    fwrite(STDERR, implode("\n", $errors) . "\n");
    exit(1);
}

echo "plugin_version_constraints_test: OK\n";
