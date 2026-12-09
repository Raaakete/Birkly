<?php

declare(strict_types=1);

$root = dirname(__DIR__);
$GLOBALS['__HARU_INTERNAL_CALL'] = true;
require_once $root . '/api/onboarding.php';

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

$tmp = sys_get_temp_dir() . '/ob_sanitize_' . bin2hex(random_bytes(3));
@mkdir($tmp . '/users', 0775, true);
$GLOBALS['__birkly_project_root'] = $tmp;

$userId = 'sanitize@test.local';
saveOnboardingProgress($userId, [
    'progress' => ['starter_template' => 'marsk', '_csrf' => 'leak-token'],
]);

$userStorage = birkly_onboarding_storage('users');
$file = normalizeOnboardingUserKey($userId) . '_onboarding.json';
$stored = $userStorage->read($file) ?? [];
assert_true(($stored['progress']['starter_template'] ?? '') === 'marsk', 'progress value kept');
assert_true(!isset($stored['progress']['_csrf']), '_csrf not stored in progress');

$status = getOnboardingStatus($userId, false);
assert_true(!isset($status['progress']['_csrf']), 'status omits progress._csrf');

@unlink($tmp . '/users/' . $file);
@rmdir($tmp . '/users');
@rmdir($tmp);
unset($GLOBALS['__birkly_project_root']);

exit($failures === 0 ? 0 : 1);