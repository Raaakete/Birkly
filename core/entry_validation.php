<?php
/**
 * Entry field validation helpers (P30).
 */

require_once __DIR__ . '/entry_multilang.php';

/**
 * Validate required schema fields before persisting an entry.
 *
 * @return array<string, string> field name => error message
 */
function birkly_validate_entry_required_fields(
    array $fields,
    array $entryOutput,
    array $entryData,
    bool $multilanguageEnabled = false,
    array $multilanguageLanguages = [],
    bool $validateOnlySubmittedLanguageBlocks = false,
    ?array $patchTouchedFieldKeys = null
): array {
    if (is_array($patchTouchedFieldKeys) && isset($patchTouchedFieldKeys['__system_only__'])) {
        return [];
    }

    $errors = [];
    $reserved = ['slug', 'status', 'published_at', 'expires_at', 'reviewer', 'meta_title', 'meta_description'];

    foreach ($fields as $field) {
        $fieldName = $field['name'] ?? '';
        if ($fieldName === '' || empty($field['required']) || in_array($fieldName, $reserved, true)) {
            continue;
        }

        if (is_array($patchTouchedFieldKeys) && $patchTouchedFieldKeys !== []) {
            $touchedThisField = isset($patchTouchedFieldKeys[$fieldName]);
            if (!$touchedThisField && $multilanguageEnabled && !empty($multilanguageLanguages)) {
                foreach ($multilanguageLanguages as $langCode) {
                    if (isset($patchTouchedFieldKeys[$fieldName . ':' . $langCode])) {
                        $touchedThisField = true;
                        break;
                    }
                }
            }
            if (!$touchedThisField) {
                continue;
            }
        }

        $label = $field['label'] ?? $fieldName;
        $isEmpty = static function ($value): bool {
            if ($value === null) {
                return true;
            }
            if (is_string($value)) {
                return trim($value) === '';
            }
            if (is_array($value)) {
                return count($value) === 0;
            }
            return false;
        };

        if ($multilanguageEnabled && !empty($multilanguageLanguages)) {
            $languagesToCheck = $multilanguageLanguages;
            if ($validateOnlySubmittedLanguageBlocks) {
                $languagesToCheck = [];
                foreach ($multilanguageLanguages as $langCode) {
                    if (!is_string($langCode) || $langCode === '') {
                        continue;
                    }
                    $langPayload = $entryData[$langCode] ?? null;
                    if (is_array($langPayload) && $langPayload !== []) {
                        $languagesToCheck[] = $langCode;
                    }
                }
                if ($languagesToCheck === []) {
                    $value = $entryOutput[$fieldName] ?? $entryData[$fieldName] ?? null;
                    if ($isEmpty($value)) {
                        $errors[$fieldName] = $label . ' is required';
                    }
                    continue;
                }
            }
            foreach ($languagesToCheck as $langCode) {
                $langValue = $entryOutput[$langCode][$fieldName]
                    ?? birkly_entry_lang_field_raw($entryData, $langCode, $fieldName);
                if ($isEmpty($langValue)) {
                    $errors[$fieldName] = $label . ' is required (' . $langCode . ')';
                    break;
                }
            }
            continue;
        }

        $value = $entryOutput[$fieldName] ?? $entryData[$fieldName] ?? null;
        if ($isEmpty($value)) {
            $errors[$fieldName] = $label . ' is required';
        }
    }

    return $errors;
}

/**
 * Human-readable missing-field list for AI/MCP tool responses.
 *
 * @param array<string, string> $fieldErrors
 */
function birkly_format_entry_field_errors_for_agent(array $fieldErrors): string
{
    if ($fieldErrors === []) {
        return '';
    }

    $parts = [];
    foreach ($fieldErrors as $fieldName => $message) {
        if (!is_string($fieldName) || $fieldName === '') {
            continue;
        }
        if (is_string($message) && preg_match('/\(([a-z]{2}(?:-[a-z]{2})?)\)\s*$/i', $message, $matches)) {
            $parts[] = $fieldName . ' (' . $matches[1] . ')';
        } else {
            $parts[] = $fieldName;
        }
    }

    if ($parts === []) {
        return '';
    }

    return 'Missing required fields: ' . implode(', ', $parts);
}
