<?php
/**
 * Public health must not run private-files HTTP probes.
 * Run: php tests/private_file_health_report_test.php
 */
declare(strict_types=1);

$root = dirname(__DIR__);
$errors = [];

function pfhr_fail(string $msg): void
{
    global $errors;
    $errors[] = $msg;
}

function pfhr_assert(bool $ok, string $msg): void
{
    if (!$ok) {
        pfhr_fail($msg);
    }
}

putenv('BIRKLY_HEALTH_SKIP_MARKETPLACE=1');
$_ENV['BIRKLY_HEALTH_SKIP_MARKETPLACE'] = '1';

require_once $root . '/core/health.php';
require_once $root . '/core/private_file_health.php';
require_once $root . '/core/private_file_storage.php';

birkly_private_files_ensure_storage();
$filesDir = birkly_private_files_dir() . '/files';
$before = glob($filesDir . '/*') ?: [];
$beforeCount = count($before);

$cachePath = birkly_private_files_http_probe_cache_path();
$cacheBackup = is_file($cachePath) ? (string) file_get_contents($cachePath) : null;
@unlink($cachePath);

$report = birkly_health_report();
$after = glob($filesDir . '/*') ?: [];
pfhr_assert(count($after) === $beforeCount, 'health report must not write private-files blobs');
pfhr_assert(
    ($report['checks']['private_files_http']['status'] ?? '') === 'unknown',
    'health without cache reports unknown for private_files_http'
);
pfhr_assert(($report['status'] ?? '') === 'ok', 'unknown private_files_http must not degrade overall status');

file_put_contents($cachePath, json_encode([
    'status' => 'exposed',
    'detail' => 'test exposed',
    'checked_at' => gmdate('c'),
], JSON_UNESCAPED_SLASHES));
$exposedReport = birkly_health_report();
pfhr_assert(($exposedReport['status'] ?? '') === 'degraded', 'cached exposed must degrade overall status');
pfhr_assert(
    ($exposedReport['checks']['private_files_http']['status'] ?? '') === 'error',
    'exposed maps to error in checks'
);

file_put_contents($cachePath, json_encode([
    'status' => 'unknown',
    'detail' => 'test unknown',
    'checked_at' => gmdate('c'),
], JSON_UNESCAPED_SLASHES));
$unknownReport = birkly_health_report();
pfhr_assert(($unknownReport['status'] ?? '') === 'ok', 'cached unknown must not change overall status');

if ($cacheBackup !== null) {
    file_put_contents($cachePath, $cacheBackup);
} else {
    @unlink($cachePath);
}

echo count($errors) === 0 ? "private_file_health_report_test: PASS\n" : "private_file_health_report_test: FAIL\n";
foreach ($errors as $e) {
    echo "  - $e\n";
}
exit(count($errors) === 0 ? 0 : 1);