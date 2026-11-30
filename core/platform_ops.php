<?php
/**
 * P34-M18 — Outbound Ops client (feedback relay already in api/feedback.php).
 */

declare(strict_types=1);

require_once __DIR__ . '/platform.php';
require_once __DIR__ . '/outbound_http.php';

function birkly_ops_installations_register_url(): string
{
    $config = birkly_platform_config();
    $fromConfig = trim((string) ($config['installations_register_url'] ?? ''));
    if ($fromConfig !== '') {
        return $fromConfig;
    }

    $env = trim((string) (getenv('BIRKLY_OPS_INSTALLATIONS_REGISTER_URL') ?: ''));
    if ($env !== '') {
        return $env;
    }

    $relay = birkly_feedback_relay_url();
    if ($relay !== '' && str_contains($relay, '/api/ops/v1/feedback')) {
        return str_replace('/api/ops/v1/feedback', '/api/ops/v1/installations/register', $relay);
    }

    // Fallback: owner installs on older CMS builds could have an empty relay URL while still
    // needing registration (P86 — provision feedback_relay_secret for Ops inbox).
    $defaultRelay = defined('BIRKLY_OPS_DEFAULT_FEEDBACK_RELAY_URL')
        ? BIRKLY_OPS_DEFAULT_FEEDBACK_RELAY_URL
        : 'https://ops.birkly.cloud/api/ops/v1/feedback';
    if (str_contains($defaultRelay, '/api/ops/v1/feedback')) {
        return str_replace('/api/ops/v1/feedback', '/api/ops/v1/installations/register', $defaultRelay);
    }

    return '';
}

function birkly_ops_updates_check_url(): string
{
    $config = birkly_platform_config();
    $fromConfig = trim((string) ($config['updates_url'] ?? ''));
    if ($fromConfig !== '') {
        return $fromConfig;
    }

    $env = trim((string) (getenv('BIRKLY_OPS_UPDATES_URL') ?: ''));
    if ($env !== '') {
        return $env;
    }

    $relay = birkly_feedback_relay_url();
    if ($relay !== '' && str_contains($relay, '/api/ops/v1/feedback')) {
        return str_replace('/api/ops/v1/feedback', '/api/ops/v1/releases/check', $relay);
    }

    if (birkly_is_platform_owner_install()) {
        return 'https://ops.birkly.cloud/api/ops/v1/releases/check';
    }

    return '';
}

function birkly_ops_release_channel(): string
{
    $config = birkly_platform_config();
    $channel = strtolower(trim((string) ($config['release_channel'] ?? '')));
    if ($channel === '') {
        $channel = strtolower(trim((string) (getenv('BIRKLY_RELEASE_CHANNEL') ?: '')));
    }
    if ($channel === '' || !in_array($channel, ['alpha', 'beta', 'stable'], true)) {
        require_once __DIR__ . '/birkly_paths.php';
        $defaultsPath = rtrim(birkly_project_root(), '/\\') . '/settings/birkly_ops_release_defaults.json';
        if (is_file($defaultsPath)) {
            $raw = file_get_contents($defaultsPath);
            $data = is_string($raw) ? json_decode($raw, true) : null;
            if (is_array($data)) {
                $fromZip = strtolower(trim((string) ($data['release_channel'] ?? '')));
                if (in_array($fromZip, ['alpha', 'beta', 'stable'], true)) {
                    $channel = $fromZip;
                }
            }
        }
    }
    if ($channel === '' || !in_array($channel, ['alpha', 'beta', 'stable'], true)) {
        $channel = 'stable';
    }
    return $channel;
}

function birkly_ops_request_signature(string $body): string
{
    $secret = birkly_feedback_relay_secret();
    return $secret !== '' ? hash_hmac('sha256', $body, $secret) : '';
}

/**
 * Installation id sent to Ops (register, feedback relay, update checks, diagnostics).
 * A configured install_id is kept. A CMS that already stored a relay secret
 * keeps its legacy host-based id (birkly_platform_install_id()) and signs with that secret
 * so Commerce licenses and existing Ops records stay aligned — no unified migration.
 * A new install uses birkly_installation_id() (inst_ + 32 hex chars).
 */
