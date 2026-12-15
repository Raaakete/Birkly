<?php
/**
 * Multi-language entry helpers.
 */

declare(strict_types=1);

/**
 * Read a language-specific field from request data (nested or flat bracket keys).
 *
 * @param mixed $default
 * @return mixed
 */
function birkly_entry_lang_field_raw(array $entryData, string $langCode, string $fieldName, $default = null)
{
    if (isset($entryData[$langCode]) && is_array($entryData[$langCode])
        && array_key_exists($fieldName, $entryData[$langCode])) {
        return $entryData[$langCode][$fieldName];
    }

    $flatKey = $langCode . '[' . $fieldName . ']';
    if (array_key_exists($flatKey, $entryData)) {
        return $entryData[$flatKey];
    }

    return $default;
}

/**
 * Sentinel / stale values that must never overwrite live localized content on save.
 */
function birkly_entry_multilang_save_value_is_ignorable($value): bool
{
    if (!is_string($value)) {
        return false;
    }
    $trimmed = trim($value);
    if ($trimmed === '') {
        return false;
    }
    if ($trimmed === '<p>PLACEHOLDER_REPLACE_VIA_UPDATE</p>') {
        return true;
    }
    if ($trimmed === 'PLACEHOLDER_REPLACE_VIA_UPDATE') {
        return true;
    }

    return false;
}

/**
 * Remove legacy top-level copies of localized schema fields (canonical values live under language keys).
 *
 * @param array<string, mixed> $entryOutput
 * @param list<array<string, mixed>> $fields
 * @return array<string, mixed>
 */
function birkly_entry_strip_legacy_multilang_flat_fields(array $entryOutput, array $fields, ?array $existingEntry = null): array
{
    require_once __DIR__ . '/entry_multilang_field_mode.php';

    $entryContext = $entryOutput;
    if (!isset($entryContext[BIRKLY_MULTILANG_ENTRY_MODES_KEY]) && is_array($existingEntry)) {
        $modes = birkly_multilang_entry_field_modes($existingEntry);
        if ($modes !== []) {
            $entryContext[BIRKLY_MULTILANG_ENTRY_MODES_KEY] = $modes;
        }
    }

    foreach ($fields as $field) {
        if (!is_array($field)) {
            continue;
        }
        $fieldName = (string) ($field['name'] ?? '');
        if ($fieldName === '' || $fieldName === 'title') {
            continue;
        }
        if (birkly_multilang_field_is_shared_for_entry($field, true, $entryContext)) {
            continue;
        }
        unset($entryOutput[$fieldName]);
    }

    return $entryOutput;
}

/**
 * Whether the request included a non-empty language block for any configured language.
 *
 * @param array<string, mixed> $entryData
 * @param list<string> $languages
 */
function birkly_entry_data_has_submitted_language_blocks(array $entryData, array $languages): bool
{
    foreach ($languages as $langCode) {
        if (!is_string($langCode) || $langCode === '') {
            continue;
        }
        $payload = $entryData[$langCode] ?? null;
        if (is_array($payload) && $payload !== []) {
            return true;
        }
    }

    return false;
}

/**
 * Fold top-level schema field values into the primary language block (AI/MCP flat payloads).
 *
 * @param array<string, mixed> $entryData
 * @param list<array<string, mixed>> $fields
 * @param list<string> $languages
 * @return array<string, mixed>
 */
function birkly_entry_fold_flat_fields_to_primary_language(
    array $entryData,
    array $fields,
    array $languages
): array {
    if ($languages === [] || birkly_entry_data_has_submitted_language_blocks($entryData, $languages)) {
        return $entryData;
    }

    $primary = $languages[0] ?? '';
    if (!is_string($primary) || $primary === '') {
        return $entryData;
    }

    if (!isset($entryData[$primary]) || !is_array($entryData[$primary])) {
        $entryData[$primary] = [];
    }

    foreach ($fields as $field) {
        if (!is_array($field)) {
            continue;
        }
        $fieldName = (string) ($field['name'] ?? '');
        if ($fieldName === '') {
            continue;
        }
        if (!array_key_exists($fieldName, $entryData) || is_array($entryData[$fieldName])) {
            continue;
        }
        $entryData[$primary][$fieldName] = $entryData[$fieldName];
    }

    $topTitle = trim((string) ($entryData['title'] ?? ''));
    if ($topTitle !== '' && trim((string) ($entryData[$primary]['title'] ?? '')) === '') {
        $entryData[$primary]['title'] = $topTitle;
    }

    return $entryData;
}

/**
 * Fold flat automation patch keys into the primary language block (translatable fields only).
 *
 * @param array<string, mixed> $patchPayload
 * @param list<array<string, mixed>> $fields
 * @param list<string> $languages
 * @param array<string, mixed>|null $existingEntry
 * @return array<string, mixed>
 */
