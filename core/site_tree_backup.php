<?php

declare(strict_types=1);

require_once __DIR__ . '/birkly_paths.php';
require_once __DIR__ . '/project_site.php';

function birkly_copy_directory_tree(string $source, string $destination): bool
{
    if (!is_dir($source)) {
        return false;
    }
    if (!is_dir($destination) && !@mkdir($destination, 0755, true)) {
        return false;
    }

    $iterator = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($source, RecursiveDirectoryIterator::SKIP_DOTS),
        RecursiveIteratorIterator::SELF_FIRST
    );

    foreach ($iterator as $item) {
        $target = $destination . DIRECTORY_SEPARATOR . $iterator->getSubPathName();
        if ($item->isDir()) {
            if (!is_dir($target) && !@mkdir($target, 0755, true)) {
                return false;
            }
        } elseif (!@copy($item->getPathname(), $target)) {
            return false;
        }
    }

    return true;
}

/**
 * @return array{ok: bool, path?: string, error?: string}
 */
function birkly_backup_content_and_project_trees(): array
{
    $root = birkly_project_root();
    $stamp = gmdate('Y-m-d-His');
    $backupBase = $root . '/data/pre_starter_backups/pre-starter-' . $stamp;
    $contentSrc = $root . '/content';
    $projectSrc = $root . '/' . birkly_public_site_dir();

    if (!is_dir($root . '/data') && !@mkdir($root . '/data', 0755, true)) {
        return ['ok' => false, 'error' => 'Could not create data directory for backup'];
    }
    if (!is_dir($root . '/data/pre_starter_backups') && !@mkdir($root . '/data/pre_starter_backups', 0755, true)) {
        return ['ok' => false, 'error' => 'Could not create pre_starter_backups directory'];
    }
    if (!@mkdir($backupBase, 0755, true)) {
        return ['ok' => false, 'error' => 'Could not create backup directory'];
    }

    $copied = false;
    if (is_dir($contentSrc)) {
        if (!birkly_copy_directory_tree($contentSrc, $backupBase . '/content')) {
            return ['ok' => false, 'error' => 'Backup of content/ failed'];
        }
        $copied = true;
    }
    if (is_dir($projectSrc)) {
        if (!birkly_copy_directory_tree($projectSrc, $backupBase . '/project')) {
            return ['ok' => false, 'error' => 'Backup of project/ failed'];
        }
        $copied = true;
    }

    if (!$copied) {
        return ['ok' => true, 'path' => $backupBase];
    }

    return ['ok' => true, 'path' => $backupBase];
}

function birkly_site_has_content_entries(): bool
{
    $root = birkly_project_root();
    foreach (glob($root . '/content/collections/*/entries/*.json') ?: [] as $file) {
        if (is_file($file)) {
            return true;
        }
    }

    return false;
}

function birkly_site_has_project_files(): bool
{
    $root = birkly_project_root();
    $websiteRoot = $root . '/' . birkly_public_site_dir();
    if (!is_dir($websiteRoot)) {
        return false;
    }

    $iterator = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($websiteRoot, RecursiveDirectoryIterator::SKIP_DOTS)
    );
    foreach ($iterator as $item) {
        if ($item->isFile()) {
            return true;
        }
    }

    return false;
}

function birkly_site_needs_starter_install_confirmation(): bool
{
    return birkly_site_has_content_entries() || birkly_site_has_project_files();
}

/**
 * @param array<string, mixed> $input
 */
function birkly_starter_install_confirmation_ok(array $input): bool
{
    if (!empty($input['confirm_install_starter'])) {
        return true;
    }
    $confirm = trim((string) ($input['confirm'] ?? ''));

    return $confirm === 'INSTALL_STARTER_OVERWRITE';
}

/**
 * @return array{success: bool, message?: string, backup_path?: string, data?: array<string, mixed>}
 */
function birkly_guarded_install_starter_template(string $templateId, array $input): array
{
    require_once __DIR__ . '/demo_starter_templates.php';

    $needsConfirm = birkly_site_needs_starter_install_confirmation();
    if ($needsConfirm && !birkly_starter_install_confirmation_ok($input)) {
        return [
            'success' => false,
            'message' => 'This site already has content or project files. Confirm overwrite to install a starter template.',
            'requires_confirmation' => true,
        ];
    }

    $backupPath = null;
    if ($needsConfirm) {
        $backup = birkly_backup_content_and_project_trees();
        if (empty($backup['ok'])) {
            return [
                'success' => false,
                'message' => $backup['error'] ?? 'Could not back up existing site files',
            ];
        }
        $backupPath = $backup['path'] ?? null;
    }

    $result = birkly_demo_install_starter_template($templateId, birkly_project_root());
    if ($backupPath !== null && !empty($result['success'])) {
        $result['backup_path'] = $backupPath;
        $relative = str_replace('\\', '/', $backupPath);
        $root = str_replace('\\', '/', birkly_project_root());
        if (str_starts_with($relative, $root)) {
            $result['backup_path_relative'] = ltrim(substr($relative, strlen($root)), '/');
        }
    }

    return $result;
}