<?php
/**
 * Regression tests for private files library fixes (#1089).
 * Run: php tests/private_file_library_fixes_test.php
 */
declare(strict_types=1);

$root = dirname(__DIR__);
$errors = [];

function pfl_fail(string $msg): void
{
    global $errors;
    $errors[] = $msg;
}

function pfl_assert(bool $ok, string $msg): void
{
    if (!$ok) {
        pfl_fail($msg);
    }
}

require_once $root . '/core/private_file_storage.php';
require_once $root . '/core/private_file_upload.php';
require_once $root . '/core/private_file_shares.php';
require_once $root . '/core/private_file_serve.php';
require_once $root . '/api/auth.php';
require_once $root . '/api/ai_helpers.php';
require_once $root . '/core/backup.php';

birkly_private_files_ensure_storage();

// 1. Streaming sends the full file (not capped at 1 MiB).
$bigSize = 2 * 1024 * 1024 + 50000;
$bigId = birkly_private_file_generate_id();
$bigPath = birkly_private_file_blob_path($bigId);
$bigPayload = str_repeat('B', $bigSize);
file_put_contents($bigPath, $bigPayload);
$expectedSha = hash('sha256', $bigPayload);
ob_start();
birkly_private_file_stream_response($bigPath, 'application/octet-stream', 'big.bin');
$captured = ob_get_clean();
pfl_assert(strlen($captured) === $bigSize, 'stream length matches file size');
pfl_assert(hash('sha256', $captured) === $expectedSha, 'stream sha256 matches source');

// 2. Storage lives under data/private-files when BIRKLY_DATA is unset.
$storageDir = birkly_private_files_dir();
pfl_assert(str_ends_with(str_replace('\\', '/', $storageDir), '/data/private-files'), 'default storage under data/private-files');
pfl_assert(str_starts_with(birkly_private_files_http_path_prefix(), '/data/private-files/'), 'HTTP probe uses data/private-files');

// 3. Share links: HEAD / preview must not consume download quota.
$fileId = birkly_private_file_generate_id();
file_put_contents(birkly_private_file_blob_path($fileId), 'share-body');
birkly_private_file_with_metadata_lock(static function (array &$meta) use ($fileId): bool {
    $meta[$fileId] = [
        'id' => $fileId,
        'original_name' => 'secret.txt',
        'mime' => 'text/plain',
        'size' => 10,
        'sha256' => hash('sha256', 'share-body'),
        'created_at' => gmdate('c'),
        'uploaded_by' => 'test',
        'note' => '',
    ];

    return true;
});
$share = birkly_private_file_share_create($fileId, 'admin', time() + 3600, 1, '');
$token = (string) ($share['data']['token'] ?? '');
pfl_assert($token !== '', 'share token created');
$before = birkly_private_file_share_resolve_token($token);
pfl_assert((int) (($before['record']['download_count'] ?? -1)) === 0, 'download count starts at 0');
$headCheck = birkly_private_file_share_resolve_token($token);
pfl_assert((int) (($headCheck['record']['download_count'] ?? -1)) === 0, 'resolve after HEAD-like check keeps count');
$GLOBALS['__birkly_base_path'] = '/site';
ob_start();
birkly_private_file_share_send_landing('secret.txt', $token);
$landing = ob_get_clean();
unset($GLOBALS['__birkly_base_path']);
pfl_assert(str_contains($landing, 'Download'), 'landing page has download button');
pfl_assert(str_contains($landing, '/site/download/file?'), 'landing download href respects install base path');
pfl_assert(!str_contains($landing, 'href="/download/file'), 'landing avoids root-only download path');
$afterLanding = birkly_private_file_share_resolve_token($token);
pfl_assert((int) (($afterLanding['record']['download_count'] ?? -1)) === 0, 'landing page does not consume download');
$claim = birkly_private_file_share_claim_download($token);
pfl_assert(($claim['ok'] ?? false) === true, 'confirmed download consumes once');
$claim2 = birkly_private_file_share_claim_download($token);
pfl_assert(($claim2['ok'] ?? false) === false, 'second confirmed download blocked');

// 4. View-only role maps to read_private_files, not manage_private_files.
$viewPerms = convertRolePermissionsToFlatList([
    'private_files' => ['view'],
]);
pfl_assert(in_array('read_private_files', $viewPerms, true), 'view grants read_private_files');
pfl_assert(!in_array('manage_private_files', $viewPerms, true), 'view alone lacks manage_private_files');
$viewer = ['role' => 'custom', 'permissions' => $viewPerms];
pfl_assert(checkPermission($viewer, 'read_private_files'), 'viewer can read');
pfl_assert(!checkPermission($viewer, 'manage_private_files'), 'viewer cannot manage');

