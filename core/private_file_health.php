<?php
/**
 * Admin health: verify private-files/ is not reachable over HTTP.
 * Live probes run only from admin; public /health reads cached results.
 */

declare(strict_types=1);

require_once __DIR__ . '/private_file_storage.php';
require_once __DIR__ . '/hosting_urls.php';
require_once __DIR__ . '/birkly_paths.php';

function birkly_private_files_http_probe_cache_path(): string
{
    return birkly_project_root() . '/cache/private_files_http_probe.json';
}

/**
 * Classify an HTTP probe of a private-files canary.
 *
 * @return 'ok'|'exposed'|'unknown'
 */
function birkly_private_files_http_probe_classify(int $httpStatus, string $body, string $probeMarker): string
{
    if ($httpStatus === 0) {
        return 'unknown';
    }
    if ($httpStatus === 200 && str_contains($body, $probeMarker)) {
        return 'exposed';
    }
    if ($httpStatus === 403 || $httpStatus === 404) {
        return 'ok';
    }

    return 'unknown';
}

/**
 * Last admin probe result for public health (no network, no canary writes).
 *
 * @return array{status:string,detail:string,checked_at?:string}
 */
function birkly_private_files_http_exposure_load(): array
{
    $path = birkly_private_files_http_probe_cache_path();
    if (!is_file($path)) {
        return [
            'status' => 'unknown',
            'detail' => 'Private files HTTP exposure has not been checked from admin yet.',
        ];
    }
    $data = json_decode((string) file_get_contents($path), true);
    if (!is_array($data)) {
        return [
            'status' => 'unknown',
            'detail' => 'Private files HTTP exposure check cache is invalid.',
        ];
    }
    $status = (string) ($data['status'] ?? 'unknown');
    if (!in_array($status, ['ok', 'exposed', 'unknown', 'degraded'], true)) {
        $status = 'unknown';
    }

    return [
        'status' => $status,
        'detail' => (string) ($data['detail'] ?? ''),
        'checked_at' => isset($data['checked_at']) ? (string) $data['checked_at'] : null,
    ];
}

/**
 * @param array{status:string,detail:string,canary?:string,checked_at?:string} $result
 */
function birkly_private_files_http_operations_blocked(): ?string
{
    $state = birkly_private_files_http_exposure_load();
    if (($state['status'] ?? '') === 'exposed') {
        return (string) ($state['detail'] !== ''
            ? $state['detail']
            : 'Private files are reachable over HTTP. Update your web server configuration.');
    }

    return null;
}

/**
 * @return array{status:int,body:string}
 */
function birkly_private_files_http_fetch(string $url): array
{
    $httpStatus = 0;
    $body = '';
    if (function_exists('curl_init')) {
        $ch = curl_init($url);
        if ($ch !== false) {
            curl_setopt_array($ch, [
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_FOLLOWLOCATION => false,
                CURLOPT_TIMEOUT => 5,
                CURLOPT_CONNECTTIMEOUT => 3,
                CURLOPT_PROTOCOLS => CURLPROTO_HTTP | CURLPROTO_HTTPS,
            ]);
            $body = (string) curl_exec($ch);
            $httpStatus = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
            curl_close($ch);
        }
    } else {
        $parts = parse_url($url);
        $host = (string) ($parts['host'] ?? '127.0.0.1');
        $port = (int) ($parts['port'] ?? 80);
        $path = (string) ($parts['path'] ?? '/');
        $fp = @fsockopen($host, $port, $errno, $errstr, 2);
        if ($fp) {
            fwrite($fp, "GET {$path} HTTP/1.0\r\nHost: {$host}\r\nConnection: close\r\n\r\n");
            $raw = stream_get_contents($fp);
            fclose($fp);
            if (preg_match('/^HTTP\/\d\.\d\s+(\d+)/', is_string($raw) ? $raw : '', $m)) {
                $httpStatus = (int) $m[1];
            }
            $body = is_string($raw) ? $raw : '';
        }
    }

    return ['status' => $httpStatus, 'body' => $body];
}

