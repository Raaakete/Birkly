<?php
/**
 * Invited users skip the install wizard and see the welcome modal on first dashboard visit.
 */

declare(strict_types=1);

$root = dirname(__DIR__);
$GLOBALS['__HARU_INTERNAL_CALL'] = true;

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

require_once $root . '/core/birkly_paths.php';
require_once $root . '/api/storage.php';
require_once $root . '/api/onboarding.php';

$email = 'test-invited-' . bin2hex(random_bytes(4)) . '@example.com';
$userKey = normalizeOnboardingUserKey($email);
$userFile = $root . '/users/' . $userKey . '_onboarding.json';

try {
    assert_true(shouldRedirectToOnboarding($email), 'should redirect before init');

    birkly_init_invited_user_onboarding($email);

    assert_true(is_file($userFile), 'onboarding file created');

    $status = getOnboardingStatus($email);
    assert_true(!empty($status['setup_wizard_completed']), 'wizard marked complete');
    assert_true(!empty($status['invited_user']), 'invited flag set');
    assert_true(!empty($status['show_welcome_modal']), 'welcome modal pending');
    assert_true(!shouldRedirectToOnboarding($email), 'no redirect after init');
} finally {
    if (is_file($userFile)) {
        @unlink($userFile);
    }
}

echo PHP_EOL . 'onboarding_invited_user_test: ' . ($failures === 0 ? 'PASS' : "FAIL ($failures)") . PHP_EOL;
exit($failures === 0 ? 0 : 1);
