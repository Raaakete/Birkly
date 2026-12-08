<?php
/**
 * Stateless HMAC download grants for entry-bound private files.
 */

declare(strict_types=1);

require_once __DIR__ . '/private_file_grant_secret.php';
require_once __DIR__ . '/private_file_access.php';
require_once __DIR__ . '/hosting_urls.php';

const BIRKLY_PRIVATE_FILE_GRANT_TTL = 900;

/**
 * @param array<string, mixed>|null $siteUser
 */
function birkly_private_file_grant_issue(
    string $fileId,
    string $collectionSlug,
    string $entryId,
    string $fieldName,
    string $language,
    ?array $siteUser,
    $storage = null
): ?string {
    $siteUserId = '';
    if (is_array($siteUser) && !empty($siteUser['id'])) {
        $siteUserId = (string) $siteUser['id'];
    }

    if (!birkly_private_file_core_access_allowed(
        $fileId,
        $collectionSlug,
        $entryId,
        $fieldName,
        $language !== '' ? $language : null,
        $siteUser,
        $storage
    )) {
        return null;
    }

    $secret = birkly_private_file_grant_secret();
    if ($secret === null) {
        return null;
    }

    $exp = time() + BIRKLY_PRIVATE_FILE_GRANT_TTL;
    $payload = implode('|', [
        'v1',
        $fileId,
        $collectionSlug,
        $entryId,
        $fieldName,
        $language,
        $siteUserId,
        (string) $exp,
    ]);
    $sig = hash_hmac('sha256', $payload, hex2bin($secret));
    $encoded = rtrim(strtr(base64_encode($payload), '+/', '-_'), '=');

    return $encoded . '.' . $sig;
}

/**
 * @return array<string, mixed>|null Decoded grant fields on success
 */
function birkly_private_file_grant_decode(string $grant): ?array
{
    $grant = trim($grant);
    if ($grant === '' || !str_contains($grant, '.')) {
        return null;
    }
    [$encoded, $sig] = explode('.', $grant, 2);
    $secret = birkly_private_file_grant_secret();
    if ($secret === null) {
        return null;
    }
    $payload = base64_decode(strtr($encoded, '-_', '+/'), true);
    if ($payload === false) {
        return null;
    }
    $expected = hash_hmac('sha256', $payload, hex2bin($secret));
    if (!hash_equals($expected, $sig)) {
        return null;
    }
    $parts = explode('|', $payload);
    if (count($parts) !== 8 || ($parts[0] ?? '') !== 'v1') {
        return null;
    }
    $exp = (int) ($parts[7] ?? 0);
    if ($exp < time()) {
        return null;
    }

    return [
        'file_id' => (string) $parts[1],
        'collection' => (string) $parts[2],
        'entry_id' => (string) $parts[3],
        'field' => (string) $parts[4],
        'language' => (string) $parts[5],
        'site_user_id' => (string) $parts[6],
        'exp' => $exp,
    ];
}

function birkly_private_file_grant_download_url(string $grant): string
{
    return birkly_hosting_absolute_app_url('/download/file?g=' . rawurlencode($grant));
}