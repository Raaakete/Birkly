<?php
/**
 * Mirrors Automation plugin entry_mutations.php direct writes (contract test baseline).
 */
declare(strict_types=1);

function aec_legacy_entry_read(string $collection, string $entryId): ?array
{
    $record = birkly_entry_read_record($collection, $entryId);

    return is_array($record) ? $record : null;
}

/**
 * @param array<string, mixed> $entryData
 */
function aec_legacy_entry_write(string $collection, string $entryId, array $entryData): bool
{
    $entryData['id'] = $entryId;
    $entryData['collection'] = $collection;
    if (empty($entryData['updated_at'])) {
        $entryData['updated_at'] = date('c');
    }

    return birkly_entry_write_record($collection, $entryId, $entryData);
}

/**
 * @return array{entry_id: string, collection: string, status: string}
 */
function aec_legacy_set_status(string $collection, string $entryId, string $status): array
{
    $entry = aec_legacy_entry_read($collection, $entryId);
    if ($entry === null) {
        throw new RuntimeException('Entry not found');
    }
    $entry['status'] = $status;
    $entry['updated_at'] = date('c');
    if (!aec_legacy_entry_write($collection, $entryId, $entry)) {
        throw new RuntimeException('Failed to update entry status');
    }

    return ['entry_id' => $entryId, 'collection' => $collection, 'status' => $status];
}

/**
 * @return array{entry_id: string, collection: string, field: string, value: mixed}
 */
function aec_legacy_set_field(string $collection, string $entryId, string $field, mixed $value): array
{
    $field = trim($field);
    if ($field === '') {
        throw new RuntimeException('Field name is required');
    }
    $entry = aec_legacy_entry_read($collection, $entryId);
    if ($entry === null) {
        throw new RuntimeException('Entry not found');
    }
    $entry[$field] = $value;
    $entry['updated_at'] = date('c');
    if (!aec_legacy_entry_write($collection, $entryId, $entry)) {
        throw new RuntimeException('Failed to update entry field');
    }

    return ['entry_id' => $entryId, 'collection' => $collection, 'field' => $field, 'value' => $value];
}

/**
 * @param list<array{field: string, value: string}> $updates
 * @return array{entry_id: string, collection: string, fields: list<string>}
 */
function aec_legacy_apply_field_updates(string $collection, string $entryId, array $updates): array
{
    if ($updates === []) {
        throw new RuntimeException('At least one field update is required');
    }
    $entry = aec_legacy_entry_read($collection, $entryId);
    if ($entry === null) {
        throw new RuntimeException('Entry not found: ' . $entryId);
    }
    $appliedFields = [];
    foreach ($updates as $row) {
        $field = $row['field'];
        $value = $row['value'];
        $entry[$field] = $value;
        $appliedFields[] = $field;
    }
    $entry['updated_at'] = date('c');
    if (!aec_legacy_entry_write($collection, $entryId, $entry)) {
        throw new RuntimeException('Failed to update entry fields');
    }

    return ['entry_id' => $entryId, 'collection' => $collection, 'fields' => $appliedFields];
}

/**
 * @param array<string, mixed> $fields
 * @return array{entry_id: string, collection: string}
 */
function aec_legacy_create(string $collection, array $fields, string $status = 'draft'): array
{
    $entryId = trim((string) ($fields['id'] ?? ''));
    if ($entryId === '') {
        $entryId = uniqid('entry_', true);
    }
    if (empty(trim((string) ($fields['title'] ?? '')))) {
        $fields['title'] = $entryId;
    }
    $entryData = array_merge($fields, [
        'id' => $entryId,
        'collection' => $collection,
        'status' => $status,
        'created_at' => $fields['created_at'] ?? date('c'),
        'updated_at' => date('c'),
    ]);
    if (!aec_legacy_entry_write($collection, $entryId, $entryData)) {
        throw new RuntimeException('Failed to create entry');
    }

    return ['entry_id' => $entryId, 'collection' => $collection];
}