<?php
/**
 * Golden parity tests for sub-entry write paths (create/update/delete, public submit, invalid paths).
 *
 * Run: php tests/sub_entry_save_parity_test.php
 * Refresh goldens: UPDATE_GOLDENS=1 php tests/sub_entry_save_parity_test.php
 */
declare(strict_types=1);

const SESP_ROOT = __DIR__ . '/..';
const SESP_FIXTURE = __DIR__ . '/fixtures/sub_entry_save_parity';
const SESP_GOLDEN_DIR = SESP_FIXTURE . '/golden';

$sespFailures = 0;
$sespUpdateGoldens = getenv('UPDATE_GOLDENS') === '1';

function sesp_fail(string $msg): void
{
    global $sespFailures;
    $sespFailures++;
    fwrite(STDERR, "FAIL: {$msg}\n");
}

function sesp_pass(string $msg): void
{
    echo "PASS: {$msg}\n";
}

function sesp_normalize_value(mixed $value, int $depth = 0): mixed
{
    if ($depth > 24) {
        return '<max_depth>';
    }
    if (is_array($value)) {
        $out = [];
        foreach ($value as $k => $v) {
            $key = is_int($k) ? $k : (string) $k;
            if (in_array($key, ['created_at', 'updated_at'], true)) {
                $out[$key] = '<timestamp>';
                continue;
            }
            if (($key === 'id' || $key === 'entry_id' || $key === 'parent_entry_id') && is_string($v) && preg_match('/^(sub_|sesp|esp)[a-z0-9_]+$/i', $v)) {
                $out[$key] = '<sub_entry_id>';
                continue;
            }
            $out[$key] = sesp_normalize_value($v, $depth + 1);
        }

        return $out;
    }

    return $value;
}

function sesp_normalize_snapshot(array $snap): array
{
    return sesp_normalize_value($snap);
}

function sesp_rrmdir(string $dir): void
{
    if (!is_dir($dir)) {
        return;
    }
    foreach (scandir($dir) ?: [] as $item) {
        if ($item === '.' || $item === '..') {
            continue;
        }
        $path = $dir . '/' . $item;
        is_dir($path) ? sesp_rrmdir($path) : @unlink($path);
    }
    @rmdir($dir);
}

function sesp_copy_tree(string $src, string $dest): void
{
    if (!is_dir($dest)) {
        mkdir($dest, 0775, true);
    }
    $iterator = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($src, FilesystemIterator::SKIP_DOTS),
        RecursiveIteratorIterator::SELF_FIRST
    );
    foreach ($iterator as $item) {
        $target = $dest . DIRECTORY_SEPARATOR . $iterator->getSubPathName();
        if ($item->isDir()) {
            if (!is_dir($target)) {
                mkdir($target, 0775, true);
            }
        } else {
            $parent = dirname($target);
            if (!is_dir($parent)) {
                mkdir($parent, 0775, true);
            }
            copy($item->getPathname(), $target);
        }
    }
}

function sesp_install_fixtures(string $sandbox): void
{
    sesp_copy_tree(SESP_FIXTURE . '/collections', $sandbox . '/content/collections');
}

function sesp_prepare_sandbox(): string
{
    static $sandbox = null;
    if ($sandbox !== null && is_dir($sandbox)) {
        return $sandbox;
    }

    $sandbox = sys_get_temp_dir() . '/birkly-sesp-' . getmypid();
    sesp_rrmdir($sandbox);
    mkdir($sandbox . '/settings', 0775, true);
    file_put_contents($sandbox . '/settings/storage.json', json_encode(['driver' => 'flatfile']));
    file_put_contents($sandbox . '/settings/plugins.json', '{}');
    sesp_install_fixtures($sandbox);

    $GLOBALS['__birkly_project_root'] = $sandbox;
    putenv('BIRKLY_DATA=' . $sandbox);

    require_once SESP_ROOT . '/core/storage/StorageFactory.php';
    StorageFactory::reset();
    get_storage($sandbox . '/content');

    return $sandbox;
}

