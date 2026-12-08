<?php
/**
 * PrivateFile write guard — all entry write paths that hit birkly_entry_write_record or the guard directly.
 */
declare(strict_types=1);

$root = dirname(__DIR__);
$errors = [];

function pfw_fail(string $msg): void
{
    global $errors;
    $errors[] = $msg;
}

function pfw_assert(bool $ok, string $msg): void
{
    if (!$ok) {
        pfw_fail($msg);
    }
}

$sandbox = sys_get_temp_dir() . '/birkly-pf-guard-' . getmypid();
@mkdir($sandbox . '/content/collections/demo/entries', 0775, true);
@mkdir($sandbox . '/settings', 0775, true);
file_put_contents($sandbox . '/settings/plugins.json', '{}');

$GLOBALS['__birkly_project_root'] = $sandbox;
$GLOBALS['__birkly_data_root'] = null;
putenv('BIRKLY_DATA');

require_once $root . '/core/private_file_storage.php';
require_once $root . '/core/entry_storage.php';
require_once $root . '/core/private_file_entry_guard.php';

birkly_private_files_ensure_storage();

$publicFile = birkly_private_file_generate_id();
$secretFile = birkly_private_file_generate_id();
file_put_contents(birkly_private_file_blob_path($publicFile), 'public');
file_put_contents(birkly_private_file_blob_path($secretFile), 'secret');
$meta = [
    $publicFile => ['original_name' => 'public.txt', 'size' => 6, 'uploaded_at' => date('c')],
    $secretFile => ['original_name' => 'secret.txt', 'size' => 6, 'uploaded_at' => date('c')],
];
birkly_private_file_save_metadata($meta);

$collectionMeta = [
    'slug' => 'demo',
    'id' => 'demo',
    'allow_public_read' => true,
];
$schema = [
    'fields' => [
        ['name' => 'title', 'type' => 'text', 'label' => 'Title'],
        ['name' => 'attachment', 'type' => 'privatefile', 'label' => 'File'],
    ],
];
file_put_contents($sandbox . '/content/collections/demo/collection.json', json_encode($collectionMeta));
file_put_contents($sandbox . '/content/collections/demo/schema.json', json_encode($schema));

$entryId = str_repeat('a', 32);
$baseEntry = [
    'id' => $entryId,
    'slug' => 'public-post',
    'title' => 'Public',
    'status' => 'published',
    'visibility' => 'public',
    'attachment' => $publicFile,
];
file_put_contents($sandbox . '/content/collections/demo/entries/' . $entryId . '.json', json_encode($baseEntry));

$editor = ['role' => 'editor', 'email' => 'editor@test'];

// bulk_field_edit / save / duplicate / restore_version / find_replace / automation / AI / MCP → birkly_entry_write_record
$mutated = $baseEntry;
$mutated['attachment'] = $secretFile;
birkly_private_file_entry_enforce_write_guard('demo', $entryId, $mutated, $editor);
pfw_assert(($mutated['attachment'] ?? '') === $publicFile, 'birkly_entry_write_record path reverts privatefile change');

// create_entry / public form → create guard
$newEntry = ['id' => str_repeat('b', 32), 'attachment' => $secretFile, 'title' => 'New'];
birkly_private_file_entry_enforce_create_guard('demo', $newEntry, $editor);
pfw_assert(($newEntry['attachment'] ?? '') === '', 'create guard strips privatefile');

// Admin with manage_private_files may change
$admin = ['role' => 'admin', 'email' => 'admin@test'];
$adminEntry = $baseEntry;
$adminEntry['attachment'] = $secretFile;
birkly_private_file_entry_enforce_write_guard('demo', $entryId, $adminEntry, $admin);
pfw_assert(($adminEntry['attachment'] ?? '') === $secretFile, 'admin may change privatefile');

// Persist via write_record (covers duplicate, restore_version, find_replace, automation, AI/MCP)
$viaRecord = $baseEntry;
$viaRecord['attachment'] = $secretFile;
$_SESSION['user'] = $editor;
birkly_entry_write_record('demo', $entryId, $viaRecord);
$reloaded = birkly_entry_read_record('demo', $entryId);
pfw_assert(($reloaded['attachment'] ?? '') === $publicFile, 'write_record enforces guard for editor session');

// find_replace: guard revert must not bump version or count as updated.
require_once $root . '/core/entries_find_replace.php';
$_SESSION['user'] = $editor;
$versionBefore = (int) ($baseEntry['version'] ?? 1);
file_put_contents(
    $sandbox . '/content/collections/demo/entries/' . $entryId . '.json',
    json_encode(array_merge($baseEntry, ['version' => $versionBefore]))
);
$fr = birkly_entries_find_replace_collection('demo', $publicFile, $secretFile, false, [$entryId], [
    'updated_by' => 'editor@test',
]);
$reloadedFr = json_decode(
    (string) file_get_contents($sandbox . '/content/collections/demo/entries/' . $entryId . '.json'),
    true
);
pfw_assert(($fr['updated'] ?? -1) === 0, 'find_replace updated count zero when guard reverts');
pfw_assert((int) ($reloadedFr['version'] ?? 0) === $versionBefore, 'find_replace skips version bump when guard reverts');
pfw_assert(($reloadedFr['attachment'] ?? '') === $publicFile, 'find_replace keeps attachment when guard reverts');

// bulk_field_edit path: same guard-before-bookkeeping behaviour.
$_SESSION['user'] = $editor;
$beforeBulk = birkly_entry_read_record('demo', $entryId);
$bulkRow = $beforeBulk;
$bulkRow['attachment'] = $secretFile;
birkly_private_file_entry_enforce_write_guard('demo', $entryId, $bulkRow, $editor);
$bulkSkipped = $bulkRow == $beforeBulk;
pfw_assert($bulkSkipped, 'bulk_field_edit would skip when guard reverts');
if (!$bulkSkipped) {
    birkly_entry_write_record('demo', $entryId, $bulkRow);
}
$afterBulk = birkly_entry_read_record('demo', $entryId);
pfw_assert(($afterBulk['attachment'] ?? '') === $publicFile, 'bulk edit does not change attachment for editor');
pfw_assert((int) ($afterBulk['version'] ?? 0) === $versionBefore, 'bulk edit does not bump version when guard reverts');

unset($GLOBALS['__birkly_project_root'], $_SESSION['user']);

echo count($errors) === 0 ? "private_file_entry_write_guard_test: PASS\n" : "private_file_entry_write_guard_test: FAIL\n";
if ($errors !== []) {
    fwrite(STDERR, implode("\n", $errors) . "\n");
    exit(1);
}