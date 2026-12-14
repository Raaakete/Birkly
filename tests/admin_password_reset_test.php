<?php
/**
 * Admin password reset tokens (CMS accounts only, neutral response, no session on complete).
 */

declare(strict_types=1);

$root = dirname(__DIR__);
require_once $root . '/core/birkly_paths.php';

$testRoot = sys_get_temp_dir() . '/birkly-pwd-reset-' . uniqid();
mkdir($testRoot . '/users', 0755, true);
mkdir($testRoot . '/settings', 0755, true);
mkdir($testRoot . '/logs', 0755, true);
$GLOBALS['__birkly_project_root'] = $testRoot;
putenv('BIRKLY_SECRETS_KEY=' . bin2hex(random_bytes(32)));

require_once $root . '/core/password_reset.php';
require_once $root . '/api/storage.php';

$failures = 0;

function pwd_reset_assert(string $name, bool $ok, string $detail = ''): void
{
    global $failures;
    echo $name . ': ' . ($ok ? "PASS\n" : "FAIL\n");
    if (!$ok) {
        $failures++;
        if ($detail !== '') {
            echo '  ' . $detail . "\n";
        }
    }
}

$email = 'admin@example.com';
$userId = md5($email);
$storage = new Storage($testRoot . '/users');
$storage->write($userId . '.json', [
    'id' => $userId,
    'email' => $email,
    'role' => 'admin',
    'password' => password_hash('OldPassword123!', PASSWORD_DEFAULT),
    '2fa' => ['enabled' => true, 'secret' => 'TESTSECRET'],
]);

// Log mail provider connection
file_put_contents($testRoot . '/settings/connections.json', json_encode([
    'version' => 1,
    'connections' => [[
        'id' => 'conn_log',
        'type' => 'email',
        'provider' => 'log',
        'alias' => 'default',
        'name' => 'Log',
        'enabled' => true,
        'is_default' => true,
        'from_email' => 'noreply@example.com',
    ]],
], JSON_THROW_ON_ERROR));

$neutral = birkly_password_reset_neutral_message();
$r1 = birkly_password_reset_request($email, '203.0.113.10');
pwd_reset_assert('request returns neutral message', ($r1['message'] ?? '') === $neutral);

$rUnknown = birkly_password_reset_request('nobody@example.com', '203.0.113.11');
pwd_reset_assert('unknown email same neutral message', ($rUnknown['message'] ?? '') === $neutral);

$tokenStore = birkly_password_reset_load_tokens();
pwd_reset_assert('token created for known user', count($tokenStore['tokens'] ?? []) === 1);

$token = null;
foreach (array_keys($tokenStore['tokens']) as $hash) {
    $token = $hash;
}
pwd_reset_assert('token hash is sha256 hex', is_string($token) && strlen($token) === 64);

// Recover raw token from file by brute is wrong — generate via controlled flow
$tokenStore = birkly_password_reset_load_tokens();
birkly_password_reset_save_tokens(['tokens' => []]);
$controlled = bin2hex(random_bytes(32));
$store = birkly_password_reset_load_tokens();
$store['tokens'][hash('sha256', $controlled)] = [
    'user_id' => $userId,
    'email' => $email,
    'created_at' => date('c'),
    'expires_at' => time() + 3600,
];
birkly_password_reset_save_tokens($store);

$valid = birkly_password_reset_validate_token($controlled);
pwd_reset_assert('token validates', ($valid['valid'] ?? false) === true);

$newPassword = 'NewPassword456!ExtraLongForPolicy';
$done = birkly_password_reset_complete($controlled, $newPassword);
pwd_reset_assert('complete succeeds', ($done['ok'] ?? false) === true);

$user = json_decode((string) file_get_contents($testRoot . '/users/' . $userId . '.json'), true);
pwd_reset_assert('password updated', password_verify($newPassword, $user['password'] ?? ''));
pwd_reset_assert('2fa still enabled', !empty($user['2fa']['enabled']));

$afterStore = birkly_password_reset_load_tokens();
pwd_reset_assert('token consumed', count($afterStore['tokens'] ?? []) === 0);

pwd_reset_assert('invalid token rejected', (birkly_password_reset_validate_token('deadbeef')['valid'] ?? true) === false);

// cleanup
$it = new RecursiveIteratorIterator(
    new RecursiveDirectoryIterator($testRoot, RecursiveDirectoryIterator::SKIP_DOTS),
    RecursiveIteratorIterator::CHILD_FIRST
);
foreach ($it as $file) {
    $file->isDir() ? rmdir($file->getRealPath()) : unlink($file->getRealPath());
}
rmdir($testRoot);

echo "\nadmin_password_reset_test: " . ($failures === 0 ? "PASS\n" : "FAIL ($failures)\n");
exit($failures === 0 ? 0 : 1);