function birkly_ops_registration_install_id(): string
{
    $config = birkly_platform_config();
    $configured = trim((string) ($config['install_id'] ?? ''));
    if ($configured !== '') {
        return $configured;
    }

    if (birkly_feedback_relay_secret() !== '') {
        return birkly_platform_install_id();
    }

    if (!function_exists('birkly_installation_id')) {
        require_once __DIR__ . '/marketplace.php';
    }

    return birkly_installation_id();
}

/**
 * Register or refresh this CMS install on Ops (best-effort).
 * Persists per-install feedback_relay_secret when Ops returns one.
 *
 * Throttled by default so admin HTML is not blocked on every navigation.
 * Pass $force=true from explicit admin actions (e.g. feedback) when needed.
 *
 * @return string Per-install relay secret when registration succeeded and returned one (may already be persisted)
 */
function birkly_ops_register_installation(bool $force = false): string
{
    if (!birkly_ops_telemetry_enabled()) {
        return birkly_feedback_relay_secret();
    }

    $url = birkly_ops_installations_register_url();
    if ($url === '' || !function_exists('curl_init')) {
        return '';
    }

    require_once __DIR__ . '/birkly_paths.php';
    $stampFile = rtrim(birkly_project_root(), '/\\') . '/settings/.ops_register_stamp';
    $ttlSeconds = 6 * 60 * 60; // 6 hours
    if (!$force && is_file($stampFile) && (time() - (int) filemtime($stampFile)) < $ttlSeconds) {
        return birkly_feedback_relay_secret();
    }

    require_once __DIR__ . '/version.php';
    require_once __DIR__ . '/hosting_urls.php';
    require_once __DIR__ . '/hosting_probe.php';

    $hostingConfig = birkly_hosting_load();
    $deliveryProbe = birkly_delivery_probe(['deep' => false]);
    $installId = birkly_ops_registration_install_id();

    $payload = [
        'installation_id' => $installId,
        'cms_version' => class_exists('BirklyVersion') ? BirklyVersion::getCurrentVersion() : '0.0.0',
        'channel' => birkly_ops_release_channel(),
        'program_tier' => trim((string) (birkly_platform_config()['program_tier'] ?? 'closed_alpha')),
        'last_seen' => gmdate('c'),
        'public_site_mode' => (string) ($hostingConfig['public_site_mode'] ?? 'none'),
        'delivery_health_summary' => (string) ($deliveryProbe['overall'] ?? 'unknown'),
    ];
    $body = json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    if ($body === false) {
        return '';
    }

    $headers = ['Content-Type: application/json', 'Accept: application/json'];
    $sig = birkly_ops_request_signature($body);
    if ($sig !== '') {
        $headers[] = 'X-Birkly-Ops-Signature: ' . $sig;
    }

    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_POST => true,
        CURLOPT_POSTFIELDS => $body,
        CURLOPT_HTTPHEADER => $headers,
        CURLOPT_RETURNTRANSFER => true,
        // Keep short: this runs on the admin request path when the stamp expires.
        CURLOPT_TIMEOUT => $force ? 6 : 3,
        CURLOPT_CONNECTTIMEOUT => $force ? 3 : 2,
    ]);
    birkly_outbound_curl_apply_transport_defaults($ch);
    $response = curl_exec($ch);
    $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $curlErr = curl_error($ch);
    curl_close($ch);

    if (!is_string($response) || $code < 200 || $code >= 300) {
        if ($force) {
            error_log(
                'ops register failed HTTP ' . $code .
                ' for install ' . $installId .
                ($curlErr !== '' ? (' curl=' . $curlErr) : '') .
                (is_string($response) ? (' body=' . substr($response, 0, 200)) : '')
            );
        }
        // Avoid hammering a dead endpoint on every page load.
        if (!$force) {
            @touch($stampFile);
        }
        return '';
    }

    $data = json_decode($response, true);
    if (!is_array($data) || empty($data['ok'])) {
        if ($force) {
            error_log(
                'ops register returned non-ok payload for install ' . $installId .
                (is_string($response) ? (' body=' . substr($response, 0, 200)) : '')
            );
        }
        if (!$force) {
            @touch($stampFile);
        }
        return '';
    }

    @touch($stampFile);

    $installation = is_array($data['installation'] ?? null) ? $data['installation'] : [];
    $relaySecret = trim((string) ($installation['feedback_relay_secret'] ?? ''));
    if ($relaySecret !== '' && birkly_feedback_relay_secret() === '') {
        $persist = ['feedback_relay_secret' => $relaySecret];
        if (trim((string) (birkly_platform_config()['install_id'] ?? '')) === '') {
            $persist['install_id'] = $installId;
        }
        birkly_platform_persist_config($persist);
    } elseif ($force && $relaySecret === '' && birkly_feedback_relay_secret() === '') {
        error_log('ops register ok but no feedback_relay_secret for install ' . $installId);
    }

    return $relaySecret !== '' ? $relaySecret : birkly_feedback_relay_secret();
}

