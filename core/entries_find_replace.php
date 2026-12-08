<?php

declare(strict_types=1);

/**
 * Find/replace across collection entries via the content storage layer (schema fields only).
 */

require_once __DIR__ . '/entry_storage.php';
require_once __DIR__ . '/entry_multilang.php';
require_once __DIR__ . '/entry_multilang_field_mode.php';

/**
 * @param array<string, mixed>|list<mixed> $value
 * @return array<string, mixed>|list<mixed>
 */
function birkly_entries_find_replace_in_value($value, string $find, string $replace, bool &$changed)
{
    if ($find === '') {
        return $value;
    }
    if (is_string($value)) {
        if (!str_contains($value, $find)) {
            return $value;
        }
        $changed = true;

        return str_replace($find, $replace, $value);
    }
    if (!is_array($value)) {
        return $value;
    }
    foreach ($value as $key => $child) {
        $value[$key] = birkly_entries_find_replace_in_value($child, $find, $replace, $changed);
    }

    return $value;
}

/**
 * @return list<string>
 */
function birkly_entries_find_replace_schema_field_names(array $schema): array
{
    $names = [];
    foreach ($schema['fields'] ?? [] as $field) {
        if (!is_array($field)) {
            continue;
        }
        $name = trim((string) ($field['name'] ?? ''));
        if ($name !== '') {
            $names[] = $name;
        }
    }

    return $names;
}

/**
 * Replace $find in title and schema content fields only (not id, slug, status, etc.).
 *
 * @param list<string> $multilanguageLanguages When non-empty, localized values live under $entry[$langCode].
 * @return array{changed: bool, entry: array<string, mixed>, languages: list<string>}
 */
function birkly_entries_apply_find_replace_to_entry(
    array $entry,
    array $schema,
    string $find,
    string $replace,
    array $multilanguageLanguages = []
): array {
    $changed = false;
    $languagesTouched = [];
    $fieldNames = birkly_entries_find_replace_schema_field_names($schema);
    $fields = is_array($schema['fields'] ?? null) ? $schema['fields'] : [];
    $multilanguageEnabled = $multilanguageLanguages !== [];

    $trackLang = static function (string $langCode) use (&$languagesTouched): void {
        if ($langCode !== '' && !in_array($langCode, $languagesTouched, true)) {
            $languagesTouched[] = $langCode;
        }
    };

    if ($multilanguageEnabled) {
        if (array_key_exists('title', $entry)) {
            $localChanged = false;
            $entry['title'] = birkly_entries_find_replace_in_value($entry['title'], $find, $replace, $localChanged);
            if ($localChanged) {
                $changed = true;
            }
        }

        foreach ($multilanguageLanguages as $langCode) {
            if (!is_string($langCode) || $langCode === '' || !isset($entry[$langCode]) || !is_array($entry[$langCode])) {
                continue;
            }
            $langBlock = $entry[$langCode];
            $langChanged = false;

            if (array_key_exists('title', $langBlock)) {
                $localChanged = false;
                $langBlock['title'] = birkly_entries_find_replace_in_value($langBlock['title'], $find, $replace, $localChanged);
                if ($localChanged) {
                    $langChanged = true;
                }
            }

            foreach ($fields as $field) {
                if (!is_array($field)) {
                    continue;
                }
                $fieldName = trim((string) ($field['name'] ?? ''));
                if ($fieldName === '' || $fieldName === 'title') {
                    continue;
                }
                if (!in_array($fieldName, $fieldNames, true)) {
                    continue;
                }
                if (birkly_multilang_field_is_shared_for_entry($field, true, $entry)) {
                    continue;
                }
                if (!array_key_exists($fieldName, $langBlock)) {
                    continue;
                }
                $localChanged = false;
                $langBlock[$fieldName] = birkly_entries_find_replace_in_value(
                    $langBlock[$fieldName],
                    $find,
                    $replace,
                    $localChanged
                );
                if ($localChanged) {
                    $langChanged = true;
                }
            }

            if ($langChanged) {
                $entry[$langCode] = $langBlock;
                $changed = true;
                $trackLang($langCode);
            }
        }

        foreach ($fields as $field) {
            if (!is_array($field)) {
                continue;
            }
            $fieldName = trim((string) ($field['name'] ?? ''));
            if ($fieldName === '' || $fieldName === 'title' || !in_array($fieldName, $fieldNames, true)) {
                continue;
            }
            if (!birkly_multilang_field_is_shared_for_entry($field, true, $entry)) {
                continue;
            }
            if (array_key_exists($fieldName, $entry)) {
                $localChanged = false;
                $entry[$fieldName] = birkly_entries_find_replace_in_value($entry[$fieldName], $find, $replace, $localChanged);
                if ($localChanged) {
                    $changed = true;
                }
            }
        }

        return ['changed' => $changed, 'entry' => $entry, 'languages' => $languagesTouched];
    }

    if (array_key_exists('title', $entry)) {
        $localChanged = false;
        $entry['title'] = birkly_entries_find_replace_in_value($entry['title'], $find, $replace, $localChanged);
        if ($localChanged) {
            $changed = true;
        }
    }

    foreach ($fieldNames as $fieldName) {
        if (array_key_exists($fieldName, $entry)) {
            $localChanged = false;
            $entry[$fieldName] = birkly_entries_find_replace_in_value($entry[$fieldName], $find, $replace, $localChanged);
            if ($localChanged) {
                $changed = true;
            }
        }
        if (isset($entry['fields']) && is_array($entry['fields']) && array_key_exists($fieldName, $entry['fields'])) {
            $localChanged = false;
            $entry['fields'][$fieldName] = birkly_entries_find_replace_in_value(
                $entry['fields'][$fieldName],
                $find,
                $replace,
                $localChanged
            );
            if ($localChanged) {
                $changed = true;
            }
        }
    }

    return ['changed' => $changed, 'entry' => $entry, 'languages' => []];
}

