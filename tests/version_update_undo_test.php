<?php
/**
 * Undo last CMS update — capture, undo, redo, staging cleanup.
 */

declare(strict_types=1);

require_once dirname(__DIR__) . '/core/version.php';
require_once dirname(__DIR__) . '/core/update_undo.php';
require_once dirname(__DIR__) . '/core/update_staging.php';
require_once dirname(__DIR__) . '/core/cms_release_manifest.php';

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

function cleanup_dir(string $dir): void
{
    if (!is_dir($dir)) {
        return;
    }
    $iterator = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($dir, RecursiveDirectoryIterator::SKIP_DOTS),
        RecursiveIteratorIterator::CHILD_FIRST
    );
    foreach ($iterator as $item) {
        if ($item->isDir()) {
            rmdir($item->getPathname());
        } else {
            unlink($item->getPathname());
        }
    }
    rmdir($dir);
}

function seed_program_tree(string $root, string $label): void
{
    @mkdir($root . '/core', 0755, true);
    @mkdir($root . '/admin', 0755, true);
    @mkdir($root . '/api', 0755, true);
    @mkdir($root . '/plugins/sample-plugin', 0755, true);
    @mkdir($root . '/scripts', 0755, true);
    file_put_contents($root . '/scripts/cms-release-manifest.json', file_get_contents(dirname(__DIR__) . '/scripts/cms-release-manifest.json'));
    file_put_contents($root . '/core/boot.php', '<?php // ' . $label);
    file_put_contents($root . '/admin/index.php', '<?php // ' . $label);
    file_put_contents($root . '/api/session.php', '<?php // ' . $label);
    file_put_contents($root . '/plugins/sample-plugin/plugin.json', '{"id":"sample","version":"1.0.0"}');
    file_put_contents($root . '/index.php', '<?php // ' . $label);
    file_put_contents($root . '/VERSION', trim($label) . "\n");
    file_put_contents($root . '/BUILD_REVISION', 'rev-' . trim($label) . "\n");
    file_put_contents($root . '/0_START-HERE.html', '<html>start ' . $label . '</html>');
}

function seed_data_tree(string $root, string $marker): void
{
    foreach (['settings', 'content', 'users', 'project'] as $tree) {
        @mkdir($root . '/' . $tree, 0755, true);
        file_put_contents($root . '/' . $tree . '/marker.txt', $marker);
    }
}

function staged_leftovers(string $root): array
{
    $suffix = birkly_update_staging_suffix();
    $found = [];

    $iterator = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($root, RecursiveDirectoryIterator::SKIP_DOTS)
    );
    foreach ($iterator as $file) {
        if (!$file->isFile()) {
            continue;
        }
        if (str_ends_with($file->getFilename(), $suffix)) {
            $found[] = $file->getPathname();
        }
    }

    return $found;
}

$paths = birkly_cms_release_runtime_paths(dirname(__DIR__));
assert_true('runtime manifest lists plugins', in_array('plugins', $paths['directories'], true));

$root = sys_get_temp_dir() . '/birkly-undo-e2e-' . uniqid();
mkdir($root, 0755, true);
mkdir($root . '/data', 0755, true);

try {
    seed_program_tree($root, '0.0.4');
    seed_data_tree($root, 'pre-update');

    $captureErr = birkly_update_undo_capture_before_install($root, '0.0.4');
    assert_true('capture before install succeeds', $captureErr === null, (string) $captureErr);

    seed_program_tree($root, '0.0.5');
    @mkdir($root . '/core', 0755, true);
    file_put_contents($root . '/core/entry_legacy_status.php', '<?php // added in 0.0.5');
    file_put_contents($root . '/BUILD_REVISION', "rev-new\n");
    file_put_contents($root . '/0_START-HERE.html', '<html>updated start</html>');
    seed_data_tree($root, 'post-update');
    mkdir($root . '/data/migrations', 0755, true);
    file_put_contents($root . '/data/migrations/sub_entry_status_published_v1.flag', "migrated\n");
    file_put_contents($root . '/content/only-after-update.txt', 'orphan');
    birkly_update_undo_finalize_install($root, '0.0.5');

    assert_true('VERSION is 0.0.5 after update', trim((string) file_get_contents($root . '/VERSION')) === '0.0.5');
    assert_true('post-update data live', (string) file_get_contents($root . '/content/marker.txt') === 'post-update');
    assert_true('migration flag present after update', is_file($root . '/data/migrations/sub_entry_status_published_v1.flag'));
    assert_true('orphan content file after update', is_file($root . '/content/only-after-update.txt'));

    $undo = birkly_update_undo_execute($root, false);
    assert_true('undo succeeds', !empty($undo['ok']), (string) ($undo['error'] ?? ''));
    birkly_apply_staged_update_files($root, true);

    assert_true('program rolled back to 0.0.4', str_contains((string) file_get_contents($root . '/core/boot.php'), '0.0.4'));
    assert_true('update-only core file removed on undo', !is_file($root . '/core/entry_legacy_status.php'));
    assert_true('BUILD_REVISION restored on undo', trim((string) file_get_contents($root . '/BUILD_REVISION')) === 'rev-0.0.4');
    assert_true('0_START-HERE restored on undo', str_contains((string) file_get_contents($root . '/0_START-HERE.html'), '0.0.4'));
    assert_true('VERSION restored to 0.0.4', trim((string) file_get_contents($root . '/VERSION')) === '0.0.4');
    assert_true('data snapshot restored (pre-update)', (string) file_get_contents($root . '/content/marker.txt') === 'pre-update');
    assert_true('orphan content file removed on replace restore', !is_file($root . '/content/only-after-update.txt'));
    assert_true(
        'migrations removed on undo when absent from pre-update snapshot',
        !is_file($root . '/data/migrations/sub_entry_status_published_v1.flag')
    );
    assert_true('plugins included in undo', is_file($root . '/plugins/sample-plugin/plugin.json'));

    $leftovers = staged_leftovers($root);
    assert_true('no leftover *.birkly-staged after undo', $leftovers === [], implode(', ', $leftovers));

    file_put_contents($root . '/content/marker.txt', 'after-undo-edit');
    $redo = birkly_update_undo_execute($root, true);
    assert_true('redo undo succeeds', !empty($redo['ok']), (string) ($redo['error'] ?? ''));
    birkly_apply_staged_update_files($root, true);

    assert_true('redo restores post-update program', str_contains((string) file_get_contents($root . '/core/boot.php'), '0.0.5'));
    assert_true('redo restores post-update data', (string) file_get_contents($root . '/content/marker.txt') === 'post-update');
    assert_true('migration flag still present after redo', is_file($root . '/data/migrations/sub_entry_status_published_v1.flag'));

    $leftoversRedo = staged_leftovers($root);
    assert_true('no staged files after redo', $leftoversRedo === [], implode(', ', $leftoversRedo));

    $status = birkly_update_undo_status($root);
    assert_true('undo still available after redo', !empty($status['can_undo']));
    assert_true('redo hidden after successful redo', empty($status['can_redo']));
} finally {
    cleanup_dir($root);
}

