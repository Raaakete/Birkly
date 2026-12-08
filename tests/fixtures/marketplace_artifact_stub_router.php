<?php
/**
 * Built-in server router for marketplace artifact download tests.
 */

declare(strict_types=1);

$path = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?: '/';
if ($path === '/api/v1/artifacts/birkly-automation/1.1.31/download') {
    $zip = getenv('BIRKLY_TEST_ARTIFACT_ZIP') ?: '';
    if ($zip !== '' && is_file($zip)) {
        header('Content-Type: application/zip');
        header('Content-Length: ' . (string) filesize($zip));
        readfile($zip);
        return true;
    }
    http_response_code(404);
    echo "artifact zip missing\n";
    return true;
}

http_response_code(404);
echo "not found\n";
return true;