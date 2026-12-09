<?php
/**
 * Shared collection configuration for AI create/update (entry_method, sub_collections, public API).
 */

declare(strict_types=1);

/** @return list<string> */
function birkly_ai_valid_entry_methods(): array
{
    return ['admin_only', 'public_api', 'user_submit'];
}

function birkly_ai_generate_public_api_key(): string
{
    $chars = 'ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz0123456789';
    $apiKey = 'birkly_';
    for ($i = 0; $i < 32; $i++) {
        $apiKey .= $chars[random_int(0, strlen($chars) - 1)];
    }

    return $apiKey;
}

/**
 * Canonical api_settings model — keys are derived from this schema so validation cannot drift.
 *
 * @return array<string, callable(mixed): mixed>
 */
function birkly_collection_api_settings_schema(): array
{
    return [
        'auto_publish' => static fn (mixed $v): bool => !empty($v),
        'rate_limit' => static fn (mixed $v): int => isset($v) ? (int) $v : 10,
        'notification_email' => static fn (mixed $v): string => (string) ($v ?? ''),
        'email_connection_alias' => static fn (mixed $v): string => trim((string) ($v ?? '')),
        'captcha_provider' => static fn (mixed $v): string => (string) ($v ?? ''),
        'captcha_site_key' => static fn (mixed $v): string => (string) ($v ?? ''),
        'captcha_secret_key' => static fn (mixed $v): string => (string) ($v ?? ''),
        'allow_anonymous_submit' => static fn (mixed $v): bool => !empty($v),
    ];
}

/** @return list<string> */
function birkly_collection_api_settings_keys(): array
{
    return array_keys(birkly_collection_api_settings_schema());
}

/**
 * @param array<string, mixed> $apiSettings
 * @return list<string>
 */
function birkly_collection_api_settings_unknown_keys(array $apiSettings): array
{
    $allowed = birkly_collection_api_settings_keys();
    $unknown = [];
    foreach ($apiSettings as $key => $_) {
        if (!in_array((string) $key, $allowed, true)) {
            $unknown[] = (string) $key;
        }
    }
    return $unknown;
}

/**
 * @param array<string, mixed> $apiSettings
 */
function birkly_validate_api_settings_keys(array $apiSettings): ?string
{
    $unknown = birkly_collection_api_settings_unknown_keys($apiSettings);
    if ($unknown !== []) {
        return 'Unknown api_settings keys: ' . implode(', ', $unknown);
    }
    return null;
}

/**
 * @param array<string, mixed> $apiSettings
 * @return array<string, mixed>
 */
function birkly_migrate_collection_api_settings(array $apiSettings): array
{
    unset($apiSettings['public_read_fields'], $apiSettings['public_read_requires'], $apiSettings['allow_anonymous_read']);
    return $apiSettings;
}

/**
 * @param array<string, mixed> $apiSettings
 * @return array<string, mixed>
 */
function birkly_ai_normalize_api_settings(array $apiSettings): array
{
    $apiSettings = birkly_migrate_collection_api_settings($apiSettings);
    $schema = birkly_collection_api_settings_schema();
    $normalized = [];
    foreach ($schema as $key => $normalize) {
        $normalized[$key] = array_key_exists($key, $apiSettings)
            ? $normalize($apiSettings[$key])
            : $normalize(null);
    }

    return $normalized;
}

/**
 * Normalize only keys present in the input (for partial api_settings updates).
 *
 * @param array<string, mixed> $apiSettings
 * @return array<string, mixed>
 */
function birkly_ai_normalize_api_settings_patch(array $apiSettings): array
{
    $apiSettings = birkly_migrate_collection_api_settings($apiSettings);
    $schema = birkly_collection_api_settings_schema();
    $normalized = [];
    foreach ($schema as $key => $normalize) {
        if (array_key_exists($key, $apiSettings)) {
            $normalized[$key] = $normalize($apiSettings[$key]);
        }
    }

    return $normalized;
}

/**
 * Merge api_settings into collection metadata (works without entry_method in the payload).
 *
 * @param array<string, mixed> $collection
 * @param array<string, mixed> $apiSettings
 * @param array<string, mixed>|null $existing
 */
function birkly_ai_apply_api_settings_patch(array &$collection, array $apiSettings, ?array $existing = null): void
{
    $entryMethod = (string) ($collection['entry_method'] ?? ($existing['entry_method'] ?? 'admin_only'));
    if ($entryMethod !== 'public_api') {
        return;
    }

    $normalized = birkly_ai_normalize_api_settings_patch($apiSettings);
    $base = [];
    if (is_array($existing['api_settings'] ?? null)) {
        $base = birkly_migrate_collection_api_settings($existing['api_settings']);
    } elseif (is_array($collection['api_settings'] ?? null)) {
        $base = birkly_migrate_collection_api_settings($collection['api_settings']);
    }
    $collection['api_settings'] = array_merge($base, $normalized);
}

