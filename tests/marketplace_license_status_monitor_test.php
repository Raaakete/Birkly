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
];

function lic_mock_response(?array $data, int $httpStatus = 200, bool $transportOk = true): array
{
    return [
        'ok' => $transportOk && $httpStatus >= 200 && $httpStatus < 300,
        'status' => $httpStatus,
        'data' => $data,
        'error' => $transportOk ? null : 'transport error',
    ];
}

function lic_monitor_seed(string $ref, array $row): void
{
    $state = birkly_marketplace_license_status_load_state();
    $state['licenses'][$ref] = $row;
    birkly_marketplace_license_status_save_state($state);
}

$statusResponses = [];
$GLOBALS['birkly_marketplace_mock_handler'] = static function (string $method, string $path, ?array $body, array $query) use (&$statusResponses): array {
    if ($method === 'GET' && $path === '/api/v1/licenses/status') {
        $ref = strtoupper((string) ($query['license_ref'] ?? ''));
        if (isset($statusResponses[$ref])) {
            return $statusResponses[$ref];
        }
        return lic_mock_response(null, 0, false);
    }
    return lic_mock_response(['ok' => true]);
};

function lic_definitive_usable(array $extra = []): array
{
    return lic_mock_response(array_merge([
        'ok' => true,
        'status' => 'active',
        'usable' => true,
        'pricing_model' => 'subscription',
        'perpetual' => false,
    ], $extra));
}

// Active license
$statusResponses['ABCD'] = lic_definitive_usable();
$check = birkly_marketplace_license_status_check_now('ABCD', 'birkly-commerce');
$assert('active check succeeds', !empty($check['ok']));
$assert('active allows updates', !empty($check['result']['updates_allowed']));
$assert('active has no notice', ($check['result']['notice_key'] ?? null) === null);

// usable:false with status active — immediate pause
lic_monitor_seed('ABCD', []);
$statusResponses['ABCD'] = lic_mock_response([
    'ok' => true,
    'status' => 'active',
    'usable' => false,
    'pricing_model' => 'subscription',
]);
$paused = birkly_marketplace_license_status_check_now('ABCD', 'birkly-commerce');
$assert('usable false pauses despite status active', empty($paused['result']['updates_allowed']));

// 429 / 500 / invalid JSON → grace (no immediate pause)
lic_monitor_seed('ABCD', [
    'license_ref' => 'ABCD',
    'offer_slug' => 'birkly-commerce',
    'plugin_name' => 'Birkly Commerce',
    'last_success_at' => gmdate('c', $baseNow),
    'last_check_outcome' => 'definitive_usable',
    'perpetual' => false,
    'first_failure_at' => gmdate('c', $baseNow + 3600),
]);
$statusResponses['ABCD'] = lic_mock_response(['ok' => false, 'error' => 'rate_limited'], 429, false);
$GLOBALS['birkly_license_status_now'] = $baseNow + 3600;
$r429 = birkly_marketplace_license_status_check_now('ABCD', 'birkly-commerce');
$assert('429 keeps updates during grace', !empty($r429['result']['updates_allowed']));

$statusResponses['ABCD'] = lic_mock_response(['ok' => false, 'error' => 'server_error'], 500, false);
$r500 = birkly_marketplace_license_status_check_now('ABCD', 'birkly-commerce');
$assert('500 keeps updates during grace', !empty($r500['result']['updates_allowed']));

$statusResponses['ABCD'] = ['ok' => false, 'status' => 503, 'data' => null, 'error' => 'Invalid JSON'];
$rJson = birkly_marketplace_license_status_check_now('ABCD', 'birkly-commerce');
$assert('invalid JSON keeps updates during grace', !empty($rJson['result']['updates_allowed']));

// not_activated → unrecognized notice, no pause
lic_monitor_seed('ABCD', [
    'license_ref' => 'ABCD',
    'offer_slug' => 'birkly-commerce',
    'plugin_name' => 'Birkly Commerce',
    'last_success_at' => gmdate('c', $baseNow),
    'first_failure_at' => gmdate('c', $baseNow + 86400),
]);
$statusResponses['ABCD'] = lic_mock_response(['ok' => false, 'error' => 'not_activated', 'message' => 'not activated'], 400, false);
$GLOBALS['birkly_license_status_now'] = $baseNow + (8 * 86400);
$notAct = birkly_marketplace_license_status_check_now('ABCD', 'birkly-commerce');
$assert('not_activated stays allowed in grace', !empty($notAct['result']['updates_allowed']));
$assert('not_activated shows unrecognized notice', ($notAct['result']['notice_key'] ?? '') === 'hub_license_status_unrecognized');

lic_monitor_seed('NODATE', [
    'license_ref' => 'NODATE',
    'offer_slug' => 'birkly-commerce',
    'plugin_name' => 'Birkly Commerce',
    'last_unreachable_code' => 'license_not_found',
]);
$noDateEval = birkly_marketplace_license_status_evaluate(birkly_marketplace_license_status_row_for('NODATE', 'birkly-commerce'));
$assert('unrecognized without grace uses no_date key', ($noDateEval['notice_key'] ?? '') === 'hub_license_status_unrecognized_no_date');
if (!function_exists('__')) {
    require_once dirname(__DIR__) . '/core/i18n.php';
}
$noDateMsg = __('admin.hub_license_status_unrecognized_no_date', ['plugin' => 'Birkly Commerce']);
$assert('unrecognized without grace has no date placeholder', strpos($noDateMsg, '{date}') === false);

