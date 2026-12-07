<?php
/**
 * P110 — POST signed artifact URL with legacy GET fallback.
 */

declare(strict_types=1);

$root = dirname(__DIR__);
require_once $root . '/core/marketplace.php';

$failures = 0;
$assert = static function (string $label, bool $ok) use (&$failures): void {
    if ($ok) {
        echo "OK  $label\n";
        return;
    }
    echo "FAIL $label\n";
    $failures++;
};

$GLOBALS['__birkly_installation_id'] = 'inst_signed_url_test';
$calls = [];
$GLOBALS['birkly_marketplace_mock_handler'] = static function (string $method, string $path, ?array $body, array $query) use (&$calls): array {
    $calls[] = ['method' => $method, 'path' => $path, 'body' => $body, 'query' => $query];
    if ($method === 'POST' && str_contains($path, '/signed-url')) {
        return [
            'ok' => true,
            'status' => 200,
            'data' => [
                'download_url' => 'https://ops.test/api/v1/artifacts/plugin-a/1.0.0/download?license_ref=ABCD&installation_id=inst_signed_url_test&sig=bound',
                'expires_at' => gmdate('c'),
            ],
        ];
    }
    return ['ok' => false, 'status' => 500, 'data' => null, 'error' => 'unexpected'];
};

$result = birkly_marketplace_request_signed_artifact_url('plugin-a', '1.0.0', 'BIRKLY-AAAA-BBBB-CCCC-ABCD');
$assert('uses POST first', ($calls[0]['method'] ?? '') === 'POST');
$assert('POST body has license_key', ($calls[0]['body']['license_key'] ?? '') === 'BIRKLY-AAAA-BBBB-CCCC-ABCD');
$assert('POST body has installation_id', ($calls[0]['body']['installation_id'] ?? '') === 'inst_signed_url_test');
$assert('POST body avoids query license_key', !array_key_exists('license_key', $calls[0]['query'] ?? []));
$assert('bound url returned', str_contains((string) ($result['download_url'] ?? ''), 'license_ref='));

$calls = [];
$GLOBALS['birkly_marketplace_mock_handler'] = static function (string $method, string $path, ?array $body, array $query) use (&$calls): array {
    $calls[] = ['method' => $method, 'path' => $path, 'body' => $body, 'query' => $query];
    if ($method === 'POST') {
        return ['ok' => false, 'status' => 404, 'data' => ['error' => 'not_found']];
    }
    if ($method === 'GET') {
        return [
            'ok' => true,
            'status' => 200,
            'data' => ['download_url' => 'https://ops.test/download?sig=legacy', 'expires_at' => gmdate('c')],
        ];
    }
    return ['ok' => false, 'status' => 500, 'data' => null];
};

$fallback = birkly_marketplace_request_signed_artifact_url('plugin-b', '2.0.0', 'BIRKLY-AAAA-BBBB-CCCC-EFGH');
$assert('falls back to GET on POST 404', ($calls[0]['method'] ?? '') === 'POST' && ($calls[1]['method'] ?? '') === 'GET');
$assert('GET fallback works', str_contains((string) ($fallback['download_url'] ?? ''), 'legacy'));

$GLOBALS['birkly_marketplace_mock_handler'] = static function (string $method, string $path, ?array $body, array $query): array {
    return ['ok' => false, 'status' => 429, 'data' => ['ok' => false, 'error' => 'rate_limited']];
};
$limited = birkly_marketplace_request_signed_artifact_url('plugin-c', '1.0.0', 'BIRKLY-AAAA-BBBB-CCCC-LIMIT');
$assert('429 returns rate_limited code', ($limited['code'] ?? '') === 'rate_limited');
$assert('429 user message', str_contains((string) ($limited['error'] ?? ''), 'few minutes'));

unset($GLOBALS['birkly_marketplace_mock_handler'], $GLOBALS['__birkly_installation_id']);

fwrite(STDOUT, "\nmarketplace_signed_artifact_url_test: " . ($failures === 0 ? "PASS\n" : "FAIL ($failures)\n"));
exit($failures === 0 ? 0 : 1);