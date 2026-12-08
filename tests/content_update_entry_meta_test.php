<?php
/**
 * content.php update_entry must replace the stored record with cleanData only,
 * so omitted meta keys (e.g. expires_at) are cleared like on main.
 */
declare(strict_types=1);

$root = dirname(__DIR__);
$errors = [];

function cuem_fail(string $msg): void
{
    global $errors;
    $errors[] = $msg;
}

function cuem_assert(bool $ok, string $msg): void
{
    if (!$ok) {
        cuem_fail($msg);
    }
}

$sandbox = sys_get_temp_dir() . '/birkly-content-update-' . getmypid();
@mkdir($sandbox . '/content/collections/posts/entries', 0775, true);
@mkdir($sandbox . '/settings', 0775, true);
file_put_contents($sandbox . '/settings/plugins.json', '{}');

$GLOBALS['__birkly_project_root'] = $sandbox;

require_once $root . '/core/entry_storage.php';

$entryId = str_repeat('a', 32);
$existing = [
    'id' => $entryId,
    'slug' => 'post',
    'title' => 'Post',
    'status' => 'published',
    'expires_at' => '2099-01-01T00:00:00+00:00',
    'meta' => ['legacy' => 'yes'],
    'body' => 'old',
];
file_put_contents(
    $sandbox . '/content/collections/posts/collection.json',
    json_encode(['slug' => 'posts', 'id' => 'posts', 'allow_public_read' => true])
);
file_put_contents(
    $sandbox . '/content/collections/posts/schema.json',
    json_encode(['fields' => [['name' => 'body', 'type' => 'text', 'label' => 'Body']]])
);
file_put_contents($sandbox . '/content/collections/posts/entries/' . $entryId . '.json', json_encode($existing));

// Mirror content.php update_entry output shape (schema fields only + conditional meta keys).
$cleanData = [
    'id' => $entryId,
    'slug' => 'post',
    'title' => 'Post',
    'status' => 'published',
    'body' => 'updated',
    'created_at' => '2020-01-01T00:00:00+00:00',
    'updated_at' => date('c'),
];

require_once $root . '/core/private_file_entry_guard.php';
birkly_private_file_entry_enforce_write_guard('posts', $entryId, $cleanData);
cuem_assert(birkly_entry_write_record('posts', $entryId, $cleanData), 'write ok');

$stored = birkly_entry_read_record('posts', $entryId);
cuem_assert(is_array($stored), 'reload entry');
cuem_assert(!array_key_exists('expires_at', $stored), 'expires_at cleared when omitted from update');
cuem_assert(!array_key_exists('meta', $stored), 'meta cleared when omitted from update');
cuem_assert(($stored['body'] ?? '') === 'updated', 'body updated');

unset($GLOBALS['__birkly_project_root']);

echo count($errors) === 0 ? "content_update_entry_meta_test: PASS\n" : "content_update_entry_meta_test: FAIL\n";
if ($errors !== []) {
    fwrite(STDERR, implode("\n", $errors) . "\n");
    exit(1);
}