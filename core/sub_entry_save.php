<?php
/**
 * Normalize admin / JSON sub-entry saves (multilanguage + fieldtypes).
 */

declare(strict_types=1);

/**
 * Remove flat bracket keys (e.g. en[cover]) left over from FormData JSON saves.
 *
 * @param array<string, mixed> $entry
 * @return array<string, mixed>
 */
function birkly_entry_strip_flat_lang_bracket_keys(array $entry): array
{
    foreach (array_keys($entry) as $key) {
        if (!is_string($key)) {
            continue;
        }
        if (preg_match('/^[a-z]{2}(?:-[a-z]{2,4})?\[/', $key)) {
            unset($entry[$key]);
        }
    }

    return $entry;
}

/**
 * @return list<array<string, mixed>>
 */
function birkly_sub_entry_schema_fields(string $parentCollection, string $subCollectionSlug): array
{
    if (!function_exists('getSubCollectionConfig')) {
        require_once __DIR__ . '/sub_entries.php';
    }

    $subConfig = getSubCollectionConfig($parentCollection, $subCollectionSlug);
    if (!is_array($subConfig)) {
        return [];
    }

    $fields = $subConfig['schema']['fields'] ?? $subConfig['fields'] ?? [];

    return is_array($fields) ? $fields : [];
}

/**
 * Apply submitted sub-entry editor payload onto an existing record.
 *
 * Uses parent collection multilanguage settings (same as entry editor UI).
 *
 * @param array<string, mixed> $entryData Raw POST / JSON body fields
 * @param array<string, mixed>|null $existingEntry
 * @return array<string, mixed>
 */
function birkly_sub_entry_prepare_save_data(
    string $parentCollection,
    string $subCollectionSlug,
    string $subEntryId,
    array $entryData,
    ?array $existingEntry
): array {
    require_once __DIR__ . '/entry_multilang.php';
    require_once __DIR__ . '/fieldtype_virtual.php';
    require_once __DIR__ . '/entry_multilang_field_mode.php';

    $existingEntry = is_array($existingEntry) ? $existingEntry : [];
    $fields = birkly_sub_entry_schema_fields($parentCollection, $subCollectionSlug);

    $entryData = birkly_entry_data_normalize_multilang_post_keys($entryData);

    $multilanguageLanguages = birkly_entry_collection_multilanguage_languages($parentCollection);
    $entryOutput = $existingEntry;

    if ($multilanguageLanguages !== []) {
        $fieldModes = birkly_multilang_entry_field_modes_from_post(
            $entryData,
            $fields,
            $existingEntry,
            true
        );
        if ($fieldModes !== []) {
            $entryOutput[BIRKLY_MULTILANG_ENTRY_MODES_KEY] = $fieldModes;
        }

        $entryOutput = birkly_entry_apply_multilang_fields(
            $entryOutput,
            $entryData,
            $fields,
            $multilanguageLanguages,
            $existingEntry,
            $subEntryId
        );
    } else {
        foreach ($fields as $field) {
            if (!is_array($field)) {
                continue;
            }
            $fieldName = (string) ($field['name'] ?? '');
            if ($fieldName === '') {
                continue;
            }

            if (!array_key_exists($fieldName, $entryData)) {
                continue;
            }

            $fieldType = (string) ($field['type'] ?? '');
            $processed = birkly_entry_process_fieldtype_value(
                $fieldName,
                $fieldType,
                $entryData[$fieldName],
                $field
            );
            if ($processed !== null) {
                $entryOutput[$fieldName] = $processed;
            }
        }

        if (array_key_exists('title', $entryData)) {
            $entryOutput['title'] = trim((string) $entryData['title']);
        }

        if (trim((string) ($entryOutput['title'] ?? '')) === '') {
            $entryOutput['title'] = birkly_entry_resolve_top_level_title(
                $entryOutput,
                $entryData,
                [],
                $subEntryId,
                $existingEntry
            );
        }
    }

    $systemKeys = [
        'status',
        'slug',
        'published_at',
        'expires_at',
        'reviewer',
        'review_notes',
        'order',
        'section_key',
        'auto_slug',
    ];
    foreach ($systemKeys as $systemKey) {
        if (array_key_exists($systemKey, $entryData)) {
            $entryOutput[$systemKey] = $entryData[$systemKey];
        }
    }

    if (trim((string) ($entryOutput['title'] ?? '')) === '') {
        $entryOutput['title'] = $subEntryId;
    }

    return birkly_entry_strip_flat_lang_bracket_keys($entryOutput);
}

