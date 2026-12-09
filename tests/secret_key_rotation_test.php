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

function rotation_set_project_root(string $tmp): void
{
    $GLOBALS['__birkly_project_root'] = $tmp;
}

function rotation_reset_project_root(bool $hadOverride, mixed $prev): void
{
    if ($hadOverride) {
        $GLOBALS['__birkly_project_root'] = $prev;
    } else {
        unset($GLOBALS['__birkly_project_root']);
    }
}

function rotation_rmtree(string $dir): void
{
    if (!is_dir($dir)) {
        return;
    }
    $rii = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS),
        RecursiveIteratorIterator::CHILD_FIRST
    );
    foreach ($rii as $file) {
        $path = $file->getPathname();
        if ($file->isDir()) {
            @rmdir($path);
        } else {
            @unlink($path);
        }
    }
    @rmdir($dir);
}

$oldKey = bin2hex(random_bytes(32));
$newKey = bin2hex(random_bytes(32));
$plain = 'connector-secret-value';

// --- Basic rotation under settings/ and users/ ---
$tmp = sys_get_temp_dir() . '/birkly_rotate_' . bin2hex(random_bytes(4));
@mkdir($tmp . '/settings', 0775, true);
@mkdir($tmp . '/users', 0775, true);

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

file_put_contents($tmp . '/settings/security.json', json_encode(['encryption_key' => $oldKey], JSON_PRETTY_PRINT));
file_put_contents($tmp . '/settings/connections.json', json_encode($connections, JSON_PRETTY_PRINT));
file_put_contents($tmp . '/users/user1.json', json_encode($userDoc, JSON_PRETTY_PRINT));

$hadRootOverride = array_key_exists('__birkly_project_root', $GLOBALS);
$prevRoot = $GLOBALS['__birkly_project_root'] ?? null;
rotation_set_project_root($tmp);

try {
    $result = birkly_rotate_instance_encryption_key(false, $newKey);
    assert_true(!empty($result['ok']), 'rotation succeeds');
    assert_true(($result['rotated'] ?? 0) === 2, 'settings and user secrets rotated');

    $sec = json_decode((string) file_get_contents($tmp . '/settings/security.json'), true);
    assert_true(($sec['encryption_key'] ?? '') === $newKey, 'security key updated');

    $conn = json_decode((string) file_get_contents($tmp . '/settings/connections.json'), true);
    $cipher = $conn['entries'][0]['secrets_ciphertext'] ?? '';
    assert_true(birkly_decrypt_secret_with_key($cipher, $newKey) === $plain, 're-encrypted secret decrypts with new key');

    $user = json_decode((string) file_get_contents($tmp . '/users/user1.json'), true);
    $aiCipher = $user['api_key_encrypted'] ?? '';
    assert_true(birkly_decrypt_secret_with_key($aiCipher, $newKey) === $aiKeyPlain, 'user ai key decrypts after rotation');
} finally {
    rotation_reset_project_root($hadRootOverride, $prevRoot);
    rotation_rmtree($tmp);
}

// --- Docker-style layout: read-only program tree, writable data dirs ---
$dockerRoot = sys_get_temp_dir() . '/birkly_rotate_docker_' . bin2hex(random_bytes(4));
@mkdir($dockerRoot . '/catalog', 0775, true);
@mkdir($dockerRoot . '/core', 0775, true);
@mkdir($dockerRoot . '/settings', 0775, true);
@mkdir($dockerRoot . '/users', 0775, true);

$catalogPayload = "{\"note\":\"smörgåsbord\",\"empty\":{}}\n";
file_put_contents($dockerRoot . '/catalog/marketplace-registry-fallback.json', $catalogPayload);
file_put_contents($dockerRoot . '/core/built-in-marker.json', "{\"k\":1}\n");
file_put_contents($dockerRoot . '/settings/security.json', json_encode(['encryption_key' => $oldKey], JSON_PRETTY_PRINT));
file_put_contents(
    $dockerRoot . '/settings/connections.json',
    json_encode([
        'entries' => [[
            'id' => 'c-docker',
            'secrets_ciphertext' => birkly_encrypt_secret_with_key('docker-secret', $oldKey),
        ]],
    ], JSON_PRETTY_PRINT)
);
@chmod($dockerRoot . '/catalog', 0555);
@chmod($dockerRoot . '/core', 0555);
@chmod($dockerRoot . '/catalog/marketplace-registry-fallback.json', 0444);
@chmod($dockerRoot . '/core/built-in-marker.json', 0444);

$catalogHashBefore = hash('sha256', (string) file_get_contents($dockerRoot . '/catalog/marketplace-registry-fallback.json'));
$coreHashBefore = hash('sha256', (string) file_get_contents($dockerRoot . '/core/built-in-marker.json'));

