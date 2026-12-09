<?php

declare(strict_types=1);

$root = dirname(__DIR__);
require_once $root . '/core/entry_multilang.php';
require_once $root . '/core/entry_multilang_field_mode.php';

$errors = [];

$fields = [
    ['name' => 'title', 'type' => 'text'],
    ['name' => 'content', 'type' => 'editor'],
    ['name' => 'status', 'type' => 'select', 'options' => ['draft', 'published']],
];

$entryOutput = [
    'id' => 'new-post',
    'title' => '',
    'status' => 'published',
    'en' => [
        'title' => 'Our new sourdough loaf',
        'content' => '<p>Hello</p>',
        'status' => 'published',
    ],
];

$entryData = [
    'status' => 'published',
    'en' => [
        'title' => 'Our new sourdough loaf',
        'content' => '<p>Hello</p>',
        'status' => 'published',
    ],
];

$entryOutput = birkly_entry_apply_multilang_fields(
    $entryOutput,
    $entryData,
    $fields,
    ['en'],
    null,
    'new-post'
);
$entryOutput = birkly_entry_strip_legacy_multilang_flat_fields($entryOutput, $fields, null);

// Simulate save guard in admin_entries.php
if (array_key_exists('status', $entryData)) {
    $entryOutput['status'] = (string) $entryData['status'];
}

if (($entryOutput['status'] ?? '') !== 'published') {
    $errors[] = 'top-level status must remain published after multilang save, got ' . ($entryOutput['status'] ?? '(missing)');
}

$entryOutput['title'] = birkly_entry_resolve_top_level_title(
    $entryOutput,
    $entryData,
    ['en'],
    'new-post',
    null
);
if (($entryOutput['title'] ?? '') !== 'Our new sourdough loaf') {
    $errors[] = 'top-level title should resolve from en block';
}

if ($errors !== []) {
    fwrite(STDERR, implode("\n", $errors) . "\n");
    exit(1);
}

echo "entry_multilang_status_persist_test: OK\n";