<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/core/login_redirect.php';

$_SERVER['HTTP_HOST'] = 'cms.example.test';
$_SERVER['HTTPS'] = 'off';

$failures = 0;

function assert_redirect(string $name, string $url, bool $expected): void
{
    global $failures;
    $ok = birkly_login_redirect_is_safe($url) === $expected;
    echo $name . ': ' . ($ok ? 'PASS' : 'FAIL') . "\n";
    if (!$ok) {
        $failures++;
    }
}

assert_redirect('admin plugins tab is allowed', '/admin/index.php?page=plugins&tab=installed', true);
assert_redirect('admin dashboard path is allowed', '/admin/index.php?page=dashboard', true);
assert_redirect('external redirect blocked', 'https://evil.test/admin/index.php?page=dashboard', false);
assert_redirect('open redirect blocked', 'https://cms.example.test/evil', false);
assert_redirect('oauth authorize allowed', '/oauth/authorize?client_id=x', true);

exit($failures === 0 ? 0 : 1);