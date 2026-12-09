<?php

declare(strict_types=1);

$root = dirname(__DIR__);
require_once $root . '/core/secret_box.php';
require_once $root . '/core/secret_key_rotation.php';

$failures = 0;

function assert_true(bool $cond, string $label): void
{
    global $failures;
    if ($cond) {
        echo "OK  $label\n";
        return;
    }
    echo "FAIL $label\n";
    $failures++;
}

$tmp = sys_get_temp_dir() . '/birkly_rotate_' . bin2hex(random_bytes(4));
@mkdir($tmp . '/settings', 0775, true);
@mkdir($tmp . '/data/users', 0775, true);

$oldKey = bin2hex(random_bytes(32));
$newKey = bin2hex(random_bytes(32));
$plain = 'connector-secret-value';

$security = ['encryption_key' => $oldKey];
$connections = [
    'entries' => [
        [
            'id' => 'c1',
            'secrets_ciphertext' => birkly_encrypt_secret_with_key($plain, $oldKey),
        ],
    ],
];

$aiKeyPlain = 'sk-test-ai-connection-key';
$userDoc = [
    'id' => 'user1',
    'email' => 'ai@test.local',
    'api_key_encrypted' => birkly_encrypt_secret_with_key($aiKeyPlain, $oldKey),
];

file_put_contents($tmp . '/settings/security.json', json_encode($security, JSON_PRETTY_PRINT));
file_put_contents($tmp . '/settings/connections.json', json_encode($connections, JSON_PRETTY_PRINT));
file_put_contents($tmp . '/data/users/user1.json', json_encode($userDoc, JSON_PRETTY_PRINT));

$hadRootOverride = array_key_exists('__birkly_project_root', $GLOBALS);
$prevRoot = $GLOBALS['__birkly_project_root'] ?? null;
$GLOBALS['__birkly_project_root'] = $tmp;

try {
    $result = birkly_rotate_instance_encryption_key(false, $newKey);
    assert_true(!empty($result['ok']), 'rotation succeeds');
    assert_true(($result['rotated'] ?? 0) === 2, 'settings and user secrets rotated');

    $sec = json_decode((string) file_get_contents($tmp . '/settings/security.json'), true);
    assert_true(($sec['encryption_key'] ?? '') === $newKey, 'security key updated');

    $conn = json_decode((string) file_get_contents($tmp . '/settings/connections.json'), true);
    $cipher = $conn['entries'][0]['secrets_ciphertext'] ?? '';
    $roundTrip = birkly_decrypt_secret_with_key($cipher, $newKey);
    assert_true($roundTrip === $plain, 're-encrypted secret decrypts with new key');

    $user = json_decode((string) file_get_contents($tmp . '/data/users/user1.json'), true);
    $aiCipher = $user['api_key_encrypted'] ?? '';
    assert_true(birkly_decrypt_secret_with_key($aiCipher, $newKey) === $aiKeyPlain, 'user ai key decrypts after rotation');
} finally {
    if ($hadRootOverride) {
        $GLOBALS['__birkly_project_root'] = $prevRoot;
    } else {
        unset($GLOBALS['__birkly_project_root']);
    }
    array_map('unlink', glob($tmp . '/settings/*') ?: []);
    @rmdir($tmp . '/settings');
    @rmdir($tmp);
}

exit($failures === 0 ? 0 : 1);