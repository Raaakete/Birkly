<?php
/**
 * P106 — periodic ops license status checks, 14-day offline grace, admin notices.
 *
 * Storage is installation-local only (no site URLs or buyer data).
 */

declare(strict_types=1);

const BIRKLY_LICENSE_STATUS_GRACE_SECONDS = 14 * 86400;
const BIRKLY_LICENSE_STATUS_CHECK_INTERVAL = 86400;
const BIRKLY_LICENSE_STATUS_NOTICE_SOFT_DAYS = 7;
const BIRKLY_LICENSE_STATUS_NOTICE_URGENT_DAYS = 13;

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

function birkly_marketplace_license_status_active_ops_statuses(): array
{
    return ['active', 'trialing', 'grace'];
}

function birkly_marketplace_license_status_is_perpetual_free(array $row): bool
{
    $model = strtolower(trim((string) ($row['pricing_model'] ?? '')));
    $endsAt = trim((string) ($row['ends_at'] ?? ''));
    if ($model !== 'free') {
        return false;
    }

    return $endsAt === '';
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
 * @return array{ok: bool, reachable: bool, active: bool, status?: string, pricing_model?: string, ends_at?: ?string, error?: string, code?: string}
 */
function birkly_marketplace_license_status_query_ops(string $offerSlug, string $licenseRef): array
{
    require_once dirname(__DIR__) . '/marketplace.php';

    $licenseRef = strtoupper(trim($licenseRef));
    $offerSlug = trim($offerSlug);
    $installId = birkly_installation_id();

    $response = birkly_marketplace_request('GET', '/api/v1/licenses/status', null, [
        'license_ref' => $licenseRef,
        'offer_slug' => $offerSlug,
        'installation_id' => $installId,
    ]);

    if (!is_array($response['data'] ?? null)) {
        return [
            'ok' => false,
            'reachable' => false,
            'active' => false,
            'error' => $response['error'] ?? 'License status check failed',
            'code' => 'status_failed',
        ];
    }

    $data = $response['data'];
    if (empty($data['ok'])) {
        $status = (string) ($data['status'] ?? 'inactive');
        $activeStatuses = birkly_marketplace_license_status_active_ops_statuses();

        return [
            'ok' => true,
            'reachable' => true,
            'active' => in_array($status, $activeStatuses, true),
            'status' => $status,
            'pricing_model' => (string) ($data['pricing_model'] ?? 'one_time'),
            'ends_at' => isset($data['ends_at']) ? (string) $data['ends_at'] : null,
            'error' => in_array($status, $activeStatuses, true)
                ? null
                : birkly_marketplace_error_message($status),
            'code' => (string) ($data['error'] ?? $status),
        ];
    }

    $status = (string) ($data['status'] ?? 'active');
    $activeStatuses = birkly_marketplace_license_status_active_ops_statuses();

    return [
        'ok' => true,
        'reachable' => true,
        'active' => in_array($status, $activeStatuses, true),
        'status' => $status,
        'pricing_model' => (string) ($data['pricing_model'] ?? 'one_time'),
        'ends_at' => isset($data['ends_at']) ? (string) $data['ends_at'] : null,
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
    $row['last_check_reachable'] = !empty($ops['reachable']);

    if (!empty($ops['reachable']) && !empty($ops['ok'])) {
        $row['last_ops_status'] = (string) ($ops['status'] ?? 'unknown');
        $row['pricing_model'] = (string) ($ops['pricing_model'] ?? 'one_time');
        $row['ends_at'] = $ops['ends_at'] ?? null;
        if (!empty($ops['active'])) {
            $row['last_success_at'] = gmdate('c', $now);
            unset($row['first_failure_at']);
        } else {
            $row['first_failure_at'] = gmdate('c', $now);
        }
    } elseif (empty($ops['reachable'])) {
        $row['first_failure_at'] = $row['first_failure_at'] ?? gmdate('c', $now);
    }

    $state['licenses'][$ref] = $row;
    birkly_marketplace_license_status_save_state($state);

    return $row;
}

/**
 * @return array{checked: int, results: list<array<string, mixed>>}
 */
function birkly_marketplace_license_status_run_all(bool $force = false): array
{
    $state = birkly_marketplace_license_status_load_state();
    $now = birkly_license_status_now();
    $lastRun = strtotime((string) ($state['scheduler']['last_run_at'] ?? '')) ?: 0;
    if (!$force && $lastRun > 0 && ($now - $lastRun) < BIRKLY_LICENSE_STATUS_CHECK_INTERVAL) {
        return ['checked' => 0, 'results' => [], 'skipped' => true];
    }

    $results = [];
    foreach (birkly_marketplace_license_status_targets() as $target) {
        $ops = birkly_marketplace_license_status_query_ops($target['offer_slug'], $target['license_ref']);
        $stored = birkly_marketplace_license_status_apply_check($target, $ops);
        $eval = birkly_marketplace_license_status_evaluate($stored);
        $results[] = array_merge($eval, [
            'license_ref' => $target['license_ref'],
            'offer_slug' => $target['offer_slug'],
            'ops_reachable' => !empty($ops['reachable']),
            'ops_active' => !empty($ops['active']),
        ]);
    }

    $state = birkly_marketplace_license_status_load_state();
    $state['scheduler']['last_run_at'] = gmdate('c', $now);
    birkly_marketplace_license_status_save_state($state);

    return ['checked' => count($results), 'results' => $results, 'skipped' => false];
}

function birkly_marketplace_license_status_maybe_run_scheduled(): void
{
  if (birkly_marketplace_license_status_targets() === []) {
    return;
  }

  try {
    birkly_marketplace_license_status_run_all(false);
  } catch (Throwable $e) {
    error_log('birkly_marketplace_license_status_run_all: ' . $e->getMessage());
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
 *   perpetual_free: bool,
 *   ops_inactive: bool
 * }
 */
function birkly_marketplace_license_status_evaluate(array $stored): array
{
    $now = birkly_license_status_now();
    if (birkly_marketplace_license_status_is_perpetual_free($stored)) {
        return [
            'updates_allowed' => true,
            'notice_level' => null,
            'notice_key' => null,
            'notice_params' => [],
            'grace_ends_at' => null,
            'perpetual_free' => true,
            'ops_inactive' => false,
        ];
    }

    $lastSuccess = strtotime((string) ($stored['last_success_at'] ?? '')) ?: 0;
    $lastStatus = strtolower(trim((string) ($stored['last_ops_status'] ?? '')));
    $activeStatuses = birkly_marketplace_license_status_active_ops_statuses();
    $pluginLabel = (string) ($stored['plugin_name'] ?? $stored['offer_slug'] ?? 'plugin');

    $graceEndsAt = $lastSuccess > 0 ? gmdate('c', $lastSuccess + BIRKLY_LICENSE_STATUS_GRACE_SECONDS) : null;
    $reachable = !empty($stored['last_check_reachable']);
    $opsInactive = $reachable && $lastStatus !== '' && !in_array($lastStatus, $activeStatuses, true);

    if ($opsInactive) {
        return [
            'updates_allowed' => false,
            'notice_level' => 'error',
            'notice_key' => 'hub_license_status_invalid',
            'notice_params' => ['plugin' => $pluginLabel],
            'grace_ends_at' => $graceEndsAt,
            'perpetual_free' => false,
            'ops_inactive' => true,
        ];
    }

    if ($lastSuccess === 0) {
        return [
            'updates_allowed' => true,
            'notice_level' => null,
            'notice_key' => null,
            'notice_params' => [],
            'grace_ends_at' => null,
            'perpetual_free' => false,
            'ops_inactive' => false,
        ];
    }

    $elapsed = $now - $lastSuccess;
    $params = ['plugin' => $pluginLabel];
    if ($graceEndsAt !== null) {
        $params['date'] = date('M j, Y', strtotime($graceEndsAt) ?: $now);
    }

    if ($elapsed > BIRKLY_LICENSE_STATUS_GRACE_SECONDS) {
        return [
            'updates_allowed' => false,
            'notice_level' => 'error',
            'notice_key' => 'hub_license_status_invalid',
            'notice_params' => ['plugin' => $pluginLabel],
            'grace_ends_at' => $graceEndsAt,
            'perpetual_free' => false,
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
        'perpetual_free' => false,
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
    $fallback = 'No valid license for ' . $pluginLabel . '. The plugin keeps working, but updates are paused.';
    $message = birkly_translate_with_fallback(
        'admin.hub_license_status_invalid',
        $fallback,
        ['plugin' => $pluginLabel]
    );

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
        $message = $key === 'hub_license_status_unreachable'
            ? __('admin.hub_license_status_unreachable', $params)
            : __('admin.hub_license_status_invalid', $params);
        $notices[] = [
            'level' => (string) $eval['notice_level'],
            'message' => $message,
            'license_ref' => (string) $ref,
            'offer_slug' => (string) ($row['offer_slug'] ?? ''),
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
            'ops_reachable' => !empty($ops['reachable']),
            'ops_active' => !empty($ops['active']),
            'ops_status' => $ops['status'] ?? null,
            'stored' => $stored,
        ]),
    ];
}