// 5. Parallel metadata writers all appear in the library (cross-process flock).
$worker = <<<'PHP'
<?php
declare(strict_types=1);
$root = getenv('BIRKLY_PF_ROOT');
require_once $root . '/core/private_file_storage.php';
birkly_private_files_ensure_storage();
$fileId = birkly_private_file_generate_id();
$blob = birkly_private_file_blob_path($fileId);
file_put_contents($blob, 'parallel-' . $fileId);
$ok = birkly_private_file_with_metadata_lock(static function (array &$meta) use ($fileId, $blob): bool {
    $meta[$fileId] = [
        'id' => $fileId,
        'original_name' => $fileId . '.txt',
        'mime' => 'text/plain',
        'size' => (int) filesize($blob),
        'sha256' => hash_file('sha256', $blob),
        'created_at' => gmdate('c'),
        'uploaded_by' => 'parallel',
        'note' => '',
    ];
    return true;
});
if (!$ok) {
    fwrite(STDERR, 'metadata save failed');
    exit(2);
}
file_put_contents(sys_get_temp_dir() . '/pf-id-' . $fileId . '.txt', $fileId);
exit(0);
PHP;
$workerPath = sys_get_temp_dir() . '/pf-parallel-worker.php';
file_put_contents($workerPath, $worker);
$procs = [];
putenv('BIRKLY_PF_ROOT=' . $root);
for ($i = 0; $i < 6; $i++) {
    $cmd = escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($workerPath);
    $procs[] = proc_open($cmd, [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes, $root);
}
foreach ($procs as $p) {
    if (is_resource($p)) {
        proc_close($p);
    }
}
$uploadedIds = [];
foreach (glob(sys_get_temp_dir() . '/pf-id-*.txt') ?: [] as $marker) {
    $id = trim((string) file_get_contents($marker));
    if ($id !== '') {
        $uploadedIds[] = $id;
    }
    @unlink($marker);
}
@unlink($workerPath);
pfl_assert(count($uploadedIds) === 6, 'all six parallel uploads returned ids');
$metaAfter = birkly_private_file_load_metadata();
foreach ($uploadedIds as $uid) {
    pfl_assert(isset($metaAfter[$uid]), 'metadata lists uploaded id ' . $uid);
}

// Backup includes each private file blob once (canonical zip prefix only).
$backupZip = sys_get_temp_dir() . '/birkly-pf-dedupe-' . bin2hex(random_bytes(3)) . '.zip';
$backupOk = birkly_backup_create_zip($root, $backupZip);
pfl_assert(($backupOk['ok'] ?? false) === true, 'backup zip created');
$zip = new ZipArchive();
pfl_assert($zip->open($backupZip) === true, 'backup zip opens');
$blobHits = 0;
$prefix = trim(birkly_private_files_backup_zip_prefix(), '/') . '/files/';
for ($i = 0; $i < $zip->numFiles; $i++) {
    $name = (string) $zip->getNameIndex($i);
    if (str_contains($name, $fileId) && str_contains($name, 'files/')) {
        $blobHits++;
    }
}
$zip->close();
pfl_assert($blobHits === 1, 'backup contains one zip entry per private file blob');
$legacyRestoreRoot = sys_get_temp_dir() . '/birkly-pf-legacy-restore-' . bin2hex(random_bytes(3));
@mkdir($legacyRestoreRoot . '/content', 0755, true);
$legacyZip = sys_get_temp_dir() . '/birkly-pf-legacy-' . bin2hex(random_bytes(3)) . '.zip';
$legacyZipObj = new ZipArchive();
$legacyZipObj->open($legacyZip, ZipArchive::CREATE | ZipArchive::OVERWRITE);
$legacyZipObj->addFromString('private-files/files/' . $fileId, 'legacy-restore-body');
$legacyZipObj->close();
$GLOBALS['__birkly_data_root'] = null;
putenv('BIRKLY_DATA');
$GLOBALS['__birkly_project_root'] = $legacyRestoreRoot;
birkly_private_files_ensure_storage();
$legacyRestore = birkly_backup_restore_zip($legacyZip, $legacyRestoreRoot);
pfl_assert(($legacyRestore['ok'] ?? false) === true, 'legacy private-files zip restores');
$legacyBlob = birkly_private_file_blob_path($fileId);
pfl_assert(is_file($legacyBlob), 'legacy backup restores into current private files storage');
pfl_assert(file_get_contents($legacyBlob) === 'legacy-restore-body', 'legacy backup blob bytes');
unset($GLOBALS['__birkly_project_root'], $GLOBALS['__birkly_data_root'], $GLOBALS['__birkly_base_path']);
putenv('BIRKLY_DATA');
putenv('BIRKLY_PF_ROOT');
@unlink($backupZip);
@unlink($legacyZip);
@unlink($legacyBlob);

@unlink($bigPath);
@unlink(birkly_private_file_blob_path($fileId));
foreach ($uploadedIds as $uid) {
    @unlink(birkly_private_file_blob_path($uid));
}

if ($errors !== []) {
    fwrite(STDERR, implode("\n", $errors) . "\n");
    exit(1);
}

echo "private_file_library_fixes_test ok (" . count($uploadedIds) . " parallel uploads)\n";