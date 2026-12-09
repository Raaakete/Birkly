<?php

declare(strict_types=1);

$root = dirname(__DIR__);
$zipPath = $root . '/starters/marsk.zip';

$errors = [];

if (!is_file($zipPath)) {
    fwrite(STDERR, "marsk_starter_schema_test: marsk.zip missing\n");
    exit(1);
}

$zip = new ZipArchive();
if ($zip->open($zipPath) !== true) {
    fwrite(STDERR, "marsk_starter_schema_test: cannot open zip\n");
    exit(1);
}

$foundSchema = false;
for ($i = 0; $i < $zip->numFiles; $i++) {
    $name = (string) $zip->getNameIndex($i);
    if (!str_ends_with($name, 'collections/blog/schema.json')) {
        continue;
    }
    $foundSchema = true;
    $raw = $zip->getFromIndex($i);
    $schema = json_decode((string) $raw, true);
    if (!is_array($schema)) {
        $errors[] = 'blog schema is not valid JSON';
        break;
    }
    foreach ($schema['fields'] ?? [] as $field) {
        $fname = strtolower((string) ($field['name'] ?? ''));
        if ($fname === 'slug' || $fname === 'status') {
            $errors[] = 'blog schema still defines reserved field ' . $fname;
        }
    }
    break;
}
if (!$foundSchema) {
    $errors[] = 'blog schema.json not found in marsk.zip';
}

$zip->close();

if ($errors !== []) {
    fwrite(STDERR, implode("\n", $errors) . "\n");
    exit(1);
}

echo "marsk_starter_schema_test: OK\n";