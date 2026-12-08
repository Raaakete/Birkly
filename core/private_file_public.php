<?php
/**
 * Public API and SSR shaping for PrivateFile fields.
 */

declare(strict_types=1);

require_once __DIR__ . '/private_file_grant.php';
require_once __DIR__ . '/private_file_access.php';
require_once __DIR__ . '/public_current_user.php';

/**
 * Replace top-level PrivateFile values for public API (grants or null).
 *
 * @param array<string, mixed> $entry
 * @return array<string, mixed>
 */
function birkly_private_file_public_hydrate_entry(
    array $entry,
    string $collectionSlug,
    ?string $language,
    $storage = null
): array {
    if (!empty($GLOBALS['birkly_project_ssr_active'])) {
        return birkly_private_file_public_empty_entry_fields($entry, $collectionSlug, $storage);
    }

    if ($storage === null) {
        require_once __DIR__ . '/storage/StorageFactory.php';
        $storage = get_storage();
    }

    $privateFields = birkly_private_file_schema_fields($storage, $collectionSlug);
    if ($privateFields === []) {
        return $entry;
    }

    $entryId = (string) ($entry['id'] ?? '');
    if ($entryId === '') {
        return $entry;
    }

    $siteUser = null;
    $siteUserResolved = false;

    foreach ($privateFields as $field) {
        $name = (string) ($field['name'] ?? '');
        if ($name === '') {
            continue;
        }
        $fileId = birkly_private_file_entry_field_value($entry, $name, $language);
        if ($fileId === '') {
            $entry[$name] = null;
            continue;
        }

        if (!$siteUserResolved) {
            $siteUser = birkly_private_file_public_resolve_site_user();
            $siteUserResolved = true;
        }

        $lang = $language ?? '';
        if (!birkly_private_file_core_access_allowed(
            $fileId,
            $collectionSlug,
            $entryId,
            $name,
            $lang !== '' ? $lang : null,
            $siteUser,
            $storage
        )) {
            $entry[$name] = null;
            continue;
        }

        $grant = birkly_private_file_grant_issue(
            $fileId,
            $collectionSlug,
            $entryId,
            $name,
            $lang,
            $siteUser,
            $storage
        );
        if ($grant === null) {
            $entry[$name] = null;
            continue;
        }

        $blob = birkly_private_file_resolve_blob($fileId);
        $meta = birkly_private_file_load_metadata();
        $row = $meta[$fileId] ?? [];
        $entry[$name] = [
            'url' => birkly_private_file_grant_download_url($grant),
            'name' => (string) ($row['original_name'] ?? 'download'),
            'size' => (int) ($row['size'] ?? 0),
            'expires_at' => gmdate('c', time() + BIRKLY_PRIVATE_FILE_GRANT_TTL),
        ];
    }

    return $entry;
}

/**
 * @param array<string, mixed> $entry
 * @return array<string, mixed>
 */
function birkly_private_file_public_empty_entry_fields(
    array $entry,
    string $collectionSlug,
    $storage = null
): array {
    if ($storage === null) {
        require_once __DIR__ . '/storage/StorageFactory.php';
        $storage = get_storage();
    }
    foreach (birkly_private_file_schema_fields($storage, $collectionSlug) as $field) {
        $name = (string) ($field['name'] ?? '');
        if ($name !== '' && array_key_exists($name, $entry)) {
            $entry[$name] = '';
        }
    }

    return $entry;
}

/**
 * @param array<string, mixed> $entry
 */
function birkly_private_file_public_entry_has_grant(array $entry): bool
{
    foreach ($entry as $value) {
        if (!is_array($value)) {
            continue;
        }
        if (isset($value['url']) && is_string($value['url']) && str_contains($value['url'], '/download/file?g=')) {
            return true;
        }
    }

    return false;
}

/**
 * Walk a public API or page_bundle payload for hydrated private-file grants.
 */
function birkly_private_file_public_payload_has_grant(mixed $payload): bool
{
    if (!is_array($payload)) {
        return false;
    }
    if (birkly_private_file_public_entry_has_grant($payload)) {
        return true;
    }
    foreach ($payload as $value) {
        if (!is_array($value)) {
            continue;
        }
        if (birkly_private_file_public_entry_has_grant($value)) {
            return true;
        }
        if (birkly_private_file_public_payload_has_grant($value)) {
            return true;
        }
    }

    return false;
}

function birkly_private_file_public_apply_grant_cache_headers(mixed $payload): void
{
    if (!birkly_private_file_public_payload_has_grant($payload)) {
        return;
    }
    header('Cache-Control: private, no-store');
    header('Vary: Cookie');
}

function birkly_private_file_public_resolve_read_language(): ?string
{
    if (isset($_REQUEST['language']) && is_string($_REQUEST['language'])) {
        $lang = trim($_REQUEST['language']);
        return $lang !== '' ? $lang : null;
    }

    return null;
}

/**
 * @param list<array<string, mixed>> $entries
 * @return list<array<string, mixed>>
 */
function birkly_private_file_public_hydrate_entries(
    array $entries,
    string $collectionSlug,
    ?string $language,
    $storage = null
): array {
    $out = [];
    foreach ($entries as $entry) {
        if (!is_array($entry)) {
            continue;
        }
        $out[] = birkly_private_file_public_hydrate_entry($entry, $collectionSlug, $language, $storage);
    }

    return $out;
}

function birkly_private_file_public_register_filters(): void
{
    // Hydration runs after birkly_public_filter_entry() in public read paths (not on this filter).
}

/**
 * Resolve site user for grant hydration without starting a session for anonymous guests.
 *
 * @return array<string, mixed>|null
 */
function birkly_private_file_public_resolve_site_user(): ?array
{
    require_once __DIR__ . '/site_session_request.php';
    if (!birkly_site_session_request_indicated()) {
        return null;
    }

    return birkly_public_current_user();
}