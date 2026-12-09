<?php
/**
 * Deferred CMS update file swaps (Windows — cannot overwrite PHP scripts while in use).
 */

declare(strict_types=1);

function birkly_update_staging_suffix(): string
{
    return '.birkly-staged';
}

/**
 * Files that cannot be replaced during the HTTP request that runs Hub Install.
 *
 * @return list<string>
 */
function birkly_update_deferred_self_replace_paths(): array
{
    return [
        'api/updates.php',
        'api/session.php',
        'core/version.php',
    ];
}

/**
 * Hub install + deferred apply order (core before api; entrypoints last).
 */
function birkly_update_is_root_level_path(string $relativePath): bool
{
    $path = str_replace('\\', '/', $relativePath);

    return $path !== '' && !str_contains($path, '/');
}

function birkly_update_install_path_priority(string $relativePath): int
{
    $path = str_replace('\\', '/', $relativePath);
    if ($path === 'api/updates.php') {
        return 1000;
    }
    if ($path === 'api/session.php') {
        return 990;
    }
    if ($path === 'core/version.php') {
        return 980;
    }
    if ($path === 'index.php') {
        return 970;
    }
    if ($path === 'server-router.php') {
        return 965;
    }
    if (birkly_update_is_root_level_path($path)) {
        return 950;
    }
    if (str_starts_with($path, 'core/')) {
        return 10;
    }
    if (str_starts_with($path, 'fieldtypes/')) {
        return 20;
    }
    if (str_starts_with($path, 'admin/')) {
        return 30;
    }
    if (str_starts_with($path, 'api/')) {
        return 50;
    }
    if (str_starts_with($path, 'lang/')) {
        return 35;
    }
    if (str_starts_with($path, 'schema/')) {
        return 36;
    }
    if (str_starts_with($path, 'scripts/')) {
        return 37;
    }
    if (str_starts_with($path, 'starters/')) {
        return 38;
    }
    if (str_starts_with($path, 'birkly-client-modules/')) {
        return 39;
    }

    return 40;
}

/**
 * @return list<array{relative:string,staged:string,target:string}>
 */
function birkly_collect_staged_update_promotions(string $root): array
{
    $root = rtrim($root, '/\\');
    $promotions = [];

    foreach (birkly_list_pending_staged_relative_paths($root) as $relative) {
        $target = $root . '/' . str_replace('/', DIRECTORY_SEPARATOR, $relative);
        $coLocated = $target . birkly_update_staging_suffix();
        $staged = is_file($coLocated) ? $coLocated : null;
        if ($staged === null) {
            $offload = birkly_update_offload_staging_path($relative, $root);
            if (is_file($offload)) {
                $staged = $offload;
            }
        }
        if ($staged === null || !is_file($staged)) {
            continue;
        }
        $promotions[] = [
            'relative' => $relative,
            'staged' => $staged,
            'target' => $target,
        ];
    }

    usort($promotions, static function (array $a, array $b): int {
        return birkly_update_install_path_priority($a['relative'])
            <=> birkly_update_install_path_priority($b['relative']);
    });

    return $promotions;
}

function birkly_update_staging_relative_from_paths(string $stagedPath, string $projectRoot): ?string
{
    $stagedPath = str_replace('\\', '/', $stagedPath);
    $root = rtrim(str_replace('\\', '/', $projectRoot), '/');
    $suffix = birkly_update_staging_suffix();

    if (!str_ends_with($stagedPath, $suffix)) {
        return null;
    }

    $offloadRoot = str_replace('\\', '/', birkly_update_offload_staging_root($projectRoot));
    if (str_starts_with($stagedPath, $offloadRoot . '/')) {
        $relative = substr($stagedPath, strlen($offloadRoot) + 1);

        return substr($relative, 0, -strlen($suffix));
    }

    if (str_starts_with($stagedPath, $root . '/')) {
        $relative = substr($stagedPath, strlen($root) + 1);

        return substr($relative, 0, -strlen($suffix));
    }

    if (str_ends_with($stagedPath, $suffix)) {
        return substr(basename($stagedPath), 0, -strlen($suffix));
    }

    return null;
}

