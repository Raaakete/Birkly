<?php
/**
 * Canonical entry save pipeline (C1).
 */
declare(strict_types=1);

require_once __DIR__ . '/entry_storage.php';
require_once __DIR__ . '/entry_slug.php';
require_once __DIR__ . '/entry_validation.php';
require_once __DIR__ . '/entry_multilang.php';
require_once __DIR__ . '/entry_ownership.php';
require_once __DIR__ . '/fieldtype_virtual.php';
require_once __DIR__ . '/entry_multilang_field_mode.php';

require_once __DIR__ . '/entry_permissions.php';
require_once __DIR__ . '/entry_request_identifiers.php';

function birkly_entry_save_version_history(string $collectionSlug, string $entryId, array $entryData, array $actor): void
{
    $version = (int) ($entryData['version'] ?? 1);
    $author = (string) ($actor['email'] ?? $actor['name'] ?? 'Unknown');
    $versionData = array_merge($entryData, [
        'author' => $author,
        'created_at' => date('Y-m-d H:i:s'),
    ]);
    birkly_entry_write_version($collectionSlug, $entryId, $version, $versionData);
}

function birkly_entry_save_ai_approval_field_order(array $entryOutput, array $fields, string $action): array
{
  $schemaNames = [];
  foreach ($fields as $fieldDef) {
      if (!is_array($fieldDef)) {
          continue;
      }
      $name = (string) ($fieldDef['name'] ?? '');
      if ($name !== '') {
          $schemaNames[] = $name;
      }
  }

  $leadKeys = $action === 'create'
      ? ['id', 'created_at', 'created_by', 'status']
      : ['id'];
  $tailKeys = $action === 'create'
      ? ['slug']
      : ['slug', 'status', 'version', 'created_at', 'updated_at', 'updated_by'];

  $ordered = [];
  foreach ($leadKeys as $key) {
      if (array_key_exists($key, $entryOutput)) {
          $ordered[$key] = $entryOutput[$key];
      }
  }
  foreach ($schemaNames as $key) {
      if (array_key_exists($key, $entryOutput)) {
          $ordered[$key] = $entryOutput[$key];
      }
  }
  foreach ($tailKeys as $key) {
      if (array_key_exists($key, $entryOutput)) {
          $ordered[$key] = $entryOutput[$key];
      }
  }
  foreach ($entryOutput as $key => $value) {
      if (!array_key_exists($key, $ordered)) {
          $ordered[$key] = $value;
      }
  }

  return $ordered;
}

function birkly_entry_save_public_submit_field_order(array $entryOutput, array $entryData): array
{
    $metaKeys = ['id', 'created_at', 'updated_at', 'status', 'slug', 'version'];
    $reordered = [];
    foreach ($entryData as $key => $value) {
        if (in_array($key, $metaKeys, true)) {
            continue;
        }
        if (array_key_exists($key, $entryOutput)) {
            $reordered[$key] = $entryOutput[$key];
        }
    }
    foreach (['id', 'created_at', 'updated_at', 'status'] as $metaKey) {
        if (array_key_exists($metaKey, $entryOutput)) {
            $reordered[$metaKey] = $entryOutput[$metaKey];
        }
    }
    foreach ($entryOutput as $key => $value) {
        if (in_array($key, $metaKeys, true) || array_key_exists($key, $reordered)) {
            continue;
        }
        $reordered[$key] = $value;
    }

    return $reordered;
}

function birkly_entry_save_slug_suffix(string $collectionSlug, string $baseSlug, string $excludeEntryId): string
{
    $candidate = $baseSlug;
    $n = 2;
    while (true) {
        $collision = false;
        foreach (birkly_entry_list_records($collectionSlug) as $existingRecord) {
            if (!is_array($existingRecord) || !birkly_entry_matches_slug($existingRecord, $candidate)) {
                continue;
            }
            $existingId = trim((string) ($existingRecord['id'] ?? ''));
            if ($existingId === '' || $existingId === $excludeEntryId) {
                continue;
            }
            $collision = true;
            break;
        }
        if (!$collision) {
            return $candidate;
        }
        $candidate = $baseSlug . '-' . $n;
        $n++;
    }
}

/**
 * @param array<string, mixed> $data
 * @param array<string, mixed> $actor
 * @param array<string, mixed> $options entry_id, on_slug_conflict, origin, dry_run
 * @return array<string, mixed>
 */
