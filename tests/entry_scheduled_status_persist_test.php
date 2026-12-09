<?php

declare(strict_types=1);

$root = dirname(__DIR__);
require_once $root . '/core/entry_legacy_status.php';

$errors = [];

// Future publish date → scheduled (must not be overwritten by posted "published").
$entryOutput = [
    'published_at' => '2030-01-01T10:00:00+00:00',
    'status' => 'scheduled',
];
$entryData = [
    'status' => 'published',
    'published_at' => '2030-01-01T10:00:00+00:00',
];
$entryOutput = birkly_entry_backfill_root_status_from_post($entryOutput, $entryData);
if (($entryOutput['status'] ?? '') !== 'scheduled') {
    $errors[] = 'scheduled status must survive posted published, got ' . ($entryOutput['status'] ?? '(missing)');
}

// Filter/plugin set status is preserved.
$entryOutput = ['status' => 'pending_review'];
$entryData = ['status' => 'published'];
$entryOutput = birkly_entry_backfill_root_status_from_post($entryOutput, $entryData);
if (($entryOutput['status'] ?? '') !== 'pending_review') {
    $errors[] = 'filter status must be kept';
}

// Legacy missing root status can backfill from the form.
$entryOutput = ['en' => ['status' => 'published']];
$entryData = ['status' => 'published'];
$entryOutput = birkly_entry_backfill_root_status_from_post($entryOutput, $entryData);
if (($entryOutput['status'] ?? '') !== 'published') {
    $errors[] = 'empty root status should backfill from post';
}

if ($errors !== []) {
    fwrite(STDERR, implode("\n", $errors) . "\n");
    exit(1);
}

echo "entry_scheduled_status_persist_test: OK\n";