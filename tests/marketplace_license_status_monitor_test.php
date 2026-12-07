<?php
/**
 * P106 — license status monitor (grace, notices, updates gate) with ops stub.
 */

declare(strict_types=1);

$root = dirname(__DIR__);
require_once $root . '/core/marketplace.php';
require_once $root . '/core/plugins.php';

$failures = 0;
$assert = static function (string $label, bool $ok) use (&$failures): void {
    if ($ok) {
        echo "OK  $label\n";
        return;
    }
    echo "FAIL $label\n";
    $failures++;
};

$settingsDir = sys_get_temp_dir() . '/birkly-lic-mon-' . bin2hex(random_bytes(4));
$pluginsDir = $settingsDir . '/plugins';
mkdir($settingsDir, 0755, true);
mkdir($pluginsDir, 0755, true);

$GLOBALS['__birkly_marketplace_settings_dir'] = $settingsDir;
$GLOBALS['__birkly_plugins_dir'] = $pluginsDir;
$GLOBALS['__birkly_installation_id'] = 'inst_test_license_status';
birkly_marketplace_license_status_reset();
birkly_marketplace_hub_licenses_reset();

$baseNow = strtotime('2026-06-15T12:00:00+00:00') ?: time();
$GLOBALS['birkly_license_status_now'] = $baseNow;

global $birkly_plugins;
$birkly_plugins = [
    'birkly-commerce' => [
        'id' => 'birkly-commerce',
        'name' => 'Birkly Commerce',
        'version' => '1.0.0',
        'active' => true,
        'license_ref' => 'ABCD',
        'marketplace_slug' => 'birkly-commerce',
    ],
    'no-license-plugin' => [
        'id' => 'no-license-plugin',
        'name' => 'No License',
        'version' => '1.0.0',
        'active' => true,
    ],
];

$statusResponses = [];
$seenQueries = [];
$GLOBALS['birkly_marketplace_mock_handler'] = static function (string $method, string $path, ?array $body, array $query) use (&$statusResponses, &$seenQueries): array {
    if ($method === 'GET' && $path === '/api/v1/licenses/status') {
        $seenQueries[] = $query;
        $ref = strtoupper((string) ($query['license_ref'] ?? ''));
        if (isset($statusResponses[$ref])) {
            return $statusResponses[$ref];
        }
        return ['ok' => false, 'status' => 0, 'data' => null, 'error' => 'unreachable'];
    }
    return ['ok' => true, 'status' => 200, 'data' => ['ok' => true]];
};

function lic_monitor_seed(string $ref, array $row): void
{
    $state = birkly_marketplace_license_status_load_state();
    $state['licenses'][$ref] = $row;
    birkly_marketplace_license_status_save_state($state);
}

function lic_monitor_active_ops_response(): array
{
    return [
        'ok' => true,
        'status' => 200,
        'data' => [
            'ok' => true,
            'status' => 'active',
            'pricing_model' => 'subscription',
        ],
    ];
}

// Active license: no notice, updates allowed
$statusResponses['ABCD'] = lic_monitor_active_ops_response();
$check = birkly_marketplace_license_status_check_now('ABCD', 'birkly-commerce');
$assert('active check succeeds', !empty($check['ok']));
$eval = $check['result'] ?? [];
$assert('active license allows updates', !empty($eval['updates_allowed']));
$assert('active license has no notice', ($eval['notice_key'] ?? null) === null);
$gate = birkly_marketplace_license_updates_allowed_for('birkly-commerce', 'ABCD');
$assert('active license gate open', !empty($gate['allowed']));

// Ops unreachable — day 6: no notice
$GLOBALS['birkly_license_status_now'] = $baseNow + (6 * 86400);
unset($statusResponses['ABCD']);
lic_monitor_seed('ABCD', [
    'license_ref' => 'ABCD',
    'offer_slug' => 'birkly-commerce',
    'plugin_name' => 'Birkly Commerce',
    'last_success_at' => gmdate('c', $baseNow),
    'last_ops_status' => 'active',
    'last_check_reachable' => true,
    'first_failure_at' => gmdate('c', $baseNow + 86400),
    'pricing_model' => 'subscription',
]);
$eval6 = birkly_marketplace_license_status_evaluate(birkly_marketplace_license_status_row_for('ABCD', 'birkly-commerce'));
$assert('day 6 no notice', ($eval6['notice_key'] ?? null) === null);
$assert('day 6 updates allowed', !empty($eval6['updates_allowed']));

// Day 7 notice
$GLOBALS['birkly_license_status_now'] = $baseNow + (7 * 86400);
$eval7 = birkly_marketplace_license_status_evaluate(birkly_marketplace_license_status_row_for('ABCD', 'birkly-commerce'));
$assert('day 7 warning notice', ($eval7['notice_key'] ?? '') === 'hub_license_status_unreachable');
$assert('day 7 still allows updates', !empty($eval7['updates_allowed']));

