<?php
/**
 * Admin health: verify private-files/ is not reachable over HTTP.
 */

declare(strict_types=1);

require_once __DIR__ . '/private_file_storage.php';
require_once __DIR__ . '/hosting_urls.php';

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

    $token = bin2hex(random_bytes(8));
    $canaryName = '.probe-' . $token;
    $canaryPath = birkly_private_files_dir() . '/' . $canaryName;
    if (file_put_contents($canaryPath, 'probe', LOCK_EX) === false) {
        return [
            'status' => 'degraded',
            'detail' => 'Could not write private files probe.',
        ];
    }

    $url = birkly_url('/private-files/' . rawurlencode($canaryName));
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

    if ($httpStatus === 200 && str_contains($body, 'probe')) {
        return [
            'status' => 'error',
            'detail' => 'Private files folder is reachable over HTTP. Update your web server configuration.',
            'canary' => $canaryName,
        ];
    }

    return [
        'status' => 'ok',
        'detail' => 'Private files folder is not served over HTTP.',
    ];
}