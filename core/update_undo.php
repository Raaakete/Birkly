<?php
/**
 * Undo last CMS Hub update — one-step rollback with reversible redo.
 */

declare(strict_types=1);

require_once __DIR__ . '/cms_release_manifest.php';
require_once __DIR__ . '/update_staging.php';
require_once __DIR__ . '/birkly_paths.php';

function birkly_update_undo_root(?string $projectRoot = null): string
{
    $root = rtrim($projectRoot ?? birkly_project_root(), '/\\');

    return $root . '/data/update_undo';
}

function birkly_update_undo_meta_path(?string $projectRoot = null): string
{
    return birkly_update_undo_root($projectRoot) . '/meta.json';
}

function birkly_update_undo_program_dir(?string $projectRoot = null): string
{
    return birkly_update_undo_root($projectRoot) . '/program';
}

function birkly_update_undo_data_dir(?string $projectRoot = null): string
{
    return birkly_update_undo_root($projectRoot) . '/data_snapshot';
}

function birkly_update_undo_reversible_root(?string $projectRoot = null): string
{
    return birkly_update_undo_root($projectRoot) . '/reversible';
}

/**
 * @return array<string, mixed>|null
 */
function birkly_update_undo_read_meta(?string $projectRoot = null): ?array
{
    $path = birkly_update_undo_meta_path($projectRoot);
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

function birkly_update_undo_write_meta(array $meta, ?string $projectRoot = null): bool
{
    $dir = birkly_update_undo_root($projectRoot);
    if (!is_dir($dir) && !@mkdir($dir, 0755, true)) {
        return false;
    }

    return @file_put_contents(
        birkly_update_undo_meta_path($projectRoot),
        json_encode($meta, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n"
    ) !== false;
}

function birkly_update_undo_available(?string $projectRoot = null): bool
{
    $meta = birkly_update_undo_read_meta($projectRoot);
    if ($meta === null || empty($meta['undo_available'])) {
        return false;
    }

    $programDir = birkly_update_undo_program_dir($projectRoot);
    if (!is_dir($programDir) || !is_file($programDir . '/.complete')) {
        return false;
    }

    return true;
}

/**
 * @return array{ok: bool, can_undo: bool, can_redo: bool, update_applied_at?: string, from_version?: string, to_version?: string, docker_undo_notice?: string, undo_snapshot_available?: bool}
 */
function birkly_update_undo_status(?string $projectRoot = null): array
{
    require_once __DIR__ . '/hub_update_filesystem.php';

    $root = rtrim($projectRoot ?? birkly_project_root(), '/\\');
    $meta = birkly_update_undo_read_meta($projectRoot);
    $canUndo = birkly_update_undo_available($projectRoot);
    $reversible = birkly_update_undo_reversible_root($projectRoot);
    $canRedo = is_file($reversible . '/meta.json') && is_dir($reversible . '/program');

    if ($meta === null) {
        $status = [
            'ok' => true,
            'can_undo' => false,
            'can_redo' => false,
        ];
        $skipReason = birkly_update_undo_read_install_skip_reason($projectRoot);
        if ($skipReason !== null) {
            $status['skip_reason'] = $skipReason;
            $status['skip_notice'] = birkly_update_undo_format_skip_notice($skipReason);
        }

        return $status;
    }

    $status = [
        'ok' => true,
        'can_undo' => $canUndo,
        'can_redo' => $canRedo,
        'update_applied_at' => isset($meta['update_applied_at']) ? (string) $meta['update_applied_at'] : '',
        'from_version' => isset($meta['from_version']) ? (string) $meta['from_version'] : '',
        'to_version' => isset($meta['to_version']) ? (string) $meta['to_version'] : '',
    ];

    $skipReason = birkly_update_undo_read_install_skip_reason($projectRoot);
    if ($skipReason !== null && !$canUndo) {
        $status['skip_reason'] = $skipReason;
        $status['skip_notice'] = birkly_update_undo_format_skip_notice($skipReason);
    }

    if (!birkly_is_docker_deployment($root)) {
        return $status;
    }

    $rollbackVersion = (string) ($meta['from_version'] ?? '');
    $status['can_undo'] = false;
    $status['can_redo'] = false;
    $status['undo_snapshot_available'] = $canUndo;

    if ($canUndo || $canRedo) {
        $status['docker_undo_notice'] = birkly_hub_update_docker_redeploy_message(
            null,
            $rollbackVersion !== '' ? $rollbackVersion : null,
        );
    }

    return $status;
}

function birkly_update_undo_remove_tree(string $dir): void
{
    if (!is_dir($dir)) {
        return;
    }

    $iterator = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($dir, RecursiveDirectoryIterator::SKIP_DOTS),
        RecursiveIteratorIterator::CHILD_FIRST
    );

    foreach ($iterator as $item) {
        if ($item->isDir()) {
            @rmdir($item->getPathname());
        } else {
            @unlink($item->getPathname());
        }
    }
    @rmdir($dir);
}

function birkly_update_undo_wipe_storage(?string $projectRoot = null): void
{
    birkly_update_undo_remove_tree(birkly_update_undo_root($projectRoot));
}

function birkly_update_undo_copy_file(string $source, string $dest): bool
{
    $parent = dirname($dest);
    if (!is_dir($parent) && !@mkdir($parent, 0755, true)) {
        return false;
    }

    if (is_file($dest)) {
        @unlink($dest);
    }

    return @copy($source, $dest) && is_file($dest);
}

function birkly_update_undo_copy_tree(string $source, string $dest): bool
{
    if (!is_dir($source)) {
        return false;
    }

    if (!is_dir($dest) && !@mkdir($dest, 0755, true)) {
        return false;
    }

    $iterator = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($source, RecursiveDirectoryIterator::SKIP_DOTS),
        RecursiveIteratorIterator::SELF_FIRST
    );

    foreach ($iterator as $item) {
        $target = $dest . DIRECTORY_SEPARATOR . $iterator->getSubPathName();
        if ($item->isDir()) {
            if (!is_dir($target) && !@mkdir($target, 0755, true)) {
                return false;
            }
        } elseif (!birkly_update_undo_copy_file($item->getPathname(), $target)) {
            return false;
        }
    }

    return true;
}

