<?php
/**
 * C1-1 core entry save options: suffix/error slug conflict, dry_run, origin stripping.
 */
declare(strict_types=1);

$root = dirname(__DIR__);
$failures = 0;

function esc_fail(string $msg): void
{
    global $failures;
    $failures++;
    fwrite(STDERR, "FAIL: {$msg}\n");
}

function esc_ok(string $msg): void
{
    echo "PASS: {$msg}\n";
}

$sandbox = sys_get_temp_dir() . '/birkly-esc-' . getmypid();
@mkdir($sandbox . '/content/collections/esp_slug/entries', 0775, true);
@mkdir($sandbox . '/settings', 0775, true);
file_put_contents($sandbox . '/settings/plugins.json', '{}');
file_put_contents($sandbox . '/content/collections/esp_slug/collection.json', json_encode([
    'slug' => 'esp_slug',
    'id' => 'esp_slug',
]));
file_put_contents($sandbox . '/content/collections/esp_slug/schema.json', json_encode([
    'fields' => [
        ['name' => 'title', 'type' => 'text', 'label' => 'Title', 'required' => true],
        ['name' => 'origin', 'type' => 'text', 'label' => 'Origin'],
    ],
]));

$GLOBALS['__birkly_project_root'] = $sandbox;
$GLOBALS['__birkly_plugin_state_settings_dir'] = $sandbox . '/settings';
putenv('BIRKLY_DATA=' . $sandbox);

require_once $root . '/core/plugins.php';
require_once $root . '/core/entry_save.php';

$actor = ['id' => 'core-test-admin', 'role' => 'admin', 'email' => 'core@test'];

$existingId = 'existingslugentry0000001';
file_put_contents(
    $sandbox . '/content/collections/esp_slug/entries/' . $existingId . '.json',
    json_encode([
        'id' => $existingId,
        'title' => 'First',
        'slug' => 'taken-slug',
        'status' => 'published',
        'version' => 1,
    ], JSON_PRETTY_PRINT)
);

$hookCount = 0;
register_hook('after_entry_save', static function () use (&$hookCount) {
    $hookCount++;
});

$beforeHookEvents = [];
add_filter('before_entry_create', static function ($value) use (&$beforeHookEvents) {
    $beforeHookEvents[] = 'before_entry_create_filter_strict';
    return $value;
}, 1);
register_hook('before_entry_create', static function () use (&$beforeHookEvents) {
    $beforeHookEvents[] = 'before_entry_create_action_strict';
}, 1);
add_filter('before_entry_save', static function ($value) use (&$beforeHookEvents) {
    $beforeHookEvents[] = 'before_entry_save_filter';
    return $value;
}, 1);

$beforeFiles = glob($sandbox . '/content/collections/esp_slug/entries/*.json') ?: [];

$suffixResult = birkly_entry_save(
    'esp_slug',
    ['title' => 'Second', 'slug' => 'taken-slug', 'status' => 'published'],
    $actor,
    ['on_slug_conflict' => 'suffix']
);
$suffixId = (string) ($suffixResult['data']['id'] ?? '');
$afterSuffix = glob($sandbox . '/content/collections/esp_slug/entries/*.json') ?: [];
if (($suffixResult['status'] ?? '') !== 'ok' || $suffixId === '') {
    esc_fail('suffix save returned ok with new id');
} else {
    $stored = json_decode((string) file_get_contents($sandbox . '/content/collections/esp_slug/entries/' . $suffixId . '.json'), true);
    if (($stored['slug'] ?? '') !== 'taken-slug-2') {
        esc_fail('suffix assigned taken-slug-2, got ' . ($stored['slug'] ?? ''));
    } elseif ($suffixId === $existingId) {
        esc_fail('suffix must not overwrite existing entry id');
    } else {
        esc_ok('suffix creates new entry with suffixed slug');
    }
}
if (count($afterSuffix) !== count($beforeFiles) + 1) {
    esc_fail('suffix should add exactly one entry file');
}

$errorResult = birkly_entry_save(
    'esp_slug',
    ['title' => 'Third', 'slug' => 'taken-slug', 'status' => 'published'],
    $actor,
    ['on_slug_conflict' => 'error']
);
if (($errorResult['status'] ?? '') !== 'error') {
    esc_fail('error mode should reject slug collision');
} else {
    esc_ok('error mode rejects slug collision');
}

