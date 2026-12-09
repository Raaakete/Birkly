<?php
/**
 * Share links for private files (token stored as hash only).
 */

declare(strict_types=1);

require_once __DIR__ . '/private_file_storage.php';

function birkly_private_file_share_download_session_ttl(): int
{
    return 900;
}

/**
 * Range resume is free only after a counted download opened a short-lived session.
 *
 * @param array<string, mixed> $record
 */
function birkly_private_file_share_download_session_allows_range(array $record): bool
{
    if ((int) ($record['download_count'] ?? 0) < 1) {
        return false;
    }
    $expires = (int) ($record['download_session_expires_at'] ?? 0);

    return $expires > time();
}

function birkly_private_file_share_path(string $shareId): string
{
    return birkly_private_files_shares_dir() . '/' . $shareId . '.json';
}

function birkly_validate_private_share_id(string $id): bool
{
    return preg_match('/^[a-f0-9]{32}$/', $id) === 1;
}

/**
 * @return array<string, mixed>|null
 */
function birkly_private_file_share_load(string $shareId): ?array
{
    if (!birkly_validate_private_share_id($shareId)) {
        return null;
    }
    $path = birkly_private_file_share_path($shareId);
    if (!is_file($path)) {
        return null;
    }
    $data = json_decode((string) file_get_contents($path), true);

    return is_array($data) ? $data : null;
}

/**
 * @param array<string, mixed> $record
 */
