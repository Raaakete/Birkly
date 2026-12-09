<?php

declare(strict_types=1);

$root = dirname(__DIR__);
$tmp = sys_get_temp_dir() . '/birkly-legacy-status-' . getmypid();
$collectionRoot = $tmp . '/content/collections/blog';
$entriesDir = $collectionRoot . '/entries';
mkdir($entriesDir, 0755, true);

$GLOBALS['__birkly_project_root'] = $tmp;

file_put_contents($collectionRoot . '/schema.json', json_encode([
    'name' => 'Blog',
    'slug' => 'blog',
    'multilanguage' => ['enabled' => true, 'languages' => ['en']],
], JSON_THROW_ON_ERROR));

$entryId = 'legacy-post';
$legacyUpdatedAt = '2026-07-01T08:00:00+00:00';
$legacy = [
    'id' => $entryId,
    'slug' => 'legacy-sourdough',
    'updated_at' => $legacyUpdatedAt,
    'en' => [
        'title' => 'Legacy post',
        'status' => 'published',
        'content' => '<p>From v0.0.8 Marsk</p>',
    ],
];
file_put_contents($entriesDir . '/' . $entryId . '.json', json_encode($legacy, JSON_THROW_ON_ERROR));

require_once $root . '/core/entry_storage.php';
require_once $root . '/core/project_ssr.php';

$read = birkly_entry_read_record('blog', $entryId);
if (($read['status'] ?? '') !== 'published') {
    fwrite(STDERR, "entry_legacy_status_repair_test: expected published root status after read, got " . ($read['status'] ?? '') . "\n");
    exit(1);
}

$records = birkly_entry_list_records('blog');
$found = false;
foreach ($records as $row) {
    if (($row['status'] ?? '') === 'published' && ($row['slug'] ?? '') === 'legacy-sourdough') {
        $found = true;
        break;
    }
}
if (!$found) {
    fwrite(STDERR, "entry_legacy_status_repair_test: repaired entry should list as published\n");
    exit(1);
}

$onDisk = json_decode(file_get_contents($entriesDir . '/' . $entryId . '.json'), true);
if (($onDisk['updated_at'] ?? '') !== $legacyUpdatedAt) {
    fwrite(STDERR, "entry_legacy_status_repair_test: updated_at must not change on lazy repair\n");
    exit(1);
}

echo "entry_legacy_status_repair_test: OK\n";