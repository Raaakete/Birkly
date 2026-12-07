<?php
/**
 * P106 — periodic ops license status checks, 14-day offline grace, admin notices.
 */

declare(strict_types=1);

const BIRKLY_LICENSE_STATUS_GRACE_SECONDS = 14 * 86400;
const BIRKLY_ENTITLEMENT_TOKEN_REFRESH_MIN_INTERVAL = 7 * 86400;
const BIRKLY_LICENSE_STATUS_CHECK_INTERVAL = 86400;
const BIRKLY_LICENSE_STATUS_NOTICE_SOFT_DAYS = 7;
const BIRKLY_LICENSE_STATUS_NOTICE_URGENT_DAYS = 13;
const BIRKLY_LICENSE_STATUS_HTTP_TIMEOUT = 5;

/** @var list<string> */
const BIRKLY_LICENSE_STATUS_RECOGNITION_ERRORS = [
    'license_not_found',
    'not_activated',
    'offer_mismatch',
];

function birkly_license_status_now(): int
{
    if (isset($GLOBALS['birkly_license_status_now']) && is_numeric($GLOBALS['birkly_license_status_now'])) {
        return (int) $GLOBALS['birkly_license_status_now'];
    }

    return time();
}

function birkly_marketplace_license_status_state_path(): string
{
    require_once dirname(__DIR__, 2) . '/api/storage.php';

    return rtrim(birkly_marketplace_settings_dir(), '/\\') . '/license_status_checks.json';
}

function birkly_marketplace_license_status_lock_path(): string
{
    return rtrim(birkly_marketplace_settings_dir(), '/\\') . '/license_status_checks.lock';
}

/**
 * @return array{scheduler: array{last_run_at?: string}, licenses: array<string, array<string, mixed>>}
 */
function birkly_marketplace_license_status_load_state(): array
{
    if (isset($GLOBALS['__birkly_license_status_state']) && is_array($GLOBALS['__birkly_license_status_state'])) {
        return $GLOBALS['__birkly_license_status_state'];
    }

    $path = birkly_marketplace_license_status_state_path();
    $data = [];
    if (is_readable($path)) {
        $decoded = json_decode((string) file_get_contents($path), true);
        if (is_array($decoded)) {
            $data = $decoded;
        }
    }

    if (!isset($data['licenses']) || !is_array($data['licenses'])) {
        $data['licenses'] = [];
    }
    if (!isset($data['scheduler']) || !is_array($data['scheduler'])) {
        $data['scheduler'] = [];
    }

    $GLOBALS['__birkly_license_status_state'] = $data;

    return $data;
}

/**
 * @param array{scheduler?: array<string, mixed>, licenses?: array<string, array<string, mixed>>} $state
 */