/**
 * Apply entry_method + api_key/api_settings to collection metadata.
 *
 * @param array<string, mixed> $collection
 * @param array<string, mixed> $actionData
 * @param array<string, mixed>|null $existing
 */
function birkly_ai_apply_entry_method_config(array &$collection, array $actionData, ?array $existing = null): void
{
    if (!isset($actionData['entry_method'])) {
        return;
    }

    $entryMethod = (string) $actionData['entry_method'];
    if (!in_array($entryMethod, birkly_ai_valid_entry_methods(), true)) {
        $entryMethod = 'admin_only';
    }

    $collection['entry_method'] = $entryMethod;
    $apiKey = (string) ($actionData['api_key'] ?? '');

    if ($entryMethod === 'public_api') {
        if ($apiKey === '' && is_array($existing) && !empty($existing['api_key'])) {
            $apiKey = (string) $existing['api_key'];
        }
        if ($apiKey === '') {
            $apiKey = birkly_ai_generate_public_api_key();
        }
        $collection['api_key'] = $apiKey;
        if (!isset($actionData['api_settings']) && !isset($collection['api_settings'])) {
            $collection['api_settings'] = birkly_ai_normalize_api_settings([]);
        }
    } else {
        unset($collection['api_key']);
        if (!isset($actionData['api_settings'])) {
            unset($collection['api_settings']);
        }
    }
}

/**
 * @param array<int, mixed> $fields
 * @return list<array<string, mixed>>
 */
function birkly_ai_normalize_sub_collection_fields(array $fields): array
{
    $processed = [];
    foreach ($fields as $fieldData) {
        if (!is_array($fieldData)) {
            continue;
        }
        $fieldName = trim((string) ($fieldData['name'] ?? ''));
        $fieldLabel = trim((string) ($fieldData['label'] ?? ''));
        $fieldType = trim((string) ($fieldData['type'] ?? ''));
        if ($fieldName === '' && $fieldLabel !== '') {
            $fieldName = strtolower(trim(preg_replace('/[^A-Za-z0-9_]+/', '_', $fieldLabel)));
        }
        if ($fieldName === '' || $fieldType === '') {
            continue;
        }
        $field = [
            'name' => strtolower(trim(preg_replace('/[^A-Za-z0-9_]+/', '_', $fieldName))),
            'label' => $fieldLabel !== '' ? $fieldLabel : $fieldName,
            'type' => $fieldType,
            'required' => !empty($fieldData['required']),
        ];
        if (!empty($fieldData['ownership'])) {
            $field['ownership'] = true;
        }
        if (array_key_exists('public_visible', $fieldData)) {
            $field['public_visible'] = (bool) $fieldData['public_visible'];
        }
        if (!empty($fieldData['multiple'])) {
            $field['multiple'] = true;
        }
        if (isset($fieldData['options']) && is_array($fieldData['options'])) {
            $field['options'] = $fieldData['options'];
        }
        $processed[] = $field;
    }

    return $processed;
}

/**
 * Summarize sub-collections for read_collection (includes nested sub_collections).
 *
 * @param array<int, mixed> $subCollections
 * @return list<array<string, mixed>>
 */
function birkly_ai_summarize_sub_collections_for_read(array $subCollections): array
{
    $summary = [];
    foreach ($subCollections as $sc) {
        if (!is_array($sc)) {
            continue;
        }
        $row = [
            'slug' => $sc['slug'] ?? '',
            'name' => $sc['name'] ?? '',
            'entry_method' => $sc['entry_method'] ?? 'admin_only',
            'field_count' => count($sc['fields'] ?? []),
        ];
        $nested = $sc['sub_collections'] ?? [];
        if (is_array($nested) && $nested !== []) {
            $row['sub_collections'] = birkly_ai_summarize_sub_collections_for_read($nested);
        }
        $summary[] = $row;
    }

    return $summary;
}

/**
 * @param array<int, mixed> $subCollections
 * @return list<array<string, mixed>>
 */
