<?php

declare(strict_types=1);

$root = dirname(__DIR__);
require_once $root . '/core/collection_schema.php';

$errors = [];

$error = birkly_collection_schema_field_name_error('status');
if ($error === null || !str_contains($error, 'built-in field name')) {
    $errors[] = 'status should be rejected with built-in message';
}

$okFields = [
    ['name' => 'title', 'type' => 'text'],
    ['name' => 'body', 'type' => 'textarea'],
];
if (birkly_validate_collection_schema_field_names($okFields) !== null) {
    $errors[] = 'benign fields should pass validation';
}

$dropped = birkly_collection_schema_drop_system_duplicate_fields([
    ['name' => 'title', 'type' => 'text'],
    ['name' => 'slug', 'type' => 'text'],
    [
        'name' => 'status',
        'type' => 'select',
        'options' => ['draft', 'published'],
    ],
]);
$droppedNames = array_map(static fn ($f) => $f['name'] ?? '', $dropped);
if (in_array('slug', $droppedNames, true) || in_array('status', $droppedNames, true)) {
    $errors[] = 'duplicate slug/status publish fields should be stripped';
}

if ($errors !== []) {
    fwrite(STDERR, implode("\n", $errors) . "\n");
    exit(1);
}

echo "collection_schema_reserved_test: OK\n";