function birkly_entries_write_version_before_save(
    string $collectionSlug,
    string $entryId,
    array $entryData,
    ?string $authorLabel = null
): void {
    $version = (int) ($entryData['version'] ?? 1);
    $author = $authorLabel !== null && $authorLabel !== '' ? $authorLabel : 'Unknown';
    $versionData = array_merge($entryData, [
        'author' => $author,
        'created_at' => date('Y-m-d H:i:s'),
    ]);
    birkly_entry_write_version($collectionSlug, $entryId, $version, $versionData);
}

/**
 * @param list<string>|null $entryIds When set, only these entry ids are scanned.
 * @param array{updated_by?: string, version_author?: string} $actor
 * @return array{status: string, matches: int, updated: int, touched_entry_ids: list<string>, match_details: list<array{entry_id: string, languages: list<string>}>, matches_by_language: array<string, int>, dry_run: bool, message?: string}
 */
function birkly_entries_find_replace_collection(
    string $collectionSlug,
    string $find,
    string $replace,
    bool $dryRun = true,
    ?array $entryIds = null,
    array $actor = []
): array {
    $find = trim($find);
    if ($find === '') {
        return ['status' => 'error', 'message' => 'Find text is required'];
    }
    if ($collectionSlug === '') {
        return ['status' => 'error', 'message' => 'Collection is required'];
    }

    if (!birkly_entry_collection_exists($collectionSlug)) {
        return ['status' => 'error', 'message' => 'Collection not found'];
    }

    $schema = birkly_entry_read_schema($collectionSlug);
    $multilanguageLanguages = birkly_entry_collection_multilanguage_languages($collectionSlug);
    $updatedBy = trim((string) ($actor['updated_by'] ?? ''));
    $versionAuthor = trim((string) ($actor['version_author'] ?? ''));
    if ($versionAuthor === '' && $updatedBy !== '') {
        $versionAuthor = $updatedBy;
    }

    $filter = null;
    if (is_array($entryIds) && $entryIds !== []) {
        $filter = array_fill_keys(array_map('strval', $entryIds), true);
    }

    $matches = 0;
    $updated = 0;
    $touched = [];
    $matchDetails = [];
    $matchesByLanguage = [];

    foreach (birkly_entry_list_records($collectionSlug) as $entry) {
        if (!is_array($entry)) {
            continue;
        }
        $entryId = trim((string) ($entry['id'] ?? ''));
        if ($entryId === '') {
            continue;
        }
        if ($filter !== null && !isset($filter[$entryId])) {
            continue;
        }

        $result = birkly_entries_apply_find_replace_to_entry($entry, $schema, $find, $replace, $multilanguageLanguages);
        if (!$result['changed']) {
            continue;
        }

        $matches++;
        $touched[] = $entryId;
        $entryLanguages = is_array($result['languages'] ?? null) ? $result['languages'] : [];
        if ($entryLanguages !== []) {
            $matchDetails[] = [
                'entry_id' => $entryId,
                'languages' => $entryLanguages,
            ];
            foreach ($entryLanguages as $langCode) {
                $matchesByLanguage[$langCode] = ($matchesByLanguage[$langCode] ?? 0) + 1;
            }
        }
        if ($dryRun) {
            continue;
        }

        $next = $result['entry'];
        $statusBefore = (string) ($entry['status'] ?? '');

        birkly_entries_write_version_before_save($collectionSlug, $entryId, $entry, $versionAuthor !== '' ? $versionAuthor : null);
        $next['version'] = (int) ($next['version'] ?? 1) + 1;
        $next['updated_at'] = date('Y-m-d H:i:s');
        if ($updatedBy !== '') {
            $next['updated_by'] = $updatedBy;
        }
        if ((string) ($next['status'] ?? '') !== $statusBefore) {
            $next['status'] = $statusBefore;
        }

        require_once __DIR__ . '/private_file_entry_guard.php';
        birkly_private_file_entry_enforce_write_guard($collectionSlug, $entryId, $next);
        if ($next == $entry) {
            continue;
        }

        if (birkly_entry_write_record($collectionSlug, $entryId, $next)) {
            $updated++;
            if (function_exists('do_action')) {
                do_action('birkly_entry_saved', [
                    'entry' => $next,
                    'collection' => $collectionSlug,
                    'old_entry' => $entry,
                    'is_new' => false,
                    'old_status' => $statusBefore,
                    'new_status' => $statusBefore,
                    'status_changed' => false,
                ]);
            }
        }
    }

    return [
        'status' => 'ok',
        'matches' => $matches,
        'updated' => $dryRun ? 0 : $updated,
        'touched_entry_ids' => $touched,
        'match_details' => $matchDetails,
        'matches_by_language' => $matchesByLanguage,
        'dry_run' => $dryRun,
        'message' => $dryRun
            ? "Dry run: {$matches} entr" . ($matches === 1 ? 'y' : 'ies') . ' would change'
            : "Updated {$updated} entr" . ($updated === 1 ? 'y' : 'ies'),
    ];
}