<?php
/**
 * Entitlement_token_v2 (Ed25519) verification, legacy path, and binding.
 */

declare(strict_types=1);

$root = dirname(__DIR__);
require_once $root . '/core/entitlement_helper.php';
require_once $root . '/core/marketplace.php';

$errors = [];

function ent_ed25519_assert(bool $cond, string $message): void
{
    global $errors;
    if (!$cond) {
        $errors[] = $message;
    }
}

function ent_ed25519_hmac_token(array $payload, string $secret = ''): string
{
    $payloadPart = birkly_entitlement_base64url_encode((string) json_encode($payload, JSON_THROW_ON_ERROR));
    if ($secret === '') {
        return $payloadPart . '.' . str_repeat('a', 64);
    }

    return $payloadPart . '.' . hash_hmac('sha256', $payloadPart, $secret);
}

/**
 * @return array{current_secret: string, current_kid: string, current_public_b64: string, previous_secret: string, previous_kid: string, previous_public_b64: string}
 */
function ent_ed25519_test_keyring(): array
{
    $current = sodium_crypto_sign_keypair();
    $currentSecret = sodium_crypto_sign_secretkey($current);
    $currentPublic = sodium_crypto_sign_publickey($current);
    $currentKid = 'test-ent-current-' . substr(hash('sha256', $currentPublic), 0, 8);

    $previous = sodium_crypto_sign_keypair();
    $previousSecret = sodium_crypto_sign_secretkey($previous);
    $previousPublic = sodium_crypto_sign_publickey($previous);
    $previousKid = 'test-ent-previous-' . substr(hash('sha256', $previousPublic), 0, 8);

    return [
        'current_secret' => $currentSecret,
        'current_kid' => $currentKid,
        'current_public_b64' => base64_encode($currentPublic),
        'previous_secret' => $previousSecret,
        'previous_kid' => $previousKid,
        'previous_public_b64' => base64_encode($previousPublic),
    ];
}

function ent_ed25519_sign_v2(string $payloadPart, string $secretKey): string
{
    return birkly_entitlement_base64url_encode(sodium_crypto_sign_detached($payloadPart, $secretKey));
}

if (!function_exists('sodium_crypto_sign_keypair')) {
    fwrite(STDERR, "skip: sodium extension not available\n");
    exit(0);
}

$liveKid = 'birkly-ent-d614a0346671';
$livePub = birkly_marketplace_entitlement_public_key_for_kid($liveKid);
ent_ed25519_assert($livePub !== null, 'shipped live kid must exist in entitlement_keys.php');
if ($livePub !== null) {
    $decoded = base64_decode($livePub, true);
    ent_ed25519_assert($decoded !== false && strlen($decoded) === SODIUM_CRYPTO_SIGN_PUBLICKEYBYTES, 'live public key must decode to 32 bytes');
}

$keys = ent_ed25519_test_keyring();
$GLOBALS['birkly_test_entitlement_public_keys'] = [
    $keys['current_kid'] => $keys['current_public_b64'],
    $keys['previous_kid'] => $keys['previous_public_b64'],
];

$installId = 'inst-test-001';
$offerSlug = 'paid-plugin';
$payload = [
    'offer_slug' => $offerSlug,
    'installation_id' => $installId,
    'status' => 'active',
    'pricing_model' => 'one_time',
    'refresh_by' => time() + 86400,
];
$payloadPart = birkly_entitlement_base64url_encode((string) json_encode($payload, JSON_THROW_ON_ERROR));
$secret = 'entitlement-test-secret';
$token = $payloadPart . '.' . hash_hmac('sha256', $payloadPart, $secret);
putenv('BIRKLY_MARKETPLACE_ENTITLEMENT_SECRET=' . $secret);

$v2 = ent_ed25519_sign_v2($payloadPart, $keys['current_secret']);
$verifyOpts = [
    'entitlement_token_v2' => $v2,
    'entitlement_kid' => $keys['current_kid'],
    'offer_slug' => $offerSlug,
    'installation_id' => $installId,
];
$verified = birkly_entitlement_token_payload($token, $verifyOpts);
ent_ed25519_assert(is_array($verified) && !empty($verified['_token_verified']), 'valid v2 verifies');

$wrongSecret = sodium_crypto_sign_secretkey(sodium_crypto_sign_keypair());
$tamperedSig = birkly_entitlement_token_payload($token, array_merge($verifyOpts, [
    'entitlement_token_v2' => ent_ed25519_sign_v2($payloadPart, $wrongSecret),
]));
ent_ed25519_assert($tamperedSig === null, 'tampered v2 signature is invalid');

$badPayloadToken = substr($payloadPart, 0, -2) . 'XX' . '.' . hash_hmac('sha256', $payloadPart, $secret);
$tamperedPayload = birkly_entitlement_token_payload($badPayloadToken, $verifyOpts);
ent_ed25519_assert($tamperedPayload === null, 'tampered payload with v2 is invalid');

$unknownKid = birkly_entitlement_token_payload($token, array_merge($verifyOpts, ['entitlement_kid' => 'unknown-kid']));
ent_ed25519_assert($unknownKid === null, 'unknown kid is invalid');

$v2Prev = ent_ed25519_sign_v2($payloadPart, $keys['previous_secret']);
$overlap = birkly_entitlement_token_payload($token, array_merge($verifyOpts, [
    'entitlement_token_v2' => $v2Prev,
    'entitlement_kid' => $keys['previous_kid'],
]));
ent_ed25519_assert(is_array($overlap) && !empty($overlap['_token_verified']), 'previous kid during overlap verifies');

