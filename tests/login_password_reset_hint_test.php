<?php
/**
 * Login page: no "Forgot password?" when email reset is unavailable;
 * recovery hint + docs link are shown instead (non-local / no email connection).
 */

declare(strict_types=1);

$root = dirname(__DIR__);
require_once $root . '/core/birkly_paths.php';

$testRoot = sys_get_temp_dir() . '/birkly-login-reset-hint-' . uniqid();
mkdir($testRoot . '/settings', 0755, true);
mkdir($testRoot . '/users', 0755, true);
mkdir($testRoot . '/logs', 0755, true);
mkdir($testRoot . '/scripts', 0755, true);
// Ship the recovery script in the sandbox so the login hint prefers it over create-default-user.
file_put_contents($testRoot . '/scripts/reset-admin-password.php', "<?php\n// stub\n");
$GLOBALS['__birkly_project_root'] = $testRoot;

require_once $root . '/core/password_reset.php';

$failures = 0;

function login_hint_assert(string $name, bool $ok, string $detail = ''): void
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

// No cms_base_url and no email connection → email reset unavailable.
file_put_contents($testRoot . '/settings/admin.json', json_encode(['project_name' => 'Test'], JSON_THROW_ON_ERROR));
login_hint_assert(
    'email reset unavailable without cms_base_url',
    birkly_password_reset_email_available() === false
);

$loginSrc = (string) file_get_contents($root . '/admin/login.php');
login_hint_assert(
    'forgot-password link gated on email available',
    str_contains($loginSrc, 'if ($passwordResetEmailAvailable):')
        && str_contains($loginSrc, 'forgot-password.php')
        && str_contains($loginSrc, 'auth_forgot_password_link')
);
login_hint_assert(
    'recovery hint shown when email unavailable',
    str_contains($loginSrc, 'if (!$passwordResetEmailAvailable):')
        && str_contains($loginSrc, 'auth_password_reset_cli_hint')
        && str_contains($loginSrc, 'docs.birkly.io/07-operations/self-host-install.html#locked-out-of-the-admin')
        && str_contains($loginSrc, 'auth_password_reset_docs')
);
login_hint_assert(
    'CLI hint uses full reset-admin-password command',
    str_contains(
        birkly_password_reset_cli_hint_command(),
        "BIRKLY_RESET_PASSWORD='…' php scripts/reset-admin-password.php --email=you@example.com"
    )
);
$enHint = json_decode((string) file_get_contents($root . '/lang/en.json'), true);
login_hint_assert(
    'en hint uses {command} placeholder',
    str_contains((string) ($enHint['admin']['auth_password_reset_cli_hint'] ?? ''), '{command}')
        && !str_contains((string) ($enHint['admin']['auth_password_reset_cli_hint'] ?? ''), '{script}')
);

// With saved cms_base_url on a local-looking host, email path is available (local-dev bypass).
// Force a non-local check by asserting the connection gate when cms_base_url is set but
// birkly_password_reset_is_local_dev would still be true in CLI — so also assert the
// login template never shows the forgot link unless $passwordResetEmailAvailable is true.
file_put_contents(
    $testRoot . '/settings/admin.json',
    json_encode(['cms_base_url' => 'https://cms.example.test'], JSON_THROW_ON_ERROR)
);

// Template contract: forgot link and recovery hint are mutually exclusive branches.
$forgotPos = strpos($loginSrc, 'if ($passwordResetEmailAvailable):');
$hintPos = strpos($loginSrc, 'if (!$passwordResetEmailAvailable):');
login_hint_assert(
    'forgot link and recovery hint are exclusive branches',
    $forgotPos !== false && $hintPos !== false && $forgotPos < $hintPos
);

// cleanup
$it = new RecursiveIteratorIterator(
    new RecursiveDirectoryIterator($testRoot, RecursiveDirectoryIterator::SKIP_DOTS),
    RecursiveIteratorIterator::CHILD_FIRST
);
foreach ($it as $file) {
    $file->isDir() ? rmdir($file->getRealPath()) : unlink($file->getRealPath());
}
rmdir($testRoot);

echo "\nlogin_password_reset_hint_test: " . ($failures === 0 ? "PASS\n" : "FAIL ($failures)\n");
exit($failures === 0 ? 0 : 1);
