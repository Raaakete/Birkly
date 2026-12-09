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

$apiDir = $root . '/api';
$skip = array_flip(birkly_api_support_includes());
$hasUsers = birkly_api_guard_expects_auth_block();

foreach (glob($apiDir . '/*.php') ?: [] as $path) {
    $basename = basename($path);
    if (isset($skip[$basename])) {
        continue;
    }

    $actions = birkly_api_discover_actions($path);
    foreach ($actions as $action) {
        $label = $basename . ($action !== '' ? '?action=' . $action : '');

        foreach (['GET', 'POST'] as $method) {
            $probe = birkly_api_probe_anonymous($root, $basename, $action, $method);
            if (!$probe['ok']) {
                assert_true(false, $label . ' probe failed: ' . $probe['body']);
                continue;
            }

            $body = $probe['body'];
            if (!birkly_api_response_is_anonymous_success($body)) {
                continue;
            }

            $query = $action !== '' ? ['action' => $action] : [];
            if ($basename === 'settings.php' && $action === 'get') {
                $query['category'] = 'all';
            }

            $allowed = birkly_api_anonymous_ok_when_has_users($basename, $action, $query);
            if ($hasUsers && !$allowed) {
                assert_true(false, $label . ' (' . $method . ') must not return ok without session: ' . substr($body, 0, 240));
            }
        }
    }
}

// Logged-out build_info must not expose PHP version.
$buildProbe = birkly_api_probe_anonymous($root, 'build_info.php', '');
if ($buildProbe['ok']) {
    $buildJson = json_decode($buildProbe['body'], true);
    assert_true(is_array($buildJson) && !isset($buildJson['php']), 'build_info hides php when logged out');
}

if (!$hasUsers) {
    echo "NOTE install has no users; setup-only endpoints not fully exercised\n";
}

exit($failures === 0 ? 0 : 1);