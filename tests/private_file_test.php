<?php
/**
 * Private files library (step A) tests.
 * Run: php tests/private_file_test.php
 */
declare(strict_types=1);

$root = dirname(__DIR__);
$errors = [];

function pf_fail(string $msg): void
{
    global $errors;
    $errors[] = $msg;
}

function pf_assert(bool $ok, string $msg): void
{
    if (!$ok) {
        pf_fail($msg);
    }
}

require_once $root . '/core/private_file_storage.php';
require_once $root . '/core/private_file_upload.php';
require_once $root . '/core/private_file_shares.php';
require_once $root . '/core/private_file_serve.php';
require_once $root . '/core/backup.php';
require_once $root . '/core/project_site.php';
require_once $root . '/core/private_file_health.php';
require_once $root . '/api/auth.php';
require_once $root . '/api/rate_limit.php';

birkly_private_files_ensure_storage();

$origRoot = $root;
// Use isolated tree under project root for backup test subdir only.

birkly_private_files_ensure_storage();

$hostingPath = $root . '/settings/hosting.json';
$hostBackup = is_file($hostingPath) ? (string) file_get_contents($hostingPath) : null;
@mkdir($root . '/settings', 0755, true);
file_put_contents($hostingPath, json_encode([
    'schema_version' => 2,
    'cms_base_url' => 'https://cms.example.test',
    'public_site_mode' => 'none',
    'public_site_url' => '',
], JSON_UNESCAPED_SLASHES));

$fileId = birkly_private_file_generate_id();
$blob = birkly_private_file_blob_path($fileId);
file_put_contents($blob, '%PDF-1.4 test');
$metadata = [
    $fileId => [
        'id' => $fileId,
        'original_name' => 'doc.pdf',
        'mime' => 'application/pdf',
        'size' => filesize($blob),
        'sha256' => hash_file('sha256', $blob),
        'created_at' => gmdate('c'),
        'uploaded_by' => 'test',
        'note' => '',
    ],
];
pf_assert(birkly_private_file_save_metadata($metadata), 'metadata save');
pf_assert(birkly_private_file_resolve_blob($fileId) !== null, 'resolve blob');

$created = birkly_private_file_share_create($fileId, 'admin', time() + 3600, 2, 'note');
pf_assert(($created['ok'] ?? false) === true, 'share create');
$token = (string) ($created['data']['token'] ?? '');
pf_assert(strlen($token) === 64, 'token length 64');
$url = (string) ($created['data']['url'] ?? '');
pf_assert($url !== '' && preg_match('#^https?://#', $url) === 1, 'share url is absolute');

$okShare = birkly_private_file_share_resolve_token($token);
pf_assert(($okShare['ok'] ?? false) === true, 'valid token resolves');

$bad = birkly_private_file_share_resolve_token(str_repeat('a', 64));
pf_assert(($bad['ok'] ?? false) === false && ($bad['reason'] ?? '') === 'bad_token', 'bad token');

$shareId = (string) $okShare['share_id'];
/** @var array<string,mixed> $record */
$record = $okShare['record'];
birkly_private_file_share_increment_download($shareId, $record);
$record['download_count'] = 1;
birkly_private_file_share_increment_download($shareId, $record);
$over = birkly_private_file_share_resolve_token($token);
pf_assert(($over['ok'] ?? false) === false && ($over['reason'] ?? '') === 'limit', 'download limit');

$tokExpired = bin2hex(random_bytes(32));
$shareExpiredId = birkly_private_file_generate_id();
birkly_private_file_share_save($shareExpiredId, [
    'share_id' => $shareExpiredId,
    'file_id' => $fileId,
    'token_hash' => hash('sha256', $tokExpired),
    'expires_at' => time() - 60,
    'max_downloads' => 0,
    'download_count' => 0,
    'revoked_at' => null,
    'created_at' => gmdate('c'),
    'created_by' => 'test',
    'note' => '',
]);
$exp = birkly_private_file_share_resolve_token($tokExpired);
pf_assert(($exp['ok'] ?? false) === false && ($exp['reason'] ?? '') === 'expired', 'expired share');

$created3 = birkly_private_file_share_create($fileId, 'admin', time() + 3600, 0, '');
$tok3 = (string) ($created3['data']['token'] ?? '');
$sid3 = (string) ($created3['data']['share_id'] ?? '');
birkly_private_file_share_revoke($sid3);
$rev = birkly_private_file_share_resolve_token($tok3);
pf_assert(($rev['ok'] ?? false) === false && ($rev['reason'] ?? '') === 'revoked', 'revoked share');

$created4 = birkly_private_file_share_create($fileId, 'admin', time() + 3600, 0, '');
$tok4 = (string) ($created4['data']['token'] ?? '');
birkly_private_file_delete($fileId);
$missing = birkly_private_file_share_resolve_token($tok4);
pf_assert(($missing['ok'] ?? false) === false, 'file deleted while link exists');

