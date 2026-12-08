<?php
/**
 * Admin health: verify private-files/ is not reachable over HTTP.
 */

declare(strict_types=1);

require_once __DIR__ . '/private_file_storage.php';
require_once __DIR__ . '/hosting_urls.php';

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
 * @return array{status:string,detail:string,canary?:string}
 */
function birkly_private_files_http_exposure_check(): array
{
    $ensure = birkly_private_files_ensure_storage();
    if (!$ensure['ok']) {
        return [
            'status' => 'degraded',
            'detail' => 'Private files storage is not writable.',
        ];
    }

    $canaryName = birkly_private_file_generate_id();
    $probeMarker = 'birkly-private-probe-' . $canaryName;
    $canaryPath = birkly_private_file_blob_path($canaryName);
    if (!is_dir(dirname($canaryPath))) {
        @mkdir(dirname($canaryPath), 0750, true);
    }
    if (file_put_contents($canaryPath, $probeMarker, LOCK_EX) === false) {
        return [
            'status' => 'degraded',
            'detail' => 'Could not write private files probe.',
        ];
    }

    $url = birkly_hosting_absolute_app_url('/private-files/files/' . rawurlencode($canaryName));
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
            if (preg_match('/^HTTP\/\d\.\d\s+(\d+)/', $raw, $m)) {
                $httpStatus = (int) $m[1];
            }
            $body = $raw;
        }
    }

    @unlink($canaryPath);

    $state = birkly_private_files_http_probe_classify($httpStatus, $body, $probeMarker);

    if ($state === 'exposed') {
        return [
            'status' => 'exposed',
            'detail' => 'Private files folder is reachable over HTTP. Update your web server configuration.',
            'canary' => $canaryName,
        ];
    }
    if ($state === 'unknown') {
        return [
            'status' => 'unknown',
            'detail' => "Couldn't verify that private files are protected. Check your web server configuration.",
        ];
    }

    return [
        'status' => 'ok',
        'detail' => 'Private files folder is not served over HTTP.',
    ];
}