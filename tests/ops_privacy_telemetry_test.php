<?php
/**
 * Ops privacy — telemetry off, install id stability, registration id consistency.
 */

declare(strict_types=1);

$root = dirname(__DIR__);
require_once $root . '/core/platform.php';
require_once $root . '/core/platform_ops.php';
require_once $root . '/core/marketplace.php';

$errors = [];

function ops_privacy_assert(bool $ok, string $message, array &$errors): void
{
    if (!$ok) {
        $errors[] = $message;
    }
}

$previousConfig = $GLOBALS['__birkly_platform_config'] ?? null;
$hadConfig = array_key_exists('__birkly_platform_config', $GLOBALS);
$previousInstall = $GLOBALS['__birkly_installation_id'] ?? null;
$hadInstall = array_key_exists('__birkly_installation_id', $GLOBALS);
$previousHost = $_SERVER['HTTP_HOST'] ?? null;

try {
    $GLOBALS['__birkly_platform_config'] = ['ops_telemetry_enabled' => false];
    ops_privacy_assert(birkly_ops_telemetry_enabled() === false, 'ops_telemetry_enabled false in config', $errors);
  ops_privacy_assert(
        !array_key_exists('installation_id', birkly_ops_updates_check_query_params('1.0.0')),
        'telemetry off: update check must omit installation_id',
        $errors
    );
    $paramsOff = birkly_ops_updates_check_query_params('1.0.0');
    ops_privacy_assert(
        ($paramsOff['version'] ?? '') === '1.0.0' && ($paramsOff['channel'] ?? '') !== '',
        'telemetry off: update check still sends version and channel',
        $errors
    );

    $GLOBALS['__birkly_platform_config'] = [];
    ops_privacy_assert(birkly_ops_telemetry_enabled() === true, 'default telemetry is on', $errors);

    $GLOBALS['__birkly_platform_config'] = [
        'ops_telemetry_enabled' => true,
        'install_id' => 'config-install',
    ];
    $paramsOn = birkly_ops_updates_check_query_params('0.0.5');
    ops_privacy_assert(
        ($paramsOn['installation_id'] ?? '') === 'config-install',
        'telemetry on: update check uses registration install id',
        $errors
    );

    $freshInst = 'inst_' . str_repeat('5', 32);
    $GLOBALS['__birkly_platform_config'] = [];
    $GLOBALS['__birkly_installation_id'] = $freshInst;
    $_SERVER['HTTP_HOST'] = 'myshop.example.com';
    $idBeforeSecret = birkly_ops_registration_install_id();
    ops_privacy_assert($idBeforeSecret === $freshInst, 'new install registers as inst_ before relay secret is stored', $errors);
    $GLOBALS['__birkly_platform_config'] = [
        'feedback_relay_secret' => 'new-relay-secret',
        'install_id' => $idBeforeSecret,
    ];
    $idAfterPersist = birkly_ops_registration_install_id();
    ops_privacy_assert($idAfterPersist === $freshInst, 'install_id persisted with relay secret stays inst_', $errors);
    $paramsFresh = birkly_ops_updates_check_query_params('0.0.5');
    ops_privacy_assert(
        ($paramsFresh['installation_id'] ?? '') === $freshInst,
        'update check matches inst_ after register persist',
        $errors
    );

    $GLOBALS['__birkly_platform_config'] = ['feedback_relay_secret' => 'legacy-secret'];
    $GLOBALS['__birkly_installation_id'] = 'inst_' . str_repeat('b', 32);
    $_SERVER['HTTP_HOST'] = 'legacy.example.com';
    $legacyReg = birkly_ops_registration_install_id();
    $legacyPlatform = birkly_platform_install_id();
    ops_privacy_assert($legacyReg === $legacyPlatform, 'legacy secret keeps host-based registration id', $errors);
    ops_privacy_assert(
        $legacyReg !== 'inst_' . str_repeat('b', 32),
        'legacy secret must not switch to inst_ id',
        $errors
    );

    $first = $legacyReg;
    $second = birkly_ops_registration_install_id();
    ops_privacy_assert($first === $second, 'registration install id is stable across calls', $errors);

    $GLOBALS['__birkly_platform_config'] = ['ops_telemetry_enabled' => false];
    putenv('BIRKLY_FEEDBACK_RELAY_SECRET');
    ops_privacy_assert(
        birkly_ops_register_installation(true) === '',
        'telemetry off: register returns empty when no secret',
        $errors
    );
    $GLOBALS['__birkly_platform_config'] = [
        'ops_telemetry_enabled' => false,
        'feedback_relay_secret' => 'keep-me',
    ];
    ops_privacy_assert(
        birkly_ops_register_installation(true) === 'keep-me',
        'telemetry off: register returns existing secret without network',
        $errors
    );

    $GLOBALS['__HARU_INTERNAL_CALL'] = true;
    require_once $root . '/api/feedback.php';
    unset($GLOBALS['__HARU_INTERNAL_CALL']);
    ops_privacy_assert(
        feedback_sanitize_page_context('https://cms.example.com/admin/?page=settings') === '/admin/?page=settings',
        'feedback page_context strips host',
        $errors
    );
} finally {
    if ($hadConfig) {
        $GLOBALS['__birkly_platform_config'] = $previousConfig;
    } else {
        unset($GLOBALS['__birkly_platform_config']);
    }
    if ($hadInstall) {
        $GLOBALS['__birkly_installation_id'] = $previousInstall;
    } else {
        unset($GLOBALS['__birkly_installation_id']);
    }
    if ($previousHost !== null) {
        $_SERVER['HTTP_HOST'] = $previousHost;
    } else {
        unset($_SERVER['HTTP_HOST']);
    }
    birkly_platform_config_reset();
}

if ($errors !== []) {
    fwrite(STDERR, implode("\n", $errors) . "\n");
    exit(1);
}

echo "ops_privacy_telemetry_test: PASS\n";