function birkly_ai_process_sub_collections(array $subCollections, string $parentSlug, ?string $parentSubCollectionSlug = null): array
{
    $processed = [];
    foreach ($subCollections as $subCollectionData) {
        if (!is_array($subCollectionData)) {
            continue;
        }
        $slug = trim((string) ($subCollectionData['slug'] ?? ''));
        $name = trim((string) ($subCollectionData['name'] ?? ''));
        if ($slug === '' || $name === '') {
            continue;
        }

        $fields = [];
        if (isset($subCollectionData['schema']['fields']) && is_array($subCollectionData['schema']['fields'])) {
            $fields = birkly_ai_normalize_sub_collection_fields($subCollectionData['schema']['fields']);
        } elseif (isset($subCollectionData['fields']) && is_array($subCollectionData['fields'])) {
            $fields = birkly_ai_normalize_sub_collection_fields($subCollectionData['fields']);
        }

        $entryMethod = (string) ($subCollectionData['entry_method'] ?? 'admin_only');
        if (!in_array($entryMethod, birkly_ai_valid_entry_methods(), true)) {
            $entryMethod = 'admin_only';
        }

        $sub = [
            'slug' => $slug,
            'name' => $name,
            'description' => trim((string) ($subCollectionData['description'] ?? '')),
            'entry_method' => $entryMethod,
            'auto_publish' => !empty($subCollectionData['auto_publish'])
                || !empty($subCollectionData['api_settings']['auto_publish']),
            'fields' => $fields,
            'parent_field' => trim((string) ($subCollectionData['parent_field'] ?? ($parentSlug . '_id'))),
        ];

        if ($parentSubCollectionSlug !== null && $parentSubCollectionSlug !== '') {
            $sub['parent_sub_collection'] = $parentSubCollectionSlug;
        } elseif (!empty($subCollectionData['parent_sub_collection'])) {
            $sub['parent_sub_collection'] = (string) $subCollectionData['parent_sub_collection'];
        }

        if (isset($subCollectionData['aggregate_on_parent']) && is_array($subCollectionData['aggregate_on_parent'])) {
            $countAs = trim((string) ($subCollectionData['aggregate_on_parent']['count_as'] ?? ''));
            if ($countAs !== '') {
                $sub['aggregate_on_parent'] = ['count_as' => $countAs];
            }
        }

        if (isset($subCollectionData['sub_collections']) && is_array($subCollectionData['sub_collections']) && $subCollectionData['sub_collections'] !== []) {
            $sub['sub_collections'] = birkly_ai_process_sub_collections(
                $subCollectionData['sub_collections'],
                $slug,
                $slug
            );
        }

        $processed[] = $sub;
    }

    return $processed;
}

/**
 * Validate and normalize multilanguage config (same shape as admin collection editor).
 *
 * @param mixed $multilanguage
 * @return array{enabled: bool, languages: list<string>}|string
 */
function birkly_ai_normalize_multilanguage_config(mixed $multilanguage): array|string
{
    if (!is_array($multilanguage)) {
        return 'multilanguage must be an object with enabled and languages';
    }

    require_once __DIR__ . '/ai_write_validation.php';
    $unknownKeys = birkly_ai_reject_unknown_keys($multilanguage, ['enabled', 'languages'], 'multilanguage');
    if ($unknownKeys !== null) {
        return $unknownKeys;
    }

    $enabled = !empty($multilanguage['enabled']);
    $languagesRaw = $multilanguage['languages'] ?? [];
    if (!is_array($languagesRaw)) {
        return 'multilanguage.languages must be an array';
    }

    $languages = [];
    foreach ($languagesRaw as $lang) {
        if (!is_string($lang) && !is_numeric($lang)) {
            continue;
        }
        $code = strtolower(trim((string) $lang));
        if ($code === '') {
            continue;
        }
        if (!in_array($code, $languages, true)) {
            $languages[] = $code;
        }
    }

    if ($enabled && $languages === []) {
        return 'multilanguage.languages must include at least one language when enabled is true';
    }

    return [
        'enabled' => $enabled,
        'languages' => $languages,
    ];
}

/**
 * Merge collection action payload into collection.json structure.
 *
 * @param array<string, mixed> $collection
 * @param array<string, mixed> $actionData
 * @param array<string, mixed>|null $existing
 */
