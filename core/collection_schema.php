<?php
/**
 * Normalize create_collection schema payloads (P2-R12).
 *
 * Accepts schema.fields, top-level fields, or a bare field list under schema.
 */

declare(strict_types=1);

/**
 * Field names that belong to entry metadata — never valid as collection schema fields.
 *
 * @return list<string>
 */
function birkly_collection_schema_forbidden_field_names(): array
{
    return [
        'id',
        'slug',
        'status',
        'created_at',
        'updated_at',
        'published_at',
        'author_id',
    ];
}

/**
 * User-facing validation error for a forbidden schema field name, or null if valid.
 */
function birkly_collection_schema_field_name_error(string $fieldName): ?string
{
    $normalized = strtolower(trim(preg_replace('/[^A-Za-z0-9_]+/', '_', $fieldName) ?? ''));
    if ($normalized === '') {
        return null;
    }
    $forbidden = array_flip(array_map('strtolower', birkly_collection_schema_forbidden_field_names()));
    if (!isset($forbidden[$normalized])) {
        return null;
    }

    return "'" . $normalized . "' is a built-in field name. Please choose another name.";
}

/**
 * @param list<array<string, mixed>> $fields
 */
function birkly_validate_collection_schema_field_names(array $fields): ?string
{
    foreach ($fields as $field) {
        if (!is_array($field) || empty($field['name'])) {
            continue;
        }
        $error = birkly_collection_schema_field_name_error((string) $field['name']);
        if ($error !== null) {
            return $error;
        }
    }

    return null;
}

/**
 * Drop legacy duplicate slug/status fields that mirror built-in entry metadata.
 *
 * @param list<array<string, mixed>> $fields
 * @return list<array<string, mixed>>
 */
function birkly_collection_schema_drop_system_duplicate_fields(array $fields): array
{
    $publishStates = ['draft', 'published', 'unpublished', 'scheduled', 'pending_review'];
    $kept = [];
    foreach ($fields as $field) {
        if (!is_array($field)) {
            continue;
        }
        $name = strtolower((string) ($field['name'] ?? ''));
        $type = (string) ($field['type'] ?? '');
        if ($name === 'slug' && $type === 'text') {
            continue;
        }
        if ($name === 'status' && $type === 'select') {
            $values = array_map(
                static fn ($o) => strtolower((string) (is_array($o) ? ($o['value'] ?? '') : $o)),
                (array) ($field['options'] ?? [])
            );
            if (array_diff($values, $publishStates) === []) {
                continue;
            }
        }
        $kept[] = $field;
    }

    return $kept;
}

/**
 * Sanitize a starter pack schema.json after extract (strip duplicate system fields).
 */
function birkly_sanitize_starter_collection_schema_file(string $schemaPath): void
{
    if (!is_file($schemaPath)) {
        return;
    }
    $decoded = json_decode((string) file_get_contents($schemaPath), true);
    if (!is_array($decoded) || !isset($decoded['fields']) || !is_array($decoded['fields'])) {
        return;
    }
    $decoded['fields'] = birkly_collection_schema_drop_system_duplicate_fields($decoded['fields']);
    file_put_contents(
        $schemaPath,
        json_encode($decoded, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n"
    );
}

function birkly_normalize_collection_schema(array $input): array
{
    if (isset($input['schema']) && is_array($input['schema'])) {
        $schema = $input['schema'];
        if (isset($schema['fields']) && is_array($schema['fields'])) {
            return ['fields' => $schema['fields']];
        }
        if ($schema !== [] && array_is_list($schema)) {
            return ['fields' => $schema];
        }
        if ($schema !== []) {
            return $schema;
        }
    }

    if (isset($input['fields']) && is_array($input['fields'])) {
        return ['fields' => $input['fields']];
    }

    return ['fields' => []];
}