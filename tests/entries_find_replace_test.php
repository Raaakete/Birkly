<?php
/**
 * Collection find/replace dry-run and apply (storage layer, schema fields only).
 * Run: php tests/entries_find_replace_test.php
 */

declare(strict_types=1);

$root = dirname(__DIR__);
require_once $root . '/core/entries_find_replace.php';

$changed = false;
$next = birkly_entries_find_replace_in_value(
    ['title' => 'old title', 'fields' => ['body' => ['en' => 'old en', 'de' => 'alte old']]],
    'old',
    'NEW',
    $changed
);
if (!$changed || ($next['fields']['body']['de'] ?? '') !== 'alte NEW') {
    fwrite(STDERR, "FAIL: in-value multilanguage replace\n");
    exit(1);
}
fwrite(STDOUT, "in-value multilanguage replace: PASS\n");

$tmpRoot = sys_get_temp_dir() . '/birkly_fr_' . bin2hex(random_bytes(4));
$content = $tmpRoot . '/content';
@mkdir($content . '/collections/demo/entries', 0755, true);
@mkdir($tmpRoot . '/settings', 0755, true);
file_put_contents($tmpRoot . '/settings/storage.json', json_encode([
    'driver' => 'flatfile',
    'base_path' => $content,
], JSON_THROW_ON_ERROR));
$GLOBALS['__birkly_project_root'] = $tmpRoot;
unset($GLOBALS['__birkly_data_root']);
putenv('BIRKLY_DATA');
require_once $root . '/core/storage/StorageFactory.php';
$ref = new ReflectionClass('StorageFactory');
$prop = $ref->getProperty('storageConfig');
$prop->setAccessible(true);
$prop->setValue(null, null);

file_put_contents($content . '/collections/demo/collection.json', json_encode(['slug' => 'demo'], JSON_PRETTY_PRINT));
file_put_contents($content . '/collections/demo/schema.json', json_encode([
    'fields' => [
        ['name' => 'body', 'type' => 'text'],
    ],
], JSON_PRETTY_PRINT));
file_put_contents($content . '/collections/demo/entries/e1.json', json_encode([
    'id' => 'e1',
    'title' => 'Hello old world',
    'status' => 'published',
    'version' => 1,
    'fields' => ['body' => ['en' => 'old text', 'de' => 'alte old welt']],
], JSON_PRETTY_PRINT));

$dry = birkly_entries_find_replace_collection('demo', 'old', 'NEW', true);
if (($dry['matches'] ?? 0) !== 1) {
    fwrite(STDERR, "FAIL: dry run match count: " . json_encode($dry) . "\n");
    exit(1);
}

// System field "status" must not change when the needle appears only as a content word.
file_put_contents($content . '/collections/demo/entries/e2.json', json_encode([
    'id' => 'e2',
    'title' => 'published headline',
    'status' => 'published',
    'version' => 1,
    'fields' => ['body' => 'notes about published'],
], JSON_PRETTY_PRINT));

$statusDry = birkly_entries_find_replace_collection('demo', 'published', 'live', true);
if (($statusDry['matches'] ?? 0) < 1) {
    fwrite(STDERR, "FAIL: expected content matches for published\n");
    exit(1);
}
birkly_entries_find_replace_collection('demo', 'published', 'live', false, null, [
    'updated_by' => 'test-user',
    'version_author' => 'test@test.local',
]);
$afterE2 = json_decode((string) file_get_contents($content . '/collections/demo/entries/e2.json'), true);
if (($afterE2['status'] ?? '') !== 'published') {
    fwrite(STDERR, "FAIL: status field was modified: " . json_encode($afterE2['status'] ?? null) . "\n");
    exit(1);
}
if (!str_contains((string) ($afterE2['title'] ?? ''), 'live')) {
    fwrite(STDERR, "FAIL: title was not updated\n");
    exit(1);
}
fwrite(STDOUT, "system fields unchanged: PASS\n");

$apply = birkly_entries_find_replace_collection('demo', 'old', 'NEW', false, ['e1'], [
    'updated_by' => 'test-user',
    'version_author' => 'test@test.local',
]);
if (($apply['updated'] ?? 0) !== 1) {
    fwrite(STDERR, "FAIL: apply updated count\n");
    exit(1);
}

require_once $root . '/core/entry_storage.php';
$versions = birkly_entry_list_version_numbers('demo', 'e1');
if ($versions === [] || !in_array(1, $versions, true)) {
    fwrite(STDERR, "FAIL: version snapshot not written: " . json_encode($versions) . "\n");
    exit(1);
}
$v1 = birkly_entry_read_version('demo', 'e1', 1);
if (!is_array($v1) || !str_contains((string) ($v1['title'] ?? ''), 'old')) {
    fwrite(STDERR, "FAIL: version 1 does not hold pre-replace content\n");
    exit(1);
}
fwrite(STDOUT, "version history: PASS\n");

unset($GLOBALS['__birkly_project_root']);

fwrite(STDOUT, "entries find_replace: PASS\n");