function birkly_update_staging_manifest_path(?string $projectRoot = null): string
{
    return birkly_update_offload_staging_root($projectRoot) . '/pending-manifest.json';
}

/**
 * @param list<string> $relativePaths
 */
function birkly_update_staging_manifest_write(array $relativePaths, ?string $projectRoot = null): void
{
    if (!function_exists('birkly_project_root')) {
        require_once __DIR__ . '/birkly_paths.php';
    }

    $root = rtrim($projectRoot ?? birkly_project_root(), '/\\');
    $normalized = [];
    foreach ($relativePaths as $relative) {
        if (!is_string($relative) || $relative === '') {
            continue;
        }
        $normalized[] = str_replace('\\', '/', $relative);
    }
    $normalized = array_values(array_unique($normalized));
    sort($normalized);

    $path = birkly_update_staging_manifest_path($root);
    $dir = dirname($path);
    if (!is_dir($dir) && !@mkdir($dir, 0755, true)) {
        return;
    }

    if ($normalized === []) {
        if (is_file($path)) {
            @unlink($path);
        }

        return;
    }

    $payload = json_encode([
        'version' => 1,
        'paths' => $normalized,
        'written_at' => gmdate('c'),
    ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

    if (is_string($payload)) {
        @file_put_contents($path, $payload . "\n");
    }
}

/**
 * @return list<string>
 */
function birkly_update_staging_manifest_read(?string $projectRoot = null): array
{
    $path = birkly_update_staging_manifest_path($projectRoot);
    if (!is_file($path)) {
        return [];
    }

    $raw = @file_get_contents($path);
    if (!is_string($raw) || $raw === '') {
        return [];
    }

    $data = json_decode($raw, true);
    if (!is_array($data)) {
        return [];
    }

    $paths = $data['paths'] ?? [];
    if (!is_array($paths)) {
        return [];
    }

    $out = [];
    foreach ($paths as $relative) {
        if (is_string($relative) && $relative !== '') {
            $out[] = str_replace('\\', '/', $relative);
        }
    }

    return array_values(array_unique($out));
}

function birkly_update_staged_blob_paths(string $relativePath, string $root): array
{
    $relativePath = str_replace('\\', '/', $relativePath);
    $target = $root . '/' . str_replace('/', DIRECTORY_SEPARATOR, $relativePath);
    $candidates = [];
    $coLocated = $target . birkly_update_staging_suffix();
    if (is_file($coLocated)) {
        $candidates[] = $coLocated;
    }
    $offload = birkly_update_offload_staging_path($relativePath, $root);
    if (is_file($offload)) {
        $candidates[] = $offload;
    }

    return $candidates;
}

function birkly_update_staging_relative_path_has_blob(string $relativePath, string $root): bool
{
    return birkly_update_staged_blob_paths($relativePath, $root) !== [];
}

/**
 * Discover co-located and offloaded *.birkly-staged files under known CMS trees.
 *
 * @return list<string>
 */
function birkly_discover_staged_relative_paths_on_disk(string $root): array
{
    $paths = [];
    $suffix = birkly_update_staging_suffix();

    foreach (birkly_update_staging_scan_directory_roots($root) as $scan) {
        if (!is_dir($scan)) {
            continue;
        }

        $iterator = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($scan, RecursiveDirectoryIterator::SKIP_DOTS)
        );
        foreach ($iterator as $file) {
            if (!$file->isFile() || !str_ends_with($file->getFilename(), $suffix)) {
                continue;
            }
            $relative = birkly_update_staging_relative_from_paths($file->getPathname(), $root);
            if ($relative !== null) {
                $paths[] = $relative;
            }
        }
    }

    foreach (birkly_update_staging_scan_root_level_staged($root) as $relative) {
        $paths[] = $relative;
    }

    $offloadRoot = birkly_update_offload_staging_root($root);
    if (is_dir($offloadRoot)) {
        $iterator = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($offloadRoot, RecursiveDirectoryIterator::SKIP_DOTS)
        );
        foreach ($iterator as $file) {
            if (!$file->isFile() || !str_ends_with($file->getFilename(), $suffix)) {
                continue;
            }
            if (str_ends_with($file->getPathname(), '/pending-manifest.json')) {
                continue;
            }
            $relative = birkly_update_staging_relative_from_paths($file->getPathname(), $root);
            if ($relative !== null) {
                $paths[] = $relative;
            }
        }
    }

    return array_values(array_unique($paths));
}

