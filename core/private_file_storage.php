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
    return birkly_project_root() . '/private-files';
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
 * @return array<string, array<string, mixed>>
 */
function birkly_private_file_load_metadata(): array
{
    $ensure = birkly_private_files_ensure_storage();
    if (!$ensure['ok']) {
        return [];
    }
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
function birkly_private_file_save_metadata(array $metadata): bool
{
    $ensure = birkly_private_files_ensure_storage();
    if (!$ensure['ok']) {
        return false;
    }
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

    $metadata = birkly_private_file_load_metadata();
    if (!isset($metadata[$fileId])) {
        return false;
    }

    $blob = birkly_private_file_blob_path($fileId);
    $filesRoot = realpath(birkly_private_files_dir() . '/files');
    if ($filesRoot !== false) {
        $real = realpath($blob);
        if ($real !== false && str_starts_with($real, $filesRoot) && is_file($real)) {
            @unlink($real);
        }
    }

    unset($metadata[$fileId]);

    return birkly_private_file_save_metadata($metadata);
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