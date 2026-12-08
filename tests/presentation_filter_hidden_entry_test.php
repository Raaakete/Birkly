<?php

declare(strict_types=1);

$root = dirname(__DIR__);
require_once $root . '/core/plugins.php';
require_once $root . '/core/fieldtype_presentation.php';

$failures = 0;

function pfhe_assert(bool $ok, string $msg): void
{
    global $failures;
    echo $msg . ': ' . ($ok ? "PASS\n" : "FAIL\n");
    if (!$ok) {
        $failures++;
    }
}

$logFile = sys_get_temp_dir() . '/birkly-pfhe-' . bin2hex(random_bytes(4)) . '.log';
$previousLog = ini_get('error_log');
ini_set('error_log', $logFile);
file_put_contents($logFile, '');

add_filter('birkly_public_entry_filter', static function ($entry) {
    return null;
}, 5);

birkly_fieldtype_presentation_register_filters();

$entry = ['id' => 'hidden', 'title' => 'Should hide'];
$result = apply_filters('birkly_public_entry_filter', $entry, 'demo', 'get');
pfhe_assert($result === null, 'hidden entry stays null through presentation filter');

$logContents = is_readable($logFile) ? (string) file_get_contents($logFile) : '';
pfhe_assert(
    $logContents === '' || !str_contains($logContents, "Fatal filter error in 'birkly_public_entry_filter'"),
    'no fatal filter error logged for null entry'
);

ini_set('error_log', $previousLog !== false ? $previousLog : '');
@unlink($logFile);

echo $failures === 0
    ? "presentation_filter_hidden_entry_test: PASS\n"
    : "presentation_filter_hidden_entry_test: FAIL ($failures)\n";
exit($failures === 0 ? 0 : 1);