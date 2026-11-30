<?php
/**
 * Release manifest helpers (scripts/cms-release-manifest.json).
 */

declare(strict_types=1);

function birkly_cms_release_manifest_path(?string $projectRoot = null): string
{
    if (!function_exists('birkly_project_root')) {
        require_once __DIR__ . '/birkly_paths.php';
    }

    $root = rtrim($projectRoot ?? birkly_project_root(), '/\\');

    return $root . '/scripts/cms-release-manifest.json';
}

/**
 * @return array<string, mixed>|null
 */
function birkly_cms_release_manifest_data(?string $projectRoot = null): ?array
{
    $path = birkly_cms_release_manifest_path($projectRoot);
    if (!is_file($path)) {
        return null;
    }

    $raw = @file_get_contents($path);
    if (!is_string($raw) || $raw === '') {
        return null;
    }

    $data = json_decode($raw, true);

    return is_array($data) ? $data : null;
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
            'birkly-client.js',
            'birkly-client.source.js',
            'birkly-template-engine.js',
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