/**
 * @param list<string> $relativeRoots
 */
function birkly_update_undo_estimate_bytes(string $cmsRoot, array $relativeRoots): int
{
    $cmsRoot = rtrim($cmsRoot, '/\\');
    $total = 0;

    foreach ($relativeRoots as $rel) {
        $rel = str_replace('\\', '/', $rel);
        $abs = $cmsRoot . '/' . $rel;
        if (is_file($abs)) {
            $total += (int) filesize($abs);

            continue;
        }
        if (!is_dir($abs)) {
            continue;
        }

        $iterator = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($abs, RecursiveDirectoryIterator::SKIP_DOTS)
        );
        foreach ($iterator as $file) {
            if ($file->isFile()) {
                $total += (int) $file->getSize();
            }
        }
    }

    return (int) round($total * 2.2) + (50 * 1024 * 1024);
}

function birkly_update_undo_disk_preflight(string $cmsRoot, int $bytesNeeded): ?string
{
    $free = @disk_free_space($cmsRoot);
    if ($free === false) {
        return null;
    }

    $margin = (int) max($bytesNeeded, 64 * 1024 * 1024) + (32 * 1024 * 1024);
    if ($free < $margin) {
        return 'Not enough free disk space to create the update safety snapshot. Free at least '
            . (int) ceil($margin / (1024 * 1024)) . ' MB and try again.';
    }

    return null;
}

function birkly_update_undo_install_skip_notice_path(?string $projectRoot = null): string
{
    return birkly_update_undo_root($projectRoot) . '/install_skip.json';
}