function birkly_sub_entry_save(
    string $parent_collection,
    string $parent_entry_id,
    string $sub_collection,
    array $data,
    array $actor,
    array $options = []
) {
    unset($data['origin'], $data['_origin']);
    $dryRun = !empty($options['dry_run']);
    $originChannel = (string) ($options['origin_channel'] ?? 'system');
    $sub_entry_id = trim((string) ($options['entry_id'] ?? ''));

    if ($sub_entry_id !== '') {
        $result = birkly_sub_entry_save_update($parent_collection, $parent_entry_id, $sub_collection, $sub_entry_id, $data, $dryRun, $originChannel);
    } else {
        $result = birkly_sub_entry_save_create($parent_collection, $parent_entry_id, $sub_collection, $data, $dryRun, $originChannel);
    }

    if ($dryRun) {
        if ($result === false) {
            return ['status' => 'error', 'valid' => false, 'message' => 'Sub-entry save validation failed', 'field_errors' => []];
        }

        return ['status' => 'ok', 'valid' => true, 'entry_preview' => $result, 'field_errors' => []];
    }

    return $result;
}

function birkly_sub_entry_save_create($parent_collection, $parent_entry_id, $sub_collection, $data, bool $dryRun, string $originChannel) {
    $parentSubCollection = isset($data['parent_sub_collection']) ? (string) $data['parent_sub_collection'] : null;
    $parentSubEntryId = isset($data['parent_sub_entry_id']) ? (string) $data['parent_sub_entry_id'] : null;
    if ($parentSubCollection === '') {
        $parentSubCollection = null;
    }
    if ($parentSubEntryId === '') {
        $parentSubEntryId = null;
    }
    birkly_sub_entries_assert_valid_path_segments(
        $parent_collection,
        $parent_entry_id,
        $sub_collection,
        null,
        $parentSubCollection,
        $parentSubEntryId
    );
    if (!function_exists('get_storage')) {
        require_once __DIR__ . '/storage/StorageFactory.php';
    }
    try {
        $storage = get_storage();
    } catch (Exception $e) {
        error_log("Error getting storage in createSubEntry: " . $e->getMessage());
        return false;
    }
    
    // Check if this is a nested sub-entry (sub-entry of a sub-entry)
    $parent_sub_collection = $data['parent_sub_collection'] ?? null;
    $parent_sub_entry_id = $data['parent_sub_entry_id'] ?? null;
    $isNested = !empty($parent_sub_collection) && !empty($parent_sub_entry_id);
    
    error_log("createSubEntry called with: parent_collection={$parent_collection}, parent_entry_id={$parent_entry_id}, sub_collection={$sub_collection}, isNested=" . ($isNested ? 'true' : 'false'));
    if ($isNested) {
        error_log("Nested sub-entry: parent_sub_collection={$parent_sub_collection}, parent_sub_entry_id={$parent_sub_entry_id}");
    }
    
    if ($isNested) {
        // Validate parent sub-entry exists
        $parentSubEntryPath = "collections/{$parent_collection}/entries/{$parent_entry_id}/sub_entries/{$parent_sub_collection}/{$parent_sub_entry_id}.json";
        error_log("Looking for parent sub-entry at: {$parentSubEntryPath}");
        $parentSubEntry = $storage->read($parentSubEntryPath);
        if (!$parentSubEntry) {
            error_log("Parent sub-entry not found: {$parentSubEntryPath}");
            // Try to list the directory to see what's there
            $parentDir = "collections/{$parent_collection}/entries/{$parent_entry_id}/sub_entries/{$parent_sub_collection}";
            try {
                $files = $storage->list($parentDir);
                error_log("Files in parent directory: " . json_encode($files));
            } catch (Exception $e) {
                error_log("Error listing parent directory: " . $e->getMessage());
            }
            return false; // Parent sub-entry doesn't exist
        }
        error_log("Parent sub-entry found successfully");
        
        // Build nested path: collections/{collection}/entries/{entry}/sub_entries/{parent_sub_collection}/{parent_sub_entry}/sub_entries/{sub_collection}/{sub_entry}.json
        $subEntryPath = "collections/{$parent_collection}/entries/{$parent_entry_id}/sub_entries/{$parent_sub_collection}/{$parent_sub_entry_id}/sub_entries/{$sub_collection}";
        error_log("Nested sub-entry path: {$subEntryPath}");
    } else {
        // Validate parent entry exists
        $parentPath = "collections/{$parent_collection}/entries/{$parent_entry_id}.json";
        error_log("Looking for parent entry at: {$parentPath}");
        $parent = $storage->read($parentPath);
        if (!$parent) {
            error_log("Parent entry not found: {$parentPath}");
            return false; // Parent doesn't exist
        }
        error_log("Parent entry found successfully");
        
        // Build first-level path: collections/{collection}/entries/{entry}/sub_entries/{sub_collection}
        $subEntryPath = "collections/{$parent_collection}/entries/{$parent_entry_id}/sub_entries/{$sub_collection}";
        error_log("First-level sub-entry path: {$subEntryPath}");
    }
    
    // Generate sub-entry ID
    $sub_entry_id = $data['id'] ?? uniqid('sub_', true);

    $data = birkly_sub_entry_prepare_save_data(
        $parent_collection,
        $sub_collection,
        $sub_entry_id,
        $data,
        null
    );
    
    // Auto-populate parent reference
    $data['parent_collection'] = $parent_collection;
    $data['parent_entry_id'] = $parent_entry_id;
    $data['sub_collection'] = $sub_collection;
    $data['id'] = $sub_entry_id;
    
    // Build ancestry path (for nested sub-entries support)
    $ancestry = [];
    if ($isNested) {
        // This is a nested sub-entry - get parent's ancestry
        if (isset($parentSubEntry['ancestry'])) {
            $ancestry = $parentSubEntry['ancestry'];
        }
        $ancestry[] = [
            'collection' => $parent_sub_collection,
            'entry_id' => $parent_sub_entry_id
        ];
        $ancestry[] = [
            'collection' => $sub_collection,
            'entry_id' => $sub_entry_id
        ];
    } else {
        // First-level sub-entry
        $ancestry[] = [
            'collection' => $parent_collection,
            'entry_id' => $parent_entry_id
        ];
        $ancestry[] = [
            'collection' => $sub_collection,
            'entry_id' => $sub_entry_id
        ];
    }
    $data['ancestry'] = $ancestry;
    
    // Set timestamps
    $now = date('c');
    $data['created_at'] = $data['created_at'] ?? $now;
    $data['updated_at'] = $now;
    
    // Set default status if not provided
    if (!isset($data['status'])) {
        $data['status'] = 'draft';
    }
    
    // Save sub-entry
    $fullSubEntryPath = "{$subEntryPath}/{$sub_entry_id}.json";
    error_log("Attempting to save sub-entry to: {$fullSubEntryPath}");
    error_log("Sub-entry data keys: " . implode(', ', array_keys($data)));
    error_log("Sub-entry ID being saved: {$sub_entry_id}");
    if ($dryRun) {
        return $data;
    }

    $result = $storage->write($fullSubEntryPath, $data);
    
    if ($result) {
        error_log("Sub-entry saved successfully to: {$fullSubEntryPath}");
        // Invalidate cache for both first-level and nested sub-entries
        if (function_exists('invalidate_sub_entries_cache')) {
            invalidate_sub_entries_cache($parent_collection, $parent_entry_id, $sub_collection);
            // If nested, also invalidate parent sub-entry cache
            if ($isNested) {
                invalidate_sub_entries_cache($parent_collection, $parent_entry_id, $parent_sub_collection);
            }
        }
        
        // Fire hook (only if hooks system is loaded)
        if (!$dryRun && function_exists('do_action')) {
            do_action('sub_entry_created', $sub_entry_id, $data, $parent_collection, $parent_entry_id, $sub_collection);
        }
        
        // Log activity
        if (!$dryRun && function_exists('log_sub_entry_activity')) {
            log_sub_entry_activity('created', $parent_collection, $parent_entry_id, $sub_collection, $sub_entry_id, [
                'title' => $data['title'] ?? $data['name'] ?? '',
                'status' => $data['status'] ?? 'draft'
            ]);
        }
        
        // Trigger automation (if automation system is available)
        if (!$dryRun && function_exists('enqueue_automation')) {
            enqueue_automation('sub_entry_created', [
                'entry' => $data,
                'collection' => $parent_collection,
                'sub_collection' => $sub_collection,
                'parent_collection' => $parent_collection,
                'parent_entry_id' => $parent_entry_id,
                'is_sub_entry' => true,
                'origin_channel' => $originChannel,
            ]);
        }
        
        return $data;
    } else {
        error_log("Failed to write sub-entry to: {$fullSubEntryPath}");
        error_log("Storage write returned: " . ($result === false ? 'false' : var_export($result, true)));
        return false;
    }
}