function birkly_entry_fold_automation_patch_to_primary_language(
    array $patchPayload,
    array $fields,
    array $languages,
    ?array $existingEntry
): array {
    if ($languages === []) {
        return $patchPayload;
    }

    require_once __DIR__ . '/entry_multilang_field_mode.php';

    $primary = $languages[0] ?? '';
    if (!is_string($primary) || $primary === '') {
        return $patchPayload;
    }

    $entryContext = is_array($existingEntry) ? $existingEntry : [];
    $out = $patchPayload;
    if (!isset($out[$primary]) || !is_array($out[$primary])) {
        $out[$primary] = [];
    }

    foreach ($fields as $field) {
        if (!is_array($field)) {
            continue;
        }
        $fieldName = trim((string) ($field['name'] ?? ''));
        if ($fieldName === '' || $fieldName === 'title' || !array_key_exists($fieldName, $out)) {
            continue;
        }
        if (is_array($out[$fieldName])) {
            continue;
        }
        if (birkly_multilang_field_is_shared_for_entry($field, true, $entryContext)) {
            continue;
        }
        $out[$primary][$fieldName] = $out[$fieldName];
        unset($out[$fieldName]);
    }

    $topTitle = trim((string) ($out['title'] ?? ''));
    if ($topTitle !== '' && trim((string) ($out[$primary]['title'] ?? '')) === '') {
        $out[$primary]['title'] = $topTitle;
        unset($out['title']);
    }

    return $out;
}

/**
 * Resolve the canonical top-level entry title for multilanguage entries.
 */
function birkly_entry_resolve_top_level_title(
    array $entryOutput,
    array $entryData,
    array $multilanguageLanguages,
    string $entryId,
    ?array $existingEntry = null
): string {
    if (!empty($multilanguageLanguages)) {
        foreach ($multilanguageLanguages as $langCode) {
            $candidate = trim((string) ($entryOutput[$langCode]['title'] ?? ''));
            if ($candidate !== '') {
                return $candidate;
            }
        }
    }

    $topLevel = trim((string) ($entryData['title'] ?? ''));
    if ($topLevel !== '' && $topLevel !== $entryId) {
        return $topLevel;
    }

    if (is_array($existingEntry)) {
        $existingTitle = trim((string) ($existingEntry['title'] ?? ''));
        $existingId = (string) ($existingEntry['id'] ?? '');
        if ($existingTitle !== '' && $existingTitle !== $existingId) {
            return $existingTitle;
        }
    }

    return $topLevel !== '' ? $topLevel : $entryId;
}

/**
 * The title to show for an entry: the top-level title, else the first language's
 * (multilanguage entries keep it under en.title, de.title, …). Empty when none.
 */
function birkly_entry_display_title(array $entry): string
{
    $title = trim((string) ($entry['title'] ?? ''));
    if ($title !== '') {
        return $title;
    }
    foreach ($entry as $key => $value) {
        if (is_string($key) && is_array($value) && preg_match('/^[a-z]{2}(?:-[a-z]{2,4})?$/', $key)) {
            $title = trim((string) ($value['title'] ?? ''));
            if ($title !== '') {
                return $title;
            }
        }
    }

    return '';
}

/**
 * Whether a top-level title value is a placeholder (entry id) rather than real content.
 */
function birkly_entry_title_is_placeholder(string $title, array $entry): bool
{
    $title = trim($title);
    if ($title === '') {
        return true;
    }

    $entryId = trim((string) ($entry['id'] ?? ''));
    return $entryId !== '' && $title === $entryId;
}

/**
 * Inject a language-specific value into rendered fieldtype HTML (after name/id rewrite).
 */
