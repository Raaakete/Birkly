<?php
/**
 * Backup zip create and restore.
 * Restore writes under content, users, media, settings, and the private files library.
 */

declare(strict_types=1);

require_once __DIR__ . '/storage/safe_path.php';
require_once __DIR__ . '/private_file_grant_secret.php';
require_once __DIR__ . '/private_file_storage.php';

/**
 * @return list<string>
 */
function birkly_backup_trees(): array
{
    return ['content', 'users', 'media', 'settings'];
}

/**
 * Writable absolute path for a short-lived admin backup zip (HTTP download).
 */
function birkly_backup_temp_zip_path(): string
{
    return sys_get_temp_dir() . '/birkly-backup-'
        . date('Ymd-His') . '-' . bin2hex(random_bytes(4)) . '.zip';
}

/**
 * Relative path inside the CMS root, or null when the entry must not be extracted.
 */
function birkly_backup_entry_relative(string $name): ?string
{
    $name = str_replace('\\', '/', $name);
    $name = ltrim($name, '/');
    if (str_ends_with($name, '/')) {
        $name = rtrim($name, '/');
    }
    $sanitized = birkly_path_sanitize_relative($name);
    if ($sanitized === null) {
        return null;
    }

    if (birkly_private_files_inner_path_from_zip($sanitized) !== null) {
        return $sanitized;
    }

    $parts = explode('/', $sanitized);
    if (!in_array($parts[0] ?? '', birkly_backup_trees(), true)) {
        return null;
    }

    return $sanitized;
}

/**
 * Add the private files library tree (once) using the canonical zip prefix.
 */
function birkly_backup_add_private_files_entries(ZipArchive $zip, string $cmsRoot, int &$fileCount): void
{
    $dir = birkly_private_files_dir();
    if (!is_dir($dir)) {
        return;
    }
    $rootReal = realpath($dir);
    if ($rootReal === false) {
        return;
    }
    $prefix = trim(birkly_private_files_backup_zip_prefix(), '/');
    $files = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($rootReal, FilesystemIterator::SKIP_DOTS),
        RecursiveIteratorIterator::SELF_FIRST
    );
    foreach ($files as $file) {
        if (!$file instanceof SplFileInfo || $file->isLink()) {
            continue;
        }
        $filePath = $file->getRealPath();
        if ($filePath === false || !str_starts_with($filePath, $rootReal . DIRECTORY_SEPARATOR)) {
            continue;
        }
        $relative = str_replace('\\', '/', substr($filePath, strlen($rootReal) + 1));
        $localPath = $prefix . '/' . $relative;
        if ($file->isDir()) {
            $zip->addEmptyDir($localPath);
        } else {
            $zip->addFile($filePath, $localPath);
            $fileCount++;
        }
    }
}

/**
 * @return array{absolute:string,kind:string}|null
 */
function birkly_backup_restore_destination(string $cmsRootReal, string $zipRelative, bool $isDir): ?array
{
    $inner = birkly_private_files_inner_path_from_zip($zipRelative);
    if ($inner !== null) {
        $ensure = birkly_private_files_ensure_storage();
        if (!$ensure['ok']) {
            return null;
        }
        $base = birkly_private_files_dir();
        $baseReal = realpath($base);
        if ($baseReal === false && !is_dir($base) && !@mkdir($base, 0750, true)) {
            return null;
        }
        $baseReal = realpath($base) ?: $base;
        if ($inner === '') {
            return ['absolute' => $baseReal, 'kind' => 'private_files'];
        }

        return ['absolute' => $baseReal . '/' . $inner, 'kind' => 'private_files'];
    }

    return ['absolute' => $cmsRootReal . '/' . $zipRelative, 'kind' => 'tree'];
}

function birkly_backup_zip_entry_is_link(ZipArchive $zip, int $index): bool
{
    $opsys = 0;
    $attr = 0;
    if (!$zip->getExternalAttributesIndex($index, $opsys, $attr)) {
        return false;
    }
    $mode = ($attr >> 16) & 0xFFFF;

    return ($mode & 0xF000) === 0xA000;
}

function birkly_backup_path_has_link(string $cmsRoot, string $relative): bool
{
    $cursor = rtrim($cmsRoot, '/\\');
    foreach (explode('/', $relative) as $i => $part) {
        if ($part === '') {
            continue;
        }
        $cursor .= '/' . $part;
        if (!is_link($cursor)) {
            continue;
        }
        // Docker/Dokploy: content, media, users, settings may symlink into BIRKLY_DATA.
        if ($i === 0 && in_array($part, birkly_backup_trees(), true)) {
            continue;
        }

        return true;
    }

    return false;
}

/**
 * Resolve a backup tree directory (follows top-level symlinks).
 */
function birkly_backup_tree_root(string $cmsRoot, string $tree): ?string
{
    $path = rtrim($cmsRoot, '/\\') . '/' . $tree;
    if (!file_exists($path)) {
        return null;
    }
    $real = realpath($path);

    return $real !== false && is_dir($real) ? $real : null;
}

/**
 * @return array{ok:bool,path?:string,error?:string}
 */
