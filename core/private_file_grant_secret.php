<?php
/**
 * HMAC secret for private-file download grants (never in backups or exports).
 */

declare(strict_types=1);

require_once __DIR__ . '/birkly_paths.php';

const BIRKLY_PRIVATE_FILE_GRANT_SECRET_BASENAME = 'private_file_grant_hmac.key';

function birkly_private_file_grant_secret_relative_path(): string
{
    return 'settings/' . BIRKLY_PRIVATE_FILE_GRANT_SECRET_BASENAME;
}

function birkly_private_file_grant_secret_path(): string
{
    return birkly_project_root() . '/' . birkly_private_file_grant_secret_relative_path();
}

/**
 * Whether a path inside a backup zip must be skipped.
 */
function birkly_backup_excludes_relative_path(string $localPath): bool
{
    return $localPath === birkly_private_file_grant_secret_relative_path();
}

/**
 * @return string|null Raw secret bytes as hex, or null if unavailable
 */
function birkly_private_file_grant_secret(): ?string
{
    static $cached = null;
    if ($cached !== null) {
        return $cached === '' ? null : $cached;
    }

    $path = birkly_private_file_grant_secret_path();
    if (is_readable($path)) {
        $raw = trim((string) file_get_contents($path));
        if (preg_match('/^[a-f0-9]{64}$/', $raw) === 1) {
            $cached = $raw;

            return $cached;
        }
    }

    $dir = dirname($path);
    if (!is_dir($dir)) {
        @mkdir($dir, 0750, true);
    }
    $hex = bin2hex(random_bytes(32));
    if (@file_put_contents($path, $hex . "\n", LOCK_EX) === false) {
        $cached = '';

        return null;
    }
    @chmod($path, 0600);
    $cached = $hex;

    return $cached;
}