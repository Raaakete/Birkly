<?php
/**
 * Built-in server router for Ops starters client tests.
 */

declare(strict_types=1);

$path = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?: '/';
$method = strtoupper($_SERVER['REQUEST_METHOD'] ?? 'GET');

if ($method === 'GET' && preg_match('#^/api/ops/v1/starters$#', $path)) {
    $zip = getenv('BIRKLY_TEST_STARTER_ZIP') ?: '';
    $sha = $zip !== '' && is_file($zip) ? hash_file('sha256', $zip) : str_repeat('a', 64);
    $base = 'http://127.0.0.1:' . (getenv('BIRKLY_TEST_STUB_PORT') ?: '0');
    header('Content-Type: application/json');
    echo json_encode([
        'ok' => true,
        'starters' => [
            [
                'id' => 'marsk',
                'label' => 'Marsk',
                'description' => 'Stub marsk starter',
                'collections' => ['blog'],
                'onboarding_enabled' => true,
                'channel' => 'alpha',
                'latest_version' => '1.0.0',
                'checksum_sha256' => $sha,
                'size_bytes' => $zip !== '' && is_file($zip) ? filesize($zip) : 0,
            ],
        ],
    ], JSON_UNESCAPED_SLASHES);
    return true;
}

if ($method === 'POST' && $path === '/api/ops/v1/starters/marsk/download') {
    $port = getenv('BIRKLY_TEST_STUB_PORT') ?: '0';
    header('Content-Type: application/json');
    echo json_encode([
        'ok' => true,
        'id' => 'marsk',
        'version' => '1.0.0',
        'checksum_sha256' => is_file(getenv('BIRKLY_TEST_STARTER_ZIP') ?: '') ? hash_file('sha256', (string) getenv('BIRKLY_TEST_STARTER_ZIP')) : str_repeat('b', 64),
        'download_url' => 'http://127.0.0.1:' . $port . '/starter-zips/marsk.zip',
    ], JSON_UNESCAPED_SLASHES);
    return true;
}

if ($method === 'GET' && $path === '/starter-zips/marsk.zip') {
    $zip = getenv('BIRKLY_TEST_STARTER_ZIP') ?: '';
    if ($zip !== '' && is_file($zip)) {
        header('Content-Type: application/zip');
        readfile($zip);
        return true;
    }
}

http_response_code(404);
echo "not found\n";
return true;