// Day 13 urgent
$GLOBALS['birkly_license_status_now'] = $baseNow + (13 * 86400);
$eval13 = birkly_marketplace_license_status_evaluate(birkly_marketplace_license_status_row_for('ABCD', 'birkly-commerce'));
$assert('day 13 urgent notice', ($eval13['notice_level'] ?? '') === 'urgent');

// Day 15 updates paused
$GLOBALS['birkly_license_status_now'] = $baseNow + (15 * 86400);
$eval15 = birkly_marketplace_license_status_evaluate(birkly_marketplace_license_status_row_for('ABCD', 'birkly-commerce'));
$assert('day 15 updates paused', empty($eval15['updates_allowed']));
$gate15 = birkly_marketplace_license_updates_allowed_for('birkly-commerce', 'ABCD');
$assert('day 15 gate closed', empty($gate15['allowed']));

// Revoked: immediate pause, plugin unaffected (gate only)
$statusResponses['ABCD'] = [
    'ok' => true,
    'status' => 200,
    'data' => [
        'ok' => true,
        'status' => 'revoked',
        'pricing_model' => 'subscription',
    ],
];
$GLOBALS['birkly_license_status_now'] = $baseNow + (16 * 86400);
$revoked = birkly_marketplace_license_status_check_now('ABCD', 'birkly-commerce');
$assert('revoked check succeeds', !empty($revoked['ok']));
$assert('revoked pauses updates', empty($revoked['result']['updates_allowed']));
$assert('commerce plugin still active in registry', !empty($birkly_plugins['birkly-commerce']['active']));

// Recovery clears notices
$statusResponses['ABCD'] = lic_monitor_active_ops_response();
$recovered = birkly_marketplace_license_status_check_now('ABCD', 'birkly-commerce');
$assert('recovery allows updates', !empty($recovered['result']['updates_allowed']));
$assert('recovery clears notice', ($recovered['result']['notice_key'] ?? null) === null);

// Free code + ops down 30 days
lic_monitor_seed('FREE1', [
    'license_ref' => 'FREE1',
    'offer_slug' => 'birkly-studio',
    'plugin_name' => 'Studio',
    'last_success_at' => gmdate('c', $baseNow),
    'last_ops_status' => 'active',
    'last_check_reachable' => false,
    'first_failure_at' => gmdate('c', $baseNow + 86400),
    'pricing_model' => 'free',
    'ends_at' => null,
]);
$birkly_plugins['birkly-studio'] = [
    'id' => 'birkly-studio',
    'name' => 'Studio',
    'version' => '1.0.0',
    'active' => true,
    'license_ref' => 'FREE1',
    'marketplace_slug' => 'birkly-studio',
];
$GLOBALS['birkly_license_status_now'] = $baseNow + (30 * 86400);
$freeEval = birkly_marketplace_license_status_evaluate(birkly_marketplace_license_status_row_for('FREE1', 'birkly-studio'));
$assert('free perpetual stays active', !empty($freeEval['updates_allowed']));
$assert('free perpetual no notice', ($freeEval['notice_key'] ?? null) === null);

// Plugin without license unchanged
$noLic = birkly_marketplace_license_updates_allowed_for('birkly-events', '');
$assert('no license_ref unchanged', !empty($noLic['allowed']));

// installation_id on status calls
$seenQueries = [];
birkly_marketplace_license_status_check_now('ABCD', 'birkly-commerce');
$last = $seenQueries[count($seenQueries) - 1] ?? [];
$assert('status sends installation_id', ($last['installation_id'] ?? '') === 'inst_test_license_status');
$assert('status omits site_url', !array_key_exists('site_url', $last));

// check_plugin_update uses grace gate (not immediate ops fail)
lic_monitor_seed('ABCD', [
    'license_ref' => 'ABCD',
    'offer_slug' => 'birkly-commerce',
    'plugin_name' => 'Birkly Commerce',
    'last_success_at' => gmdate('c', $baseNow),
    'last_ops_status' => 'active',
    'last_check_reachable' => true,
    'first_failure_at' => gmdate('c', $baseNow + 86400),
    'pricing_model' => 'subscription',
]);
$GLOBALS['birkly_license_status_now'] = $baseNow + (8 * 86400);
unset($statusResponses['ABCD']);
$GLOBALS['birkly_marketplace_mock_handler'] = static function (): array {
    return ['ok' => false, 'status' => 0, 'data' => null, 'error' => 'down'];
};
$update = birkly_marketplace_check_plugin_update('birkly-commerce', '1.0.0', 'ABCD');
$assert('update check respects grace despite verify fail', empty($update['license_lapsed']));

unset(
    $GLOBALS['birkly_marketplace_mock_handler'],
    $GLOBALS['__birkly_marketplace_settings_dir'],
    $GLOBALS['__birkly_plugins_dir'],
    $GLOBALS['__birkly_installation_id'],
    $GLOBALS['birkly_license_status_now'],
    $GLOBALS['birkly_plugins']
);

fwrite(STDOUT, "\nmarketplace_license_status_monitor_test: " . ($failures === 0 ? "PASS\n" : "FAIL ($failures)\n"));
exit($failures === 0 ? 0 : 1);