function birkly_entry_save(string $collectionSlug, array $data, array $actor, array $options = []): array
{
    unset($data['_origin']);
    $entryData = $data;
    $entryId = trim((string) ($options['entry_id'] ?? ''));
    if ($entryId === '') {
        $entryId = trim((string) ($entryData['id'] ?? ''));
    }
    $action = birkly_resolve_entry_save_action($entryId);
    if ($action === 'update' && $entryId !== '' && !birkly_entry_record_exists($collectionSlug, $entryId)) {
        $action = 'create';
    }
    $onSlugConflict = (string) ($options['on_slug_conflict'] ?? 'update');
    if (!in_array($onSlugConflict, ['update', 'suffix', 'error'], true)) {
        $onSlugConflict = 'update';
    }
    $dryRun = !empty($options['dry_run']);
    $originType = '';
    if (is_array($options['origin'] ?? null)) {
        $originType = (string) ($options['origin']['type'] ?? '');
    }

// Validate collection exists and get schema
if (!birkly_entry_collection_exists($collectionSlug)) {
    return ['status' => 'error', 'message' => 'Invalid collection'];
}

$schema = birkly_entry_read_schema($collectionSlug);

// Load existing entry if updating
$entry = null;
if ($action === 'update' && !empty($entryId)) {
    $entry = birkly_entry_read_record($collectionSlug, $entryId);
    if ($entry !== null) {
    } else {
    }
} else {
}

// Generate entry ID if not provided (for new entries)
if ($entryId === '') {
    $entryId = uniqid();
}

// Title is resolved after language fields are processed for multilanguage entries.
$title = trim((string) ($entryData['title'] ?? ''));

// Handle versioning for existing entries
$currentVersion = 1;
if ($entry && isset($entry['version'])) {
    $currentVersion = intval($entry['version']) + 1;
}

// Save current version to history if updating
if (!$dryRun && $action === 'update' && $entry) {
    birkly_entry_save_version_history($collectionSlug, $entryId, $entry, $actor);
}

// Prepare entry data
// Map old 'draft' status to 'unpublished' for consistency
$status = $entryData['status'] ?? ($entry['status'] ?? 'unpublished');
if ($status === 'draft') {
    $status = 'unpublished';
}

$createdAt = $entry['created_at'] ?? date('Y-m-d H:i:s');
if ($action === 'create' && isset($entryData['created_at']) && trim((string) $entryData['created_at']) !== '') {
    $createdAt = (string) $entryData['created_at'];
}
$updatedAt = date('Y-m-d H:i:s');
if ($action === 'create' && isset($entryData['updated_at']) && trim((string) $entryData['updated_at']) !== '') {
    $updatedAt = (string) $entryData['updated_at'];
} elseif ($action === 'update' && isset($entryData['updated_at']) && trim((string) $entryData['updated_at']) !== '') {
    $updatedAt = (string) $entryData['updated_at'];
}

$entryOutput = [
    'id' => $entryId,
    'title' => $title !== '' ? $title : $entryId,
    'slug' => $entryData['slug'] ?? '',
    'status' => $status,
    'version' => $currentVersion,
    'created_at' => $createdAt,
    'updated_at' => $updatedAt,
];

// Handle language and translations
if (isset($entryData['language']) && !empty($entryData['language'])) {
    $entryOutput['language'] = $entryData['language'];
} elseif (isset($entry['language'])) {
    $entryOutput['language'] = $entry['language'];
}

// Handle translations (links to other language versions)
if (isset($entryData['translations'])) {
    if (is_string($entryData['translations'])) {
        // Try to decode JSON string
        $decoded = json_decode($entryData['translations'], true);
        if (is_array($decoded)) {
            $entryOutput['translations'] = $decoded;
        } elseif (is_array($entryData['translations'])) {
            $entryOutput['translations'] = $entryData['translations'];
        }
    } elseif (is_array($entryData['translations'])) {
        $entryOutput['translations'] = $entryData['translations'];
    }
} elseif (isset($entry['translations']) && is_array($entry['translations'])) {
    $entryOutput['translations'] = $entry['translations'];
}

// Handle translation_parent (if this is a translation of another entry)
if (isset($entryData['translation_parent']) && !empty($entryData['translation_parent'])) {
    $entryOutput['translation_parent'] = $entryData['translation_parent'];
} elseif (isset($entry['translation_parent'])) {
    $entryOutput['translation_parent'] = $entry['translation_parent'];
}

// Handle reviewer assignment
// Check both 'reviewer' and 'reviewer_hidden' fields
// Prefer 'reviewer' if it exists, otherwise use 'reviewer_hidden'
$reviewerValue = null;
$reviewerSubmitted = false;

if (isset($entryData['reviewer'])) {
    $reviewerSubmitted = true;
    if ($entryData['reviewer'] !== '') {
        $reviewerValue = $entryData['reviewer'];
    }
} elseif (isset($entryData['reviewer_hidden'])) {
    $reviewerSubmitted = true;
    if ($entryData['reviewer_hidden'] !== '') {
        $reviewerValue = $entryData['reviewer_hidden'];
    }
}


if ($reviewerSubmitted) {
    // Reviewer field was submitted (either visible or hidden)
    if (!empty($reviewerValue)) {
        // Reviewer was set - normalize it to user ID (not email)
        // If it's an email, find the user ID
        $normalizedReviewer = $reviewerValue;
        if (strpos($reviewerValue, '@') !== false) {
            // It's an email, find the user ID
            $userFiles = glob(dirname(__DIR__) . '/users/*.json');
            foreach ($userFiles as $userFile) {
                $userData = json_decode(file_get_contents($userFile), true);
                if ($userData && strtolower(trim($userData['email'] ?? '')) === strtolower(trim($reviewerValue))) {
                    $normalizedReviewer = $userData['id'] ?? $reviewerValue;
                    break;
                }
            }
        }
        $entryOutput['reviewer'] = $normalizedReviewer;
    } else {
        // Reviewer field is explicitly empty
        if ($status === 'pending_review') {
            // Status is pending_review and reviewer is empty - user explicitly cleared it
            unset($entryOutput['reviewer']);
        } elseif (isset($entry['reviewer']) && !empty($entry['reviewer'])) {
            // Status is not pending_review and reviewer was empty (field was hidden) - preserve existing reviewer
            $entryOutput['reviewer'] = $entry['reviewer'];
        } else {
            // No existing reviewer to preserve - remove it
            unset($entryOutput['reviewer']);
        }
    }
} elseif (isset($entry['reviewer']) && !empty($entry['reviewer'])) {
    // Reviewer field not in POST at all, but exists in existing entry - preserve it
    $entryOutput['reviewer'] = $entry['reviewer'];
}

// Don't save reviewer_hidden to the entry - it's only a form helper
// Also remove it from any existing entry data that might have it
if (isset($entryOutput['reviewer_hidden'])) {
    unset($entryOutput['reviewer_hidden']);
}
if (isset($entry['reviewer_hidden'])) {
    unset($entry['reviewer_hidden']);
}

// Handle review notes if provided
if (isset($entryData['review_notes'])) {
    if (!empty($entryData['review_notes'])) {
        $entryOutput['review_notes'] = $entryData['review_notes'];
    } else {
        // Explicitly cleared - remove review notes
        unset($entryOutput['review_notes']);
    }
} elseif (isset($entry['review_notes']) && !empty($entry['review_notes'])) {
    // Review notes not in POST, but exists in existing entry - preserve it
    $entryOutput['review_notes'] = $entry['review_notes'];
}

// Handle scheduled publishing
if (isset($entryData['published_at']) && !empty($entryData['published_at'])) {
    $entryOutput['published_at'] = $entryData['published_at'];
    // Auto-set status to scheduled if future date
    $publishTime = strtotime($entryData['published_at']);
    if ($publishTime > time()) {
        $entryOutput['status'] = 'scheduled';
    } else {
        $entryOutput['status'] = 'published';
    }
}

if (isset($entryData['expires_at']) && !empty($entryData['expires_at'])) {
    $entryOutput['expires_at'] = $entryData['expires_at'];
}

// Check if collection has multi-language enabled
$collectionData = birkly_entry_read_collection_meta($collectionSlug) ?? [];
$multilanguageEnabled = !empty($collectionData['multilanguage']['enabled']);
$multilanguageLanguages = $collectionData['multilanguage']['languages'] ?? [];

// Process fieldtypes to save values properly
// Set flag to prevent admin_fieldtypes.php from executing its switch statement
$GLOBALS['__HARU_INTERNAL_CALL'] = true;
require_once dirname(__DIR__) . '/api' . '/admin_fieldtypes.php';
$fields = $schema['fields'] ?? [];

// Handle multi-language content structure
if ($multilanguageEnabled && !empty($multilanguageLanguages)) {
    require_once __DIR__ . '/entry_multilang.php';
    require_once __DIR__ . '/entry_multilang_field_mode.php';

    $fieldModes = birkly_multilang_entry_field_modes_from_post(
        $entryData,
        $fields,
        is_array($entry) ? $entry : null,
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
        is_array($entry) ? $entry : null,
        $entryId
    );
    $entryOutput = birkly_entry_strip_legacy_multilang_flat_fields(
        $entryOutput,
        $fields,
        is_array($entry) ? $entry : null
    );
} else {
    // Single language - process fields normally
    foreach ($fields as $field) {
        $fieldName = $field['name'] ?? '';
        $fieldType = $field['type'] ?? '';
        if (empty($fieldName)) continue;

        if (!birkly_fieldtype_persists_in_entry($field)) {
            continue;
        }
        
        // Get raw value - check both direct key and array key (for FormData)
        $rawValue = null;
        if (isset($entryData[$fieldName])) {
            $rawValue = $entryData[$fieldName];
        } elseif (array_key_exists($fieldName, $entryData)) {
            // Field exists but might be empty string
            $rawValue = $entryData[$fieldName];
        }
        
        // Default to empty string for text-like fields if not set
        if ($rawValue === null && in_array($fieldType, ['text', 'email', 'url', 'textarea', 'wysiwyg', 'date', 'datetime', 'time'])) {
            $rawValue = '';
        }

        if ($fieldType === 'password' && ($rawValue === null || trim((string) $rawValue) === '')) {
            if (isset($entry[$fieldName])) {
                $entryOutput[$fieldName] = $entry[$fieldName];
            }
            continue;
        }

        if ($fieldType === 'privatefile') {
            $canPrivateFiles = isset($actor) && birkly_check_permission($actor, 'manage_private_files');
            if (!$canPrivateFiles) {
                if (isset($entry[$fieldName])) {
                    $entryOutput[$fieldName] = $entry[$fieldName];
                }
                continue;
            }
        }
        
        $value = $rawValue;
    
    // Process value through fieldtype if it exists
    if ($rawValue !== null && !empty($fieldType)) {
        $className = getFieldtypeClass($fieldType);
        if ($className && class_exists($className)) {
            try {
                // Suppress warnings temporarily when instantiating
                $tempErrorReporting = error_reporting(E_ALL & ~E_DEPRECATED & ~E_WARNING);
                $ft = new $className([
                    'name' => $fieldName,
                    'label' => $field['label'] ?? $fieldName,
                    'value' => $rawValue,
                    'required' => $field['required'] ?? false,
                    'options' => $field['options'] ?? []
                ]);
                    error_reporting($tempErrorReporting);
                
                // Process the value
                if (method_exists($ft, 'processValue')) {
                    $value = $ft->processValue($rawValue);
                }
            } catch (Exception $e) {
                error_log("Error processing fieldtype {$fieldType} for field {$fieldName}: " . $e->getMessage());
                // Continue with raw value
            }
        }
    }
    
        // Always set the value, even if null or empty (so fields can be cleared)
    $entryOutput[$fieldName] = $value;
}
}

// Also add any other fields that might have been submitted but aren't in schema
$localizedFlatFieldNames = [];
if ($multilanguageEnabled && !empty($multilanguageLanguages)) {
    require_once __DIR__ . '/entry_multilang_field_mode.php';
    $entryContext = $entryOutput;
    foreach ($fields as $field) {
        if (!is_array($field)) {
            continue;
        }
        $fieldName = (string) ($field['name'] ?? '');
        if ($fieldName === '' || $fieldName === 'title') {
            continue;
        }
        if (!birkly_multilang_field_is_shared_for_entry($field, true, $entryContext)) {
            $localizedFlatFieldNames[$fieldName] = true;
        }
    }
}
foreach ($entryData as $key => $value) {
    // Skip system fields and form helper fields
    // Also skip password field (used for user creation only, not stored in entry)
    if (isset($localizedFlatFieldNames[$key])) {
        continue;
    }
    if (!in_array($key, ['id', 'title', 'slug', 'status', 'created_at', 'updated_at', 'meta_title', 'meta_description', 'meta_keywords', 'og_title', 'og_description', 'og_image', 'canonical_url', 'robots_noindex', 'ai_summary', 'structured_data_json', 'reviewer_hidden', 'password']) 
        && !isset($entryOutput[$key])) {
        // Special handling for JSON strings
        if (is_string($value) && (str_starts_with($value, '[') || str_starts_with($value, '{'))) {
            $decoded = json_decode($value, true);
            if ($decoded !== null) {
                $entryOutput[$key] = $decoded;
            } else {
                $entryOutput[$key] = $value;
            }
        } else {
            $entryOutput[$key] = $value;
        }
    }
}

// Add meta fields
$metaKeys = [
    'meta_title', 'meta_description', 'meta_keywords',
    'og_title', 'og_description', 'og_image',
    'canonical_url', 'ai_summary', 'structured_data_json',
];
foreach ($metaKeys as $metaKey) {
    if (isset($entryData[$metaKey])) {
        $entryOutput[$metaKey] = $entryData[$metaKey];
    }
}
if (isset($entryData['robots_noindex'])) {
    $entryOutput['robots_noindex'] = !empty($entryData['robots_noindex']);
} elseif (array_key_exists('robots_noindex', $entryData)) {
    $entryOutput['robots_noindex'] = false;
}

// Auto-generate slug from title only when missing (preserve slug on title-only updates)
$entryOutput['slug'] = birkly_resolve_entry_slug(
    $action,
    $entryData,
    $entry ?: null,
    $entryOutput['title'],
    $entryId
);

if ($originType === 'public_submit') {
    if (!array_key_exists('slug', $entryData)) {
        unset($entryOutput['slug']);
    }
    unset($entryOutput['version']);
} elseif ($originType === 'ai_approval' && $action === 'create' && !array_key_exists('version', $entryData)) {
    unset($entryOutput['version']);
}

// dry_run skips before_* hooks (plugins may create users or other side effects).
// entry_preview reflects core validation/merge only, not plugin before_* transforms.
if (!$dryRun) {
    if ($action === 'create') {
        try {
            if (function_exists('apply_filters_strict')) {
                $entryOutput = apply_filters_strict('before_entry_create', $entryOutput, $collectionSlug);
            }
            if ($originType === 'public_submit') {
                $entryOutput = birkly_entry_save_public_submit_field_order($entryOutput, $entryData);
            }
            if (function_exists('do_action_strict')) {
                do_action_strict('before_entry_create', $collectionSlug, $entryOutput);
            }
        } catch (Exception $e) {
            return ['status' => 'error', 'message' => $e->getMessage()];
        }
    }

    if (function_exists('apply_filters')) {
        $entryOutput = apply_filters('before_entry_save', $entryOutput, $collectionSlug);
    }
}

if ($originType === 'public_submit') {
    $entryOutput = birkly_entry_save_public_submit_field_order($entryOutput, $entryData);
}

if ($multilanguageEnabled && !empty($multilanguageLanguages)) {
    require_once __DIR__ . '/entry_multilang.php';
    $entryOutput['title'] = birkly_entry_resolve_top_level_title(
        $entryOutput,
        $entryData,
        $multilanguageLanguages,
        $entryId,
        is_array($entry) ? $entry : null
    );
}

require_once __DIR__ . '/entry_legacy_status.php';
$entryOutput = birkly_entry_backfill_root_status_from_post($entryOutput, $entryData);

$entryOutput = birkly_strip_non_persisting_entry_fields(
    $entryOutput,
    $fields,
    $multilanguageEnabled,
    $multilanguageLanguages
);

$fieldErrors = birkly_validate_entry_required_fields($fields, $entryOutput, $entryData, $multilanguageEnabled, $multilanguageLanguages);
if (!empty($fieldErrors)) {
    if ($dryRun) {
        return [
            'status' => 'ok',
            'valid' => false,
            'entry_preview' => $entryOutput,
            'field_errors' => $fieldErrors,
        ];
    }
    return [
        'status' => 'error',
        'message' => 'Please fix the highlighted fields.',
        'field_errors' => $fieldErrors,
    ];
}

foreach (['author_id', 'author_user_id', 'created_by', 'submitted_by', 'submitted_at'] as $metaKey) {
    if (!isset($entryOutput[$metaKey]) && is_array($entry) && isset($entry[$metaKey])) {
        $entryOutput[$metaKey] = $entry[$metaKey];
    }
}

$currentUserId = (string) ($actor['id'] ?? '');
$previousStatus = is_array($entry) ? (string) ($entry['status'] ?? '') : '';
if ($action === 'create') {
    try {
        $entryOutput = birkly_stamp_entry_owner($entryOutput, $schema, $currentUserId, true);
    } catch (RuntimeException $e) {
        return ['status' => 'error', 'message' => $e->getMessage()];
    }
}
if ($currentUserId !== '') {
    if ($action === 'create' && empty($entryOutput['author_id']) && empty($entryOutput['author_user_id'])) {
        $entryOutput['author_id'] = $currentUserId;
    }
    if ($action === 'create' && empty($entryOutput['created_by'])) {
        $entryOutput['created_by'] = $currentUserId;
    }
    if ($action !== 'create' || $originType !== 'ai_approval') {
        $entryOutput['updated_by'] = $currentUserId;
    }
    if ($status === 'pending_review') {
        if (empty($entryOutput['author_id']) && empty($entryOutput['author_user_id'])) {
            $entryOutput['author_id'] = $entry['author_id'] ?? $entry['author_user_id'] ?? $currentUserId;
        }
        if ($previousStatus !== 'pending_review') {
            $entryOutput['submitted_by'] = $currentUserId;
            $entryOutput['submitted_at'] = date('c');
        }
    }
}
if (($entryOutput['status'] ?? '') !== 'trashed') {
    unset($entryOutput['deleted_at']);
}

// Slug collision handling for creates
if ($action === 'create') {
    $candidateSlug = trim((string) ($entryOutput['slug'] ?? ''));
    if ($candidateSlug !== '') {
        $conflictId = null;
        foreach (birkly_entry_list_records($collectionSlug) as $existingRecord) {
            if (!is_array($existingRecord) || !birkly_entry_matches_slug($existingRecord, $candidateSlug)) {
                continue;
            }
            $existingId = trim((string) ($existingRecord['id'] ?? ''));
            if ($existingId === '' || $existingId === $entryId) {
                continue;
            }
            $conflictId = $existingId;
            break;
        }
        if ($conflictId !== null) {
            if ($onSlugConflict === 'error') {
                return [
                    'status' => 'error',
                    'message' => 'An entry with this slug already exists.',
                ];
            }
            if ($onSlugConflict === 'suffix') {
                $entryOutput['slug'] = birkly_entry_save_slug_suffix($collectionSlug, $candidateSlug, $entryId);
            } else {
                $entryId = $conflictId;
                $action = 'update';
                $entry = birkly_entry_read_record($collectionSlug, $entryId);
                if ($entry && isset($entry['version'])) {
                    $currentVersion = intval($entry['version']) + 1;
                    $entryOutput['version'] = $currentVersion;
                    if (!$dryRun) {
                        birkly_entry_save_version_history($collectionSlug, $entryId, $entry, $actor);
                    }
                }
            }
        }
    }
}

if ($originType === 'ai_approval') {
    if ($action === 'create') {
        foreach (['version', 'updated_at', 'updated_by', 'author_id', 'author_user_id'] as $stripKey) {
            if (!array_key_exists($stripKey, $entryData)) {
                unset($entryOutput[$stripKey]);
            }
        }
    }
    $entryOutput = birkly_entry_save_ai_approval_field_order($entryOutput, $fields, $action);
}

if ($dryRun) {
    return [
        'status' => 'ok',
        'valid' => true,
        'entry_preview' => $entryOutput,
        'field_errors' => [],
    ];
}

// Save entry through the configured storage driver
$isNewEntry = ($action === 'create') || !birkly_entry_record_exists($collectionSlug, $entryId);
if (!birkly_entry_write_record($collectionSlug, $entryId, $entryOutput)) {
    error_log("Failed to save entry for collection={$collectionSlug}, entryId={$entryId}");
    return ['status' => 'error', 'message' => 'Failed to save entry'];
}

// Allow plugins to react to entry save (e.g., sync status with user)
if (function_exists('do_action')) {
    do_action('after_entry_save', $entryOutput, $collectionSlug, $entry);
}

if (function_exists('do_action')) {
    $oldStatus = $entry['status'] ?? '';
    $newStatus = $entryOutput['status'] ?? '';
    $savedPayload = [
        'entry' => $entryOutput,
        'collection' => $collectionSlug,
        'old_entry' => $isNewEntry ? null : $entry,
        'is_new' => $isNewEntry,
        'old_status' => $oldStatus,
        'new_status' => $newStatus,
        'status_changed' => !$isNewEntry && $oldStatus !== $newStatus,
    ];
    $originChannel = trim((string) ($options['origin_channel'] ?? ''));
    if ($originChannel !== '') {
        $savedPayload['origin_channel'] = $originChannel;
    }
    do_action('birkly_entry_saved', $savedPayload);
}

// Trigger webhooks
if (file_exists(dirname(__DIR__) . '/api' . '/webhooks.php')) {
        // Set flag to prevent webhooks.php from executing its switch statement
        $GLOBALS['__HARU_INTERNAL_CALL'] = true;
        require_once dirname(__DIR__) . '/api' . '/webhooks.php';
        $webhookEvent = $isNewEntry ? 'entry.created' : 'entry.updated';
        
        // Also trigger publish/unpublish events if status changed
        if (isset($entryData['status'])) {
            $newStatus = $entryData['status'];
            $oldStatus = $entry['status'] ?? '';
            
            if ($newStatus === 'published' && $oldStatus !== 'published') {
                triggerWebhook('entry.published', [
                    'collection' => $collectionSlug,
                    'entry_id' => $entryId,
                    'entry' => $entryOutput
                ]);
            } else if ($newStatus !== 'published' && $oldStatus === 'published') {
                triggerWebhook('entry.unpublished', [
                    'collection' => $collectionSlug,
                    'entry_id' => $entryId,
                    'entry' => $entryOutput
                ]);
            }
        }
        
        triggerWebhook($webhookEvent, [
            'collection' => $collectionSlug,
            'entry_id' => $entryId,
            'entry' => $entryOutput,
            'action' => $action
        ]);
    }
    
    // Send notification to reviewer if entry is set to pending_review with a reviewer assigned
    $entryStatus = $entryOutput['status'] ?? '';
    $reviewerId = $entryOutput['reviewer'] ?? '';
    
    
    if ($entryStatus === 'pending_review' && !empty($reviewerId)) {
        // Get reviewer's email
        $reviewerEmail = null;
        $reviewerName = null;
        
        // Try to get reviewer info from user files
        $userFiles = glob(dirname(__DIR__) . '/users/*.json');
        
        foreach ($userFiles as $userFile) {
            $userData = json_decode(file_get_contents($userFile), true);
            if ($userData) {
                // Check both ID and email match
                $userId = $userData['id'] ?? '';
                $userEmail = $userData['email'] ?? '';
                if ($userId === $reviewerId || $userEmail === $reviewerId) {
                    $reviewerEmail = $userEmail ?: $userId; // Use email if available, otherwise use ID
                    $reviewerName = $userData['name'] ?? $reviewerEmail;
                    break;
                }
            }
        }
        
        if (!$reviewerEmail) {
        }
        
        // If we found the reviewer, create a notification log entry for them
        if ($reviewerEmail) {
            require_once dirname(__DIR__) . '/api' . '/log.php';
            
            // Use log_security_event but we need to set the user to the reviewer
            // Since log_security_event uses $actor['email'], we'll write directly
            $logDir = dirname(__DIR__) . '/logs';
            if (!file_exists($logDir)) {
                mkdir($logDir, 0700, true);
            }
            $logFile = $logDir . '/security.log';
            
            $notificationEntry = [
                'timestamp' => date('c'),
                'user' => strtolower(trim($reviewerEmail)), // Normalize email: lowercase and trim
                'event' => 'review_action',
                'ip' => $_SERVER['REMOTE_ADDR'] ?? 'unknown',
                'details' => [
                    'collection' => $collectionSlug,
                    'id' => $entryId,
                    'title' => $entryOutput['title'] ?? 'Untitled',
                    'action' => 'pending_review',
                    'reviewer' => strtolower(trim($reviewerEmail)), // Normalize email
                    'assigned_by' => strtolower(trim($actor['email'] ?? 'unknown'))
                ]
            ];
            
            $entryJson = json_encode($notificationEntry) . "\n";
            $result = @file_put_contents($logFile, $entryJson, FILE_APPEND | LOCK_EX);
            
            // Force flush
            if ($result !== false) {
                clearstatcache(false, $logFile);
                usleep(100000); // 0.1 second delay to ensure write
            }
            
            // Log for debugging
        } else {
        }
    }
    
    return [
        'status' => 'ok',
        'data' => [
            'id' => $entryId,
            'title' => (string) ($entryOutput['title'] ?? ''),
            'message' => 'Entry saved successfully'
        ]
    ];
}