function sesp_reset_observability(): void
{
    $GLOBALS['__sesp_hook_log'] = [];
    $GLOBALS['__sesp_enqueue_log'] = [];
    $GLOBALS['birkly_hooks'] = [];
}

function sesp_register_observability(): void
{
    require_once SESP_ROOT . '/core/plugins.php';
    $logHook = static function (string $name) {
        return static function (...$args) use ($name) {
            $GLOBALS['__sesp_hook_log'][] = ['name' => $name, 'args' => $args];
        };
    };
    register_hook('sub_entry_created', $logHook('sub_entry_created'), 1);
    register_hook('sub_entry_updated', $logHook('sub_entry_updated'), 1);
    register_hook('sub_entry_deleted', $logHook('sub_entry_deleted'), 1);
}

function sesp_sub_entry_rel_path(
    string $parentCollection,
    string $parentEntryId,
    string $subCollection,
    string $subEntryId,
    ?string $parentSubCollection = null,
    ?string $parentSubEntryId = null
): string {
    if ($parentSubCollection !== null && $parentSubEntryId !== null) {
        return "collections/{$parentCollection}/entries/{$parentEntryId}/sub_entries/{$parentSubCollection}/{$parentSubEntryId}/sub_entries/{$subCollection}/{$subEntryId}.json";
    }

    return "collections/{$parentCollection}/entries/{$parentEntryId}/sub_entries/{$subCollection}/{$subEntryId}.json";
}

function sesp_read_stored_sub_entry(
    string $parentCollection,
    string $parentEntryId,
    string $subCollection,
    string $subEntryId,
    ?string $parentSubCollection = null,
    ?string $parentSubEntryId = null
): ?array {
    $storage = get_storage();
    $path = sesp_sub_entry_rel_path(
        $parentCollection,
        $parentEntryId,
        $subCollection,
        $subEntryId,
        $parentSubCollection,
        $parentSubEntryId
    );
    $data = $storage->read($path);

    return is_array($data) ? $data : null;
}

function sesp_compare_golden(string $name, array $actual): void
{
    global $sespUpdateGoldens;
    $path = SESP_GOLDEN_DIR . '/' . $name . '.json';
    $normalized = sesp_normalize_snapshot($actual);
    $encoded = json_encode($normalized, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE) . "\n";

    if ($sespUpdateGoldens) {
        if (!is_dir(SESP_GOLDEN_DIR)) {
            mkdir(SESP_GOLDEN_DIR, 0775, true);
        }
        file_put_contents($path, $encoded);
        sesp_pass("updated golden {$name}");

        return;
    }

    if (!is_file($path)) {
        sesp_fail("missing golden {$name}");

        return;
    }
    $expected = json_decode((string) file_get_contents($path), true);
    if (!is_array($expected)) {
        sesp_fail("invalid golden {$name}");

        return;
    }
    if ($expected === $normalized) {
        sesp_pass($name);

        return;
    }
    $diffPath = sys_get_temp_dir() . '/sesp-diff-' . $name . '.json';
    file_put_contents($diffPath, $encoded);
    sesp_fail("{$name} mismatch (wrote {$diffPath})");
}

function sesp_snap_write(string $subEntryId, ?array $stored, array $extra = []): array
{
    return array_merge([
        'sub_entry_id' => $subEntryId,
        'stored' => $stored,
        'hooks' => $GLOBALS['__sesp_hook_log'] ?? [],
        'enqueue' => $GLOBALS['__sesp_enqueue_log'] ?? [],
    ], $extra);
}

if (!function_exists('enqueue_automation')) {
    function enqueue_automation($event, $payload = []): void
    {
        if (!isset($GLOBALS['__sesp_enqueue_log']) || !is_array($GLOBALS['__sesp_enqueue_log'])) {
            $GLOBALS['__sesp_enqueue_log'] = [];
        }
        $GLOBALS['__sesp_enqueue_log'][] = [
            'event' => (string) $event,
            'payload' => $payload,
        ];
    }
}