$hookCount = 0;
$beforeHookEvents = [];
$dry = birkly_entry_save(
    'esp_slug',
    ['title' => 'Dry entry', 'slug' => 'dry-run-slug', 'status' => 'published'],
    $actor,
    ['dry_run' => true, 'on_slug_conflict' => 'suffix']
);
$dryFiles = glob($sandbox . '/content/collections/esp_slug/entries/*.json') ?: [];
if ($hookCount !== 0) {
    esc_fail('dry_run must not fire after_entry_save');
} elseif ($beforeHookEvents !== []) {
    esc_fail('dry_run must not fire before_entry_create/before_entry_save hooks (got: ' . implode(', ', $beforeHookEvents) . ')');
} elseif (count($dryFiles) !== count($afterSuffix)) {
    esc_fail('dry_run must not create entry files');
} elseif (empty($dry['valid']) || !isset($dry['entry_preview'])) {
    esc_fail('dry_run preview missing');
} else {
    esc_ok('dry_run validates without writes or hooks');
}

$beforeHookEvents = [];
$hookCount = 0;
$dryCreate = birkly_entry_save(
    'esp_slug',
    ['title' => 'Dry create', 'slug' => 'dry-create-only', 'status' => 'published'],
    $actor,
    ['dry_run' => true, 'on_slug_conflict' => 'suffix']
);
if ($beforeHookEvents !== [] || $hookCount !== 0) {
    esc_fail('dry_run create path must skip all before_* and after_* entry hooks');
} elseif (empty($dryCreate['valid'])) {
    esc_fail('dry_run create should return valid preview');
} else {
    esc_ok('dry_run create skips before_entry_create hooks');
}

$originField = birkly_entry_save(
    'esp_slug',
    [
        'title' => 'Origin field',
        'slug' => 'origin-field',
        'status' => 'published',
        'origin' => 'Ethiopia',
        '_origin' => 'ignored',
    ],
    $actor,
    ['dry_run' => true]
);
$preview = $originField['entry_preview'] ?? [];
if (isset($preview['_origin'])) {
    esc_fail('_origin must be stripped from saved data');
} elseif (($preview['origin'] ?? '') !== 'Ethiopia') {
    esc_fail('schema field origin must be preserved on save');
} else {
    esc_ok('origin field preserved; _origin stripped');
}

@mkdir($sandbox . '/content/collections/esp_noorigin/entries', 0775, true);
file_put_contents($sandbox . '/content/collections/esp_noorigin/collection.json', json_encode([
    'slug' => 'esp_noorigin',
    'id' => 'esp_noorigin',
]));
file_put_contents($sandbox . '/content/collections/esp_noorigin/schema.json', json_encode([
    'fields' => [['name' => 'title', 'type' => 'text', 'label' => 'Title', 'required' => true]],
]));
$stripForged = birkly_entry_save(
    'esp_noorigin',
    [
        'title' => 'No origin field',
        'slug' => 'no-origin-field',
        'status' => 'published',
        'origin' => ['type' => 'automation', 'run_id' => 'x'],
        '_origin' => ['type' => 'automation'],
    ],
    $actor,
    ['dry_run' => true, 'on_slug_conflict' => 'suffix']
);
$stripPreview = $stripForged['entry_preview'] ?? [];
if (isset($stripPreview['origin']) || isset($stripPreview['_origin'])) {
    esc_fail('client origin/_origin keys must be stripped when not schema fields');
} else {
    esc_ok('client origin/_origin stripped from payload');
}

if (!function_exists('birkly_entry_save_supports') || !birkly_entry_save_supports('automation_origin')) {
    esc_fail('birkly_entry_save_supports(automation_origin) missing');
} else {
    esc_ok('birkly_entry_save_supports(automation_origin)');
}

@mkdir($sandbox . '/content/collections/esp_i18n/entries', 0775, true);
file_put_contents($sandbox . '/content/collections/esp_i18n/collection.json', json_encode([
    'slug' => 'esp_i18n',
    'id' => 'esp_i18n',
    'multilanguage' => ['enabled' => true, 'languages' => ['en', 'de']],
]));
file_put_contents($sandbox . '/content/collections/esp_i18n/schema.json', json_encode([
    'fields' => [
        ['name' => 'title', 'type' => 'text', 'label' => 'Title', 'required' => true],
        ['name' => 'body', 'type' => 'textarea', 'label' => 'Body'],
    ],
]));

