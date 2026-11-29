<?php
/**
 * Collection find/replace dry-run and apply.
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
file_put_contents($content . '/collections/demo/entries/e1.json', json_encode([
    'id' => 'e1',
    'title' => 'Hello old world',
    'fields' => ['body' => ['en' => 'old text', 'de' => 'alte old welt']],
], JSON_PRETTY_PRINT));

$dry = birkly_entries_find_replace_collection('demo', 'old', 'NEW', true);
if (($dry['matches'] ?? 0) !== 1) {
    fwrite(STDERR, "FAIL: dry run match count: " . json_encode($dry) . "\n");
    exit(1);
}

$apply = birkly_entries_find_replace_collection('demo', 'old', 'NEW', false);
if (($apply['updated'] ?? 0) !== 1) {
    fwrite(STDERR, "FAIL: apply updated count\n");
    exit(1);
}

unset($GLOBALS['__birkly_project_root']);

fwrite(STDOUT, "entries find_replace: PASS\n");