/**
 * @return list<string> Root-level *.birkly-staged only (e.g. index.php.birkly-staged).
 */
function birkly_update_staging_scan_root_level_staged(string $root): array
{
    $root = rtrim($root, '/\\');
    $suffix = birkly_update_staging_suffix();
    $paths = [];

    foreach (scandir($root) ?: [] as $entry) {
        if ($entry === '.' || $entry === '..') {
            continue;
        }
        if (!str_ends_with($entry, $suffix)) {
            continue;
        }
        $relative = substr($entry, 0, -strlen($suffix));
        if ($relative !== '') {
            $paths[] = str_replace('\\', '/', $relative);
        }
    }

    return $paths;
}

/**
 * Directories scanned for staged suffix files (not individual mistaken paths like index.php).
 *
 * @return list<string>
 */
function birkly_update_staging_scan_directory_roots(string $root): array
{
    $root = rtrim($root, '/\\');

    return [
        $root . '/api',
        $root . '/core',
        $root . '/admin',
        $root . '/fieldtypes',
        $root . '/lang',
        $root . '/schema',
        $root . '/scripts',
        $root . '/starters',
        $root . '/birkly-client-modules',
    ];
}

/**
 * @return list<string>
 */
function birkly_list_pending_staged_relative_paths(?string $projectRoot = null): array
{
    if (!function_exists('birkly_project_root')) {
        require_once __DIR__ . '/birkly_paths.php';
    }

    $root = rtrim($projectRoot ?? birkly_project_root(), '/\\');
    $candidates = array_merge(
        birkly_update_staging_manifest_read($root),
        birkly_discover_staged_relative_paths_on_disk($root)
    );
    $candidates = array_values(array_unique($candidates));

    $pending = [];
    foreach ($candidates as $relative) {
        if (!birkly_update_staging_relative_path_has_blob($relative, $root)) {
            continue;
        }
        $pending[] = $relative;
    }

    return array_values(array_unique($pending));
}

function birkly_count_blocking_pending_staged_update_files(?string $projectRoot = null): int
{
    $deferred = birkly_update_deferred_self_replace_paths();
    $count = 0;
    foreach (birkly_list_pending_staged_relative_paths($projectRoot) as $relative) {
        if (!in_array($relative, $deferred, true)) {
            $count++;
        }
    }

    return $count;
}

/**
 * Remove staged update artifacts after a failed install (prevent silent partial apply on reload).
 */
function birkly_purge_update_staging(?string $projectRoot = null): void
{
    if (!function_exists('birkly_project_root')) {
        require_once __DIR__ . '/birkly_paths.php';
    }

    $root = rtrim($projectRoot ?? birkly_project_root(), '/\\');
    $suffix = birkly_update_staging_suffix();

    foreach (birkly_list_pending_staged_relative_paths($root) as $relative) {
        $target = $root . '/' . str_replace('/', DIRECTORY_SEPARATOR, $relative);
        $coLocated = $target . $suffix;
        if (is_file($coLocated)) {
            @unlink($coLocated);
        }
        $offload = birkly_update_offload_staging_path($relative, $root);
        if (is_file($offload)) {
            @unlink($offload);
        }
    }

    $manifestPath = birkly_update_staging_manifest_path($root);
    if (is_file($manifestPath)) {
        @unlink($manifestPath);
    }

    $offloadRoot = birkly_update_offload_staging_root($root);
    if (is_dir($offloadRoot)) {
        $iterator = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($offloadRoot, RecursiveDirectoryIterator::SKIP_DOTS),
            RecursiveIteratorIterator::CHILD_FIRST
        );
        foreach ($iterator as $item) {
            if ($item->isDir()) {
                @rmdir($item->getPathname());
            } else {
                @unlink($item->getPathname());
            }
        }
    }
}