function birkly_automation_origin_channel_for_request(): string
{
    return (string) ($GLOBALS['__sesp_origin_channel'] ?? 'cli');
}

function sesp_set_origin_channel(string $channel): void
{
    $GLOBALS['__sesp_origin_channel'] = $channel;
}

require_once SESP_ROOT . '/core/sub_entries.php';
require_once SESP_ROOT . '/core/entry_ownership.php';

$sandbox = sesp_prepare_sandbox();
$parent = 'esp_parent';
$parentId = 'espparent000000000001';
$messages = 'esp_messages';

// 1) create first-level
sesp_reset_observability();
sesp_register_observability();
sesp_set_origin_channel('cli');
$_SESSION = [];
$createId = 'sespsub00000000000001';
$created = createSubEntry($parent, $parentId, $messages, [
    'id' => $createId,
    'title' => 'Hello sub',
    'body' => 'Body',
    'status' => 'draft',
]);
sesp_compare_golden('create_first_level', sesp_snap_write(
    $createId,
    is_array($created) ? sesp_read_stored_sub_entry($parent, $parentId, $messages, $createId) : null,
    ['result' => $created !== false]
));

// 2) update first-level
sesp_reset_observability();
sesp_register_observability();
sesp_set_origin_channel('admin');
$_SESSION = ['user' => ['id' => 'esp-admin', 'role' => 'admin', 'email' => 'admin@test']];
$updated = updateSubEntry($parent, $parentId, $messages, $createId, [
    'title' => 'Hello sub updated',
    'body' => 'Body v2',
]);
sesp_compare_golden('update_first_level', sesp_snap_write(
    $createId,
    is_array($updated) ? sesp_read_stored_sub_entry($parent, $parentId, $messages, $createId) : null,
    ['result' => $updated !== false]
));

// 3) status change → status_changed enqueue
sesp_reset_observability();
sesp_register_observability();
sesp_set_origin_channel('admin');
$_SESSION = ['user' => ['id' => 'esp-admin', 'role' => 'admin', 'email' => 'admin@test']];
$statusUpdated = updateSubEntry($parent, $parentId, $messages, $createId, [
    'status' => 'published',
]);
sesp_compare_golden('update_status_changed_enqueue', sesp_snap_write(
    $createId,
    is_array($statusUpdated) ? sesp_read_stored_sub_entry($parent, $parentId, $messages, $createId) : null,
    ['result' => $statusUpdated !== false]
));

// 4) nested create
$threadId = 'sespthread000000000001';
$storage = get_storage();
$storage->write(
    "collections/{$parent}/entries/{$parentId}/sub_entries/esp_threads/{$threadId}.json",
    [
        'id' => $threadId,
        'title' => 'Thread',
        'status' => 'published',
        'parent_collection' => $parent,
        'parent_entry_id' => $parentId,
        'sub_collection' => 'esp_threads',
    ]
);
sesp_reset_observability();
sesp_register_observability();
sesp_set_origin_channel('cli');
$_SESSION = [];
$nestedId = 'sespreply000000000001';
$nested = createSubEntry($parent, $parentId, 'esp_replies', [
    'id' => $nestedId,
    'parent_sub_collection' => 'esp_threads',
    'parent_sub_entry_id' => $threadId,
    'body' => 'Nested reply',
    'status' => 'published',
]);
sesp_compare_golden('create_nested', sesp_snap_write(
    $nestedId,
    is_array($nested) ? sesp_read_stored_sub_entry($parent, $parentId, 'esp_replies', $nestedId, 'esp_threads', $threadId) : null,
    ['result' => $nested !== false]
));

// 5) invalid path segments
$invalid = null;
try {
    createSubEntry('..', $parentId, $messages, ['title' => 'Bad']);
} catch (InvalidArgumentException $e) {
    $invalid = $e->getMessage();
}
sesp_compare_golden('invalid_path_segments', [
    'exception' => $invalid,
    'hooks' => $GLOBALS['__sesp_hook_log'] ?? [],
    'enqueue' => $GLOBALS['__sesp_enqueue_log'] ?? [],
]);