function birkly_sub_entry_save_update($parent_collection, $parent_entry_id, $sub_collection, $sub_entry_id, $data, bool $dryRun, string $originChannel) {
    birkly_sub_entries_assert_valid_path_segments($parent_collection, $parent_entry_id, $sub_collection, $sub_entry_id);
    if (!function_exists('get_storage')) {
        require_once __DIR__ . '/storage/StorageFactory.php';
    }
    try {
        $storage = get_storage();
    } catch (Exception $e) {
        error_log("Error getting storage in updateSubEntry: " . $e->getMessage());
        return false;
    }
    
    // Get existing entry
    $entryPath = "collections/{$parent_collection}/entries/{$parent_entry_id}/sub_entries/{$sub_collection}/{$sub_entry_id}.json";
    $existing = $storage->read($entryPath);
    
    if (!$existing) {
        return false; // Entry doesn't exist
    }

    $data = birkly_sub_entry_prepare_save_data(
        $parent_collection,
        $sub_collection,
        $sub_entry_id,
        $data,
        $existing
    );
    
    // Merge data (preserve system fields)
    $updated = array_merge($existing, $data);
    $updated = birkly_entry_strip_flat_lang_bracket_keys($updated);
    $updated['updated_at'] = date('c');
    
    // Preserve parent references and ancestry
    $updated['parent_collection'] = $parent_collection;
    $updated['parent_entry_id'] = $parent_entry_id;
    $updated['sub_collection'] = $sub_collection;
    $updated['id'] = $sub_entry_id;
    
    // Preserve ancestry if it exists
    if (isset($existing['ancestry'])) {
        $updated['ancestry'] = $existing['ancestry'];
    }
    
    if ($dryRun) {
        return $updated;
    }

    // Save
    $result = $storage->write($entryPath, $updated);
    
    if ($result) {
        // Invalidate cache
        if (function_exists('invalidate_sub_entries_cache')) {
            invalidate_sub_entries_cache($parent_collection, $parent_entry_id, $sub_collection);
        }

        if (!$dryRun) {
            require_once __DIR__ . '/project_ssr.php';
            if (function_exists('birkly_project_ssr_invalidate_all')) {
                birkly_project_ssr_invalidate_all();
            }
        }
        
        // Fire hook
        if (!$dryRun && function_exists('do_action')) {
            do_action('sub_entry_updated', $sub_entry_id, $updated, $existing, $parent_collection, $parent_entry_id, $sub_collection);
        }
        
        // Calculate changes
        $changes = [];
        foreach ($updated as $key => $value) {
            if (!isset($existing[$key]) || $existing[$key] !== $value) {
                $changes[$key] = ['old' => $existing[$key] ?? null, 'new' => $value];
            }
        }
        
        // Log activity
        if (!$dryRun && function_exists('log_sub_entry_activity')) {
            log_sub_entry_activity('updated', $parent_collection, $parent_entry_id, $sub_collection, $sub_entry_id, [
                'changes' => $changes,
                'old_status' => $existing['status'] ?? null,
                'new_status' => $updated['status'] ?? null
            ]);
        }
        
        // Trigger automation (if automation system is available)
        if (!$dryRun && function_exists('enqueue_automation')) {
            $oldStatus = $existing['status'] ?? '';
            $newStatus = $updated['status'] ?? '';
            
            enqueue_automation('sub_entry_updated', [
                'entry' => $updated,
                'collection' => $parent_collection,
                'sub_collection' => $sub_collection,
                'old_entry' => $existing,
                'parent_collection' => $parent_collection,
                'parent_entry_id' => $parent_entry_id,
                'is_sub_entry' => true,
                'origin_channel' => $originChannel,
            ]);
            
            // Status changed trigger
            if ($oldStatus !== $newStatus) {
                enqueue_automation('status_changed', [
                    'entry' => $updated,
                    'collection' => $sub_collection,
                    'from_status' => $oldStatus,
                    'to_status' => $newStatus,
                    'parent_collection' => $parent_collection,
                    'parent_entry_id' => $parent_entry_id,
                    'is_sub_entry' => true,
                    'origin_channel' => $originChannel,
                ]);
                
                // Log status change activity
                if (!$dryRun && function_exists('log_sub_entry_activity')) {
                    log_sub_entry_activity('status_changed', $parent_collection, $parent_entry_id, $sub_collection, $sub_entry_id, [
                        'old_status' => $oldStatus,
                        'new_status' => $newStatus
                    ]);
                }
            }
        }
        
        return $updated;
    }
    
    return false;
}