function birkly_update_undo_format_skip_notice(string $reason): string
{
    return 'Undo is not available for this update: ' . $reason;
}

function birkly_update_undo_record_install_skip(string $cmsRoot, string $reason): void
{
    $cmsRoot = rtrim($cmsRoot, '/\\');
    birkly_ensure_runtime_dirs($cmsRoot);
    $dir = birkly_update_undo_root($cmsRoot);
    if (!is_dir($dir) && !@mkdir($dir, 0755, true)) {
        return;
    }

    @file_put_contents(
        birkly_update_undo_install_skip_notice_path($cmsRoot),
        json_encode(
            [
                'reason' => $reason,
                'message' => birkly_update_undo_format_skip_notice($reason),
                'recorded_at' => gmdate('c'),
            ],
            JSON_PRETTY_PRINT
        ) . "\n"
    );
}

function birkly_update_undo_read_install_skip_payload(?string $projectRoot = null): ?array
{
    $path = birkly_update_undo_install_skip_notice_path($projectRoot);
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

function birkly_update_undo_read_install_skip_reason(?string $projectRoot = null): ?string
{
    $data = birkly_update_undo_read_install_skip_payload($projectRoot);
    if ($data === null) {
        return null;
    }

    $reason = (string) ($data['reason'] ?? '');

    return $reason !== '' ? $reason : null;
}

function birkly_update_undo_read_install_skip_notice(?string $projectRoot = null): ?string
{
    $data = birkly_update_undo_read_install_skip_payload($projectRoot);
    if ($data === null) {
        return null;
    }

    $message = (string) ($data['message'] ?? '');
    if ($message !== '') {
        return $message;
    }

    $reason = (string) ($data['reason'] ?? '');
    return $reason !== '' ? birkly_update_undo_format_skip_notice($reason) : null;
}

function birkly_update_undo_clear_install_skip(string $cmsRoot): void
{
    $path = birkly_update_undo_install_skip_notice_path($cmsRoot);
    if (is_file($path)) {
        @unlink($path);
    }
}

/**
 * @return array{status: 'ok'}|array{status: 'blocked', reason: string}|array{status: 'skipped', reason: string}
 */
function birkly_update_undo_abandon_capture(string $cmsRoot, string $reason, bool $blockInstall): array
{
    birkly_update_undo_wipe_storage($cmsRoot);

    if ($blockInstall) {
        return ['status' => 'blocked', 'reason' => $reason];
    }

    return ['status' => 'skipped', 'reason' => $reason];
}

/**
 * @return array{status: 'ok'}|array{status: 'blocked', reason: string}|array{status: 'skipped', reason: string}
 */
function birkly_update_undo_attempt_capture_before_install(string $cmsRoot, string $fromVersion): array
{
    $cmsRoot = rtrim($cmsRoot, '/\\');
    birkly_ensure_runtime_dirs($cmsRoot);

    $runtime = birkly_cms_release_runtime_paths($cmsRoot);
    $dataTrees = birkly_cms_release_undo_data_trees();
    $estimateRoots = array_merge($runtime['directories'], $runtime['files'], $dataTrees);
    $diskError = birkly_update_undo_disk_preflight($cmsRoot, birkly_update_undo_estimate_bytes($cmsRoot, $estimateRoots));
    if ($diskError !== null) {
        return ['status' => 'blocked', 'reason' => $diskError];
    }

    birkly_update_undo_wipe_storage($cmsRoot);

    $base = birkly_update_undo_root($cmsRoot);
    if (!is_dir($base) && !@mkdir($base, 0755, true)) {
        return birkly_update_undo_abandon_capture($cmsRoot, 'Could not create update undo storage under data/update_undo/.', false);
    }

    $programDest = birkly_update_undo_program_dir($cmsRoot);
    if (!is_dir($programDest) && !@mkdir($programDest, 0755, true)) {
        return birkly_update_undo_abandon_capture($cmsRoot, 'Could not create program snapshot for undo.', false);
    }

    foreach ($runtime['directories'] as $dir) {
        $src = $cmsRoot . '/' . $dir;
        if (!is_dir($src)) {
            continue;
        }
        if (!birkly_update_undo_copy_tree($src, $programDest . '/' . $dir)) {
            return birkly_update_undo_abandon_capture($cmsRoot, 'Program snapshot failed while copying ' . $dir . '/.', false);
        }
    }

    foreach ($runtime['files'] as $file) {
        $src = $cmsRoot . '/' . $file;
        if (!is_file($src)) {
            continue;
        }
        if (!birkly_update_undo_copy_file($src, $programDest . '/' . $file)) {
            return birkly_update_undo_abandon_capture($cmsRoot, 'Program snapshot failed while copying ' . $file . '.', false);
        }
    }

    $dataDest = birkly_update_undo_data_dir($cmsRoot);
    foreach ($dataTrees as $tree) {
        $src = $cmsRoot . '/' . $tree;
        if (!is_dir($src)) {
            continue;
        }
        if (!birkly_update_undo_copy_tree($src, $dataDest . '/' . $tree)) {
            return birkly_update_undo_abandon_capture($cmsRoot, 'Data snapshot failed while copying ' . $tree . '/.', false);
        }
    }

    @file_put_contents($programDest . '/.complete', gmdate('c') . "\n");

    $meta = [
        'from_version' => $fromVersion,
        'to_version' => '',
        'captured_at' => gmdate('c'),
        'update_applied_at' => '',
        'undo_available' => false,
    ];
    if (!birkly_update_undo_write_meta($meta, $cmsRoot)) {
        return birkly_update_undo_abandon_capture($cmsRoot, 'Could not write undo metadata.', false);
    }

    birkly_update_undo_clear_install_skip($cmsRoot);

    return ['status' => 'ok'];
}

/**
 * @return null|string Error message, or null on success (disk or snapshot failure).
 */
function birkly_update_undo_capture_before_install(string $cmsRoot, string $fromVersion): ?string
{
    $result = birkly_update_undo_attempt_capture_before_install($cmsRoot, $fromVersion);
    if ($result['status'] === 'ok') {
        return null;
    }

    if ($result['status'] === 'blocked') {
        return $result['reason'];
    }

    return $result['reason'];
}

function birkly_update_undo_finalize_install(string $cmsRoot, string $toVersion): void
{
    $meta = birkly_update_undo_read_meta($cmsRoot);
    if ($meta === null) {
        return;
    }

    $meta['to_version'] = $toVersion;
    $meta['update_applied_at'] = gmdate('c');
    $meta['undo_available'] = true;
    birkly_update_undo_write_meta($meta, $cmsRoot);

    require_once __DIR__ . '/cache.php';
    if (function_exists('birkly_clear_public_page_caches')) {
        birkly_clear_public_page_caches();
    }
}

function birkly_update_undo_capture_pair(string $cmsRoot, string $destRoot): bool
{
    $cmsRoot = rtrim($cmsRoot, '/\\');
    $destRoot = rtrim($destRoot, '/\\');

    if (!is_dir($destRoot) && !@mkdir($destRoot, 0755, true)) {
        return false;
    }

    $runtime = birkly_cms_release_runtime_paths($cmsRoot);
    $programDest = $destRoot . '/program';
    if (!is_dir($programDest) && !@mkdir($programDest, 0755, true)) {
        return false;
    }

    foreach ($runtime['directories'] as $dir) {
        $src = $cmsRoot . '/' . $dir;
        if (!is_dir($src)) {
            continue;
        }
        if (!birkly_update_undo_copy_tree($src, $programDest . '/' . $dir)) {
            return false;
        }
    }

    foreach ($runtime['files'] as $file) {
        $src = $cmsRoot . '/' . $file;
        if (is_file($src) && !birkly_update_undo_copy_file($src, $programDest . '/' . $file)) {
            return false;
        }
    }

    $dataDest = $destRoot . '/data_snapshot';
    foreach (birkly_cms_release_undo_data_trees() as $tree) {
        $src = $cmsRoot . '/' . $tree;
        if (!is_dir($src)) {
            continue;
        }
        if (!birkly_update_undo_copy_tree($src, $dataDest . '/' . $tree)) {
            return false;
        }
    }

    return true;
}

function birkly_update_undo_replace_tree(string $source, string $target): bool
{
    birkly_update_undo_remove_tree($target);

    if (!is_dir($source)) {
        return true;
    }

    return birkly_update_undo_copy_tree($source, $target);
}

function birkly_update_stage_file_replacement(string $cmsRoot, string $relativePath, string $sourceFile): bool
{
    $cmsRoot = rtrim($cmsRoot, '/\\');
    $relativePath = str_replace('\\', '/', $relativePath);
    $target = $cmsRoot . '/' . str_replace('/', DIRECTORY_SEPARATOR, $relativePath);

    $candidates = [
        $target . birkly_update_staging_suffix(),
        birkly_update_offload_staging_path($relativePath, $cmsRoot),
    ];

    foreach ($candidates as $stagingPath) {
        $dir = dirname($stagingPath);
        if (!is_dir($dir) && !@mkdir($dir, 0755, true)) {
            continue;
        }
        if (is_file($stagingPath)) {
            @unlink($stagingPath);
        }
        if (@copy($sourceFile, $stagingPath) && is_file($stagingPath)) {
            return true;
        }
    }

    return false;
}

/**
 * @return array{ok:bool, staged:list<string>, error?:string, finish_on_reload?:bool, pending_staged?:int}
 */
function birkly_update_undo_restore_program_via_staging(string $cmsRoot, string $programBackupDir): array
{
    $cmsRoot = rtrim($cmsRoot, '/\\');
    $programBackupDir = rtrim($programBackupDir, '/\\');

    if (!is_dir($programBackupDir)) {
        return ['ok' => false, 'staged' => [], 'error' => 'Program backup missing.'];
    }

    birkly_purge_update_staging($cmsRoot);

    $iterator = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($programBackupDir, RecursiveDirectoryIterator::SKIP_DOTS)
    );

    $relatives = [];
    foreach ($iterator as $item) {
        if (!$item->isFile() || $item->getFilename() === '.complete') {
            continue;
        }
        $pathname = $item->getPathname();
        $relative = substr($pathname, strlen($programBackupDir) + 1);
        $relative = str_replace('\\', '/', $relative);
        if ($relative === '' || !birkly_update_stage_file_replacement($cmsRoot, $relative, $pathname)) {
            birkly_purge_update_staging($cmsRoot);

            return ['ok' => false, 'staged' => [], 'error' => 'Could not stage ' . $relative];
        }
        $relatives[] = $relative;
    }

    $relatives = array_values(array_unique($relatives));
    birkly_update_staging_manifest_write($relatives, $cmsRoot);
    birkly_apply_staged_update_files($cmsRoot, true);

    $remaining = birkly_count_pending_staged_update_files($cmsRoot);
    if ($remaining > 0) {
        return [
            'ok' => true,
            'staged' => $relatives,
            'finish_on_reload' => true,
            'pending_staged' => $remaining,
        ];
    }

    birkly_purge_update_staging($cmsRoot);

    return ['ok' => true, 'staged' => $relatives];
}