pf_assert(birkly_is_private_tree_uri('/private-files/files/x'), 'legacy private-files path denied');
$pfPrefix = trim(birkly_private_files_http_path_prefix(), '/');
pf_assert(birkly_is_private_tree_uri('/' . $pfPrefix . '/files/x'), 'storage path denied over HTTP router');

$editorPerms = getPermissionsForRole('editor');
pf_assert(!in_array('manage_private_files', $editorPerms, true), 'editor lacks manage_private_files by default');
pf_assert(checkPermission(['role' => 'editor'], 'manage_private_files') === false, 'editor 403 capability');
pf_assert(checkPermission(['role' => 'admin'], 'manage_private_files') === true, 'admin has capability');

// Backup roundtrip for private-files tree
$cmsRoot = $root;
$zipPath = sys_get_temp_dir() . '/birkly-pf-backup-' . bin2hex(random_bytes(3)) . '.zip';
$fileId2 = birkly_private_file_generate_id();
$blob2 = birkly_private_file_blob_path($fileId2);
file_put_contents($blob2, 'backup-me');
$metadata2 = birkly_private_file_load_metadata();
$metadata2[$fileId2] = [
    'id' => $fileId2,
    'original_name' => 'b.txt',
    'mime' => 'text/plain',
    'size' => 9,
    'sha256' => hash_file('sha256', $blob2),
    'created_at' => gmdate('c'),
    'uploaded_by' => 'test',
    'note' => '',
];
birkly_private_file_save_metadata($metadata2);
$created = birkly_backup_create_zip($cmsRoot, $zipPath);
pf_assert(($created['ok'] ?? false) === true, 'backup includes private-files');

unset($GLOBALS['__birkly_project_root'], $GLOBALS['__birkly_data_root']);
$restoreRoot = sys_get_temp_dir() . '/birkly-pf-restore-' . bin2hex(random_bytes(3));
@mkdir($restoreRoot, 0755, true);
$GLOBALS['__birkly_project_root'] = $restoreRoot;
$GLOBALS['__birkly_data_root'] = null;
putenv('BIRKLY_DATA');
$restore = birkly_backup_restore_zip($zipPath, $restoreRoot);
pf_assert(($restore['ok'] ?? false) === true, 'restore zip ok');
$restoredBlob = birkly_private_file_blob_path($fileId2);
pf_assert(is_file($restoredBlob), 'restored private file blob');
unset($GLOBALS['__birkly_project_root']);

$mime = birkly_private_file_normalize_download_mime('text/html');
pf_assert($mime === 'application/octet-stream', 'html forced to octet-stream');

pf_assert(birkly_private_files_http_probe_classify(403, '', 'x') === 'ok', 'probe 403 ok');
pf_assert(birkly_private_files_http_probe_classify(404, '', 'x') === 'ok', 'probe 404 ok');
pf_assert(birkly_private_files_http_probe_classify(200, 'abcMARKERxyz', 'MARKER') === 'exposed', 'probe exposed');
pf_assert(birkly_private_files_http_probe_classify(0, '', 'x') === 'unknown', 'probe status 0 unknown');
pf_assert(birkly_private_files_http_probe_classify(500, '', 'x') === 'unknown', 'probe 500 unknown');

$limitToken = bin2hex(random_bytes(32));
$limitShareId = birkly_private_file_generate_id();
birkly_private_file_share_save($limitShareId, [
    'share_id' => $limitShareId,
    'file_id' => $fileId,
    'token_hash' => hash('sha256', $limitToken),
    'expires_at' => time() + 3600,
    'max_downloads' => 1,
    'download_count' => 0,
    'revoked_at' => null,
    'created_at' => gmdate('c'),
    'created_by' => 'test',
    'note' => '',
]);
$claim1 = birkly_private_file_share_claim_download($limitToken);
pf_assert(($claim1['ok'] ?? false) === true, 'claim first download');
$claim2 = birkly_private_file_share_claim_download($limitToken);
pf_assert(($claim2['ok'] ?? false) === false && ($claim2['reason'] ?? '') === 'limit', 'claim respects limit under lock');

$failLimiter = new RateLimiter('pf_test_' . bin2hex(random_bytes(4)), 2, 60);
pf_assert($failLimiter->isAllowed(), 'limiter starts allowed');
$failLimiter->recordFailure();
$failLimiter->recordFailure();
pf_assert(!$failLimiter->isAllowed(), 'failures exhaust limit');

if ($hostBackup !== null) {
    file_put_contents($hostingPath, $hostBackup);
} else {
    @unlink($hostingPath);
}

@unlink($zipPath);
@unlink($blob2);
@unlink($restoredBlob);

echo count($errors) === 0 ? "private_file_test: PASS\n" : "private_file_test: FAIL\n";
foreach ($errors as $e) {
    echo "  - $e\n";
}
exit(count($errors) === 0 ? 0 : 1);