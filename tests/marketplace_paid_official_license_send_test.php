<?php
/**
 * Paid official offers must send the stored Hub license for artifact URLs.
 */

declare(strict_types=1);

$root = dirname(__DIR__);
require_once $root . '/core/marketplace.php';

$failures = 0;
$check = static function (string $label, bool $ok) use (&$failures): void {
    if ($ok) {
        echo "OK  $label\n";
        return;
    }
    echo "FAIL $label\n";
    $failures++;
};

$GLOBALS['__birkly_installation_id'] = 'inst_paid_official_lic';
$GLOBALS['__birkly_hub_licenses'] = [
    'birkly-commerce' => [
        'offer_slug' => 'birkly-commerce',
        'license_key' => 'BIRKLY-PAID-OFFICIAL-KEY',
    ],
];

$paidOfficial = [
    'slug' => 'birkly-commerce',
    'title' => 'Birkly Commerce',
    'pricing' => ['model' => 'subscription', 'amount_cents' => 2990],
    'latest_version' => '1.0.0',
    'releases' => [
        [
            'version' => '1.0.0',
            'artifact' => [
                'url' => 'https://marketplace.test/api/v1/artifacts/birkly-commerce/1.0.0/download',
                'checksum_sha256' => str_repeat('a', 64),
            ],
        ],
    ],
];

$calls = [];
$GLOBALS['birkly_marketplace_mock_handler'] = static function (string $method, string $path, ?array $body, array $query) use (&$calls): array {
    $calls[] = ['method' => $method, 'path' => $path, 'body' => $body, 'query' => $query];
    if ($method === 'POST' && str_contains($path, '/signed-url')) {
        return [
            'ok' => true,
            'status' => 200,
            'data' => [
                'download_url' => 'https://marketplace.test/download?sig=paid',
                'expires_at' => gmdate('c'),
            ],
        ];
    }
    if ($method === 'GET' && str_contains($path, '/signed-url')) {
        return [
            'ok' => false,
            'status' => 403,
            'data' => ['ok' => false, 'error' => 'license_required', 'message' => 'This plugin needs a license.'],
        ];
    }

    return ['ok' => false, 'status' => 404, 'data' => null];
};

$resolved = [
    'ok' => true,
    'version' => '1.0.0',
    'download_url' => 'https://marketplace.test/api/v1/artifacts/birkly-commerce/1.0.0/download',
    'checksum_sha256' => str_repeat('a', 64),
];

$GLOBALS['birkly_marketplace_test_install_offer'] = $paidOfficial;
// Stub resolve_install_offer path via fallback finder is not used; pass license via release_download mock below.

$fromReleases = birkly_marketplace_prefer_signed_artifact_url($resolved, 'birkly-commerce', '1.0.0');
$check('paid official with stored license resolves signed URL', !empty($fromReleases['ok']));
$sent = false;
foreach ($calls as $call) {
    $key = (string) (($call['body']['license_key'] ?? '') ?: ($call['query']['license_key'] ?? ''));
    if ($key === 'BIRKLY-PAID-OFFICIAL-KEY') {
        $sent = true;
    }
}
$check('stored license is sent for paid official offers', $sent);

$calls = [];
$GLOBALS['__birkly_hub_licenses'] = [];
$GLOBALS['birkly_marketplace_mock_handler'] = static function (string $method, string $path, ?array $body, array $query) use (&$calls): array {
    $calls[] = ['method' => $method, 'path' => $path, 'body' => $body, 'query' => $query];
    if ($method === 'POST' && str_contains($path, '/signed-url')) {
        return [
            'ok' => true,
            'status' => 200,
            'data' => [
                'download_url' => 'https://marketplace.test/download?sig=anonymous',
                'expires_at' => gmdate('c'),
            ],
        ];
    }

    return [
        'ok' => true,
        'status' => 200,
        'data' => [
            'download_url' => 'https://marketplace.test/download?sig=anonymous',
            'expires_at' => gmdate('c'),
        ],
    ];
};
$noLicense = birkly_marketplace_prefer_signed_artifact_url($resolved, 'birkly-commerce', '1.0.0');
$check('paid official without stored license still asks ops', !empty($noLicense['ok']));
$check(
    'no local license_required when ops allows anonymous signed URL',
    ($noLicense['code'] ?? '') !== 'license_required'
);
$anonymousCall = false;
foreach ($calls as $call) {
    $key = (string) (($call['body']['license_key'] ?? '') ?: ($call['query']['license_key'] ?? ''));
    if ($key === '') {
        $anonymousCall = true;
    }
}
$check('anonymous signed-url request is sent when no license is stored', $anonymousCall);

$calls = [];
$GLOBALS['birkly_marketplace_mock_handler'] = static function (): array {
    return [
        'ok' => false,
        'status' => 403,
        'data' => ['ok' => false, 'error' => 'license_required', 'message' => 'This plugin needs a license.'],
    ];
};
$GLOBALS['__birkly_hub_licenses'] = [
    'birkly-commerce' => ['offer_slug' => 'birkly-commerce', 'license_key' => 'BIRKLY-PAID-OFFICIAL-KEY'],
];
$opsDenied = birkly_marketplace_prefer_signed_artifact_url($resolved, 'birkly-commerce', '1.0.0');
$check('ops license_required propagates to CMS', ($opsDenied['code'] ?? '') === 'license_required');
$check('does not keep anonymous URL when ops requires license', empty($opsDenied['signed_url']));

unset(
    $GLOBALS['birkly_marketplace_mock_handler'],
    $GLOBALS['__birkly_hub_licenses'],
    $GLOBALS['__birkly_installation_id'],
    $GLOBALS['birkly_marketplace_test_install_offer']
);

fwrite(STDOUT, "\nmarketplace_paid_official_license_send_test: " . ($failures === 0 ? "PASS\n" : "FAIL ($failures)\n"));
exit($failures === 0 ? 0 : 1);