function birkly_private_files_http_exposure_save(array $result): void
{
    $dir = birkly_project_root() . '/cache';
    if (!is_dir($dir)) {
        @mkdir($dir, 0755, true);
    }
    $payload = [
        'status' => (string) ($result['status'] ?? 'unknown'),
        'detail' => (string) ($result['detail'] ?? ''),
        'checked_at' => (string) ($result['checked_at'] ?? gmdate('c')),
    ];
    if (!empty($result['canary'])) {
        $payload['canary'] = (string) $result['canary'];
    }
    $json = json_encode($payload, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
    if ($json !== false) {
        file_put_contents(birkly_private_files_http_probe_cache_path(), $json, LOCK_EX);
    }
}

/**
 * Run live HTTP probe (admin only) and persist the result.
 *
 * @return array{status:string,detail:string,canary?:string,checked_at?:string}
 */
function birkly_private_files_http_exposure_check(): array
{
    $ensure = birkly_private_files_ensure_storage();
    if (!$ensure['ok']) {
        $result = [
            'status' => 'degraded',
            'detail' => 'Private files storage is not writable.',
            'checked_at' => gmdate('c'),
        ];
        birkly_private_files_http_exposure_save($result);

        return $result;
    }

    $canaryName = birkly_private_file_generate_id();
    $probeMarker = 'birkly-private-probe-' . $canaryName;
    $canaryPath = birkly_private_file_blob_path($canaryName);
    if (!is_dir(dirname($canaryPath))) {
        @mkdir(dirname($canaryPath), 0750, true);
    }
    if (file_put_contents($canaryPath, $probeMarker, LOCK_EX) === false) {
        $result = [
            'status' => 'degraded',
            'detail' => 'Could not write private files probe.',
            'checked_at' => gmdate('c'),
        ];
        birkly_private_files_http_exposure_save($result);

        return $result;
    }

    $probePaths = [
        birkly_private_files_http_path_prefix() . 'files/' . rawurlencode($canaryName),
        birkly_private_files_http_path_prefix() . '.metadata.json',
        '/private-files/files/' . rawurlencode($canaryName),
        '/private-files/.metadata.json',
    ];
    $probePaths = array_values(array_unique($probePaths));
    $checkedAt = gmdate('c');
    $anyUnknown = false;
    foreach ($probePaths as $webPath) {
        $fetch = birkly_private_files_http_fetch(birkly_hosting_absolute_app_url($webPath));
        $httpStatus = (int) $fetch['status'];
        $body = $fetch['body'];
        if (str_contains($webPath, '.metadata')) {
            $state = ($httpStatus === 200) ? 'exposed' : birkly_private_files_http_probe_classify($httpStatus, $body, $probeMarker);
        } else {
            $state = birkly_private_files_http_probe_classify($httpStatus, $body, $probeMarker);
        }
        if ($state === 'exposed') {
            @unlink($canaryPath);
            $result = [
                'status' => 'exposed',
                'detail' => 'Private files are reachable over HTTP at ' . $webPath . '. Update your web server configuration.',
                'canary' => $canaryName,
                'checked_at' => $checkedAt,
            ];
            birkly_private_files_http_exposure_save($result);

            return $result;
        }
        if ($state === 'unknown') {
            $anyUnknown = true;
        }
    }

    @unlink($canaryPath);

    if ($anyUnknown) {
        $result = [
            'status' => 'unknown',
            'detail' => "Couldn't verify that private files are protected. Check your web server configuration.",
            'checked_at' => $checkedAt,
        ];
        birkly_private_files_http_exposure_save($result);

        return $result;
    }

    $result = [
        'status' => 'ok',
        'detail' => 'Private files folder is not served over HTTP.',
        'checked_at' => $checkedAt,
    ];
    birkly_private_files_http_exposure_save($result);

    return $result;
}