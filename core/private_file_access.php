<?php
/**
 * Private file access for entry-bound grants (default deny).
 */

declare(strict_types=1);

require_once __DIR__ . '/public_read.php';
require_once __DIR__ . '/public_current_user.php';
require_once __DIR__ . '/private_file_storage.php';

/**
 * Top-level PrivateFile fields only (not sub-entries / repeaters).
 *
 * @return list<array<string, mixed>>
 */
function birkly_private_file_schema_fields($storage, string $collectionSlug): array
{
    require_once __DIR__ . '/fieldtype_presentation.php';
    $dir = birkly_fieldtype_resolve_collection_dir($storage, $collectionSlug);
    if ($dir === null) {
        return [];
    }
    require_once __DIR__ . '/fieldtype_html.php';
    $meta = birkly_collection_meta_with_schema($storage, $dir);
    $fields = birkly_collection_schema_fields($meta);
    $out = [];
    foreach ($fields as $field) {
        if (!is_array($field)) {
            continue;
        }
        if (strtolower((string) ($field['type'] ?? '')) !== 'privatefile') {
            continue;
        }
        $name = (string) ($field['name'] ?? '');
        if ($name !== '') {
            $out[] = $field;
        }
    }

    return $out;
}

/**
 * Stored file ID for a top-level field (current language slice).
 *
 * @param array<string, mixed> $entry
 */
function birkly_private_file_entry_field_value(array $entry, string $fieldName, ?string $language): string
{
    if (!array_key_exists($fieldName, $entry)) {
        return '';
    }
    $raw = $entry[$fieldName];
    if ($language !== null && $language !== '' && is_array($raw)) {
        $raw = $raw[$language] ?? $raw['en'] ?? reset($raw);
    }
    if (is_array($raw)) {
        return '';
    }
    $id = trim((string) $raw);

    return birkly_validate_private_file_id($id) ? $id : '';
}

/**
 * Core gate before the filter (collection public, published, filter entry, field holds file).
 *
 * @param array<string, mixed>|null $siteUser
 */
function birkly_private_file_core_access_allowed(
    string $fileId,
    string $collectionSlug,
    string $entryId,
    string $fieldName,
    ?string $language,
    ?array $siteUser,
    $storage = null
): bool {
    if (!birkly_validate_private_file_id($fileId)) {
        return false;
    }
    if ($storage === null) {
        require_once __DIR__ . '/storage/StorageFactory.php';
        $storage = get_storage();
    }

    $dir = birkly_public_resolve_collection_dir($storage, $collectionSlug);
    if ($dir === null) {
        return false;
    }
    $collectionMeta = $storage->read("collections/$dir/collection.json");
    if (!is_array($collectionMeta) || empty($collectionMeta['allow_public_read'])) {
        return false;
    }

    $entry = $storage->read("collections/$dir/entries/$entryId.json");
    if (!is_array($entry) || (string) ($entry['status'] ?? '') !== 'published') {
        return false;
    }

    if ($language !== null && $language !== '') {
        $entry = birkly_public_transform_entry_for_language(
            $entry,
            $language,
            !empty($collectionMeta['multilanguage']['enabled']),
            is_array($collectionMeta['multilanguage']['languages'] ?? null)
                ? $collectionMeta['multilanguage']['languages']
                : []
        );
    }

    $filtered = birkly_public_filter_entry($entry, $collectionSlug, 'get');
    if ($filtered === null) {
        return false;
    }

    $schemaFields = birkly_private_file_schema_fields($storage, $collectionSlug);
    $fieldFound = false;
    foreach ($schemaFields as $field) {
        if ((string) ($field['name'] ?? '') !== $fieldName) {
            continue;
        }
        $fieldFound = true;
        $stored = birkly_private_file_entry_field_value($filtered, $fieldName, $language);
        if ($stored !== $fileId) {
            return false;
        }
        break;
    }
    if (!$fieldFound) {
        return false;
    }

    if (birkly_private_file_resolve_blob($fileId) === null) {
        return false;
    }

    if (!function_exists('apply_filters')) {
        require_once __DIR__ . '/plugins.php';
    }
    birkly_public_bootstrap_plugins();

    $context = [
        'file_id' => $fileId,
        'collection' => $collectionSlug,
        'entry_id' => $entryId,
        'field' => $fieldName,
        'language' => $language ?? '',
        'site_user' => $siteUser,
        'entry' => $filtered,
    ];
    $narrow = apply_filters('birkly_private_file_access_allowed', true, $context);

    return $narrow === true;
}

/**
 * Whether a guest (no site user) may access this file in context.
 */
function birkly_private_file_guest_access_allowed(
    string $fileId,
    string $collectionSlug,
    string $entryId,
    string $fieldName,
    ?string $language,
    $storage = null
): bool {
    return birkly_private_file_core_access_allowed(
        $fileId,
        $collectionSlug,
        $entryId,
        $fieldName,
        $language,
        null,
        $storage
    );
}