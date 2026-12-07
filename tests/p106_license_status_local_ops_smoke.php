<?php
/**
 * Optional live smoke: CMS license status monitor against local Ops on :8090.
 * Skips gracefully when Ops is not running.
 */

declare(strict_types=1);

$root = dirname(__DIR__);
require_once $root . '/core/marketplace.php';

$opsBase = trim((string) (getenv('BIRKLY_OPS_URL') ?: 'http://localhost:8090'));
$probe = @file_get_contents($opsBase . '/');
if ($probe === false) {
    fwrite(STDOUT, "SKIP p106 local ops smoke (Ops not reachable at {$opsBase})\n");
    exit(0);
}

$settingsDir = sys_get_temp_dir() . '/birkly-p106-live-' . bin2hex(random_bytes(3));
mkdir($settingsDir, 0755, true);
$GLOBALS['__birkly_marketplace_settings_dir'] = $settingsDir;
$GLOBALS['__birkly_installation_id'] = 'inst_p106_local_smoke';
birkly_marketplace_license_status_reset();

require_once $root . '/api/storage.php';
$storage = new Storage($settingsDir);
$storage->write('marketplace.json', ['marketplace_url' => $opsBase]);

global $birkly_plugins;
$birkly_plugins = [
    'birkly-commerce' => [
        'id' => 'birkly-commerce',
        'name' => 'Birkly Commerce',
        'version' => '1.0.0',
        'active' => true,
        'license_ref' => 'ZZZZ',
        'marketplace_slug' => 'birkly-commerce',
    ],
];

$failures = 0;
$assert = static function (string $label, bool $ok) use (&$failures): void {
    fwrite(STDOUT, ($ok ? 'OK  ' : 'FAIL ') . $label . "\n");
    if (!$ok) {
        $failures++;
    }
};

$ops = birkly_marketplace_license_status_query_ops('birkly-commerce', 'ZZZZ');
if (empty($ops['reachable'])) {
    fwrite(STDOUT, "SKIP p106 local ops smoke (CMS PHP HTTP could not reach Ops at {$opsBase}: " . ($ops['error'] ?? 'unreachable') . ")\n");
    exit(0);
}
$assert('ops reachable for status probe', !empty($ops['reachable']));

$baseNow = time();
$GLOBALS['birkly_license_status_now'] = $baseNow;
$state = birkly_marketplace_license_status_load_state();
$state['licenses']['ZZZZ'] = [
    'license_ref' => 'ZZZZ',
    'offer_slug' => 'birkly-commerce',
    'plugin_name' => 'Birkly Commerce',
    'last_success_at' => gmdate('c', $baseNow - (8 * 86400)),
    'last_ops_status' => 'active',
    'last_check_reachable' => true,
    'first_failure_at' => gmdate('c', $baseNow - (7 * 86400)),
    'pricing_model' => 'subscription',
];
birkly_marketplace_license_status_save_state($state);
$eval = birkly_marketplace_license_status_evaluate($state['licenses']['ZZZZ']);
$assert('simulated day 8 notice while ops up', ($eval['notice_key'] ?? '') === 'hub_license_status_unreachable');

fwrite(STDOUT, "p106_license_status_local_ops_smoke: " . ($failures === 0 ? "PASS\n" : "FAIL ({$failures})\n"));
exit($failures === 0 ? 0 : 1);