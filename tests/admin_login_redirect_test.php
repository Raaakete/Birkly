<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/core/login_redirect.php';

$_SERVER['HTTP_HOST'] = 'cms.example.test';
$_SERVER['HTTPS'] = 'off';

$failures = 0;

function assert_redirect(string $name, string $url, bool $expectedAllow): void
{
    global $failures;
    $safe = birkly_login_redirect_is_safe($url);
    $location = birkly_login_redirect_location($url);
    $ok = $safe === $expectedAllow;
    if ($expectedAllow) {
        $ok = $ok && $location !== null && !str_starts_with($url, '//');
    } else {
        $ok = $ok && $location === null;
    }
    echo $name . ': ' . ($ok ? 'PASS' : 'FAIL') . "\n";
    if (!$ok) {
        $failures++;
    }
}

$cases = [
    ['plugins tab', '/admin/index.php?page=plugins&tab=installed', true],
    ['oauth authorize', '/oauth/authorize?x=1', true],
    ['protocol-relative admin', '//evil.com/admin/index.php', false],
    ['protocol-relative oauth', '//evil.com/oauth/authorize', false],
    ['slash-backslash path', '/\evil.com/admin/', false],
    ['admin in query only', '/x?/admin/index.php', false],
    ['admin in foreign query param', '/api/x.php?r=/admin/index.php', false],
    ['admin path traversal', '/admin/../../evil', false],
    ['https foreign admin', 'https://evil.com/admin/', false],
    ['http foreign oauth', 'http://evil.com/oauth/authorize', false],
];

foreach ($cases as [$label, $url, $allow]) {
    assert_redirect($label, $url, $allow);
}

exit($failures === 0 ? 0 : 1);