/**
 * @return list<string>
 */
function birkly_update_undo_discover_staged_files(string $cmsRoot): array
{
    $cmsRoot = rtrim($cmsRoot, '/\\');
    $suffix = birkly_update_staging_suffix();
    $found = [];

    $scanRoots = array_merge(
        [birkly_update_offload_staging_root($cmsRoot), $cmsRoot],
        birkly_update_staging_scan_directory_roots($cmsRoot)
    );

    foreach ($scanRoots as $scan) {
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
            $found[] = $file->getPathname();
        }
    }

    return $found;
}

/**
 * @return array<string, true>
 */
function birkly_update_undo_index_program_backup(string $programBackupDir): array
{
    $programBackupDir = rtrim($programBackupDir, '/\\');
    $index = [];
    if (!is_dir($programBackupDir)) {
        return $index;
    }

    $iterator = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($programBackupDir, RecursiveDirectoryIterator::SKIP_DOTS)
    );
    foreach ($iterator as $item) {
        if (!$item->isFile() || $item->getFilename() === '.complete') {
            continue;
        }
        $pathname = $item->getPathname();
        $relative = substr($pathname, strlen($programBackupDir) + 1);
        $relative = str_replace('\\', '/', $relative);
        if ($relative !== '') {
            $index[$relative] = true;
        }
    }

    return $index;
}

