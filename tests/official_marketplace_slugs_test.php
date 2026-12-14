<?php

declare(strict_types=1);

$root = dirname(__DIR__);
require_once $root . '/core/cms_release_manifest.php';
require_once $root . '/core/marketplace.php';
require_once $root . '/core/marketplace/install.php';

$errors = [];

$slugs = birkly_official_marketplace_slugs_data($root);
$expectedIds = ['commerce', 'events', 'automation', 'user_management', 'studio'];
foreach ($expectedIds as $id) {
    if (!isset($slugs[$id]) || $slugs[$id] === '') {
        $errors[] = "missing official slug for {$id}";
    }
}

if (count($slugs) < 5) {
    $errors[] = 'official slug map should contain five entries, got ' . count($slugs);
}

$manifestOnlyRoot = sys_get_temp_dir() . '/birkly-slug-map-' . uniqid();
mkdir($manifestOnlyRoot . '/core', 0775, true);
mkdir($manifestOnlyRoot . '/scripts', 0775, true);
file_put_contents(
    $manifestOnlyRoot . '/scripts/cms-release-manifest.json',
    json_encode([
        'official_marketplace_slugs' => ['user_management' => 'birkly-user-management'],
    ], JSON_THROW_ON_ERROR)
);
$fallback = birkly_official_marketplace_slugs_data($manifestOnlyRoot);
if (($fallback['user_management'] ?? '') !== 'birkly-user-management') {
    $errors[] = 'manifest fallback slug map failed';
}
@unlink($manifestOnlyRoot . '/scripts/cms-release-manifest.json');
@rmdir($manifestOnlyRoot . '/scripts');
@rmdir($manifestOnlyRoot . '/core');
@rmdir($manifestOnlyRoot);

$zipPath = sys_get_temp_dir() . '/birkly-slug-zip-' . uniqid() . '.zip';
$zip = new ZipArchive();
if ($zip->open($zipPath, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
    $errors[] = 'cannot create test zip';
} else {
    $zip->addFromString(
        'plugin.json',
        json_encode(['name' => 'User Management', 'version' => '1.0.0'], JSON_THROW_ON_ERROR)
    );
    $zip->close();

    $resolved = birkly_marketplace_resolve_plugin_id($zipPath, 'birkly-user-management');
    if ($resolved !== 'user_management') {
        $errors[] = 'resolve plugin id expected user_management, got ' . $resolved;
    }
    @unlink($zipPath);
}

$releaseScript = $root . '/scripts/build-cms-release.sh';
if (DIRECTORY_SEPARATOR === '\\') {
    echo "official_marketplace_slugs release-zip check: skipped on Windows (needs bash + git)\n";
} elseif (is_file($releaseScript) && is_executable($releaseScript)) {
    $outZip = sys_get_temp_dir() . '/birkly-release-slug-test-' . uniqid() . '.zip';
    $cmd = 'cd ' . escapeshellarg($root) . ' && OUT=' . escapeshellarg($outZip) . ' bash scripts/build-cms-release.sh 2>&1';
    exec($cmd, $buildOut, $buildCode);
    if ($buildCode !== 0) {
        $errors[] = 'build-cms-release.sh failed: ' . implode("\n", $buildOut);
    } else {
        $staging = sys_get_temp_dir() . '/birkly-release-extract-' . uniqid();
        mkdir($staging, 0755, true);
        $extractZip = new ZipArchive();
        if ($extractZip->open($outZip) === true) {
            $extractZip->extractTo($staging);
            $extractZip->close();
            $builtSlugs = birkly_official_marketplace_slugs_data($staging);
            if (count($builtSlugs) < 5) {
                $errors[] = 'release zip missing official_marketplace_slugs.json entries';
            }
            if (!is_file($staging . '/core/official_marketplace_slugs.json')) {
                $errors[] = 'release zip does not ship core/official_marketplace_slugs.json';
            }
        } else {
            $errors[] = 'cannot open built release zip';
        }
        @unlink($outZip);
        $rii = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($staging, FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::CHILD_FIRST
        );
        foreach ($rii as $file) {
            $file->isDir() ? @rmdir($file->getPathname()) : @unlink($file->getPathname());
        }
        @rmdir($staging);
    }
}

if ($errors !== []) {
    fwrite(STDERR, implode("\n", $errors) . "\n");
    exit(1);
}

echo "official_marketplace_slugs_test: OK\n";