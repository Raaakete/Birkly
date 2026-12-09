<?php

declare(strict_types=1);

/**
 * Repairs entries that stored workflow status only inside a language block (legacy Marsk schemas).
 */

function birkly_entry_canonical_workflow_statuses(): array
{
    return ['published', 'unpublished', 'draft', 'scheduled', 'pending_review', 'trashed'];
}

function birkly_entry_is_canonical_workflow_status(string $status): bool
{
    return in_array($status, birkly_entry_canonical_workflow_statuses(), true);
}

function birkly_entry_language_codes_from_meta(?array $collectionMeta): array
{
    if (!is_array($collectionMeta)) {
        return ['en'];
    }
    if (!empty($collectionMeta['multilanguage']['enabled'])) {
        $langs = $collectionMeta['multilanguage']['languages'] ?? [];
        if (is_array($langs) && $langs !== []) {
            return array_values(array_unique(array_map('strval', $langs)));
        }
    }

    return ['en'];
}

function birkly_entry_collection_language_codes(string $collectionSlug): array
{
    if (!function_exists('birkly_entry_read_collection_meta')) {
        require_once __DIR__ . '/entry_storage.php';
    }
    $meta = birkly_entry_read_collection_meta($collectionSlug);

    return birkly_entry_language_codes_from_meta(is_array($meta) ? $meta : null);
}

/**
 * @return array{entry: array, repaired: bool}
 */
function birkly_entry_repair_legacy_root_status(array $entry, array $languageCodes): array
{
    $current = isset($entry['status']) ? trim((string) $entry['status']) : '';
    if ($current !== '') {
        return ['entry' => $entry, 'repaired' => false];
    }

    foreach ($languageCodes as $lang) {
        if (!is_string($lang) || $lang === '') {
            continue;
        }
        if (!isset($entry[$lang]) || !is_array($entry[$lang])) {
            continue;
        }
        $langStatus = trim((string) ($entry[$lang]['status'] ?? ''));
        if ($langStatus === '' || !birkly_entry_is_canonical_workflow_status($langStatus)) {
            continue;
        }
        $entry['status'] = $langStatus;
        return ['entry' => $entry, 'repaired' => true];
    }

    return ['entry' => $entry, 'repaired' => false];
}

/**
 * Normalize in memory (public SSR / API) without persisting.
 */
function birkly_entry_normalize_legacy_root_status_array(array $entry, array $languageCodes): array
{
    return birkly_entry_repair_legacy_root_status($entry, $languageCodes)['entry'];
}

/**
 * Set top-level status from the form only when scheduling/filters left it empty.
 */
function birkly_entry_backfill_root_status_from_post(array $entryOutput, array $entryData): array
{
    $rootStatus = isset($entryOutput['status']) ? trim((string) $entryOutput['status']) : '';
    if ($rootStatus !== '') {
        return $entryOutput;
    }
    if (!array_key_exists('status', $entryData)) {
        return $entryOutput;
    }
    $canonicalStatus = (string) $entryData['status'];
    if ($canonicalStatus === 'draft') {
        $canonicalStatus = 'unpublished';
    }
    if ($canonicalStatus !== '') {
        $entryOutput['status'] = $canonicalStatus;
    }

    return $entryOutput;
}

function birkly_entry_apply_lazy_status_repair(string $collectionSlug, string $entryId, array $entry): array
{
    $languageCodes = birkly_entry_collection_language_codes($collectionSlug);
    $result = birkly_entry_repair_legacy_root_status($entry, $languageCodes);
    if (!$result['repaired']) {
        return $entry;
    }

    $patched = $result['entry'];
    if (birkly_entry_write_record($collectionSlug, $entryId, $patched)) {
        return $patched;
    }

    return $entry;
}