<?php
/**
 * Release manifest helpers (scripts/cms-release-manifest.json).
 */

declare(strict_types=1);

/**
 * @return list<string> Manifest candidates (installed sites use core/; dev repo uses scripts/).
 */
function birkly_cms_release_manifest_paths(?string $projectRoot = null): array
{
    if (!function_exists('birkly_project_root')) {
        require_once __DIR__ . '/birkly_paths.php';
    }

    $root = rtrim($projectRoot ?? birkly_project_root(), '/\\');

    return [
        $root . '/core/cms_release_manifest.json',
        $root . '/scripts/cms-release-manifest.json',
    ];
}

function birkly_cms_release_manifest_path(?string $projectRoot = null): string
{
    foreach (birkly_cms_release_manifest_paths($projectRoot) as $path) {
        if (is_file($path)) {
            return $path;
        }
    }

    return birkly_cms_release_manifest_paths($projectRoot)[0];
}

/**
 * @return array<string, mixed>|null
 */
function birkly_official_marketplace_slugs_path(?string $projectRoot = null): string
{
    if (!function_exists('birkly_project_root')) {
        require_once __DIR__ . '/birkly_paths.php';
    }

    $root = rtrim($projectRoot ?? birkly_project_root(), '/\\');

    return $root . '/core/official_marketplace_slugs.json';
}

/**
 * Official plugin directory id → marketplace offer slug (shipped in release zip under core/).
 *
 * @return array<string, string>
 */
function birkly_official_marketplace_slugs_data(?string $projectRoot = null): array
{
    static $cacheByRoot = [];
    $cacheKey = $projectRoot ?? '';
    if (isset($cacheByRoot[$cacheKey])) {
        return $cacheByRoot[$cacheKey];
    }

    $map = [];
    $path = birkly_official_marketplace_slugs_path($projectRoot);
    if (is_file($path)) {
        $decoded = json_decode((string) file_get_contents($path), true);
        if (is_array($decoded)) {
            foreach ($decoded as $pluginId => $slug) {
                if (is_string($pluginId) && is_string($slug) && $slug !== '') {
                    $map[$pluginId] = $slug;
                }
            }
        }
    }

    if ($map === []) {
        $manifest = birkly_cms_release_manifest_data($projectRoot);
        if (is_array($manifest['official_marketplace_slugs'] ?? null)) {
            foreach ($manifest['official_marketplace_slugs'] as $pluginId => $slug) {
                if (is_string($pluginId) && is_string($slug) && $slug !== '') {
                    $map[$pluginId] = $slug;
                }
            }
        }
    }

    $cacheByRoot[$cacheKey] = $map;

    return $map;
}

function birkly_cms_release_manifest_data(?string $projectRoot = null): ?array
{
    foreach (birkly_cms_release_manifest_paths($projectRoot) as $path) {
        if (!is_file($path)) {
            continue;
        }

        $raw = @file_get_contents($path);
        if (!is_string($raw) || $raw === '') {
            continue;
        }

        $data = json_decode($raw, true);
        if (is_array($data)) {
            return $data;
        }
    }

    return null;
}

/**
 * Program trees and root files to include in pre-update undo backup (includes plugins/).
 *
 * @return array{directories: list<string>, files: list<string>}
 */
function birkly_cms_release_runtime_paths(?string $projectRoot = null): array
{
    $manifest = birkly_cms_release_manifest_data($projectRoot);
    $runtime = is_array($manifest['runtime_paths'] ?? null) ? $manifest['runtime_paths'] : [];

    $directories = [];
    foreach (($runtime['directories'] ?? []) as $dir) {
        if (is_string($dir) && $dir !== '') {
            $directories[] = str_replace('\\', '/', $dir);
        }
    }

    $files = [];
    foreach (($runtime['files'] ?? []) as $file) {
        if (is_string($file) && $file !== '') {
            $files[] = str_replace('\\', '/', $file);
        }
    }

    if ($directories === [] && $files === []) {
        $directories = [
            'admin',
            'api',
            'core',
            'fieldtypes',
            'lang',
            'schema',
            'scripts',
            'starters',
            'birkly-client-modules',
            'plugins',
            'runtime',
        ];
        $files = [
            'index.php',
            'server-router.php',
            'VERSION',
            'BUILD_REVISION',
            '0_START-HERE.html',
            'birkly-client.js',
            'birkly-client.source.js',
            'birkly-template-engine.js',
            'birkly-analytics.js',
            'birkly-analytics-consent.js',
            'birkly-client-sub-entries.js',
            'birkly-components.js',
            'birkly-webmcp.js',
            'NOTICE',
            'LICENSE',
            'start-server.sh',
            'check-php.sh',
            'check-php.ps1',
            'start-server.ps1',
            'install-php.ps1',
        ];
    }

    return [
        'directories' => array_values(array_unique($directories)),
        'files' => array_values(array_unique($files)),
    ];
}

/**
 * @return list<string>
 */
function birkly_cms_release_undo_data_trees(): array
{
    return ['settings', 'content', 'users', 'project', 'data/migrations'];
}