$unreadableRoot = sys_get_temp_dir() . '/birkly-undo-unreadable-' . uniqid();
mkdir($unreadableRoot, 0755, true);
mkdir($unreadableRoot . '/data', 0755, true);

try {
    seed_program_tree($unreadableRoot, '0.0.4');
    seed_data_tree($unreadableRoot, 'pre-update');
    $blockedFile = $unreadableRoot . '/content/unreadable.dat';
    file_put_contents($blockedFile, "cannot copy\n");
    @chmod($blockedFile, 0000);

    // chmod(0000) is not enforced on Windows NTFS the way it is on Unix.
    if (DIRECTORY_SEPARATOR === '\\') {
        echo "unreadable content undo-skip checks: skipped on Windows\n";
    } else {
        $attempt = birkly_update_undo_attempt_capture_before_install($unreadableRoot, '0.0.4');
        assert_true('unreadable content skips undo capture', ($attempt['status'] ?? '') === 'skipped', json_encode($attempt));
        assert_true('skip reason mentions content', str_contains((string) ($attempt['reason'] ?? ''), 'content'));

        birkly_update_undo_record_install_skip($unreadableRoot, (string) $attempt['reason']);
        birkly_update_undo_finalize_install($unreadableRoot, '0.0.5');
        $skipStatus = birkly_update_undo_status($unreadableRoot);
        assert_true('can_undo false when capture skipped', empty($skipStatus['can_undo']));
        assert_true('admin skip notice present', !empty($skipStatus['skip_notice']));
        assert_true(
            'skip notice uses required wording',
            str_starts_with((string) ($skipStatus['skip_notice'] ?? ''), 'Undo is not available for this update:')
        );
    }

    @chmod($blockedFile, 0644);
} finally {
    if (isset($blockedFile) && is_file($blockedFile)) {
        @chmod($blockedFile, 0644);
    }
    cleanup_dir($unreadableRoot);
}

$dockerRoot = sys_get_temp_dir() . '/birkly-undo-docker-' . uniqid();
mkdir($dockerRoot, 0755, true);
mkdir($dockerRoot . '/data', 0755, true);
file_put_contents($dockerRoot . '/.birkly-docker', "1\n");

try {
    seed_program_tree($dockerRoot, '0.0.4');
    seed_data_tree($dockerRoot, 'pre-update');
    assert_true('docker capture ok', birkly_update_undo_capture_before_install($dockerRoot, '0.0.4') === null);
    seed_program_tree($dockerRoot, '0.0.5');
    birkly_update_undo_finalize_install($dockerRoot, '0.0.5');

    $dockerStatus = birkly_update_undo_status($dockerRoot);
    assert_true('docker status omits in-app undo', empty($dockerStatus['can_undo']));
    assert_true('docker undo notice when snapshot exists', !empty($dockerStatus['docker_undo_notice']));
    assert_true(
        'docker notice mentions image redeploy',
        str_contains((string) ($dockerStatus['docker_undo_notice'] ?? ''), 'Docker')
    );

    $dockerExec = birkly_update_undo_execute($dockerRoot, false);
    assert_true('docker blocks in-app undo execute', empty($dockerExec['ok']));
} finally {
    cleanup_dir($dockerRoot);
}

if ($failures > 0) {
    echo "\nversion_update_undo_test: FAIL ($failures)\n";
    exit(1);
}

echo "\nversion_update_undo_test: PASS\n";
exit(0);