function birkly_backup_create_zip(string $cmsRoot, string $zipPath): array
{
    if (!class_exists('ZipArchive')) {
        return ['ok' => false, 'error' => 'ZipArchive extension is required'];
    }

    $cmsRoot = rtrim($cmsRoot, '/\\');
    $zip = new ZipArchive();
    if ($zip->open($zipPath, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
        return ['ok' => false, 'error' => 'Could not create backup file'];
    }

    $fileCount = 0;

    try {
        foreach (birkly_backup_trees() as $tree) {
            $rootReal = birkly_backup_tree_root($cmsRoot, $tree);
            if ($rootReal === null) {
                continue;
            }
            $files = new RecursiveIteratorIterator(
                new RecursiveDirectoryIterator($rootReal, FilesystemIterator::SKIP_DOTS),
                RecursiveIteratorIterator::SELF_FIRST
            );
            foreach ($files as $file) {
                if (!$file instanceof SplFileInfo || $file->isLink()) {
                    continue;
                }
                $filePath = $file->getRealPath();
                if ($filePath === false || !str_starts_with($filePath, $rootReal . DIRECTORY_SEPARATOR)) {
                    continue;
                }
                $relative = str_replace('\\', '/', substr($filePath, strlen($rootReal) + 1));
                $localPath = $tree . '/' . $relative;
                if (function_exists('birkly_backup_excludes_relative_path')
                    && birkly_backup_excludes_relative_path($localPath)) {
                    continue;
                }
                if ($file->isDir()) {
                    $zip->addEmptyDir($localPath);
                } else {
                    $zip->addFile($filePath, $localPath);
                    $fileCount++;
                }
            }
        }
        birkly_backup_add_private_files_entries($zip, $cmsRoot, $fileCount);
    } catch (UnexpectedValueException $e) {
        $zip->close();
        @unlink($zipPath);

        return ['ok' => false, 'error' => 'Could not read backup directories'];
    }

    $zip->close();

    if ($fileCount === 0) {
        @unlink($zipPath);

        return ['ok' => false, 'error' => 'Nothing to back up (content, users, media, and settings are empty or unreadable)'];
    }

    return ['ok' => true, 'path' => $zipPath];
}

/**
 * @return array{ok:bool,restored?:int,error?:string}
 */
function birkly_backup_restore_zip(string $zipPath, string $cmsRoot): array
{
    if (!class_exists('ZipArchive')) {
        return ['ok' => false, 'error' => 'ZipArchive extension is required'];
    }
    if (!is_file($zipPath)) {
        return ['ok' => false, 'error' => 'Invalid backup file'];
    }

    $cmsRoot = rtrim($cmsRoot, '/\\');
    $rootReal = realpath($cmsRoot);
    if ($rootReal === false || !is_dir($rootReal)) {
        return ['ok' => false, 'error' => 'Backup destination is not available'];
    }

    $zip = new ZipArchive();
    if ($zip->open($zipPath) !== true) {
        return ['ok' => false, 'error' => 'Invalid backup file'];
    }

    $entries = [];
    for ($i = 0; $i < $zip->numFiles; $i++) {
        $stat = $zip->statIndex($i);
        $name = $zip->getNameIndex($i);
        if (!is_array($stat) || !is_string($name)) {
            $zip->close();

            return ['ok' => false, 'error' => 'Invalid backup file'];
        }
        if (birkly_backup_zip_entry_is_link($zip, $i)) {
            $zip->close();

            return ['ok' => false, 'error' => 'Backup contains a link'];
        }
        $relative = birkly_backup_entry_relative($name);
        if ($relative === null) {
            $zip->close();

            return ['ok' => false, 'error' => 'Backup path is not allowed'];
        }
        $isDir = str_ends_with($name, '/');
        $entries[] = ['index' => $i, 'relative' => $relative, 'dir' => $isDir];
    }

    $restored = 0;
    foreach ($entries as $entry) {
        $relative = $entry['relative'];
        if (birkly_private_files_inner_path_from_zip($relative) === null
            && birkly_backup_path_has_link($rootReal, $relative)) {
            $zip->close();

            return ['ok' => false, 'error' => 'Backup destination contains a link'];
        }

        $destInfo = birkly_backup_restore_destination($rootReal, $relative, $entry['dir']);
        if ($destInfo === null) {
            $zip->close();

            return ['ok' => false, 'error' => 'Backup path is not allowed'];
        }
        $dest = $destInfo['absolute'];

        if ($entry['dir']) {
            if (!is_dir($dest) && !mkdir($dest, 0750, true) && !is_dir($dest)) {
                $zip->close();

                return ['ok' => false, 'error' => 'Could not create backup directory'];
            }
            continue;
        }

        $parent = dirname($dest);
        if (!is_dir($parent) && !mkdir($parent, 0750, true) && !is_dir($parent)) {
            $zip->close();

            return ['ok' => false, 'error' => 'Could not create backup directory'];
        }

        $bytes = $zip->getFromIndex($entry['index']);
        if (!is_string($bytes)) {
            $zip->close();

            return ['ok' => false, 'error' => 'Invalid backup file'];
        }
        if (file_put_contents($dest, $bytes) === false) {
            $zip->close();

            return ['ok' => false, 'error' => 'Could not write backup file'];
        }
        if ($destInfo['kind'] === 'tree') {
            $written = realpath($dest);
            $tree = explode('/', $relative)[0];
            $treeReal = realpath($rootReal . '/' . $tree);
            if ($written === false || $treeReal === false || !str_starts_with($written, $treeReal . DIRECTORY_SEPARATOR)) {
                @unlink($dest);
                $zip->close();

                return ['ok' => false, 'error' => 'Backup path is not allowed'];
            }
        } else {
            $written = realpath($dest);
            $base = realpath(birkly_private_files_dir());
            if ($written === false || $base === false
                || (!str_starts_with($written, $base . DIRECTORY_SEPARATOR) && $written !== $base)) {
                @unlink($dest);
                $zip->close();

                return ['ok' => false, 'error' => 'Backup path is not allowed'];
            }
        }
        $restored++;
    }

    $zip->close();

    return ['ok' => true, 'restored' => $restored];
}