function birkly_ai_merge_collection_config(array &$collection, array $actionData, ?array $existing = null): ?string
{
    require_once __DIR__ . '/ai_write_validation.php';

    $unknownKeys = birkly_ai_reject_unknown_keys($actionData, birkly_ai_collection_action_allowed_keys(), 'update_collection');
    if ($unknownKeys !== null) {
        return $unknownKeys;
    }

    if (isset($actionData['api_settings']) && is_array($actionData['api_settings'])) {
        $apiSettingsError = birkly_validate_api_settings_keys($actionData['api_settings']);
        if ($apiSettingsError !== null) {
            return $apiSettingsError;
        }
    }

    if (isset($actionData['fields']) && is_array($actionData['fields'])) {
        $fieldTypeError = birkly_ai_validate_collection_field_types($actionData['fields']);
        if ($fieldTypeError !== null) {
            return $fieldTypeError;
        }
        require_once __DIR__ . '/collection_schema.php';
        $reservedError = birkly_validate_collection_schema_field_names($actionData['fields']);
        if ($reservedError !== null) {
            return $reservedError;
        }
    }

    birkly_ai_apply_entry_method_config($collection, $actionData, $existing);

    if (isset($actionData['api_settings']) && is_array($actionData['api_settings'])) {
        birkly_ai_apply_api_settings_patch($collection, $actionData['api_settings'], $existing);
    }

    if (array_key_exists('allow_public_read', $actionData)) {
        $collection['allow_public_read'] = !empty($actionData['allow_public_read']);
    }

    if (isset($actionData['sub_collections']) && is_array($actionData['sub_collections'])) {
        $parentSlug = (string) ($collection['slug'] ?? $actionData['slug'] ?? '');
        $collection['sub_collections'] = birkly_ai_process_sub_collections($actionData['sub_collections'], $parentSlug);
    }

    if (
        (isset($actionData['fields']) && is_array($actionData['fields']))
        || (isset($actionData['sub_collections']) && is_array($actionData['sub_collections']))
    ) {
        require_once __DIR__ . '/entry_ownership.php';
        $fieldsForOwnership = isset($actionData['fields']) && is_array($actionData['fields'])
            ? $actionData['fields']
            : (is_array($existing['fields'] ?? null) ? $existing['fields'] : ($collection['fields'] ?? []));
        $subCollectionsForOwnership = isset($actionData['sub_collections']) && is_array($actionData['sub_collections'])
            ? ($collection['sub_collections'] ?? [])
            : (is_array($existing['sub_collections'] ?? null) ? $existing['sub_collections'] : ($collection['sub_collections'] ?? []));
        $ownershipError = birkly_validate_collection_ownership_schemas(
            is_array($fieldsForOwnership) ? $fieldsForOwnership : [],
            is_array($subCollectionsForOwnership) ? $subCollectionsForOwnership : []
        );
        if ($ownershipError !== null) {
            return $ownershipError;
        }
    }

    if (array_key_exists('multilanguage', $actionData)) {
        $normalized = birkly_ai_normalize_multilanguage_config($actionData['multilanguage']);
        if (is_string($normalized)) {
            return $normalized;
        }
        $collection['multilanguage'] = $normalized;
    }

    return null;
}

/**
 * Load persisted collection metadata + schema fields (same shape as read_collection).
 *
 * @return array<string, mixed>|null
 */
function birkly_ai_load_collection_record(string $slug): ?array
{
    require_once __DIR__ . '/../api/ai_helpers.php';

    $collectionFile = birkly_ai_content_collections_dir() . '/' . $slug . '/collection.json';
    if (!is_file($collectionFile)) {
        return null;
    }

    $collection = json_decode((string) file_get_contents($collectionFile), true);
    if (!is_array($collection)) {
        return null;
    }

    $schemaFile = birkly_ai_content_collections_dir() . '/' . $slug . '/schema.json';
    if (is_file($schemaFile)) {
        $schema = json_decode((string) file_get_contents($schemaFile), true);
        if (is_array($schema)) {
            $collection['fields'] = $schema['fields'] ?? $collection['fields'] ?? [];
        }
    }

    return $collection;
}

/**
 * Summary row for list_collections AI read action.
 *
 * @return array<string, mixed>|null
 */
function birkly_ai_summarize_collection_from_dir(string $dir): ?array
{
    $collectionFile = $dir . '/collection.json';
    if (!is_file($collectionFile)) {
        return null;
    }

    $collectionMeta = json_decode((string) file_get_contents($collectionFile), true);
    if (!is_array($collectionMeta)) {
        return null;
    }

    $fields = $collectionMeta['fields'] ?? [];
    $schemaFile = $dir . '/schema.json';
    if (is_file($schemaFile)) {
        $schema = json_decode((string) file_get_contents($schemaFile), true);
        if (is_array($schema) && !empty($schema['fields'])) {
            $fields = $schema['fields'];
        }
    }

    $subCollections = $collectionMeta['sub_collections'] ?? [];
    $subSummary = [];
    if (is_array($subCollections)) {
        foreach ($subCollections as $sc) {
            if (!is_array($sc)) {
                continue;
            }
            $subSummary[] = [
                'slug' => $sc['slug'] ?? '',
                'name' => $sc['name'] ?? '',
                'entry_method' => $sc['entry_method'] ?? 'admin_only',
            ];
        }
    }

    return [
        'slug' => $collectionMeta['slug'] ?? basename($dir),
        'name' => $collectionMeta['name'] ?? $collectionMeta['title'] ?? basename($dir),
        'description' => $collectionMeta['description'] ?? '',
        'entry_method' => $collectionMeta['entry_method'] ?? 'admin_only',
        'field_count' => is_array($fields) ? count($fields) : 0,
        'fields' => $fields,
        'sub_collections' => $subSummary,
    ];
}