/**
 * Remove program files introduced by an update that were not in the pre-update snapshot.
 */
function birkly_update_undo_prune_program_files_not_in_backup(string $cmsRoot, string $programBackupDir): void
{
    $cmsRoot = rtrim($cmsRoot, '/\\');
    require_once __DIR__ . '/cms_release_manifest.php';

    $index = birkly_update_undo_index_program_backup($programBackupDir);
    $runtime = birkly_cms_release_runtime_paths($cmsRoot);

    foreach ($runtime['directories'] as $dir) {
        $liveDir = $cmsRoot . '/' . str_replace('/', DIRECTORY_SEPARATOR, $dir);
        if (!is_dir($liveDir)) {
            continue;
        }
        $iterator = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($liveDir, RecursiveDirectoryIterator::SKIP_DOTS),
            RecursiveIteratorIterator::CHILD_FIRST
        );
        foreach ($iterator as $item) {
            $pathname = $item->getPathname();
            $relative = substr($pathname, strlen($cmsRoot) + 1);
            $relative = str_replace('\\', '/', $relative);
            if ($relative === '' || isset($index[$relative])) {
                continue;
            }
            if ($item->isFile()) {
                @unlink($pathname);
            } elseif ($item->isDir()) {
                @rmdir($pathname);
            }
        }
    }

    foreach ($runtime['files'] as $file) {
        $live = $cmsRoot . '/' . str_replace('/', DIRECTORY_SEPARATOR, $file);
        if (is_file($live) && !isset($index[$file])) {
            @unlink($live);
        }
    }
}

