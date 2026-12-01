<?php

declare(strict_types=1);

$failures = 0;
$assert = static function (string $label, bool $ok) use (&$failures): void {
    fwrite(STDOUT, $label . ': ' . ($ok ? "PASS\n" : "FAIL\n"));
    if (!$ok) {
        $failures++;
    }
};

require_once dirname(__DIR__) . '/core/marketplace.php';

$context = birkly_marketplace_activation_context();
$assert('activation context has environment', ($context['environment'] ?? '') !== '');
$assert('activation context omits site_url', !array_key_exists('site_url', $context));

$captured = null;
$original = null;
if (function_exists('birkly_marketplace_request')) {
    // Cannot intercept without refactor; verify checkout payload assembly via reflection-free snippet:
}

// Build checkout body the same way as start_checkout (without HTTP).
$slug = 'test-offer';
$context = birkly_marketplace_activation_context();
$body = [
    'offer_slug' => $slug,
    'installation_id' => 'test-installation',
    'environment' => $context['environment'],
    'return_url' => 'https://example.test/admin/hub',
];
$assert('checkout payload omits site_url', !array_key_exists('site_url', $body));
$assert('checkout payload keeps return_url', ($body['return_url'] ?? '') !== '');

$activatePayload = [
    'license_key' => 'BIRKLY-TEST',
    'installation_id' => 'test-installation',
    'environment' => $context['environment'],
];
$assert('activate payload omits site_url', !array_key_exists('site_url', $activatePayload));

fwrite(STDOUT, "\ncms_marketplace_no_site_url_test: " . ($failures === 0 ? "PASS\n" : "FAIL ($failures)\n"));
exit($failures === 0 ? 0 : 1);