function birkly_marketplace_license_status_save_state(array $state): void
{
    if (!isset($state['licenses']) || !is_array($state['licenses'])) {
        $state['licenses'] = [];
    }
    if (!isset($state['scheduler']) || !is_array($state['scheduler'])) {
        $state['scheduler'] = [];
    }

    $GLOBALS['__birkly_license_status_state'] = $state;
    $path = birkly_marketplace_license_status_state_path();
    $dir = dirname($path);
    if (!is_dir($dir)) {
        mkdir($dir, 0755, true);
    }

    file_put_contents(
        $path,
        json_encode($state, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . "\n",
        LOCK_EX
    );
}

function birkly_marketplace_license_status_reset(): void
{
    unset($GLOBALS['__birkly_license_status_state']);
}

function birkly_marketplace_license_status_is_perpetual(array $row): bool
{
    if (!empty($row['perpetual'])) {
        return true;
    }

    return birkly_marketplace_license_status_is_perpetual_free($row);
}

function birkly_marketplace_license_status_is_perpetual_free(array $row): bool
{
    $model = strtolower(trim((string) ($row['pricing_model'] ?? '')));
    $endsAt = trim((string) ($row['ends_at'] ?? ''));

    return $model === 'free' && $endsAt === '';
}

/**
 * @return list<array{license_ref: string, offer_slug: string, plugin_id?: string, plugin_name?: string}>
 */
function birkly_marketplace_license_status_targets(): array
{
    birkly_marketplace_ensure_plugins_core();
    require_once __DIR__ . '/hub_licenses.php';

    $targets = [];
    $byRef = [];

    foreach (get_all_plugins() as $id => $plugin) {
        if (!is_array($plugin)) {
            continue;
        }
        $licenseRef = strtoupper(trim((string) ($plugin['license_ref'] ?? '')));
        if ($licenseRef === '') {
            continue;
        }
        $offerSlug = birkly_marketplace_plugin_offer_slug((string) $id, $plugin);
        if ($offerSlug === '') {
            continue;
        }
        $byRef[$licenseRef] = [
            'license_ref' => $licenseRef,
            'offer_slug' => $offerSlug,
            'plugin_id' => (string) $id,
            'plugin_name' => (string) ($plugin['name'] ?? $id),
        ];
    }

    foreach (birkly_marketplace_load_hub_licenses() as $slug => $row) {
        if (!is_array($row)) {
            continue;
        }
        $licenseRef = strtoupper(trim((string) ($row['license_ref'] ?? '')));
        $offerSlug = trim((string) ($row['offer_slug'] ?? $slug));
        if ($licenseRef === '' || $offerSlug === '') {
            continue;
        }
        if (!isset($byRef[$licenseRef])) {
            $byRef[$licenseRef] = [
                'license_ref' => $licenseRef,
                'offer_slug' => $offerSlug,
                'plugin_id' => isset($row['plugin_id']) ? (string) $row['plugin_id'] : '',
                'plugin_name' => (string) ($row['title'] ?? $offerSlug),
            ];
        }
    }

    foreach ($byRef as $target) {
        $targets[] = $target;
    }

    return $targets;
}

/**
 * @return array{
 *   outcome: string,
 *   definitive?: bool,
 *   usable?: bool,
 *   status?: string,
 *   perpetual?: bool,
 *   pricing_model?: string,
 *   code?: string,
 *   error?: string,
 *   http_status?: int
 * }
 */
function birkly_marketplace_license_status_query_ops(string $offerSlug, string $licenseRef): array
{
    require_once dirname(__DIR__) . '/marketplace.php';

    $licenseRef = strtoupper(trim($licenseRef));
    $offerSlug = trim($offerSlug);
    $installId = birkly_installation_id();

    $response = birkly_marketplace_request(
        'GET',
        '/api/v1/licenses/status',
        null,
        [
            'license_ref' => $licenseRef,
            'offer_slug' => $offerSlug,
            'installation_id' => $installId,
        ],
        false,
        BIRKLY_LICENSE_STATUS_HTTP_TIMEOUT
    );

    $httpStatus = (int) ($response['status'] ?? 0);
    $data = is_array($response['data'] ?? null) ? $response['data'] : null;

    if ($data === null) {
        return [
            'outcome' => 'unreachable',
            'definitive' => false,
            'code' => 'status_failed',
            'error' => $response['error'] ?? 'License status check failed',
            'http_status' => $httpStatus,
        ];
    }

    if ($httpStatus === 200 && !empty($data['ok'])) {
        $usable = ($data['usable'] ?? false) === true;

        return [
            'outcome' => $usable ? 'definitive_usable' : 'definitive_not_usable',
            'definitive' => true,
            'usable' => $usable,
            'status' => (string) ($data['status'] ?? 'active'),
            'perpetual' => !empty($data['perpetual']),
            'pricing_model' => (string) ($data['pricing_model'] ?? 'one_time'),
            'http_status' => $httpStatus,
        ];
    }

    $code = (string) ($data['error'] ?? 'status_failed');

    return [
        'outcome' => 'unreachable',
        'definitive' => false,
        'code' => $code,
        'error' => (string) ($data['message'] ?? $response['error'] ?? 'License status check failed'),
        'http_status' => $httpStatus,
    ];
}

/**
 * @param array{license_ref: string, offer_slug: string, plugin_id?: string, plugin_name?: string} $target
 * @return array<string, mixed>
 */
function birkly_marketplace_license_status_apply_check(array $target, array $ops): array
{
    $state = birkly_marketplace_license_status_load_state();
    $ref = strtoupper(trim((string) $target['license_ref']));
    $now = birkly_license_status_now();
    $row = is_array($state['licenses'][$ref] ?? null) ? $state['licenses'][$ref] : [];
    $row['license_ref'] = $ref;
    $row['offer_slug'] = (string) $target['offer_slug'];
    if (!empty($target['plugin_id'])) {
        $row['plugin_id'] = (string) $target['plugin_id'];
    }
    if (!empty($target['plugin_name'])) {
        $row['plugin_name'] = (string) $target['plugin_name'];
    }
    $row['last_check_at'] = gmdate('c', $now);
    $row['last_check_outcome'] = (string) ($ops['outcome'] ?? 'unreachable');

    $outcome = (string) ($ops['outcome'] ?? 'unreachable');
    if ($outcome === 'definitive_usable') {
        $row['last_success_at'] = gmdate('c', $now);
        $row['last_ops_usable'] = true;
        $row['perpetual'] = !empty($ops['perpetual']);
        $row['pricing_model'] = (string) ($ops['pricing_model'] ?? $row['pricing_model'] ?? 'one_time');
        $row['last_ops_status'] = (string) ($ops['status'] ?? 'active');
        unset($row['first_failure_at'], $row['last_unreachable_code']);
    } elseif ($outcome === 'definitive_not_usable') {
        $row['last_ops_usable'] = false;
        $row['perpetual'] = !empty($ops['perpetual']);
        $row['pricing_model'] = (string) ($ops['pricing_model'] ?? $row['pricing_model'] ?? 'one_time');
        $row['last_ops_status'] = (string) ($ops['status'] ?? 'inactive');
        $row['last_definitive_at'] = gmdate('c', $now);
    } else {
        $row['last_check_reachable'] = false;
        $row['first_failure_at'] = $row['first_failure_at'] ?? gmdate('c', $now);
        $code = (string) ($ops['code'] ?? '');
        if (in_array($code, BIRKLY_LICENSE_STATUS_RECOGNITION_ERRORS, true)) {
            $row['last_unreachable_code'] = $code;
        }
    }

    $state['licenses'][$ref] = $row;
    birkly_marketplace_license_status_save_state($state);

    return $row;
}

/**
 * @return array{checked: int, results: list<array<string, mixed>>, skipped?: bool}
 */
function birkly_marketplace_license_status_run_all(bool $force = false): array
{
    $state = birkly_marketplace_license_status_load_state();
    $now = birkly_license_status_now();
    $lastRun = strtotime((string) ($state['scheduler']['last_run_at'] ?? '')) ?: 0;
    if (!$force && $lastRun > 0 && ($now - $lastRun) < BIRKLY_LICENSE_STATUS_CHECK_INTERVAL) {
        return ['checked' => 0, 'results' => [], 'skipped' => true];
    }

    $targets = birkly_marketplace_license_status_targets();
    if ($targets === []) {
        return ['checked' => 0, 'results' => [], 'skipped' => true];
    }

    $results = [];
    foreach ($targets as $target) {
        $ops = birkly_marketplace_license_status_query_ops($target['offer_slug'], $target['license_ref']);
        $stored = birkly_marketplace_license_status_apply_check($target, $ops);
        birkly_marketplace_refresh_entitlement_tokens_for_target($target, $ops);
        $eval = birkly_marketplace_license_status_evaluate($stored);
        $results[] = array_merge($eval, [
            'license_ref' => $target['license_ref'],
            'offer_slug' => $target['offer_slug'],
            'ops_outcome' => $ops['outcome'] ?? null,
        ]);
    }

    $state = birkly_marketplace_license_status_load_state();
    $state['scheduler']['last_run_at'] = gmdate('c', $now);
    birkly_marketplace_license_status_save_state($state);

    return ['checked' => count($results), 'results' => $results, 'skipped' => false];
}

function birkly_marketplace_license_status_maybe_run_scheduled(): void
{
    $state = birkly_marketplace_license_status_load_state();
    $now = birkly_license_status_now();
    $lastRun = strtotime((string) ($state['scheduler']['last_run_at'] ?? '')) ?: 0;
    if ($lastRun > 0 && ($now - $lastRun) < BIRKLY_LICENSE_STATUS_CHECK_INTERVAL) {
        return;
    }

    $lockPath = birkly_marketplace_license_status_lock_path();
    $lockDir = dirname($lockPath);
    if (!is_dir($lockDir)) {
        mkdir($lockDir, 0755, true);
    }
    $lock = fopen($lockPath, 'c+');
    if ($lock === false || !flock($lock, LOCK_EX | LOCK_NB)) {
        if (is_resource($lock)) {
            fclose($lock);
        }
        return;
    }

    try {
        $state = birkly_marketplace_license_status_load_state();
        $lastRun = strtotime((string) ($state['scheduler']['last_run_at'] ?? '')) ?: 0;
        if ($lastRun > 0 && ($now - $lastRun) < BIRKLY_LICENSE_STATUS_CHECK_INTERVAL) {
            return;
        }
        birkly_marketplace_license_status_run_all(false);
    } catch (Throwable $e) {
        error_log('birkly_marketplace_license_status_run_all: ' . $e->getMessage());
    } finally {
        flock($lock, LOCK_UN);
        fclose($lock);
    }
}

/**
 * @param array<string, mixed> $stored
 * @return array{
 *   updates_allowed: bool,
 *   notice_level: ?string,
 *   notice_key: ?string,
 *   notice_params: array<string, mixed>,
 *   grace_ends_at: ?string,
 *   perpetual: bool,
 *   ops_inactive: bool
 * }
 */
function birkly_marketplace_license_status_evaluate(array $stored): array
{
    $now = birkly_license_status_now();
    $perpetual = birkly_marketplace_license_status_is_perpetual($stored);
    $pluginLabel = (string) ($stored['plugin_name'] ?? $stored['offer_slug'] ?? 'plugin');
    $lastSuccess = strtotime((string) ($stored['last_success_at'] ?? '')) ?: 0;
    $graceEndsAt = $lastSuccess > 0 ? gmdate('c', $lastSuccess + BIRKLY_LICENSE_STATUS_GRACE_SECONDS) : null;
    $params = ['plugin' => $pluginLabel];
    if ($graceEndsAt !== null) {
        $params['date'] = date('M j, Y', strtotime($graceEndsAt) ?: $now);
    }

    if (array_key_exists('last_ops_usable', $stored) && $stored['last_ops_usable'] === false) {
        return [
            'updates_allowed' => false,
            'notice_level' => 'error',
            'notice_key' => 'hub_license_status_invalid',
            'notice_params' => ['plugin' => $pluginLabel],
            'grace_ends_at' => $graceEndsAt,
            'perpetual' => $perpetual,
            'ops_inactive' => true,
        ];
    }

    if ($perpetual) {
        return [
            'updates_allowed' => true,
            'notice_level' => null,
            'notice_key' => null,
            'notice_params' => [],
            'grace_ends_at' => $graceEndsAt,
            'perpetual' => true,
            'ops_inactive' => false,
        ];
    }

    if ($lastSuccess === 0) {
        $recognition = (string) ($stored['last_unreachable_code'] ?? '');
        if (in_array($recognition, BIRKLY_LICENSE_STATUS_RECOGNITION_ERRORS, true)) {
            $noticeKey = 'hub_license_status_unrecognized_no_date';
            $noticeParams = ['plugin' => $pluginLabel];

            return [
                'updates_allowed' => true,
                'notice_level' => 'warning',
                'notice_key' => $noticeKey,
                'notice_params' => $noticeParams,
                'grace_ends_at' => null,
                'perpetual' => false,
                'ops_inactive' => false,
            ];
        }

        return [
            'updates_allowed' => true,
            'notice_level' => null,
            'notice_key' => null,
            'notice_params' => [],
            'grace_ends_at' => null,
            'perpetual' => false,
            'ops_inactive' => false,
        ];
    }

    $elapsed = $now - $lastSuccess;
    if ($elapsed > BIRKLY_LICENSE_STATUS_GRACE_SECONDS) {
        return [
            'updates_allowed' => false,
            'notice_level' => 'error',
            'notice_key' => 'hub_license_status_invalid',
            'notice_params' => ['plugin' => $pluginLabel],
            'grace_ends_at' => $graceEndsAt,
            'perpetual' => false,
            'ops_inactive' => false,
        ];
    }

    $recognition = (string) ($stored['last_unreachable_code'] ?? '');
    if (in_array($recognition, BIRKLY_LICENSE_STATUS_RECOGNITION_ERRORS, true)) {
        $noticeKey = $graceEndsAt === null
            ? 'hub_license_status_unrecognized_no_date'
            : 'hub_license_status_unrecognized';
        $noticeParams = $noticeKey === 'hub_license_status_unrecognized_no_date'
            ? ['plugin' => $pluginLabel]
            : $params;

        return [
            'updates_allowed' => true,
            'notice_level' => $elapsed >= (BIRKLY_LICENSE_STATUS_NOTICE_URGENT_DAYS * 86400) ? 'urgent' : 'warning',
            'notice_key' => $noticeKey,
            'notice_params' => $noticeParams,
            'grace_ends_at' => $graceEndsAt,
            'perpetual' => false,
            'ops_inactive' => false,
        ];
    }

    $daysWithoutSuccess = (int) floor($elapsed / 86400);
    $noticeLevel = null;
    $noticeKey = null;
    if ($daysWithoutSuccess >= BIRKLY_LICENSE_STATUS_NOTICE_URGENT_DAYS) {
        $noticeLevel = 'urgent';
        $noticeKey = 'hub_license_status_unreachable';
    } elseif ($daysWithoutSuccess >= BIRKLY_LICENSE_STATUS_NOTICE_SOFT_DAYS) {
        $noticeLevel = 'warning';
        $noticeKey = 'hub_license_status_unreachable';
    }

    $firstFailure = strtotime((string) ($stored['first_failure_at'] ?? '')) ?: 0;
    if ($noticeKey !== null && $firstFailure <= $lastSuccess) {
        $noticeLevel = null;
        $noticeKey = null;
    }

    return [
        'updates_allowed' => true,
        'notice_level' => $noticeLevel,
        'notice_key' => $noticeKey,
        'notice_params' => $params,
        'grace_ends_at' => $graceEndsAt,
        'perpetual' => false,
        'ops_inactive' => false,
    ];
}

function birkly_marketplace_license_status_row_for(string $licenseRef, string $offerSlug): array
{
    $licenseRef = strtoupper(trim($licenseRef));
    $state = birkly_marketplace_license_status_load_state();
    $row = is_array($state['licenses'][$licenseRef] ?? null) ? $state['licenses'][$licenseRef] : [];
    if ($row === []) {
        $row = [
            'license_ref' => $licenseRef,
            'offer_slug' => $offerSlug,
        ];
    }

    return $row;
}

function birkly_marketplace_license_status_clear_for_ref(string $licenseRef): void
{
    $licenseRef = strtoupper(trim($licenseRef));
    if ($licenseRef === '') {
        return;
    }
    $state = birkly_marketplace_license_status_load_state();
    unset($state['licenses'][$licenseRef]);
    birkly_marketplace_license_status_save_state($state);
}

/**
 * @param array{outcome?: string, usable?: bool, code?: string} $ops
 */
function birkly_marketplace_ops_allows_entitlement_token_refresh(array $ops): bool
{
    if (($ops['outcome'] ?? '') !== 'definitive_usable') {
        return false;
    }

    return ($ops['usable'] ?? false) === true;
}

/**
 * Read issued_at from a stored entitlement_token payload (unsigned decode).
 */
function birkly_marketplace_entitlement_token_issued_at(string $entitlementToken): ?int
{
    $entitlementToken = trim($entitlementToken);
    if ($entitlementToken === '' || !str_contains($entitlementToken, '.')) {
        return null;
    }
    [$payloadPart] = explode('.', $entitlementToken, 2);
    if (!function_exists('birkly_entitlement_base64url_decode')) {
        require_once dirname(__DIR__) . '/entitlement_helper.php';
    }
    $json = birkly_entitlement_base64url_decode($payloadPart);
    if ($json === false || $json === '') {
        return null;
    }
    $payload = json_decode($json, true);
    if (!is_array($payload)) {
        return null;
    }
    $issued = (int) ($payload['issued_at'] ?? 0);

    return $issued > 0 ? $issued : null;
}

function birkly_marketplace_hub_license_v2_fresh_enough(array $hubRow, ?int $now = null): bool
{
    if (trim((string) ($hubRow['entitlement_token_v2'] ?? '')) === '') {
        return false;
    }
    $issuedAt = birkly_marketplace_entitlement_token_issued_at((string) ($hubRow['entitlement_token'] ?? ''));
    if ($issuedAt === null) {
        return false;
    }
    $now = $now ?? birkly_license_status_now();

    return ($now - $issuedAt) < BIRKLY_ENTITLEMENT_TOKEN_REFRESH_MIN_INTERVAL;
}

/**
 * Re-issue entitlement_token(+v2) via licenses/activate (already_activated uses no extra seat).
 *
 * @param array{license_ref: string, offer_slug: string, plugin_id?: string, plugin_name?: string} $target
 * @param array{outcome?: string, usable?: bool, code?: string} $ops
 */
function birkly_marketplace_refresh_entitlement_tokens_for_target(array $target, array $ops): void
{
    if (!birkly_marketplace_ops_allows_entitlement_token_refresh($ops)) {
        return;
    }

    $offerSlug = trim((string) ($target['offer_slug'] ?? ''));
    if ($offerSlug === '') {
        return;
    }

    require_once __DIR__ . '/hub_licenses.php';
    $licenses = birkly_marketplace_load_hub_licenses();
    $row = $licenses[$offerSlug] ?? null;
    if (!is_array($row)) {
        return;
    }

    if (birkly_marketplace_hub_license_v2_fresh_enough($row)) {
        return;
    }

    $licenseKey = trim((string) ($row['license_key'] ?? ''));
    if ($licenseKey === '') {
        return;
    }

    $activation = birkly_marketplace_activate_license($licenseKey, ['offer_slug' => $offerSlug]);
    if (!($activation['ok'] ?? false)) {
        return;
    }

    $pluginId = trim((string) ($target['plugin_id'] ?? ''));
    if ($pluginId === '') {
        $pluginId = trim((string) ($row['plugin_id'] ?? ''));
    }

    birkly_marketplace_store_license_activation(
        $offerSlug,
        $licenseKey,
        $activation,
        (string) ($row['title'] ?? $offerSlug),
        (string) ($row['version'] ?? ''),
        $pluginId !== '' ? $pluginId : null
    );
}

function birkly_marketplace_license_status_on_activation(string $offerSlug, string $licenseKey): void
{
    $offerSlug = trim($offerSlug);
    $licenseKey = trim($licenseKey);
    if ($offerSlug === '' || $licenseKey === '') {
        return;
    }
    $ref = strtoupper(birkly_marketplace_license_ref($licenseKey));
    if ($ref === '') {
        return;
    }
    birkly_marketplace_license_status_clear_for_ref($ref);
    birkly_marketplace_license_status_check_now($ref, $offerSlug);
}

/**
 * @return array{allowed: bool, message?: string, code?: string, evaluation: array<string, mixed>}
 */
function birkly_marketplace_license_updates_allowed_for(string $offerSlug, string $licenseRef): array
{
    $licenseRef = strtoupper(trim($licenseRef));
    if ($licenseRef === '') {
        return [
            'allowed' => true,
            'evaluation' => ['updates_allowed' => true],
        ];
    }

    $row = birkly_marketplace_license_status_row_for($licenseRef, $offerSlug);
    $eval = birkly_marketplace_license_status_evaluate($row);
    if (!empty($eval['updates_allowed'])) {
        return ['allowed' => true, 'evaluation' => $eval];
    }

    if (!function_exists('birkly_translate_with_fallback')) {
        require_once dirname(__DIR__) . '/i18n.php';
    }
    $pluginLabel = (string) ($eval['notice_params']['plugin'] ?? $offerSlug);
    $noticeKey = (string) ($eval['notice_key'] ?? 'hub_license_status_invalid');
    $fallback = 'No valid license for ' . $pluginLabel . '. The plugin keeps working, but updates are paused.';
    $message = birkly_translate_with_fallback('admin.' . $noticeKey, $fallback, ['plugin' => $pluginLabel]);

    return [
        'allowed' => false,
        'code' => 'license_updates_paused',
        'message' => birkly_marketplace_error_message('license_updates_paused', $message),
        'evaluation' => $eval,
    ];
}

/**
 * @return list<array{level: string, message: string, license_ref: string, offer_slug: string}>
 */
function birkly_marketplace_license_status_admin_notices(): array
{
    $notices = [];
    $state = birkly_marketplace_license_status_load_state();
    foreach ($state['licenses'] as $ref => $row) {
        if (!is_array($row)) {
            continue;
        }
        $eval = birkly_marketplace_license_status_evaluate($row);
        if ($eval['notice_key'] === null || $eval['notice_level'] === null) {
            continue;
        }
        $key = (string) $eval['notice_key'];
        $params = is_array($eval['notice_params']) ? $eval['notice_params'] : [];
        $message = match ($key) {
            'hub_license_status_unreachable' => __('admin.hub_license_status_unreachable', $params),
            'hub_license_status_unrecognized' => __('admin.hub_license_status_unrecognized', $params),
            'hub_license_status_unrecognized_no_date' => __('admin.hub_license_status_unrecognized_no_date', $params),
            default => __('admin.hub_license_status_invalid', $params),
        };
        $notices[] = [
            'level' => (string) $eval['notice_level'],
            'message' => $message,
            'license_ref' => (string) $ref,
            'offer_slug' => (string) ($row['offer_slug'] ?? ''),
        ];
    }

    if (!function_exists('birkly_entitlement_admin_notices')) {
        require_once dirname(__DIR__) . '/entitlement_helper.php';
    }
    foreach (birkly_entitlement_admin_notices() as $notice) {
        $notices[] = [
            'level' => (string) ($notice['level'] ?? 'warning'),
            'message' => (string) ($notice['message'] ?? ''),
            'license_ref' => '',
            'offer_slug' => '',
        ];
    }

    return $notices;
}

/**
 * @return array{ok: bool, result?: array<string, mixed>, error?: string}
 */
function birkly_marketplace_license_status_check_now(string $licenseRef, string $offerSlug): array
{
    $licenseRef = strtoupper(trim($licenseRef));
    $offerSlug = trim($offerSlug);
    if ($licenseRef === '' || $offerSlug === '') {
        return ['ok' => false, 'error' => 'license_ref and offer_slug required'];
    }

    $target = [
        'license_ref' => $licenseRef,
        'offer_slug' => $offerSlug,
    ];
    foreach (birkly_marketplace_license_status_targets() as $row) {
        if ($row['license_ref'] === $licenseRef) {
            $target = $row;
            break;
        }
    }

    $ops = birkly_marketplace_license_status_query_ops($offerSlug, $licenseRef);
    $stored = birkly_marketplace_license_status_apply_check($target, $ops);
    $eval = birkly_marketplace_license_status_evaluate($stored);

    return [
        'ok' => true,
        'result' => array_merge($eval, [
            'license_ref' => $licenseRef,
            'offer_slug' => $offerSlug,
            'ops_outcome' => $ops['outcome'] ?? null,
            'ops_usable' => $ops['usable'] ?? null,
            'stored' => $stored,
        ]),
    ];
}