function birkly_private_file_share_save(string $shareId, array $record): bool
{
    if (!birkly_validate_private_share_id($shareId)) {
        return false;
    }
    birkly_private_files_ensure_storage();
    $path = birkly_private_file_share_path($shareId);
    $json = json_encode($record, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
    if ($json === false) {
        return false;
    }
    $tmp = $path . '.tmp.' . bin2hex(random_bytes(4));
    if (file_put_contents($tmp, $json, LOCK_EX) === false) {
        @unlink($tmp);

        return false;
    }

    return @rename($tmp, $path);
}

/**
 * @return list<array<string, mixed>>
 */
function birkly_private_file_shares_for_file(string $fileId): array
{
    if (!birkly_validate_private_file_id($fileId)) {
        return [];
    }
    $dir = birkly_private_files_shares_dir();
    if (!is_dir($dir)) {
        return [];
    }
    $out = [];
    foreach (glob($dir . '/*.json') ?: [] as $path) {
        $data = json_decode((string) file_get_contents($path), true);
        if (!is_array($data) || (string) ($data['file_id'] ?? '') !== $fileId) {
            continue;
        }
        $out[] = birkly_private_file_share_admin_view($data);
    }
    usort($out, static fn ($a, $b) => strcmp((string) ($b['created_at'] ?? ''), (string) ($a['created_at'] ?? '')));

    return $out;
}

/**
 * @param array<string, mixed> $record
 * @return array<string, mixed>
 */
function birkly_private_file_share_admin_view(array $record): array
{
    $now = time();
    $revoked = !empty($record['revoked_at']);
    $expiresAt = (int) ($record['expires_at'] ?? 0);
    $max = (int) ($record['max_downloads'] ?? 0);
    $count = (int) ($record['download_count'] ?? 0);
    $expired = $expiresAt > 0 && $now > $expiresAt;
    $limitReached = $max > 0 && $count >= $max;

    $status = 'active';
    if ($revoked) {
        $status = 'revoked';
    } elseif ($expired) {
        $status = 'expired';
    } elseif ($limitReached) {
        $status = 'limit_reached';
    }

    return [
        'share_id' => (string) ($record['share_id'] ?? ''),
        'file_id' => (string) ($record['file_id'] ?? ''),
        'status' => $status,
        'expires_at' => $expiresAt > 0 ? gmdate('c', $expiresAt) : null,
        'max_downloads' => $max,
        'download_count' => $count,
        'created_at' => (string) ($record['created_at'] ?? ''),
        'note' => (string) ($record['note'] ?? ''),
        'revoked_at' => !empty($record['revoked_at']) ? (string) $record['revoked_at'] : null,
    ];
}

/**
 * @return array{ok:bool,data?:array<string,mixed>,message?:string}
 */
function birkly_private_file_share_create(
    string $fileId,
    string $createdBy,
    int $expiresAt,
    int $maxDownloads,
    string $note = ''
): array {
    if (!birkly_private_file_resolve_blob($fileId)) {
        return ['ok' => false, 'message' => 'File not found.'];
    }
    if ($expiresAt > 0 && $expiresAt < time()) {
        return ['ok' => false, 'message' => 'Expiry must be in the future.'];
    }
    if ($maxDownloads < 0) {
        $maxDownloads = 0;
    }

    $token = bin2hex(random_bytes(32));
    $shareId = birkly_private_file_generate_id();
    $record = [
        'share_id' => $shareId,
        'file_id' => $fileId,
        'token_hash' => hash('sha256', $token),
        'expires_at' => $expiresAt,
        'max_downloads' => $maxDownloads,
        'download_count' => 0,
        'revoked_at' => null,
        'created_at' => gmdate('c'),
        'created_by' => $createdBy,
        'note' => $note,
    ];
    if (!birkly_private_file_share_save($shareId, $record)) {
        return ['ok' => false, 'message' => 'Could not save share link.'];
    }

    require_once __DIR__ . '/hosting_urls.php';
    $url = birkly_hosting_absolute_app_url('/download/file?t=' . rawurlencode($token));

    return [
        'ok' => true,
        'data' => array_merge(birkly_private_file_share_admin_view($record), [
            'url' => $url,
            'token' => $token,
        ]),
    ];
}

function birkly_private_file_share_revoke(string $shareId): bool
{
    $record = birkly_private_file_share_load($shareId);
    if ($record === null) {
        return false;
    }
    $record['revoked_at'] = gmdate('c');

    return birkly_private_file_share_save($shareId, $record);
}

function birkly_private_file_revoke_shares_for_file(string $fileId): void
{
    $dir = birkly_private_files_shares_dir();
    if (!is_dir($dir)) {
        return;
    }
    foreach (glob($dir . '/*.json') ?: [] as $path) {
        $data = json_decode((string) file_get_contents($path), true);
        if (!is_array($data) || (string) ($data['file_id'] ?? '') !== $fileId) {
            continue;
        }
        $data['revoked_at'] = gmdate('c');
        $shareId = (string) ($data['share_id'] ?? basename($path, '.json'));
        birkly_private_file_share_save($shareId, $data);
    }
}

/**
 * Validate share record state (no download increment).
 *
 * @param array<string, mixed> $data
 * @return array{ok:bool,share_id?:string,file_id?:string,reason?:string,record?:array<string,mixed>}
 */
function birkly_private_file_share_validate_record(array $data, string $shareId): array
{
    if (!empty($data['revoked_at'])) {
        return ['ok' => false, 'reason' => 'revoked', 'share_id' => $shareId, 'file_id' => (string) ($data['file_id'] ?? '')];
    }
    $expiresAt = (int) ($data['expires_at'] ?? 0);
    if ($expiresAt > 0 && time() > $expiresAt) {
        return ['ok' => false, 'reason' => 'expired', 'share_id' => $shareId, 'file_id' => (string) ($data['file_id'] ?? '')];
    }
    $max = (int) ($data['max_downloads'] ?? 0);
    $count = (int) ($data['download_count'] ?? 0);
    if ($max > 0 && $count >= $max) {
        return ['ok' => false, 'reason' => 'limit', 'share_id' => $shareId, 'file_id' => (string) ($data['file_id'] ?? '')];
    }

    return [
        'ok' => true,
        'share_id' => $shareId,
        'file_id' => (string) ($data['file_id'] ?? ''),
        'record' => $data,
    ];
}

/**
 * Resolve token and atomically consume one download under an exclusive lock.
 *
 * @return array{ok:bool,share_id?:string,file_id?:string,reason?:string,record?:array<string,mixed>}
 */
function birkly_private_file_share_claim_download(string $token): array
{
    if (!preg_match('/^[a-f0-9]{64}$/i', $token)) {
        return ['ok' => false, 'reason' => 'bad_token'];
    }
    $hash = hash('sha256', $token);
    $dir = birkly_private_files_shares_dir();
    if (!is_dir($dir)) {
        return ['ok' => false, 'reason' => 'bad_token'];
    }

    foreach (glob($dir . '/*.json') ?: [] as $path) {
        $shareId = basename($path, '.json');
        if (!birkly_validate_private_share_id($shareId)) {
            continue;
        }
        $fp = fopen($path, 'c+');
        if ($fp === false) {
            continue;
        }
        if (!flock($fp, LOCK_EX)) {
            fclose($fp);
            continue;
        }
        $raw = stream_get_contents($fp);
        $data = json_decode(is_string($raw) ? $raw : '', true);
        if (!is_array($data) || !hash_equals((string) ($data['token_hash'] ?? ''), $hash)) {
            flock($fp, LOCK_UN);
            fclose($fp);
            continue;
        }
        $check = birkly_private_file_share_validate_record($data, $shareId);
        if (empty($check['ok'])) {
            flock($fp, LOCK_UN);
            fclose($fp);

            return $check;
        }
        $data['download_count'] = (int) ($data['download_count'] ?? 0) + 1;
        $data['download_session_expires_at'] = time() + birkly_private_file_share_download_session_ttl();
        $json = json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
        if ($json === false) {
            flock($fp, LOCK_UN);
            fclose($fp);

            return ['ok' => false, 'reason' => 'bad_token'];
        }
        ftruncate($fp, 0);
        rewind($fp);
        fwrite($fp, $json);
        fflush($fp);
        flock($fp, LOCK_UN);
        fclose($fp);

        return [
            'ok' => true,
            'share_id' => $shareId,
            'file_id' => (string) ($data['file_id'] ?? ''),
            'record' => $data,
        ];
    }

    return ['ok' => false, 'reason' => 'bad_token'];
}

/**
 * @return array{ok:bool,share_id?:string,file_id?:string,reason?:string,record?:array<string,mixed>}
 */
function birkly_private_file_share_resolve_token(string $token): array
{
    $lookup = birkly_private_file_share_lookup_token($token);
    if (empty($lookup['ok'])) {
        return $lookup;
    }
    $shareId = (string) ($lookup['share_id'] ?? '');
    $data = is_array($lookup['record'] ?? null) ? $lookup['record'] : [];

    return birkly_private_file_share_validate_record($data, $shareId);
}

/**
 * Resolve token without enforcing download limits (revoked/expired only).
 *
 * @return array{ok:bool,share_id?:string,file_id?:string,reason?:string,record?:array<string,mixed>}
 */
function birkly_private_file_share_lookup_token(string $token): array
{
    if (!preg_match('/^[a-f0-9]{64}$/i', $token)) {
        return ['ok' => false, 'reason' => 'bad_token'];
    }
    $hash = hash('sha256', $token);
    $dir = birkly_private_files_shares_dir();
    if (!is_dir($dir)) {
        return ['ok' => false, 'reason' => 'bad_token'];
    }
    foreach (glob($dir . '/*.json') ?: [] as $path) {
        $data = json_decode((string) file_get_contents($path), true);
        if (!is_array($data) || !hash_equals((string) ($data['token_hash'] ?? ''), $hash)) {
            continue;
        }
        $shareId = (string) ($data['share_id'] ?? basename($path, '.json'));
        if (!empty($data['revoked_at'])) {
            return ['ok' => false, 'reason' => 'revoked', 'share_id' => $shareId, 'file_id' => (string) ($data['file_id'] ?? '')];
        }
        $expiresAt = (int) ($data['expires_at'] ?? 0);
        if ($expiresAt > 0 && time() > $expiresAt) {
            return ['ok' => false, 'reason' => 'expired', 'share_id' => $shareId, 'file_id' => (string) ($data['file_id'] ?? '')];
        }

        return [
            'ok' => true,
            'share_id' => $shareId,
            'file_id' => (string) ($data['file_id'] ?? ''),
            'record' => $data,
        ];
    }

    return ['ok' => false, 'reason' => 'bad_token'];
}

/**
 * @param array<string, mixed> $record
 */
function birkly_private_file_share_increment_download(string $shareId, array $record): bool
{
    $record['download_count'] = (int) ($record['download_count'] ?? 0) + 1;

    return birkly_private_file_share_save($shareId, $record);
}