/**
 * Query parameters for Ops releases/check (testable; no network).
 *
 * @return array<string, string>
 */
function birkly_ops_updates_check_query_params(string $currentVersion): array
{
    $query = [
        'channel' => birkly_ops_release_channel(),
        'version' => $currentVersion,
    ];
    if (birkly_ops_telemetry_enabled()) {
        $query['installation_id'] = birkly_ops_registration_install_id();
    }

    return $query;
}

/**
 * @return array<string, mixed>|null Ops release check payload or null when not configured / failed
 */
function birkly_ops_check_updates(string $currentVersion): ?array
{
    if (isset($GLOBALS['birkly_ops_check_updates_override']) && is_callable($GLOBALS['birkly_ops_check_updates_override'])) {
        return ($GLOBALS['birkly_ops_check_updates_override'])($currentVersion);
    }

    $baseUrl = birkly_ops_updates_check_url();
    if ($baseUrl === '' || !function_exists('curl_init')) {
        return null;
    }

    $query = http_build_query(birkly_ops_updates_check_query_params($currentVersion));
    $url = str_contains($baseUrl, '?') ? $baseUrl . '&' . $query : $baseUrl . '?' . $query;

    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_HTTPGET => true,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT => 8,
        CURLOPT_CONNECTTIMEOUT => 4,
        CURLOPT_HTTPHEADER => ['Accept: application/json'],
    ]);
    birkly_outbound_curl_apply_transport_defaults($ch);
    $response = curl_exec($ch);
    $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    curl_close($ch);

    if (!is_string($response) || $code < 200 || $code >= 300) {
        return null;
    }

    $data = json_decode($response, true);
    if (!is_array($data) || empty($data['ok'])) {
        return null;
    }

    return $data;
}

/**
 * Diagnostics for Settings / developer tools (no secrets returned).
 *
 * @return array<string, mixed>
 */
function birkly_ops_relay_status(bool $forceRegister = false): array
{
    $installId = birkly_ops_registration_install_id();
    $status = [
        'installation_id' => $installId,
        'relay_url' => birkly_feedback_relay_url(),
        'register_url' => birkly_ops_installations_register_url(),
        'has_relay_secret' => birkly_feedback_relay_secret() !== '',
        'owner_mode' => birkly_is_platform_owner_install(),
        'feedback_ui_enabled' => birkly_feedback_submit_ui_enabled(),
        'ops_telemetry_enabled' => birkly_ops_telemetry_enabled(),
    ];

    if ($forceRegister && birkly_ops_telemetry_enabled()) {
        $provisioned = birkly_ops_register_installation(true);
        $status['register_attempted'] = true;
        $status['register_provisioned_secret'] = $provisioned !== '';
        $status['has_relay_secret'] = birkly_feedback_relay_secret() !== '';
    }

    $opsHealthUrl = 'https://ops.birkly.cloud/health';
    if (!function_exists('curl_init')) {
        $status['ops_reachable'] = false;
        $status['ops_health_error'] = 'curl extension missing';
        return $status;
    }

    $ch = curl_init($opsHealthUrl);
    curl_setopt_array($ch, [
        CURLOPT_HTTPGET => true,
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT => 6,
        CURLOPT_CONNECTTIMEOUT => 3,
        CURLOPT_HTTPHEADER => ['Accept: application/json'],
    ]);
    birkly_outbound_curl_apply_transport_defaults($ch);
    $response = curl_exec($ch);
    $code = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $curlErr = curl_error($ch);
    curl_close($ch);

    $status['ops_reachable'] = is_string($response) && $code >= 200 && $code < 300;
    $status['ops_health_http'] = $code;
    if ($curlErr !== '') {
        $status['ops_health_error'] = $curlErr;
    }

    return $status;
}