// Grace days 6/7/13/15
lic_monitor_seed('ABCD', [
    'license_ref' => 'ABCD',
    'offer_slug' => 'birkly-commerce',
    'plugin_name' => 'Birkly Commerce',
    'last_success_at' => gmdate('c', $baseNow),
    'first_failure_at' => gmdate('c', $baseNow + 86400),
    'last_unreachable_code' => '',
]);
$GLOBALS['birkly_license_status_now'] = $baseNow + (6 * 86400);
$eval6 = birkly_marketplace_license_status_evaluate(birkly_marketplace_license_status_row_for('ABCD', 'birkly-commerce'));
$assert('day 6 no notice', ($eval6['notice_key'] ?? null) === null);

$GLOBALS['birkly_license_status_now'] = $baseNow + (7 * 86400);
$eval7 = birkly_marketplace_license_status_evaluate(birkly_marketplace_license_status_row_for('ABCD', 'birkly-commerce'));
$assert('day 7 unreachable notice', ($eval7['notice_key'] ?? '') === 'hub_license_status_unreachable');

$GLOBALS['birkly_license_status_now'] = $baseNow + (13 * 86400);
$eval13 = birkly_marketplace_license_status_evaluate(birkly_marketplace_license_status_row_for('ABCD', 'birkly-commerce'));
$assert('day 13 urgent', ($eval13['notice_level'] ?? '') === 'urgent');

$GLOBALS['birkly_license_status_now'] = $baseNow + (15 * 86400);
$eval15 = birkly_marketplace_license_status_evaluate(birkly_marketplace_license_status_row_for('ABCD', 'birkly-commerce'));
$assert('day 15 paused', empty($eval15['updates_allowed']));

// Revoked definitive
$statusResponses['ABCD'] = lic_mock_response(['ok' => true, 'status' => 'revoked', 'usable' => false, 'pricing_model' => 'subscription']);
$revoked = birkly_marketplace_license_status_check_now('ABCD', 'birkly-commerce');
$assert('revoked definitive pauses', empty($revoked['result']['updates_allowed']));
$assert('plugin still active', !empty($birkly_plugins['birkly-commerce']['active']));

$statusResponses['ABCD'] = lic_mock_response(null, 0, false);
$opsDown = birkly_marketplace_license_status_check_now('ABCD', 'birkly-commerce');
$assert('revoked then unreachable stays paused', empty($opsDown['result']['updates_allowed']));
$assert('revoked then unreachable keeps invalid notice', ($opsDown['result']['notice_key'] ?? '') === 'hub_license_status_invalid');
$pausedRow = birkly_marketplace_license_status_row_for('ABCD', 'birkly-commerce');
$assert('revoked then unreachable keeps last_ops_usable false', ($pausedRow['last_ops_usable'] ?? null) === false);
$assert('revoked then unreachable records unreachable outcome', ($pausedRow['last_check_outcome'] ?? '') === 'unreachable');

// Recovery after reactivation clear + check
birkly_marketplace_license_status_on_activation('birkly-commerce', 'BIRKLY-AAAA-BBBB-CCCC-ABCD');
$statusResponses['ABCD'] = lic_definitive_usable();
$recovered = birkly_marketplace_license_status_check_now('ABCD', 'birkly-commerce');
$assert('recovery allows updates', !empty($recovered['result']['updates_allowed']));

// Perpetual flag — 30 days unreachable still allowed
$statusResponses['FREE1'] = lic_mock_response(null, 0, false);
$birkly_plugins['birkly-studio'] = [
    'id' => 'birkly-studio',
    'name' => 'Studio',
    'version' => '1.0.0',
    'active' => true,
    'license_ref' => 'FREE1',
    'marketplace_slug' => 'birkly-studio',
];
lic_monitor_seed('FREE1', []);
$statusResponses['FREE1'] = lic_definitive_usable(['perpetual' => true, 'pricing_model' => 'subscription']);
birkly_marketplace_license_status_check_now('FREE1', 'birkly-studio');
lic_monitor_seed('FREE1', array_merge(birkly_marketplace_license_status_row_for('FREE1', 'birkly-studio'), [
    'first_failure_at' => gmdate('c', $baseNow + 86400),
    'last_check_outcome' => 'unreachable',
]));
$GLOBALS['birkly_license_status_now'] = $baseNow + (30 * 86400);
$statusResponses['FREE1'] = lic_mock_response(null, 0, false);
$freeEval = birkly_marketplace_license_status_evaluate(birkly_marketplace_license_status_row_for('FREE1', 'birkly-studio'));
$assert('perpetual unreachable 30d still allowed', !empty($freeEval['updates_allowed']));
$assert('perpetual unreachable no notice', ($freeEval['notice_key'] ?? null) === null);

