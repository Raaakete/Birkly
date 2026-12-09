<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/core/cms_release_manifest.php';

$tmp = sys_get_temp_dir() . '/birkly-runtime-paths-' . bin2hex(random_bytes(4));
@mkdir($tmp . '/core', 0755, true);
@mkdir($tmp . '/scripts', 0755, true);

$coreManifest = dirname(__DIR__) . '/core/cms_release_manifest.json';
if (!is_readable($coreManifest)) {
    fwrite(STDERR, "cms_release_runtime_paths_installed_test: missing shipped core manifest\n");
    exit(1);
}
copy($coreManifest, $tmp . '/core/cms_release_manifest.json');

$GLOBALS['__birkly_project_root'] = $tmp;

$paths = birkly_cms_release_runtime_paths($tmp);
$files = $paths['files'] ?? [];

$required = ['BUILD_REVISION', '0_START-HERE.html', 'VERSION'];
foreach ($required as $name) {
    if (!in_array($name, $files, true)) {
        fwrite(STDERR, "cms_release_runtime_paths_installed_test: missing {$name} in runtime files without scripts manifest\n");
        exit(1);
    }
}

if (is_file($tmp . '/scripts/cms-release-manifest.json')) {
    fwrite(STDERR, "cms_release_runtime_paths_installed_test: scripts manifest should not be present in fixture\n");
    exit(1);
}

echo "cms_release_runtime_paths_installed_test: OK\n";