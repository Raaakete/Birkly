<?php
/**
 * Sub-entry ids from uniqid('sub_', true) contain a dot; path validation must allow them.
 */
declare(strict_types=1);

$root = dirname(__DIR__);
$failures = 0;

function sedi_fail(string $msg): void
{
    global $failures;
    $failures++;
    fwrite(STDERR, "FAIL: {$msg}\n");
}

function sedi_ok(string $msg): void
{
    echo "PASS: {$msg}\n";
}

require_once $root . '/core/entry_slug.php';

$dotted = 'sub_6b214ac1066789.98271844';
if (!birkly_validate_content_entry_id($dotted)) {
    sedi_fail('validator must accept uniqid-style dotted id');
} else {
    sedi_ok('validator accepts dotted sub-entry id');
}

foreach (['.leadingdot', 'trailingdot.', 'foo..bar', '../x', 'a/b', 'a\\b'] as $bad) {
    if (birkly_validate_content_entry_id($bad)) {
        sedi_fail('validator must reject ' . $bad);
    }
}
sedi_ok('validator still rejects traversal and leading-dot ids');

$sandbox = sys_get_temp_dir() . '/birkly-sedi-' . getmypid();
@mkdir($sandbox . '/settings', 0775, true);
file_put_contents($sandbox . '/settings/storage.json', json_encode(['driver' => 'flatfile']));
file_put_contents($sandbox . '/settings/plugins.json', '{}');

$parent = 'sed_parent';
$parentId = 'sedparent00000000001';
$messages = 'sed_messages';
@mkdir($sandbox . "/content/collections/{$parent}/entries", 0775, true);
file_put_contents($sandbox . "/content/collections/{$parent}/collection.json", json_encode([
    'slug' => $parent,
    'sub_collections' => [[
        'slug' => $messages,
        'fields' => [
            ['name' => 'title', 'type' => 'text', 'required' => true],
        ],
    ]],
], JSON_PRETTY_PRINT));
file_put_contents($sandbox . "/content/collections/{$parent}/entries/{$parentId}.json", json_encode([
    'id' => $parentId,
    'title' => 'Parent',
    'status' => 'published',
]));

$subPath = $sandbox . "/content/collections/{$parent}/entries/{$parentId}/sub_entries/{$messages}";
@mkdir($subPath, 0775, true);
file_put_contents($subPath . '/' . $dotted . '.json', json_encode([
    'id' => $dotted,
    'title' => 'Dotted id row',
    'status' => 'published',
    'parent_collection' => $parent,
    'parent_entry_id' => $parentId,
    'sub_collection' => $messages,
]));

$GLOBALS['__birkly_project_root'] = $sandbox;
putenv('BIRKLY_DATA=' . $sandbox);

require_once $root . '/core/storage/StorageFactory.php';
StorageFactory::reset();
get_storage($sandbox . '/content');
require_once $root . '/core/sub_entries.php';

$read = getSubEntry($parent, $parentId, $messages, $dotted);
if (!is_array($read) || ($read['title'] ?? '') !== 'Dotted id row') {
    sedi_fail('getSubEntry must load dotted id sub-entry');
} else {
    sedi_ok('getSubEntry works for dotted id');
}

$updated = updateSubEntry($parent, $parentId, $messages, $dotted, ['title' => 'Dotted updated']);
if (!is_array($updated) || ($updated['title'] ?? '') !== 'Dotted updated') {
    sedi_fail('updateSubEntry must update dotted id sub-entry');
} else {
    sedi_ok('updateSubEntry works for dotted id');
}

$deleted = deleteSubEntry($parent, $parentId, $messages, $dotted);
if (!$deleted || is_file($subPath . '/' . $dotted . '.json')) {
    sedi_fail('deleteSubEntry must delete dotted id sub-entry');
} else {
    sedi_ok('deleteSubEntry works for dotted id');
}

if ($failures > 0) {
    fwrite(STDERR, "\n{$failures} failure(s)\n");
    exit(1);
}

echo "\nAll sub_entry_dotted_id_test checks passed.\n";
exit(0);