<?php
/**
 * Private file upload validation (same allowlist and size limits as media).
 */

declare(strict_types=1);

require_once __DIR__ . '/private_file_storage.php';

/**
 * @return array{ok:bool,message?:string}
 */
function birkly_private_file_validate_uploaded_file(array $file): array
{
    require_once dirname(__DIR__) . '/api/admin_media.php';

    if (!isset($file['error']) || (int) $file['error'] === UPLOAD_ERR_NO_FILE) {
        return ['ok' => false, 'message' => 'No file uploaded.'];
    }
    if ((int) $file['error'] !== UPLOAD_ERR_OK) {
        return ['ok' => false, 'message' => 'Upload failed.'];
    }

    $maxBytes = admin_media_configured_max_bytes();
    if (($file['size'] ?? 0) > $maxBytes) {
        $mb = max(1, (int) round($maxBytes / (1024 * 1024)));

        return ['ok' => false, 'message' => 'File too large. Maximum size is ' . $mb . 'MB.'];
    }

    $original = (string) ($file['name'] ?? '');
    $extension = strtolower(pathinfo($original, PATHINFO_EXTENSION));
    $map = admin_media_extension_mime_map();
    if ($extension === '' || !isset($map[$extension])) {
        return ['ok' => false, 'message' => 'File type is not allowed.'];
    }

    $tmp = (string) ($file['tmp_name'] ?? '');
    if ($tmp === '' || !is_uploaded_file($tmp)) {
        return ['ok' => false, 'message' => 'Invalid upload.'];
    }

    $detected = '';
    if (function_exists('finfo_open')) {
        $finfo = finfo_open(FILEINFO_MIME_TYPE);
        if ($finfo !== false) {
            $detected = (string) finfo_file($finfo, $tmp);
            finfo_close($finfo);
        }
    }
    if ($detected === '') {
        $detected = (string) mime_content_type($tmp);
    }

    $expected = $map[$extension];
    if ($detected !== '' && $detected !== $expected && !($detected === 'application/octet-stream' && in_array($extension, ['jpg', 'jpeg', 'png', 'webp'], true))) {
        return ['ok' => false, 'message' => 'File type does not match extension.'];
    }

    return [
        'ok' => true,
        'extension' => $extension,
        'mime' => $expected,
        'original_name' => $original,
    ];
}

/**
 * @return array{ok:bool,data?:array<string,mixed>,message?:string}
 */
function birkly_private_file_store_upload(array $file, string $uploadedBy, string $note = ''): array
{
    $check = birkly_private_file_validate_uploaded_file($file);
    if (!$check['ok']) {
        return ['ok' => false, 'message' => $check['message'] ?? 'Upload rejected.'];
    }

    $ensure = birkly_private_files_ensure_storage();
    if (!$ensure['ok']) {
        return ['ok' => false, 'message' => $ensure['message'] ?? 'Storage unavailable.'];
    }

    $fileId = birkly_private_file_generate_id();
    $dest = birkly_private_file_blob_path($fileId);
    $tmpDest = $dest . '.tmp.' . bin2hex(random_bytes(4));

    if (!move_uploaded_file((string) $file['tmp_name'], $tmpDest)) {
        return ['ok' => false, 'message' => 'Could not save file.'];
    }
    if (!@rename($tmpDest, $dest)) {
        @unlink($tmpDest);

        return ['ok' => false, 'message' => 'Could not save file.'];
    }

    $record = [
        'id' => $fileId,
        'original_name' => (string) $check['original_name'],
        'mime' => (string) $check['mime'],
        'size' => (int) filesize($dest),
        'sha256' => hash_file('sha256', $dest),
        'created_at' => gmdate('c'),
        'uploaded_by' => $uploadedBy,
        'note' => $note,
    ];
    $saved = birkly_private_file_with_metadata_lock(static function (array &$metadata) use ($fileId, $record): bool {
        $metadata[$fileId] = $record;

        return true;
    });
    if (!$saved) {
        @unlink($dest);

        return ['ok' => false, 'message' => 'Could not save metadata.'];
    }

    return ['ok' => true, 'data' => $record];
}