/**
 * @return array{ok:bool, error?:string, finish_on_reload?:bool, version?:string, action?:string}
 */
function birkly_update_undo_execute(string $cmsRoot, bool $redo = false): array
{
    $cmsRoot = rtrim($cmsRoot, '/\\');

    if ($redo) {
        $sourceRoot = birkly_update_undo_reversible_root($cmsRoot);
        if (!is_dir($sourceRoot . '/program')) {
            return ['ok' => false, 'error' => 'Nothing to redo — run Undo last update first.'];
        }
        $programDir = $sourceRoot . '/program';
        $dataDir = $sourceRoot . '/data_snapshot';
        $metaSource = $sourceRoot . '/meta.json';
        $action = 'redo';
    } else {
        if (!birkly_update_undo_available($cmsRoot)) {
            return ['ok' => false, 'error' => 'Undo is not available for this site.'];
        }
        $programDir = birkly_update_undo_program_dir($cmsRoot);
        $dataDir = birkly_update_undo_data_dir($cmsRoot);
        $metaSource = birkly_update_undo_meta_path($cmsRoot);
        $action = 'undo';
    }

    require_once __DIR__ . '/hub_update_filesystem.php';

    if (birkly_is_docker_deployment($cmsRoot)) {
        $rollbackVersion = '';
        if ($redo) {
            $reversibleMeta = $sourceRoot . '/meta.json';
            if (is_file($reversibleMeta)) {
                $raw = @file_get_contents($reversibleMeta);
                if (is_string($raw)) {
                    $parsed = json_decode($raw, true);
                    if (is_array($parsed)) {
                        $rollbackVersion = (string) ($parsed['version'] ?? '');
                    }
                }
            }
        } else {
            $meta = birkly_update_undo_read_meta($cmsRoot);
            if (is_array($meta)) {
                $rollbackVersion = (string) ($meta['from_version'] ?? '');
            }
        }

        return [
            'ok' => false,
            'error' => birkly_hub_update_docker_redeploy_message(
                null,
                $rollbackVersion !== '' ? $rollbackVersion : null,
            ),
        ];
    }

    $fsError = birkly_hub_update_preflight_error($cmsRoot);
    if ($fsError !== null) {
        return ['ok' => false, 'error' => $fsError];
    }

    $estimateRoots = array_merge(
        birkly_cms_release_runtime_paths($cmsRoot)['directories'],
        birkly_cms_release_undo_data_trees()
    );
    $diskError = birkly_update_undo_disk_preflight($cmsRoot, birkly_update_undo_estimate_bytes($cmsRoot, $estimateRoots));
    if ($diskError !== null) {
        return ['ok' => false, 'error' => $diskError];
    }

    if (!$redo) {
        $reversible = birkly_update_undo_reversible_root($cmsRoot);
        birkly_update_undo_remove_tree($reversible);
        if (!birkly_update_undo_capture_pair($cmsRoot, $reversible)) {
            return ['ok' => false, 'error' => 'Could not save the current site state before undo.'];
        }
        $liveMeta = [
            'saved_at' => gmdate('c'),
            'version' => is_file($cmsRoot . '/VERSION') ? trim((string) file_get_contents($cmsRoot . '/VERSION')) : '',
        ];
        @file_put_contents($reversible . '/meta.json', json_encode($liveMeta, JSON_PRETTY_PRINT) . "\n");
    }

    $programResult = birkly_update_undo_restore_program_via_staging($cmsRoot, $programDir);
    if (!$programResult['ok']) {
        return ['ok' => false, 'error' => $programResult['error'] ?? 'Program restore failed.'];
    }

    if ($action === 'undo') {
        birkly_update_undo_prune_program_files_not_in_backup($cmsRoot, $programDir);
    }

    foreach (birkly_cms_release_undo_data_trees() as $tree) {
        $from = $dataDir . '/' . $tree;
        $into = $cmsRoot . '/' . $tree;
        if (!is_dir($dataDir)) {
            birkly_update_undo_remove_tree($into);
            continue;
        }
        if (!birkly_update_undo_replace_tree(is_dir($from) ? $from : '', $into)) {
            return ['ok' => false, 'error' => 'Data restore failed for ' . $tree . '/.'];
        }
    }

    $restoredVersion = '';
    if (is_file($metaSource)) {
        $raw = @file_get_contents($metaSource);
        if (is_string($raw)) {
            $data = json_decode($raw, true);
            if (is_array($data)) {
                $restoredVersion = (string) ($data['from_version'] ?? $data['version'] ?? '');
            }
        }
    }

    if ($restoredVersion === '' && is_file($programDir . '/VERSION')) {
        $restoredVersion = trim((string) file_get_contents($programDir . '/VERSION'));
    }

    if ($restoredVersion !== '') {
        @file_put_contents($cmsRoot . '/VERSION', $restoredVersion . "\n");
    }

    if ($action === 'redo') {
        birkly_update_undo_remove_tree(birkly_update_undo_reversible_root($cmsRoot));
    }

    require_once __DIR__ . '/cache.php';
    if (function_exists('birkly_clear_public_page_caches')) {
        birkly_clear_public_page_caches();
    }

    return [
        'ok' => true,
        'action' => $action,
        'version' => $restoredVersion,
        'finish_on_reload' => !empty($programResult['finish_on_reload']),
        'pending_staged' => (int) ($programResult['pending_staged'] ?? 0),
    ];
}