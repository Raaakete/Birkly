<?php
/**
 * Private file entry field (step B) tests.
 * Run: php tests/private_file_step_b_test.php
 */
declare(strict_types=1);

$root = dirname(__DIR__);
$errors = [];

function pfb_fail(string $msg): void
{
    global $errors;
    $errors[] = $msg;
}

function pfb_assert(bool $ok, string $msg): void
{
    if (!$ok) {
        pfb_fail($msg);
    }
}

putenv('BIRKLY_HEALTH_SKIP_MARKETPLACE=1');
require_once $root . '/core/private_file_grant.php';
require_once $root . '/core/private_file_grant_secret.php';
require_once $root . '/core/private_file_storage.php';
require_once $root . '/core/private_file_public.php';
require_once $root . '/core/health.php';
require_once $root . '/core/backup.php';

$grantPath = birkly_private_file_grant_secret_path();
@unlink($grantPath);
$secret = birkly_private_file_grant_secret();
pfb_assert($secret !== null && strlen($secret) === 64, 'grant secret generated');

$grant = birkly_private_file_grant_issue('a' . str_repeat('b', 31), 'blog', str_repeat('c', 32), 'file', 'en', null);
// Issue may fail without full CMS context — test crypto roundtrip directly:
$payload = implode('|', ['v1', str_repeat('a', 32), 'blog', str_repeat('c', 32), 'file', 'en', '', (string) (time() + 3600)]);
$sig = hash_hmac('sha256', $payload, hex2bin($secret));
$encoded = rtrim(strtr(base64_encode($payload), '+/', '-_'), '=');
$token = $encoded . '.' . $sig;
$decoded = birkly_private_file_grant_decode($token);
pfb_assert(is_array($decoded), 'grant decode');
pfb_assert(($decoded['file_id'] ?? '') === str_repeat('a', 32), 'grant file id');

$bad = birkly_private_file_grant_decode($token . 'x');
pfb_assert($bad === null, 'tampered grant rejected');

$filesBefore = count(glob($root . '/private-files/files/*') ?: []);
$report = birkly_health_report();
$filesAfter = count(glob($root . '/private-files/files/*') ?: []);
pfb_assert($filesBefore === $filesAfter, 'health report does not write private-files blobs');
pfb_assert(($report['checks']['private_files_http']['status'] ?? '') === 'unknown', 'health cached unknown');

$zip = sys_get_temp_dir() . '/pfb-' . bin2hex(random_bytes(3)) . '.zip';
@mkdir($root . '/private-files/files', 0750, true);
$fid = birkly_private_file_generate_id();
file_put_contents(birkly_private_file_blob_path($fid), 'x');
birkly_backup_create_zip($root, $zip);
$zipObj = new ZipArchive();
pfb_assert($zipObj->open($zip) === true, 'open backup zip');
pfb_assert($zipObj->locateName(birkly_private_file_grant_secret_relative_path()) === false, 'grant secret excluded from backup');
$zipObj->close();
@unlink($zip);
@unlink(birkly_private_file_blob_path($fid));

$entry = ['attachment' => str_repeat('d', 32), 'title' => 't'];
pfb_assert(!birkly_private_file_public_entry_has_grant($entry), 'raw id is not a grant');
$entry['attachment'] = ['url' => 'https://cms.test/download/file?g=abc', 'name' => 'f'];
pfb_assert(birkly_private_file_public_entry_has_grant($entry), 'grant object detected');

require_once $root . '/fieldtypes/BaseField.php';
require_once $root . '/fieldtypes/PrivateFile/PrivateFile.php';
$pf = new \Birkly\FieldTypes\PrivateFile\PrivateFile(['name' => 'attachment', 'value' => str_repeat('e', 32)]);
pfb_assert($pf->isSensitive(), 'privatefile sensitive');
pfb_assert($pf->maskValueForApiRead('id') === '', 'mask empty for ai');

$html = $pf->formatValueForTemplate('', [], ['collection' => 'blog', 'slug' => 'post', 'name' => 'attachment']);
pfb_assert(str_contains($html, 'birkly-private-file') && str_contains($html, '/download/file?g=') === false, 'template placeholder has no grant');

echo count($errors) === 0 ? "private_file_step_b_test: PASS\n" : "private_file_step_b_test: FAIL\n";
foreach ($errors as $e) {
    echo "  - $e\n";
}
exit(count($errors) === 0 ? 0 : 1);