$updateStale = birkly_entry_save(
    'esp_slug',
    ['title' => 'Stale clock', 'updated_at' => '2020-01-01 00:00:00'],
    $actor,
    ['entry_id' => $existingId, 'on_slug_conflict' => 'update']
);
if (($updateStale['status'] ?? '') !== 'ok') {
    esc_fail('admin update with stale updated_at in payload should succeed');
} else {
    $storedStale = json_decode(
        (string) file_get_contents($sandbox . '/content/collections/esp_slug/entries/' . $existingId . '.json'),
        true
    );
    $updatedAt = (string) ($storedStale['updated_at'] ?? '');
    if (str_starts_with($updatedAt, '2020-01-01')) {
        esc_fail('admin update must ignore updated_at from payload (case A)');
    } else {
        esc_ok('admin update ignores stale updated_at in payload (case A)');
    }
}

$createBackdate = birkly_entry_save(
    'esp_slug',
    ['title' => 'Backdated', 'created_at' => '2001-01-01 00:00:00', 'slug' => 'backdated-create', 'status' => 'published'],
    $actor,
    ['on_slug_conflict' => 'suffix']
);
$backdateId = (string) ($createBackdate['data']['id'] ?? '');
if (($createBackdate['status'] ?? '') !== 'ok' || $backdateId === '') {
    esc_fail('admin create with stale created_at in payload should succeed');
} else {
    $storedBack = json_decode(
        (string) file_get_contents($sandbox . '/content/collections/esp_slug/entries/' . $backdateId . '.json'),
        true
    );
    $createdAt = (string) ($storedBack['created_at'] ?? '');
    if (str_starts_with($createdAt, '2001-01-01')) {
        esc_fail('admin create must ignore created_at from payload (case B)');
    } else {
        esc_ok('admin create ignores backdated created_at in payload (case B)');
    }
}

$protectedId = 'p1protege000000001';
file_put_contents(
    $sandbox . '/content/collections/esp_slug/entries/' . $protectedId . '.json',
    json_encode([
        'id' => $protectedId,
        'title' => 'Original protected',
        'slug' => 'protected-p1',
        'status' => 'published',
        'version' => 1,
    ], JSON_PRETTY_PRINT)
);
$sneakyCreate = birkly_entry_save(
    'esp_slug',
    ['id' => $protectedId, 'title' => 'Sneaky overwrite', 'slug' => 'sneaky-new', 'status' => 'published'],
    $actor,
    ['on_slug_conflict' => 'suffix']
);
$sneakyId = (string) ($sneakyCreate['data']['id'] ?? '');
$protectedAfter = json_decode(
    (string) file_get_contents($sandbox . '/content/collections/esp_slug/entries/' . $protectedId . '.json'),
    true
);
if (($sneakyCreate['status'] ?? '') !== 'ok' || $sneakyId === '') {
    esc_fail('create with id in payload and no entry_id option should still create');
} elseif ($sneakyId === $protectedId) {
    esc_fail('data id must not route update (case C)');
} elseif (($protectedAfter['title'] ?? '') !== 'Original protected') {
    esc_fail('existing entry must be untouched when id only appears in payload (case C)');
} else {
    esc_ok('data id does not route update; existing entry untouched (case C)');
}

$multilangPartial = birkly_entry_save(
    'esp_i18n',
    [
        'en' => ['title' => 'English only'],
        'status' => 'unpublished',
        'slug' => 'en-only-block',
    ],
    $actor,
    ['on_slug_conflict' => 'suffix']
);
if (($multilangPartial['status'] ?? '') === 'ok') {
    esc_fail('multilang create with only en block must fail for admin (case E)');
} else {
    $fieldErrors = $multilangPartial['field_errors'] ?? [];
    $deTitleError = false;
    if (is_array($fieldErrors)) {
        foreach ($fieldErrors as $err) {
            $msg = is_array($err) ? (string) ($err['message'] ?? $err['title'] ?? '') : (string) $err;
            if (stripos($msg, 'de') !== false && stripos($msg, 'title') !== false) {
                $deTitleError = true;
                break;
            }
        }
        if (!$deTitleError && isset($fieldErrors['de.title'])) {
            $deTitleError = true;
        }
    }
    if (!$deTitleError && stripos((string) ($multilangPartial['message'] ?? ''), 'de') === false) {
        esc_fail('multilang partial create should mention missing de title (case E)');
    } else {
        esc_ok('admin multilang create validates all languages (case E)');
    }
}

if ($failures > 0) {
    fwrite(STDERR, "\n{$failures} failure(s)\n");
    exit(1);
}

echo "\nAll entry_save_core_test checks passed.\n";
exit(0);