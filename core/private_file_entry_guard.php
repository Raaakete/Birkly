<?php
/**
 * Central guard: PrivateFile field values may only change when the actor has manage_private_files.
 */
declare(strict_types=1);

require_once __DIR__ . '/entry_storage.php';
require_once __DIR__ . '/private_file_access.php';

/**
 * @param array<string, mixed>|null $actor Admin/session user array from $_SESSION['user'] or explicit context.
 * @return list<string> Field names that were reverted to the stored value.
 */
function birkly_private_file_entry_enforce_write_guard(
    string $collectionSlug,
    string $entryId,
    array &$entryData,
    ?array $actor = null
): array {
    require_once __DIR__ . '/../api/auth.php';
    if ($actor === null && isset($_SESSION['user']) && is_array($_SESSION['user'])) {
        $actor = $_SESSION['user'];
    }

    if ($actor !== null && checkPermission($actor, 'manage_private_files')) {
        return [];
    }

    $storage = birkly_entry_content_storage();
    $privateFields = birkly_private_file_schema_fields($storage, $collectionSlug);
    if ($privateFields === []) {
        return [];
    }

    $oldEntry = birkly_entry_read_record($collectionSlug, $entryId);
    $reverted = [];

    foreach ($privateFields as $field) {
        $name = (string) ($field['name'] ?? '');
        if ($name === '') {
            continue;
        }
        $oldValue = is_array($oldEntry) && array_key_exists($name, $oldEntry) ? $oldEntry[$name] : '';
        $newValue = array_key_exists($name, $entryData) ? $entryData[$name] : '';
        if (!birkly_private_file_entry_field_values_equal($oldValue, $newValue)) {
            if (is_array($oldEntry)) {
                $entryData[$name] = $oldValue;
            } else {
                $entryData[$name] = '';
            }
            $reverted[] = $name;
        }
    }

    if ($reverted !== []) {
        error_log(
            'birkly_private_file_write_guard: reverted fields without manage_private_files'
            . ' collection=' . $collectionSlug
            . ' entry=' . $entryId
            . ' fields=' . implode(',', $reverted)
        );
    }

    return $reverted;
}

/**
 * Strip PrivateFile values on create when the actor lacks manage_private_files.
 *
 * @param array<string, mixed> $entryData
 * @return list<string>
 */
function birkly_private_file_entry_enforce_create_guard(
    string $collectionSlug,
    array &$entryData,
    ?array $actor = null
): array {
    require_once __DIR__ . '/../api/auth.php';
    if ($actor === null && isset($_SESSION['user']) && is_array($_SESSION['user'])) {
        $actor = $_SESSION['user'];
    }

    if ($actor !== null && checkPermission($actor, 'manage_private_files')) {
        return [];
    }

    $storage = birkly_entry_content_storage();
    $privateFields = birkly_private_file_schema_fields($storage, $collectionSlug);
    $stripped = [];

    foreach ($privateFields as $field) {
        $name = (string) ($field['name'] ?? '');
        if ($name === '' || !array_key_exists($name, $entryData)) {
            continue;
        }
        $value = $entryData[$name];
        if (birkly_private_file_entry_field_values_equal('', $value)) {
            continue;
        }
        $entryData[$name] = '';
        $stripped[] = $name;
    }

    if ($stripped !== []) {
        error_log(
            'birkly_private_file_write_guard: stripped privatefile on create without manage_private_files'
            . ' collection=' . $collectionSlug
            . ' fields=' . implode(',', $stripped)
        );
    }

    return $stripped;
}

/** @param mixed $a @param mixed $b */
function birkly_private_file_entry_field_values_equal($a, $b): bool
{
    if ($a === $b) {
        return true;
    }
    if (is_array($a) && is_array($b)) {
        return $a === $b;
    }
    $normA = birkly_private_file_entry_normalize_field_value($a);
    $normB = birkly_private_file_entry_normalize_field_value($b);

    return $normA === $normB;
}

/** @param mixed $value */
function birkly_private_file_entry_normalize_field_value($value): string
{
    if (is_array($value)) {
        foreach ($value as $item) {
            if (is_scalar($item) || $item === null) {
                $id = trim((string) $item);
                if ($id !== '') {
                    require_once __DIR__ . '/private_file_storage.php';

                    return birkly_validate_private_file_id($id) ? $id : '';
                }
            }
        }

        return '';
    }
    $id = trim((string) $value);

    if ($id === '') {
        return '';
    }
    require_once __DIR__ . '/private_file_storage.php';

    return birkly_validate_private_file_id($id) ? $id : '';
}