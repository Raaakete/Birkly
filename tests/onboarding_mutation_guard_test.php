<?php

declare(strict_types=1);

$root = dirname(__DIR__);
require_once $root . '/core/api_public_allowlist.php';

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

$getStarter = birkly_api_probe_viewer_post($root, 'onboarding.php', 'install_starter');
assert_true($getStarter['ok'], 'viewer probe booted');
assert_true(!birkly_api_response_is_anonymous_success($getStarter['body']), 'viewer install_starter without CSRF blocked');

$anonGet = birkly_api_probe_anonymous($root, 'onboarding.php', 'install_starter', 'GET');
assert_true($anonGet['ok'], 'anonymous probe booted');
assert_true(!birkly_api_response_is_anonymous_success($anonGet['body']), 'GET install_starter blocked');

exit($failures === 0 ? 0 : 1);