function birkly_update_offload_staging_root(?string $projectRoot = null): string
{
    if (!function_exists('birkly_project_root')) {
        require_once __DIR__ . '/birkly_paths.php';
    }

    $root = rtrim($projectRoot ?? birkly_project_root(), '/\\');

    return $root . '/data/cms_update_staging';
}

function birkly_update_offload_staging_path(string $relativePath, ?string $projectRoot = null): string
{
    $relativePath = str_replace('\\', '/', $relativePath);

    return birkly_update_offload_staging_root($projectRoot) . '/' . $relativePath . birkly_update_staging_suffix();
}

/**
 * @return list<string>
 * @deprecated Use birkly_update_staging_scan_directory_roots() and birkly_list_pending_staged_relative_paths().
 */
function birkly_update_staging_scan_roots(?string $projectRoot = null): array
{
    if (!function_exists('birkly_project_root')) {
        require_once __DIR__ . '/birkly_paths.php';
    }

    $root = rtrim($projectRoot ?? birkly_project_root(), '/\\');
    $dirs = birkly_update_staging_scan_directory_roots($root);
    $dirs[] = birkly_update_offload_staging_root($root);

    return $dirs;
}

function birkly_apply_staged_update_files(?string $projectRoot = null, bool $force = false): void
{
    static $ran = false;
    if ($ran && !$force) {
        return;
    }
    $ran = true;

    if (!function_exists('birkly_project_root')) {
        require_once __DIR__ . '/birkly_paths.php';
    }

    $root = rtrim($projectRoot ?? birkly_project_root(), '/\\');

    $promoted = [];
    foreach (birkly_collect_staged_update_promotions($root) as $promotion) {
        if (birkly_promote_staged_file($promotion['staged'], $promotion['target'])) {
            $promoted[] = $promotion['relative'];
        }
    }

    birkly_update_staging_manifest_write(birkly_list_pending_staged_relative_paths($root), $root);

    if ($promoted !== []) {
        require_once __DIR__ . '/cache.php';
        if (function_exists('birkly_clear_public_page_caches')) {
            birkly_clear_public_page_caches();
        }
    }
}

function birkly_apply_one_staged_file(string $stagedPath): void
{
    $suffix = birkly_update_staging_suffix();
    if (!str_ends_with($stagedPath, $suffix) || !is_file($stagedPath)) {
        return;
    }

    $target = substr($stagedPath, 0, -strlen($suffix));
    if ($target === '') {
        return;
    }

    birkly_promote_staged_file($stagedPath, $target);
}

function birkly_promote_staged_file(string $stagingPath, string $target): bool
{
    if (!is_file($stagingPath)) {
        return false;
    }

    $targetDir = dirname($target);
    if (!is_dir($targetDir) && !@mkdir($targetDir, 0755, true)) {
        return false;
    }

    if (@rename($stagingPath, $target)) {
        return true;
    }

    if (@copy($stagingPath, $target)) {
        @unlink($stagingPath);
        return true;
    }

    if (is_file($target)) {
        @chmod($target, 0644);
        if (@unlink($target)) {
            if (@rename($stagingPath, $target)) {
                return true;
            }
            if (@copy($stagingPath, $target)) {
                @unlink($stagingPath);
                return true;
            }
        }
    }

    return is_file($target) && !is_file($stagingPath);
}

/**
 * Count remaining staged update files (install verification).
 */
function birkly_count_pending_staged_update_files(?string $projectRoot = null): int
{
    return count(birkly_list_pending_staged_relative_paths($projectRoot));
}
