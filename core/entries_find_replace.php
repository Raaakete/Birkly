<?php

declare(strict_types=1);

/**
 * Find/replace across all entries in a collection (all language variants in stored JSON).
 */

require_once __DIR__ . '/cache.php';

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
 * @param list<string>|null $entryIds When set, only these entry ids are scanned.
 * @return array{status: string, matches: int, updated: int, touched_entry_ids: list<string>, dry_run: bool, message?: string}
 */
function birkly_entries_find_replace_collection(
    string $collectionSlug,
    string $find,
    string $replace,
    bool $dryRun = true,
    ?array $entryIds = null
): array {
    $find = trim($find);
    if ($find === '') {
        return ['status' => 'error', 'message' => 'Find text is required'];
    }
    if ($collectionSlug === '') {
        return ['status' => 'error', 'message' => 'Collection is required'];
    }

    $entriesDir = birkly_cache_collection_entries_dir($collectionSlug);
    if ($entriesDir === null || !is_dir($entriesDir)) {
        return ['status' => 'error', 'message' => 'Collection not found'];
    }
    if (!is_dir($entriesDir)) {
        return ['status' => 'ok', 'matches' => 0, 'updated' => 0, 'touched_entry_ids' => [], 'dry_run' => $dryRun];
    }

    $filter = null;
    if (is_array($entryIds) && $entryIds !== []) {
        $filter = array_fill_keys(array_map('strval', $entryIds), true);
    }

    $matches = 0;
    $updated = 0;
    $touched = [];

    foreach (scandir($entriesDir) ?: [] as $file) {
        if (!str_ends_with($file, '.json')) {
            continue;
        }
        $entryId = substr($file, 0, -5);
        if ($filter !== null && !isset($filter[$entryId])) {
            continue;
        }
        $path = $entriesDir . '/' . $file;
        $raw = file_get_contents($path);
        if ($raw === false) {
            continue;
        }
        $entry = json_decode($raw, true);
        if (!is_array($entry)) {
            continue;
        }

        $changed = false;
        $next = birkly_entries_find_replace_in_value($entry, $find, $replace, $changed);
        if (!$changed) {
            continue;
        }
        $matches++;
        $touched[] = $entryId;
        if (!$dryRun) {
            $encoded = json_encode($next, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            if ($encoded !== false && file_put_contents($path, $encoded . "\n") !== false) {
                $updated++;
            }
        }
    }

    return [
        'status' => 'ok',
        'matches' => $matches,
        'updated' => $dryRun ? 0 : $updated,
        'touched_entry_ids' => $touched,
        'dry_run' => $dryRun,
        'message' => $dryRun
            ? "Dry run: {$matches} entr" . ($matches === 1 ? 'y' : 'ies') . ' would change'
            : "Updated {$updated} entr" . ($updated === 1 ? 'y' : 'ies'),
    ];
}