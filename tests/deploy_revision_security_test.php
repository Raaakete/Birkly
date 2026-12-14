<?php
/**
 * P88 — deploy_revision public vs diagnostic authorization.
 */
declare(strict_types=1);

$root = dirname(__DIR__);
require_once $root . '/core/birkly_paths.php';
require_once $root . '/core/birkly_data_paths.php';
require_once $root . '/core/deploy_health.php';

$failures = 0;

function assert_true(bool $cond, string $label): void
{
    global $failures;
    if ($cond) {
        echo "OK  $label\n";
        return;
    }
    echo "FAIL $label\n";
    $failures++;
}

echo "==> Public deploy health payload\n";
$public = birkly_public_deploy_health_payload();
$allowedKeys = ['status', 'service', 'build_revision', 'time'];
sort($allowedKeys);
$keys = array_keys($public);
sort($keys);
assert_true($keys === $allowedKeys, 'public payload keys are allowlisted');
$encoded = json_encode($public);
assert_true(!str_contains($encoded, 'installation_id'), 'public payload has no installation_id');
assert_true(!str_contains($encoded, 'data_root'), 'public payload has no data_root');
assert_true(!str_contains(strtolower($encoded), 'secret'), 'public payload has no secret substring');
assert_true(!str_contains(strtolower($encoded), 'password'), 'public payload has no password substring');

echo "==> Plugin probe in-process\n";
$probe = birkly_probe_plugin_load('not_a_real_plugin_id_xxx');
assert_true($probe['ok'] === false, 'invalid plugin id fails smoke load');

echo "==> Legacy public ?action= gate (P88.1)\n";
$phpBin = defined('PHP_BINARY') && PHP_BINARY !== '' ? PHP_BINARY : PHP_BINDIR . DIRECTORY_SEPARATOR . 'php';
$legacyCode = -1;
$legacyOut = '';
$descriptors = [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']];
$legacyPipes = [];
// Array form avoids Windows escapeshellarg stripping quotes from the -r snippet.
$legacyProc = @proc_open(
    [$phpBin, '-d', 'variables_order=EGPCS', '-r', '$_GET["action"]="plugins"; include "api/deploy_revision.php";'],
    $descriptors,
    $legacyPipes,
    $root
);
if (is_resource($legacyProc)) {
    if (isset($legacyPipes[0]) && is_resource($legacyPipes[0])) {
        fclose($legacyPipes[0]);
    }
    $stdout = isset($legacyPipes[1]) && is_resource($legacyPipes[1]) ? (string) stream_get_contents($legacyPipes[1]) : '';
    $stderr = isset($legacyPipes[2]) && is_resource($legacyPipes[2]) ? (string) stream_get_contents($legacyPipes[2]) : '';
    if (isset($legacyPipes[1]) && is_resource($legacyPipes[1])) {
        fclose($legacyPipes[1]);
    }
    if (isset($legacyPipes[2]) && is_resource($legacyPipes[2])) {
        fclose($legacyPipes[2]);
    }
    // Let the short CLI script exit on its own (do not taskkill/terminate).
    $legacyCode = proc_close($legacyProc);
    $legacyOut = trim($stdout . $stderr);
}
$legacy = json_decode($legacyOut, true);
assert_true($legacyCode === 0 && $legacyOut !== '', 'legacy subprocess exits cleanly');
assert_true(is_array($legacy) && ($legacy['status'] ?? '') === 'error', 'legacy action returns error JSON');
assert_true(str_contains($legacyOut, 'admin_deploy_diagnostics'), 'legacy action points to admin API');

if ($failures > 0) {
    echo "\ndeploy_revision_security_test: FAIL ($failures)\n";
    exit(1);
}

echo "\ndeploy_revision_security_test: PASS\n";
exit(0);
