<?php

declare(strict_types=1);

$root = dirname(__DIR__);
require_once $root . '/core/plugins.php';
require_once $root . '/core/plugins/health_messages.php';
require_once $root . '/core/plugins/health.php';

$errors = [];

function health_followups_assert(bool $ok, string $message, array &$errors): void
{
    if (!$ok) {
        $errors[] = $message;
    }
}

$level = birkly_plugin_health_issue_level("Required PHP extension 'curl' is not loaded", true, false);
health_followups_assert($level === 'broken', 'missing PHP extension in errors should be broken', $errors);

$summary = birkly_plugin_health_summary_for_issue("Required PHP extension 'curl' is not loaded");
health_followups_assert(
    ($summary['key'] ?? '') === 'hub_plugin_health_php_extension',
    'PHP extension summary key',
    $errors
);
health_followups_assert(
    str_contains($summary['fallback'] ?? '', 'curl'),
    'PHP extension summary mentions extension name',
    $errors
);

$GLOBALS['birkly_plugins'] = [
    'commerce' => ['name' => 'Commerce', 'version' => '1.0.0', 'active' => true, 'path' => '/tmp', 'capabilities' => []],
    'events' => ['name' => 'Events', 'version' => '1.0.0', 'active' => true, 'path' => '/tmp', 'capabilities' => []],
];
$depSummary = birkly_plugin_health_summary_for_issue(
    "Plugin 'commerce' version mismatch. Required: >=1.1.5, Found: 1.0.0",
    'events'
);
health_followups_assert(
    str_contains($depSummary['fallback'] ?? '', 'Commerce'),
    'dependency version summary uses display name',
    $errors
);
health_followups_assert(
    str_contains($depSummary['fallback'] ?? '', '1.1.5'),
    'dependency version summary includes required version',
    $errors
);

$depLevel = birkly_plugin_health_issue_level(
    "Plugin 'commerce' version mismatch. Required: >=1.1.5, Found: 1.0.0",
    true,
    false
);
health_followups_assert($depLevel === 'broken', 'required dependency version mismatch is broken', $errors);

$unknownErrorLevel = birkly_plugin_health_issue_level('Something unexpected broke', true, false);
health_followups_assert($unknownErrorLevel === 'broken', 'unrecognized errors default to broken', $errors);

$unknownWarningLevel = birkly_plugin_health_issue_level('Something unexpected warned', false, false);
health_followups_assert($unknownWarningLevel === 'info', 'unrecognized warnings stay informational', $errors);

$birklyInfo = birkly_plugin_health_issue_level('Birkly version mismatch. Required: >=1.1.0, Found: 0.0.8', true, false);
health_followups_assert($birklyInfo === 'info', 'Birkly version mismatch without load failure stays info', $errors);

$birklyBroken = birkly_plugin_health_issue_level('Birkly version mismatch. Required: >=1.1.0, Found: 0.0.8', true, true);
health_followups_assert($birklyBroken === 'broken', 'Birkly version mismatch with load failure is broken', $errors);

$inactiveSummary = birkly_plugin_health_summary_for_issue(
    "Required plugin 'commerce' is not active",
    'events'
);
health_followups_assert(
    str_contains($inactiveSummary['fallback'] ?? '', 'Activate Commerce'),
    'inactive dependency summary is actionable',
    $errors
);

if ($errors !== []) {
    fwrite(STDERR, implode("\n", $errors) . "\n");
    exit(1);
}

$js = (string) file_get_contents($root . '/admin/js/plugins-page.js');
$html = (string) file_get_contents($root . '/admin/templates/plugins.html');
if (strpos($js, 'open-plugin-details') === false || strpos($html, 'plugin-details-modal') === false) {
    $errors[] = 'installed plugins need a Details modal without Hub offer';
}
if (strpos($js, 'plugin-health-technical--collapsible') === false) {
    $errors[] = 'Hub offer technical details should be collapsible';
}

if ($errors !== []) {
    fwrite(STDERR, implode("\n", $errors) . "\n");
    exit(1);
}

echo "plugin_health_followups_test: OK\n";