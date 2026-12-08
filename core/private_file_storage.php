<?php
/**
 * Private files library storage (not web-served; separate from public media/).
 */

declare(strict_types=1);

require_once __DIR__ . '/birkly_paths.php';
require_once __DIR__ . '/storage/safe_path.php';
require_once __DIR__ . '/media_storage.php';

function birkly_private_files_dir(): string
{
    require_once __DIR__ . '/birkly_data_paths.php';
    $dataRoot = birkly_data_root();
    if ($dataRoot !== null) {
        return rtrim($dataRoot, '/\\') . '/private-files';
    }

    return birkly_project_root() . '/data/private-files';
}

/**
 * Zip prefix for backup/restore (matches on-disk location under the CMS root).
 */
function birkly_private_files_backup_zip_prefix(): string
{
    $dir = birkly_private_files_dir();
    $root = rtrim(birkly_project_root(), '/\\');
    if (str_starts_with($dir, $root)) {
        return ltrim(str_replace('\\', '/', substr($dir, strlen($root))), '/');
    }

    return 'private-files';
}

/**
 * Web path prefix used for HTTP exposure probes (must stay non-servable).
 */
function birkly_private_files_http_path_prefix(): string
{
    return '/' . trim(birkly_private_files_backup_zip_prefix(), '/') . '/';
}

/**
 * Zip/backup path prefixes that may appear in older backups.
 *
 * @return list<string>
 */
function birkly_private_files_backup_zip_prefixes(): array
{
    $current = trim(birkly_private_files_backup_zip_prefix(), '/');
    $prefixes = [$current, 'private-files', 'data/private-files'];

    return array_values(array_unique($prefixes));
}

/**
 * Path inside the private-files storage root from a zip entry, or null.
 */
function birkly_private_files_inner_path_from_zip(string $zipRelative): ?string
{
    $zipRelative = str_replace('\\', '/', ltrim($zipRelative, '/'));
    foreach (birkly_private_files_backup_zip_prefixes() as $prefix) {
        if ($zipRelative === $prefix) {
            return '';
        }
        $lead = $prefix . '/';
        if (str_starts_with($zipRelative, $lead)) {
            $inner = substr($zipRelative, strlen($lead));
            $sanitized = birkly_path_sanitize_relative($inner);
            if ($sanitized === null) {
                return null;
            }

            return $sanitized;
        }
    }

    return null;
}

function birkly_private_files_metadata_path(): string
{
    return birkly_private_files_dir() . '/.metadata.json';
}

function birkly_private_files_shares_dir(): string
{
    return birkly_private_files_dir() . '/shares';
}

function birkly_validate_private_file_id(string $id): bool
{
    return preg_match('/^[a-f0-9]{32}$/', $id) === 1;
}

/**
 * @return array{ok:bool,message?:string}
 */
function birkly_private_files_ensure_storage(): array
{
    $root = birkly_private_files_dir();
    foreach (['', '/files', '/shares'] as $suffix) {
        $path = $root . $suffix;
        if (!is_dir($path) && !@mkdir($path, 0750, true)) {
            return ['ok' => false, 'message' => 'Could not create private files directory.'];
        }
    }

    $denyHtaccess = $root . '/.htaccess';
    if (!is_file($denyHtaccess)) {
        @file_put_contents($denyHtaccess, "<IfModule mod_authz_core.c>\nRequire all denied\n</IfModule>\n<IfModule !mod_authz_core.c>\nDeny from all\n</IfModule>\n");
    }
    $indexPhp = $root . '/index.php';
    if (!is_file($indexPhp)) {
        @file_put_contents($indexPhp, "<?php\nhttp_response_code(403);\nheader('Content-Type: text/plain; charset=utf-8');\necho \"Forbidden\\n\";\n");
    }

    return ['ok' => true];
}

/**
 * @return resource|false
 */
function birkly_private_file_metadata_lock()
{
    $ensure = birkly_private_files_ensure_storage();
    if (!$ensure['ok']) {
        return false;
    }
    $lockPath = birkly_private_files_dir() . '/.metadata.lock';
    $fp = fopen($lockPath, 'c+');
    if ($fp === false) {
        return false;
    }
    if (!flock($fp, LOCK_EX)) {
        fclose($fp);

        return false;
    }

    return $fp;
}

/**
 * @param resource $lock
 */
function birkly_private_file_metadata_unlock($lock): void
{
    if (!is_resource($lock)) {
        return;
    }
    flock($lock, LOCK_UN);
    fclose($lock);
}

/**
 * @return array<string, array<string, mixed>>
 */
function birkly_private_file_load_metadata(): array
{
    $lock = birkly_private_file_metadata_lock();
    if ($lock === false) {
        return [];
    }
    $metadata = birkly_private_file_load_metadata_unlocked();
    birkly_private_file_metadata_unlock($lock);

    return $metadata;
}

/**
 * @return array<string, array<string, mixed>>
 */