$wrongInstall = birkly_entitlement_token_payload($token, array_merge($verifyOpts, ['installation_id' => 'other-install']));
ent_ed25519_assert($wrongInstall === null, 'token for another installation_id is invalid');

$wrongOffer = birkly_entitlement_token_payload($token, array_merge($verifyOpts, ['offer_slug' => 'other-offer']));
ent_ed25519_assert($wrongOffer === null, 'token for another offer_slug is invalid');

putenv('BIRKLY_MARKETPLACE_ENTITLEMENT_SECRET=');
$legacyToken = ent_ed25519_hmac_token([
    'offer_slug' => $offerSlug,
    'installation_id' => $installId,
    'status' => 'active',
    'pricing_model' => 'one_time',
]);
$legacy = birkly_entitlement_token_payload($legacyToken, [
    'offer_slug' => $offerSlug,
    'installation_id' => $installId,
]);
ent_ed25519_assert(is_array($legacy) && !empty($legacy['_token_trusted']), 'legacy token without v2 still works');

$legacyPayloadPart = birkly_entitlement_base64url_encode((string) json_encode([
    'offer_slug' => $offerSlug,
    'installation_id' => $installId,
    'status' => 'active',
    'pricing_model' => 'one_time',
], JSON_THROW_ON_ERROR));
$legacyWithV2Token = $legacyPayloadPart . '.' . str_repeat('a', 64);
$legacyV2 = ent_ed25519_sign_v2($legacyPayloadPart, $keys['current_secret']);
$storedV2 = birkly_entitlement_token_payload($legacyWithV2Token, [
    'entitlement_token_v2' => $legacyV2,
    'entitlement_kid' => $keys['current_kid'],
    'offer_slug' => $offerSlug,
    'installation_id' => $installId,
]);
ent_ed25519_assert(is_array($storedV2) && !empty($storedV2['_token_verified']), 'legacy HMAC plus stored v2 verifies');

$forgedLegacy = birkly_entitlement_token_payload($legacyToken, [
    'offer_slug' => $offerSlug,
    'installation_id' => $installId,
    'require_v2' => true,
]);
ent_ed25519_assert($forgedLegacy === null, 'legacy-only token rejected after v2 is required');

putenv('BIRKLY_MARKETPLACE_ENTITLEMENT_SECRET=' . $secret);
$hmacOnly = birkly_entitlement_token_payload($token, [
    'offer_slug' => $offerSlug,
    'installation_id' => $installId,
]);
ent_ed25519_assert(is_array($hmacOnly) && !empty($hmacOnly['_token_verified']), 'HMAC path unchanged when secret configured');

$GLOBALS['birkly_test_sodium_verify_available'] = false;
putenv('BIRKLY_MARKETPLACE_ENTITLEMENT_SECRET=');
unset($GLOBALS['birkly_entitlement_sodium_missing_notice']);
$v2WithoutSodium = birkly_entitlement_token_payload($token, $verifyOpts);
ent_ed25519_assert(is_array($v2WithoutSodium) && !empty($v2WithoutSodium['_token_trusted']), 'sodium-missing falls back for v2 issuance');
$v2StoredSodiumMissing = birkly_entitlement_token_payload($token, array_merge($verifyOpts, ['require_v2' => true]));
ent_ed25519_assert(
    is_array($v2StoredSodiumMissing) && !empty($v2StoredSodiumMissing['_token_trusted']),
    'sodium missing with v2 stored accepts legacy path and does not lock updates'
);
ent_ed25519_assert(birkly_entitlement_admin_notices() !== [], 'sodium-missing registers admin notice');
$sodiumMissing = birkly_entitlement_token_payload($legacyToken, [
    'offer_slug' => $offerSlug,
    'installation_id' => $installId,
]);
ent_ed25519_assert(is_array($sodiumMissing) && !empty($sodiumMissing['_token_trusted']), 'sodium-missing keeps legacy behaviour');

$settingsDir = sys_get_temp_dir() . '/birkly-ent-v2-' . bin2hex(random_bytes(4));
mkdir($settingsDir, 0755, true);
$GLOBALS['__birkly_marketplace_settings_dir'] = $settingsDir;
birkly_marketplace_hub_licenses_reset();
birkly_marketplace_remember_hub_license(
    $offerSlug,
    'BIRKLY-AAAA-BBBB-CCCC-REF1',
    $legacyWithV2Token,
    ['status' => 'active'],
    'Paid plugin',
    '1.0.0',
    null,
    $legacyV2,
    $keys['current_kid']
);
$row = birkly_marketplace_load_hub_licenses()[$offerSlug] ?? [];
ent_ed25519_assert(($row['entitlement_token_v2'] ?? '') === $legacyV2, 'refresh storage keeps entitlement_token_v2 in hub_licenses');
ent_ed25519_assert(($row['entitlement_kid'] ?? '') === $keys['current_kid'], 'refresh storage keeps entitlement_kid in hub_licenses');

unset($GLOBALS['birkly_test_sodium_verify_available'], $GLOBALS['birkly_test_entitlement_public_keys'], $GLOBALS['__birkly_marketplace_settings_dir']);
putenv('BIRKLY_MARKETPLACE_ENTITLEMENT_SECRET=');

if ($errors !== []) {
    foreach ($errors as $error) {
        fwrite(STDERR, $error . PHP_EOL);
    }
    exit(1);
}

echo "marketplace_entitlement_ed25519_test: PASS\n";
exit(0);