<?php
/**
 * Ops Ed25519 public keys for entitlement_token_v2 verification (kid → base64 public key).
 *
 * During Ops key rotation, add the previous kid here for ~90 days of overlap.
 */

declare(strict_types=1);

/**
 * @return array<string, string>
 */
function birkly_marketplace_entitlement_public_keys(): array
{
    if (isset($GLOBALS['birkly_test_entitlement_public_keys']) && is_array($GLOBALS['birkly_test_entitlement_public_keys'])) {
        return $GLOBALS['birkly_test_entitlement_public_keys'];
    }

    return [
        'birkly-ent-d614a0346671' => '8AdrbDQcXukLarDTUH9L3hwYCRb5VsVNby8hTh5wvjk=',
    ];
}

function birkly_marketplace_entitlement_public_key_for_kid(string $kid): ?string
{
    $kid = trim($kid);
    if ($kid === '') {
        return null;
    }
    $keys = birkly_marketplace_entitlement_public_keys();

    return isset($keys[$kid]) ? (string) $keys[$kid] : null;
}