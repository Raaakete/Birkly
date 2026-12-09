<?php

declare(strict_types=1);

$root = dirname(__DIR__);
require_once $root . '/core/private_file_storage.php';
require_once $root . '/core/private_file_commerce.php';
require_once $root . '/core/plugins/permissions.php';
require_once $root . '/core/plugins/capabilities.php';

$errors = [];

$dir = sys_get_temp_dir() . '/pf-commerce-' . bin2hex(random_bytes(4));
mkdir($dir, 0755, true);
$GLOBALS['__birkly_data_root'] = $dir;
birkly_private_files_ensure_storage();

$fileId = birkly_private_file_generate_id();
$blobPath = birkly_private_file_blob_path($fileId);
file_put_contents($blobPath, str_repeat('A', 128 * 1024));

$bpath = birkly_private_file_blob_path($fileId);
$metadata = [
    $fileId => [
        'id' => $fileId,
        'original_name' => 'large.bin',
        'mime' => 'application/octet-stream',
        'size' => filesize($bpath),
        'sha256' => hash_file('sha256', $bpath),
        'created_at' => gmdate('c'),
        'uploaded_by' => 'test',
        'note' => '',
    ],
];
if (!birkly_private_file_save_metadata($metadata)) {
    fwrite(STDERR, "metadata save failed\n");
    exit(1);
}

$GLOBALS['birkly_plugins'] = [
    'commerce' => ['id' => 'commerce', 'active' => true, 'name' => 'Commerce'],
];
$settingsDir = $dir . '/settings';
mkdir($settingsDir, 0755, true);
$GLOBALS['__birkly_plugin_settings_dir'] = $settingsDir;
set_plugin_permissions('commerce', ['global' => [BIRKLY_PRIVATE_FILE_COMMERCE_CAPABILITY]]);

ob_start();
birkly_private_file_stream_for_context($fileId, ['plugin_id' => 'commerce', 'order_id' => 'o1']);
$full = ob_get_clean();
if (strlen($full) !== 128 * 1024) {
    $errors[] = 'stream should emit full file bytes';
}

$GLOBALS['birkly_plugins']['commerce']['active'] = false;
ob_start();
birkly_private_file_stream_for_context($fileId, ['plugin_id' => 'commerce']);
$inactive = ob_get_clean();
if ($inactive !== 'Not found') {
    $errors[] = 'inactive plugin should fail closed';
}

$GLOBALS['birkly_plugins']['commerce']['active'] = true;
set_plugin_permissions('commerce', ['global' => []]);
ob_start();
birkly_private_file_stream_for_context($fileId, ['plugin_id' => 'commerce']);
$denied = ob_get_clean();
if ($denied !== 'Not found') {
    $errors[] = 'missing capability should fail closed';
}

set_plugin_permissions('commerce', ['global' => [BIRKLY_PRIVATE_FILE_COMMERCE_CAPABILITY]]);
$_SERVER['HTTP_RANGE'] = 'bytes=0-1023';
ob_start();
birkly_private_file_stream_for_context($fileId, ['plugin_id' => 'commerce', 'order_id' => 'o1']);
$partial = ob_get_clean();
unset($_SERVER['HTTP_RANGE']);
if (strlen($partial) !== 1024) {
    $errors[] = 'range request should return partial content length';
}

ob_start();
birkly_private_file_stream_for_context('missingfile000000000000000001', ['plugin_id' => 'commerce']);
$missing = ob_get_clean();
if ($missing !== 'Not found') {
    $errors[] = 'missing file should 404';
}

if ($errors !== []) {
    fwrite(STDERR, implode("\n", $errors) . "\n");
    exit(1);
}

echo "private_file_commerce_stream_test: OK\n";