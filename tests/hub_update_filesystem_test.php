<?php
/**
 * Hub update filesystem detection (Docker vs zip hosting).
 */

declare(strict_types=1);

require_once dirname(__DIR__) . '/core/hub_update_filesystem.php';

$failures = 0;

function assert_true(string $name, bool $ok, string $detail = ''): void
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

$tempBase = dirname(__DIR__) . '/temp';
if (!is_dir($tempBase)) {
    mkdir($tempBase, 0777, true);
}
$root = $tempBase . '/hub-fs-' . uniqid();
mkdir($root, 0700, true);
mkdir($root . '/core', 0555, true);
foreach (['admin', 'api', 'fieldtypes'] as $programDir) {
    mkdir($root . '/' . $programDir, 0555, true);
}
file_put_contents($root . '/BUILD_REVISION', 'test');

try {
    assert_true('detects docker deployment', birkly_is_docker_deployment($root) === true);
    assert_true('core not writable in fixture', birkly_hub_update_program_dirs_writable($root) === false);
    assert_true(
        'install mode is docker_redeploy',
        birkly_hub_update_install_mode($root) === 'docker_redeploy',
    );

    $writableRoot = $tempBase . '/hub-fs-w-' . uniqid();
    mkdir($writableRoot, 0700, true);
    foreach (['core', 'admin', 'api', 'fieldtypes'] as $programDir) {
        mkdir($writableRoot . '/' . $programDir, 0755, true);
    }
    file_put_contents($writableRoot . '/BUILD_REVISION', 'test');
    try {
        assert_true(
            'docker install mode ignores writable program dirs',
            birkly_hub_update_install_mode($writableRoot) === 'docker_redeploy',
        );
        $writablePreflight = birkly_hub_update_preflight_error($writableRoot, '0.0.6', '0.0.5');
        assert_true(
            'writable docker preflight still blocks in-app install',
            is_string($writablePreflight) && str_contains($writablePreflight, 'Docker'),
        );
    } finally {
        foreach (['core', 'admin', 'api', 'fieldtypes'] as $programDir) {
            if (is_dir($writableRoot . '/' . $programDir)) {
                rmdir($writableRoot . '/' . $programDir);
            }
        }
        if (is_file($writableRoot . '/BUILD_REVISION')) {
            unlink($writableRoot . '/BUILD_REVISION');
        }
        if (is_dir($writableRoot)) {
            rmdir($writableRoot);
        }
    }

    assert_true(
        'docker image reference includes version tag',
        birkly_hub_update_docker_image_reference('0.0.6') === 'ghcr.io/raaakete/birkly:0.0.6',
    );

    $msg = birkly_hub_update_docker_redeploy_message('0.0.6', '0.0.5');
    assert_true(
        'redeploy message includes target image tag',
        str_contains($msg, 'ghcr.io/raaakete/birkly:0.0.6'),
        'got: ' . $msg,
    );
    assert_true(
        'redeploy message includes rollback image tag',
        str_contains($msg, 'ghcr.io/raaakete/birkly:0.0.5'),
        'got: ' . $msg,
    );
    assert_true(
        'redeploy message mentions undo',
        stripos($msg, 'undo') !== false,
    );

    $preflight = birkly_hub_update_preflight_error($root, '0.0.6', '0.0.5');
    assert_true(
        'preflight mentions Docker redeploy',
        is_string($preflight) && str_contains($preflight, 'Docker'),
        'got: ' . var_export($preflight, true),
    );
    assert_true(
        'preflight includes target ghcr tag',
        is_string($preflight) && str_contains($preflight, 'ghcr.io/raaakete/birkly:0.0.6'),
    );
} finally {
    foreach (['core', 'admin', 'api', 'fieldtypes'] as $programDir) {
        if (is_dir($root . '/' . $programDir)) {
            chmod($root . '/' . $programDir, 0755);
            rmdir($root . '/' . $programDir);
        }
    }
    if (is_file($root . '/BUILD_REVISION')) {
        unlink($root . '/BUILD_REVISION');
    }
    if (is_dir($root)) {
        rmdir($root);
    }
}

if ($failures > 0) {
    echo "\nhub_update_filesystem_test: FAIL ($failures)\n";
    exit(1);
}

echo "\nhub_update_filesystem_test: PASS\n";
exit(0);