function birkly_entry_multilang_apply_field_value(string $html, string $fieldName, string $langCode, $langValue): string
{
    if ($html === '' || $fieldName === '' || $langCode === '') {
        return $html;
    }

    if ($langValue === null || $langValue === '') {
        return $html;
    }

    if (is_array($langValue)) {
        $encoded = htmlspecialchars(
            json_encode($langValue, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            ENT_QUOTES,
            'UTF-8'
        );
    } else {
        $stringValue = (string) $langValue;
        if ($stringValue === '') {
            return $html;
        }
        $encoded = htmlspecialchars($stringValue, ENT_QUOTES, 'UTF-8');
    }

    $langFieldId = 'field_' . $langCode . '_' . $fieldName;
    $hiddenId = $langFieldId . '_value';

    foreach ([$hiddenId, $langFieldId] as $elementId) {
        foreach (['"', "'"] as $quote) {
            $q = preg_quote($quote, '/');
            $pattern = '/(\bid=' . $q . preg_quote($elementId, '/') . $q . '[^>]*\bvalue=' . $q . ')([^' . $q . ']*?)(' . $q . ')/i';
            if (preg_match($pattern, $html)) {
                return preg_replace_callback(
                    $pattern,
                    static function (array $m) use ($encoded): string {
                        return $m[1] . $encoded . $m[3];
                    },
                    $html,
                    1
                ) ?? $html;
            }

            $pattern = '/(\bvalue=' . $q . ')([^' . $q . ']*?)(' . $q . '[^>]*\bid=' . $q . preg_quote($elementId, '/') . $q . ')/i';
            if (preg_match($pattern, $html)) {
                return preg_replace_callback(
                    $pattern,
                    static function (array $m) use ($encoded): string {
                        return $m[1] . $encoded . $m[3];
                    },
                    $html,
                    1
                ) ?? $html;
            }
        }
    }

    return $html;
}

/**
 * @return list<string>
 */
function birkly_entry_collection_multilanguage_languages(string $collectionSlug): array
{
    require_once __DIR__ . '/entry_storage.php';
    $collectionMeta = birkly_entry_read_collection_meta($collectionSlug);
    if (!is_array($collectionMeta) || empty($collectionMeta['multilanguage']['enabled'])) {
        return [];
    }

    $languages = $collectionMeta['multilanguage']['languages'] ?? [];
    if (!is_array($languages)) {
        return [];
    }

    $normalized = [];
    foreach ($languages as $langCode) {
        if (is_string($langCode) && $langCode !== '') {
            $normalized[] = $langCode;
        }
    }

    return $normalized;
}

/**
 * Reject top-level writes to localized schema fields (multilanguage collections).
 *
 * @param array<string, mixed> $entryData
 * @param list<array<string, mixed>> $fields
 * @param list<string> $multilanguageLanguages
 * @return string|null Error message when invalid
 */
function birkly_multilang_reject_top_level_localized_writes(
    array $entryData,
    array $fields,
    array $multilanguageLanguages,
    ?array $existingEntry = null
): ?string {
    if ($multilanguageLanguages === []) {
        return null;
    }

    require_once __DIR__ . '/entry_multilang_field_mode.php';
    $entryContext = is_array($existingEntry) ? $existingEntry : [];
    $blocked = [];
    foreach ($fields as $field) {
        if (!is_array($field)) {
            continue;
        }
        $fieldName = (string) ($field['name'] ?? '');
        if ($fieldName === '' || $fieldName === 'title') {
            continue;
        }
        if (birkly_multilang_field_is_shared_for_entry($field, true, $entryContext)) {
            continue;
        }
        if (array_key_exists($fieldName, $entryData) && !is_array($entryData[$fieldName])) {
            $blocked[] = $fieldName;
        }
    }

    if ($blocked === []) {
        return null;
    }
    sort($blocked);

    return 'On multilanguage entries, localized fields must be set inside a language block ('
        . implode(', ', $multilanguageLanguages) . '). Top-level keys not allowed: '
        . implode(', ', $blocked) . '.';
}

/**
 * @param mixed $rawValue
 * @param array<string, mixed> $field
 * @return mixed
 */
function birkly_entry_process_fieldtype_value(string $fieldName, string $fieldType, $rawValue, array $field)
{
    if (!function_exists('birkly_fieldtype_persists_in_entry')) {
        require_once __DIR__ . '/fieldtype_virtual.php';
    }
    if (!birkly_fieldtype_persists_in_entry($field)) {
        return null;
    }

    $value = $rawValue;
    if ($fieldType === '') {
        return $value;
    }

    $GLOBALS['__HARU_INTERNAL_CALL'] = true;
    require_once __DIR__ . '/../api/admin_fieldtypes.php';

    $className = getFieldtypeClass($fieldType);
    if (!$className || !class_exists($className)) {
        return $value;
    }

    try {
        $tempErrorReporting = error_reporting(E_ALL & ~E_DEPRECATED & ~E_WARNING);
        $ft = new $className([
            'name' => $fieldName,
            'label' => $field['label'] ?? $fieldName,
            'value' => $rawValue,
            'required' => $field['required'] ?? false,
            'options' => $field['options'] ?? [],
        ]);
        error_reporting($tempErrorReporting);

        if (method_exists($ft, 'processValue')) {
            $value = $ft->processValue($rawValue);
        }
    } catch (Exception $e) {
        error_log("Error processing fieldtype {$fieldType} for field {$fieldName}: " . $e->getMessage());
    }

    return $value;
}

/**
 * Merge language-specific field writes into entry output (admin + MCP shared path).
 *
 * Only fields present in $entryData for each configured language are updated; other
 * language blocks and fields on the entry are preserved.
 *
 * @param array<string, mixed> $entryOutput
 * @param array<string, mixed> $entryData
 * @param list<array<string, mixed>> $fields
 * @param list<string> $multilanguageLanguages
 * @param array<string, mixed>|null $existingEntry
 * @return array<string, mixed>
 */
function birkly_entry_apply_multilang_fields(
    array $entryOutput,
    array $entryData,
    array $fields,
    array $multilanguageLanguages,
    ?array $existingEntry,
    string $entryId
): array {
    require_once __DIR__ . '/entry_multilang_field_mode.php';

    $entryContext = $entryOutput;
    if (!isset($entryContext[BIRKLY_MULTILANG_ENTRY_MODES_KEY]) && is_array($existingEntry)) {
        $modes = birkly_multilang_entry_field_modes($existingEntry);
        if ($modes !== []) {
            $entryContext[BIRKLY_MULTILANG_ENTRY_MODES_KEY] = $modes;
        }
    }
    if (isset($entryOutput[BIRKLY_MULTILANG_ENTRY_MODES_KEY])) {
        $entryContext[BIRKLY_MULTILANG_ENTRY_MODES_KEY] = $entryOutput[BIRKLY_MULTILANG_ENTRY_MODES_KEY];
    }

    $sharedProcessed = [];
    foreach ($fields as $field) {
        if (!is_array($field)) {
            continue;
        }
        $fieldName = (string) ($field['name'] ?? '');
        if ($fieldName === '' || $fieldName === 'title') {
            continue;
        }
        if (!birkly_multilang_field_is_shared_for_entry($field, true, $entryContext)) {
            continue;
        }
        if (!function_exists('birkly_fieldtype_persists_in_entry')) {
            require_once __DIR__ . '/fieldtype_virtual.php';
        }
        if (!birkly_fieldtype_persists_in_entry($field)) {
            continue;
        }

        $rawValue = birkly_multilang_shared_field_raw_from_post($entryData, $fieldName, $multilanguageLanguages);
        if ($rawValue === null) {
            continue;
        }

        $fieldType = (string) ($field['type'] ?? '');
        $sharedProcessed[$fieldName] = birkly_entry_process_fieldtype_value(
            $fieldName,
            $fieldType,
            $rawValue,
            $field
        );
    }

    $primaryLang = $multilanguageLanguages[0] ?? null;

    foreach ($multilanguageLanguages as $langCode) {
        if (!is_string($langCode) || $langCode === '') {
            continue;
        }

        if (!isset($entryOutput[$langCode]) || !is_array($entryOutput[$langCode])) {
            $entryOutput[$langCode] = is_array($existingEntry[$langCode] ?? null)
                ? $existingEntry[$langCode]
                : [];
        }

        foreach ($fields as $field) {
            if (!is_array($field)) {
                continue;
            }
            $fieldName = (string) ($field['name'] ?? '');
            if ($fieldName === '') {
                continue;
            }

            if (!function_exists('birkly_fieldtype_persists_in_entry')) {
                require_once __DIR__ . '/fieldtype_virtual.php';
            }
            if (!birkly_fieldtype_persists_in_entry($field)) {
                continue;
            }

            if (birkly_multilang_field_is_shared_for_entry($field, true, $entryContext)) {
                if (array_key_exists($fieldName, $sharedProcessed)) {
                    $entryOutput[$langCode][$fieldName] = $sharedProcessed[$fieldName];
                }
                continue;
            }

            $rawValue = birkly_entry_lang_field_raw($entryData, $langCode, $fieldName);
            if ($rawValue === null
                && $langCode === $primaryLang
                && array_key_exists($fieldName, $entryData)
                && !is_array($entryData[$fieldName])) {
                $rawValue = $entryData[$fieldName];
            }
            if ($rawValue === null) {
                continue;
            }

            if (birkly_entry_multilang_save_value_is_ignorable($rawValue)) {
                continue;
            }

            $fieldType = (string) ($field['type'] ?? '');
            $entryOutput[$langCode][$fieldName] = birkly_entry_process_fieldtype_value(
                $fieldName,
                $fieldType,
                $rawValue,
                $field
            );
        }

        $rawTitle = birkly_entry_lang_field_raw($entryData, $langCode, 'title');
        if ($rawTitle !== null) {
            $entryOutput[$langCode]['title'] = trim((string) $rawTitle);
        }
    }

    $entryOutput['title'] = birkly_entry_resolve_top_level_title(
        $entryOutput,
        $entryData,
        $multilanguageLanguages,
        $entryId,
        $existingEntry
    );

    $fieldModes = birkly_multilang_entry_field_modes($entryOutput);
    if ($fieldModes !== []) {
        $entryOutput = birkly_multilang_entry_apply_shared_dynamic_block_values(
            $entryOutput,
            $fields,
            $multilanguageLanguages,
            $fieldModes,
            $existingEntry
        );
    }

    $entryOutput = birkly_entry_strip_legacy_multilang_flat_fields($entryOutput, $fields, $existingEntry);

    return $entryOutput;
}

