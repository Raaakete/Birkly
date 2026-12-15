<?php
/**
 * core/entry_save.php must not pull admin auth or mutate global error_reporting.
 */
declare(strict_types=1);

$root = dirname(__DIR__);
$failures = 0;

function esl_fail(string $msg): void
{
    global $failures;
    $failures++;
    fwrite(STDERR, "FAIL: {$msg}\n");
}

function esl_ok(string $msg): void
{
    echo "PASS: {$msg}\n";
}

$beforeReporting = error_reporting();
require_once $root . '/core/entry_save.php';
$afterReporting = error_reporting();

if ($afterReporting !== $beforeReporting) {
    esl_fail('entry_save must not change error_reporting()');
} else {
    esl_ok('entry_save leaves error_reporting unchanged');
}

if (function_exists('requireAuth')) {
    esl_fail('loading entry_save must not define requireAuth from api/auth.php');
} else {
    esl_ok('entry_save does not define requireAuth');
}

if (!function_exists('birkly_entry_save')) {
    esl_fail('birkly_entry_save must be available');
} else {
    esl_ok('birkly_entry_save is defined');
}

if ($failures > 0) {
    fwrite(STDERR, "\n{$failures} entry_save_layering failure(s)\n");
    exit(1);
}

echo "\nAll entry_save_layering_test checks passed.\n";
exit(0);