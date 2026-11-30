<?php
/**
 * Hub deferred update promotion — manifest ∪ disk discovery, root index.php staging.
 */

declare(strict_types=1);

require_once dirname(__DIR__) . '/core/update_staging.php';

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

$root = dirname(__DIR__) . '/temp/staging-manifest-' . uniqid();
mkdir($root . '/lang', 0777, true);
mkdir($root . '/scripts', 0777, true);
mkdir($root . '/core', 0777, true);
mkdir($root . '/data/cms_update_staging', 0777, true);

try {
  // (1) manifest ∪ disk: lang file only listed in manifest, scripts only on disk
    file_put_contents($root . '/lang/de.php.birkly-staged', '<?php');
    file_put_contents($root . '/scripts/build.php.birkly-staged', '#');
    birkly_update_staging_manifest_write(['lang/de.php', 'core/missing.php'], $root);

    $listed = birkly_list_pending_staged_relative_paths($root);
    assert_true('manifest lists existing staged lang', in_array('lang/de.php', $listed, true));
    assert_true('disk discovers scripts staging', in_array('scripts/build.php', $listed, true));
    assert_true('manifest skips missing blob', !in_array('core/missing.php', $listed, true));

    // (2) root index.php.birkly-staged discovered
    file_put_contents($root . '/index.php.birkly-staged', '<?php // staged');
    $listedRoot = birkly_list_pending_staged_relative_paths($root);
    assert_true('root index.php staging discovered', in_array('index.php', $listedRoot, true));

    // (3) promotion order: core before root index
    touch($root . '/core/boot.php.birkly-staged');
    $promotions = birkly_collect_staged_update_promotions($root);
    $order = array_map(static fn(array $p): string => $p['relative'], $promotions);
    $coreIndex = array_search('core/boot.php', $order, true);
    $indexIndex = array_search('index.php', $order, true);
    assert_true(
        'core promotes before root index.php',
        $coreIndex !== false && $indexIndex !== false && $coreIndex < $indexIndex,
        'order: ' . implode(', ', $order)
    );

    // (4) apply clears staging and manifest
    file_put_contents($root . '/core/boot.php.birkly-staged', '<?php // boot');
    birkly_update_staging_manifest_write(birkly_list_pending_staged_relative_paths($root), $root);
    birkly_apply_staged_update_files($root);
    assert_true('no staged files after apply', birkly_count_pending_staged_update_files($root) === 0);
    assert_true('manifest removed when empty', !is_file(birkly_update_staging_manifest_path($root)));
    assert_true('index.php promoted', is_file($root . '/index.php') && !is_file($root . '/index.php.birkly-staged'));
} finally {
    cleanup_dir($root);
}

if ($failures > 0) {
    echo "\nversion_update_staging_manifest_test: FAIL ($failures)\n";
    exit(1);
}

echo "\nversion_update_staging_manifest_test: PASS\n";
exit(0);