function birkly_private_file_load_metadata_unlocked(): array
{
    $path = birkly_private_files_metadata_path();
    if (!is_file($path)) {
        return [];
    }
    $raw = json_decode((string) file_get_contents($path), true);

    return is_array($raw) ? $raw : [];
}

/**
 * @param array<string, array<string, mixed>> $metadata
 */
function birkly_private_file_save_metadata_unlocked(array $metadata): bool
{
    $path = birkly_private_files_metadata_path();
    $json = json_encode($metadata, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
    if ($json === false) {
        return false;
    }

    $tmp = $path . '.tmp.' . bin2hex(random_bytes(4));
    if (file_put_contents($tmp, $json, LOCK_EX) === false) {
        @unlink($tmp);

        return false;
    }
    if (!@rename($tmp, $path)) {
        @unlink($tmp);

        return false;
    }

    return true;
}

/**
 * @param array<string, array<string, mixed>> $metadata
 */
function birkly_private_file_save_metadata(array $metadata): bool
{
    $ensure = birkly_private_files_ensure_storage();
    if (!$ensure['ok']) {
        return false;
    }
    $lock = birkly_private_file_metadata_lock();
    if ($lock === false) {
        return false;
    }
    $ok = birkly_private_file_save_metadata_unlocked($metadata);
    birkly_private_file_metadata_unlock($lock);

    return $ok;
}

/**
 * @param callable(array<string, array<string, mixed>>):bool $writer
 */
function birkly_private_file_with_metadata_lock(callable $writer): bool
{
    $ensure = birkly_private_files_ensure_storage();
    if (!$ensure['ok']) {
        return false;
    }
    $lock = birkly_private_file_metadata_lock();
    if ($lock === false) {
        return false;
    }
    $metadata = birkly_private_file_load_metadata_unlocked();
    $ok = (bool) $writer($metadata);
    if ($ok) {
        $ok = birkly_private_file_save_metadata_unlocked($metadata);
    }
    birkly_private_file_metadata_unlock($lock);

    return $ok;
}

function birkly_private_file_generate_id(): string
{
    return bin2hex(random_bytes(16));
}

function birkly_private_file_blob_path(string $fileId): string
{
    return birkly_private_files_dir() . '/files/' . $fileId;
}

/**
 * @return array{path:string,mime:string,filename:string,size:int}|null
 */
function birkly_private_file_resolve_blob(string $fileId): ?array
{
    if (!birkly_validate_private_file_id($fileId)) {
        return null;
    }

    $filesRoot = realpath(birkly_private_files_dir() . '/files');
    if ($filesRoot === false) {
        return null;
    }

    $candidate = $filesRoot . '/' . $fileId;
    $real = realpath($candidate);
    if ($real === false || !str_starts_with($real, $filesRoot . DIRECTORY_SEPARATOR) || !is_file($real)) {
        return null;
    }

    $metadata = birkly_private_file_load_metadata();
    if (!isset($metadata[$fileId]) || !is_array($metadata[$fileId])) {
        return null;
    }
    $item = $metadata[$fileId];
    $mime = (string) ($item['mime'] ?? mime_content_type($real) ?: 'application/octet-stream');
    $name = (string) ($item['original_name'] ?? 'download');

    return [
        'path' => $real,
        'mime' => $mime,
        'filename' => birkly_media_safe_download_filename($name),
        'size' => (int) ($item['size'] ?? filesize($real)),
    ];
}

/**
 * @return array<string, mixed>|null
 */
function birkly_private_file_get_record(string $fileId): ?array
{
    if (!birkly_validate_private_file_id($fileId)) {
        return null;
    }
    $metadata = birkly_private_file_load_metadata();
    $item = $metadata[$fileId] ?? null;

    return is_array($item) ? $item : null;
}

function birkly_private_file_delete(string $fileId): bool
{
    if (!birkly_validate_private_file_id($fileId)) {
        return false;
    }

    require_once __DIR__ . '/private_file_shares.php';
    birkly_private_file_revoke_shares_for_file($fileId);

    $blob = birkly_private_file_blob_path($fileId);

    return birkly_private_file_with_metadata_lock(static function (array &$metadata) use ($fileId, $blob): bool {
        if (!isset($metadata[$fileId])) {
            return false;
        }
        $filesRoot = realpath(birkly_private_files_dir() . '/files');
        if ($filesRoot !== false) {
            $real = realpath($blob);
            if ($real !== false && str_starts_with($real, $filesRoot) && is_file($real)) {
                @unlink($real);
            }
        }
        unset($metadata[$fileId]);

        return true;
    });
}

/**
 * @param array<string, mixed> $record
 */
function birkly_private_file_admin_list_item(array $record): array
{
    return [
        'id' => (string) ($record['id'] ?? ''),
        'original_name' => (string) ($record['original_name'] ?? ''),
        'mime' => (string) ($record['mime'] ?? ''),
        'size' => (int) ($record['size'] ?? 0),
        'created_at' => (string) ($record['created_at'] ?? ''),
        'uploaded_by' => (string) ($record['uploaded_by'] ?? ''),
        'note' => (string) ($record['note'] ?? ''),
    ];
}