// 6) public_sub_entry visitor create (same write path after public sanitization/stamp)
sesp_reset_observability();
sesp_register_observability();
sesp_set_origin_channel('visitor');
$_SESSION = [];
$publicId = 'sesppublic000000000001';
$subSchema = ['fields' => [
    ['name' => 'title', 'type' => 'text', 'required' => true],
    ['name' => 'body', 'type' => 'textarea'],
    ['name' => 'owner', 'type' => 'user', 'ownership' => true],
]];
$publicData = ['id' => $publicId, 'title' => 'Visitor note', 'body' => 'From portal'];
$publicData = birkly_stamp_entry_owner($publicData, $subSchema, null, false);
$publicData['status'] = 'draft';
$publicCreated = createSubEntry($parent, $parentId, $messages, $publicData);
sesp_compare_golden('public_sub_entry_create_visitor', sesp_snap_write(
    $publicId,
    is_array($publicCreated) ? sesp_read_stored_sub_entry($parent, $parentId, $messages, $publicId) : null,
    ['result' => $publicCreated !== false]
));

// 7) public_sub_entry owner-checked delete path (ownership verified before deleteSubEntry in API)
$ownerId = 'esp-site-owner-99';
$_SESSION = ['user' => ['id' => $ownerId, 'role' => 'viewer', 'email' => 'owner@test']];
$ownedSubId = 'sespowned000000000001';
createSubEntry($parent, $parentId, $messages, [
    'id' => $ownedSubId,
    'title' => 'Owned',
    'body' => 'Mine',
    'owner' => $ownerId,
    'status' => 'published',
]);
sesp_reset_observability();
sesp_register_observability();
sesp_set_origin_channel('visitor');
$_SESSION = ['user' => ['id' => $ownerId, 'role' => 'viewer', 'email' => 'owner@test']];
$existingOwned = getSubEntry($parent, $parentId, $messages, $ownedSubId);
$ownerOnRecord = birkly_get_entry_owner_id($existingOwned, $subSchema);
$deleteAllowed = $ownerOnRecord === $ownerId;
$deleted = $deleteAllowed ? deleteSubEntry($parent, $parentId, $messages, $ownedSubId) : false;
sesp_compare_golden('public_sub_entry_delete_owner', [
    'delete_allowed' => $deleteAllowed,
    'delete_result' => $deleted,
    'stored_after' => sesp_read_stored_sub_entry($parent, $parentId, $messages, $ownedSubId),
    'hooks' => $GLOBALS['__sesp_hook_log'] ?? [],
    'enqueue' => $GLOBALS['__sesp_enqueue_log'] ?? [],
]);

// 8) Owner update path (logged-in member; public_sub_entry.php has no update — portal uses updateSubEntry)
sesp_reset_observability();
sesp_register_observability();
sesp_set_origin_channel('visitor');
$_SESSION = ['user' => ['id' => $ownerId, 'role' => 'viewer', 'email' => 'owner@test']];
$ownerEditId = 'sespowneredit000000001';
createSubEntry($parent, $parentId, $messages, [
    'id' => $ownerEditId,
    'title' => 'Editable',
    'owner' => $ownerId,
    'status' => 'draft',
]);
$ownerUpdated = updateSubEntry($parent, $parentId, $messages, $ownerEditId, [
    'title' => 'Edited by owner',
]);
sesp_compare_golden('public_owner_update_sub_entry', sesp_snap_write(
    $ownerEditId,
    is_array($ownerUpdated) ? sesp_read_stored_sub_entry($parent, $parentId, $messages, $ownerEditId) : null,
    ['result' => $ownerUpdated !== false]
));

if ($sespFailures > 0) {
    fwrite(STDERR, "\n{$sespFailures} sub_entry_save_parity failure(s)\n");
    exit(1);
}

echo "\nAll sub_entry_save_parity_test scenarios passed.\n";
exit(0);