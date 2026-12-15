<?php
/**
 * C1-1b core sub-entry save: dry_run, origin stripping, actor/options (no $_SESSION in core).
 */
declare(strict_types=1);

$root = dirname(__DIR__);
$failures = 0;

function sesc_fail(string $msg): void
{
    global $failures;
    $failures++;
    fwrite(STDERR, "FAIL: {$msg}\n");
}

function sesc_ok(string $msg): void
{
    echo "PASS: {$msg}\n";
}

$fixtureRoot = __DIR__ . '/fixtures/sub_entry_save_parity/collections';
$sandbox = sys_get_temp_dir() . '/birkly-sesc-' . getmypid();
@mkdir($sandbox . '/settings', 0775, true);
file_put_contents($sandbox . '/settings/storage.json', json_encode(['driver' => 'flatfile']));
file_put_contents($sandbox . '/settings/plugins.json', '{}');

$copyTree = static function (string $src, string $dest) use (&$copyTree): void {
    if (!is_dir($dest)) {
        mkdir($dest, 0775, true);
    }
    foreach (scandir($src) ?: [] as $item) {
        if ($item === '.' || $item === '..') {
            continue;
        }
        $from = $src . '/' . $item;
        $to = $dest . '/' . $item;
        is_dir($from) ? $copyTree($from, $to) : copy($from, $to);
    }
};
$copyTree($fixtureRoot, $sandbox . '/content/collections');

$parentCollectionPath = $sandbox . '/content/collections/esp_parent/collection.json';
$parentCollection = json_decode((string) file_get_contents($parentCollectionPath), true);
if (is_array($parentCollection['sub_collections'][0]['fields'] ?? null)) {
    $parentCollection['sub_collections'][0]['fields'][] = [
        'name' => 'origin',
        'type' => 'text',
        'label' => 'Origin',
    ];
    file_put_contents($parentCollectionPath, json_encode($parentCollection, JSON_PRETTY_PRINT));
}

$GLOBALS['__birkly_project_root'] = $sandbox;
putenv('BIRKLY_DATA=' . $sandbox);

require_once $root . '/core/storage/StorageFactory.php';
StorageFactory::reset();
get_storage($sandbox . '/content');

$GLOBALS['__sesc_enqueue_log'] = [];
if (!function_exists('enqueue_automation')) {
    function enqueue_automation(string $event, array $payload = []): void
    {
        $GLOBALS['__sesc_enqueue_log'][] = ['event' => $event, 'payload' => $payload];
    }
}

require_once $root . '/core/plugins.php';
require_once $root . '/core/sub_entries.php';
require_once $root . '/core/sub_entry_save.php';

$hookLog = [];
$register = static function (string $name) use (&$hookLog): void {
    register_hook($name, static function (...$args) use (&$hookLog, $name) {
        $hookLog[] = $name;
    }, 1);
};
$register('sub_entry_created');
$register('sub_entry_updated');

$parent = 'esp_parent';
$parentId = 'espparent000000000001';
$messages = 'esp_messages';
$actor = ['id' => 'core-sub-actor', 'role' => 'admin', 'email' => 'subcore@test'];

$coreSrc = (string) file_get_contents($root . '/core/sub_entry_save.php');
if (str_contains($coreSrc, '$_SESSION')) {
    sesc_fail('core/sub_entry_save.php must not read $_SESSION');
} else {
    sesc_ok('core sub_entry_save avoids $_SESSION');
}

$_SESSION['user'] = ['id' => 'session-should-not-win', 'email' => 'session@test'];

$beforeFiles = glob($sandbox . '/content/collections/esp_parent/entries/espparent000000000001/sub_entries/esp_messages/*.json') ?: [];
$hookLog = [];
$GLOBALS['__sesc_enqueue_log'] = [];

$dry = birkly_sub_entry_save(
    $parent,
    $parentId,
    $messages,
    [
        'title' => 'Dry sub',
        'status' => 'published',
        'origin' => 'Colombia',
        '_origin' => 'ignored',
    ],
    $actor,
    ['dry_run' => true, 'origin_channel' => 'test-channel']
);

$afterFiles = glob($sandbox . '/content/collections/esp_parent/entries/espparent000000000001/sub_entries/esp_messages/*.json') ?: [];
$preview = $dry['entry_preview'] ?? [];
if ($hookLog !== []) {
    sesc_fail('dry_run must not fire sub_entry hooks (got: ' . implode(', ', $hookLog) . ')');
} elseif ($GLOBALS['__sesc_enqueue_log'] !== []) {
    sesc_fail('dry_run must not enqueue automation');
} elseif (count($afterFiles) !== count($beforeFiles)) {
    sesc_fail('dry_run must not write sub-entry files');
} elseif (empty($dry['valid']) || isset($preview['_origin']) || (($preview['origin'] ?? '') !== 'Colombia')) {
    sesc_fail('dry_run preview invalid, _origin not stripped, or origin field missing');
} else {
    sesc_ok('dry_run validates without writes, hooks, or enqueue');
}

$hookLog = [];
$GLOBALS['__sesc_enqueue_log'] = [];
$create = birkly_sub_entry_save(
    $parent,
    $parentId,
    $messages,
    [
        'id' => 'sesc_explicit_id_00001',
        'title' => 'Live sub',
        'status' => 'published',
        'origin' => 'Kenya',
        '_origin' => 'drop-me',
    ],
    $actor,
    ['origin_channel' => 'explicit-origin']
);

$storedPath = $sandbox . '/content/collections/esp_parent/entries/espparent000000000001/sub_entries/esp_messages/sesc_explicit_id_00001.json';
if (!is_file($storedPath)) {
    sesc_fail('live create should write sub-entry file');
} else {
    $stored = json_decode((string) file_get_contents($storedPath), true);
    if (isset($stored['_origin'])) {
        sesc_fail('_origin must not be stored');
    } elseif (($stored['origin'] ?? '') !== 'Kenya') {
        sesc_fail('schema origin field must be stored on live save');
    } else {
        sesc_ok('origin field stored; _origin stripped on live save');
    }
}

if ($hookLog !== ['sub_entry_created']) {
    sesc_fail('live create should fire sub_entry_created once');
} elseif (($GLOBALS['__sesc_enqueue_log'][0]['payload']['origin_channel'] ?? '') !== 'explicit-origin') {
    sesc_fail('origin_channel must come from options, not session');
} else {
    sesc_ok('origin_channel taken from options');
}

if ($failures > 0) {
    fwrite(STDERR, "\n{$failures} failure(s)\n");
    exit(1);
}

echo "\nAll sub_entry_save_core_test checks passed.\n";
exit(0);