rotation_set_project_root($dockerRoot);
$dockerNewKey = bin2hex(random_bytes(32));
try {
    $dockerResult = birkly_rotate_instance_encryption_key(false, $dockerNewKey);
    assert_true(!empty($dockerResult['ok']), 'docker-layout rotation succeeds');

    assert_true(
        hash('sha256', (string) file_get_contents($dockerRoot . '/catalog/marketplace-registry-fallback.json')) === $catalogHashBefore,
        'catalog json byte-identical after rotation'
    );
    assert_true(
        hash('sha256', (string) file_get_contents($dockerRoot . '/core/built-in-marker.json')) === $coreHashBefore,
        'core json byte-identical after rotation'
    );

    $paths = birkly_secret_rotation_json_file_paths($dockerRoot);
    assert_true(!in_array('catalog/marketplace-registry-fallback.json', $paths, true), 'catalog files never scanned');
} finally {
    rotation_reset_project_root($hadRootOverride, $prevRoot);
    @chmod($dockerRoot . '/catalog', 0755);
    @chmod($dockerRoot . '/core', 0755);
    @chmod($dockerRoot . '/catalog/marketplace-registry-fallback.json', 0644);
    @chmod($dockerRoot . '/core/built-in-marker.json', 0644);
    rotation_rmtree($dockerRoot);
}

// --- Writable failure aborts before key change; secrets stay on old key ---
$failRoot = sys_get_temp_dir() . '/birkly_rotate_fail_' . bin2hex(random_bytes(4));
@mkdir($failRoot . '/settings', 0775, true);
@mkdir($failRoot . '/users', 0775, true);
$failOld = bin2hex(random_bytes(32));
$userPlain = 'still-readable';
$userCipher = birkly_encrypt_secret_with_key($userPlain, $failOld);
file_put_contents($failRoot . '/settings/security.json', json_encode(['encryption_key' => $failOld], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));
file_put_contents($failRoot . '/users/locked.json', json_encode([
    'api_key_encrypted' => $userCipher,
], JSON_PRETTY_PRINT));
@chmod($failRoot . '/users/locked.json', 0444);

rotation_set_project_root($failRoot);
try {
    $failResult = birkly_rotate_instance_encryption_key(false, bin2hex(random_bytes(32)));
    assert_true(empty($failResult['ok']), 'rotation fails when a target file is not writable');
    assert_true(
        str_contains((string) ($failResult['error'] ?? ''), 'users/locked.json'),
        'error names the blocked file'
    );

    $secAfter = json_decode((string) file_get_contents($failRoot . '/settings/security.json'), true);
    assert_true(($secAfter['encryption_key'] ?? '') === $failOld, 'security encryption key unchanged after abort');

    $lockedCipher = json_decode((string) file_get_contents($failRoot . '/users/locked.json'), true)['api_key_encrypted'] ?? '';
    assert_true(birkly_decrypt_secret_with_key($lockedCipher, $failOld) === $userPlain, 'user secret still readable with old key');
} finally {
    @chmod($failRoot . '/users/locked.json', 0644);
    rotation_reset_project_root($hadRootOverride, $prevRoot);
    rotation_rmtree($failRoot);
}

// --- Empty object {} stays an object in rewritten files ---
$objectRoot = sys_get_temp_dir() . '/birkly_rotate_obj_' . bin2hex(random_bytes(4));
@mkdir($objectRoot . '/data/plugins/automation', 0775, true);
@mkdir($objectRoot . '/settings', 0775, true);
$objectOld = bin2hex(random_bytes(32));
$recipeCipher = birkly_encrypt_secret_with_key('smtp-pass', $objectOld);
file_put_contents($objectRoot . '/settings/security.json', json_encode(['encryption_key' => $objectOld], JSON_PRETTY_PRINT));
file_put_contents(
    $objectRoot . '/data/plugins/automation/mail.json',
    json_encode([
        'label' => 'smörgåsbord',
        'smtp_password' => $recipeCipher,
        'options' => (object) [],
    ], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE)
);
rotation_set_project_root($objectRoot);
try {
    $objectResult = birkly_rotate_instance_encryption_key(false, bin2hex(random_bytes(32)));
    assert_true(!empty($objectResult['ok']), 'plugin-data rotation succeeds');
    $mailRaw = (string) file_get_contents($objectRoot . '/data/plugins/automation/mail.json');
    assert_true(str_contains($mailRaw, '"options": {}'), 'empty object encoded as {} not []');
    assert_true(str_contains($mailRaw, 'smörgåsbord'), 'rewritten json keeps unescaped unicode');
} finally {
    rotation_reset_project_root($hadRootOverride, $prevRoot);
    rotation_rmtree($objectRoot);
}

exit($failures === 0 ? 0 : 1);