// Revoked perpetual free still pauses
$statusResponses['FREE1'] = lic_mock_response(['ok' => true, 'status' => 'revoked', 'usable' => false, 'perpetual' => true]);
$revFree = birkly_marketplace_license_status_check_now('FREE1', 'birkly-studio');
$assert('revoked perpetual pauses', empty($revFree['result']['updates_allowed']));

// installation_id sent
$seen = [];
$GLOBALS['birkly_marketplace_mock_handler'] = static function (string $method, string $path, ?array $body, array $query) use (&$seen): array {
    if ($path === '/api/v1/licenses/status') {
        $seen[] = $query;
        return lic_definitive_usable();
    }
    return lic_mock_response(['ok' => true]);
};
birkly_marketplace_license_status_check_now('ABCD', 'birkly-commerce');
$last = $seen[count($seen) - 1] ?? [];
$assert('installation_id sent', ($last['installation_id'] ?? '') === 'inst_test_license_status');
$assert('no site_url', !array_key_exists('site_url', $last));

require_once $root . '/core/entitlement_helper.php';

$activateCalls = 0;
$refreshTarget = [
    'license_ref' => 'ABCD',
    'offer_slug' => 'birkly-commerce',
    'plugin_id' => 'birkly-commerce',
    'plugin_name' => 'Birkly Commerce',
];
$issuedFresh = $baseNow - (2 * 86400);
$issuedStale = $baseNow - (10 * 86400);
$tokenBody = static function (int $issuedAt): string {
    $part = birkly_entitlement_base64url_encode((string) json_encode([
        'offer_slug' => 'birkly-commerce',
        'installation_id' => 'inst_test_license_status',
        'status' => 'active',
        'pricing_model' => 'one_time',
        'issued_at' => $issuedAt,
    ], JSON_THROW_ON_ERROR));

    return $part . '.' . str_repeat('b', 64);
};

birkly_marketplace_hub_licenses_reset();
birkly_marketplace_remember_hub_license(
    'birkly-commerce',
    'BIRKLY-AAAA-BBBB-CCCC-ABCD',
    $tokenBody($issuedStale),
    ['status' => 'active'],
    'Birkly Commerce',
    '1.0.0',
    'birkly-commerce',
    'old_v2_sig',
    'old_kid'
);

$GLOBALS['birkly_marketplace_mock_handler'] = static function (string $method, string $path, ?array $body, array $query) use (&$activateCalls, &$statusResponses, $tokenBody, $baseNow): array {
    if ($method === 'POST' && $path === '/api/v1/licenses/activate') {
        $activateCalls++;
        return lic_mock_response([
            'ok' => true,
            'code' => 'already_activated',
            'offer_slug' => 'birkly-commerce',
            'entitlement_token' => $tokenBody($baseNow),
            'entitlement_token_v2' => 'refreshed_v2_sig',
            'entitlement_kid' => 'refreshed_kid',
        ]);
    }
    if ($method === 'GET' && $path === '/api/v1/licenses/status') {
        $ref = strtoupper((string) ($query['license_ref'] ?? ''));
        if (isset($statusResponses[$ref])) {
            return $statusResponses[$ref];
        }
        return lic_mock_response(null, 0, false);
    }

    return lic_mock_response(['ok' => true]);
};

$activateCalls = 0;
$opsNotActivated = [
    'outcome' => 'unreachable',
    'definitive' => false,
    'code' => 'not_activated',
];
birkly_marketplace_refresh_entitlement_tokens_for_target($refreshTarget, $opsNotActivated);
$assert('deactivated / not_activated skips licenses/activate', $activateCalls === 0);

$activateCalls = 0;
$opsUsable = [
    'outcome' => 'definitive_usable',
    'definitive' => true,
    'usable' => true,
    'status' => 'active',
];
birkly_marketplace_refresh_entitlement_tokens_for_target($refreshTarget, $opsUsable);
$assert('usable status refresh calls activate', $activateCalls === 1);
$row = birkly_marketplace_load_hub_licenses()['birkly-commerce'] ?? [];
$assert('usable refresh stores new v2', ($row['entitlement_token_v2'] ?? '') === 'refreshed_v2_sig');

$GLOBALS['birkly_license_status_now'] = $baseNow;
birkly_marketplace_remember_hub_license(
    'birkly-commerce',
    'BIRKLY-AAAA-BBBB-CCCC-ABCD',
    $tokenBody($issuedFresh),
    ['status' => 'active'],
    'Birkly Commerce',
    '1.0.0',
    'birkly-commerce',
    'fresh_v2_sig',
    'fresh_kid'
);
$rowFresh = birkly_marketplace_load_hub_licenses()['birkly-commerce'] ?? [];
$assert(
    'fresh v2 hub row is young enough',
    birkly_marketplace_hub_license_v2_fresh_enough($rowFresh)
);
$activateCalls = 0;
birkly_marketplace_refresh_entitlement_tokens_for_target($refreshTarget, $opsUsable);
$assert('fresh v2 younger than 7 days skips activate', $activateCalls === 0);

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