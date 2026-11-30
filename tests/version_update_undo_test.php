<?php
/**
 * Undo-last-update — manifest paths and meta round-trip.
 */

declare(strict_types=1);

require_once dirname(__DIR__) . '/core/cms_release_manifest.php';
require_once dirname(__DIR__) . '/core/update_undo.php';

$failures = 0;

function undo_assert(string $name, bool $ok): void
{
    global $failures;
    echo $name . ': ' . ($ok ? "PASS\n" : "FAIL\n");
    if (!$ok) {
        $failures++;
    }
}

$root = dirname(__DIR__);
$paths = birkly_cms_release_runtime_paths($root);
undo_assert('runtime manifest lists core', in_array('core', $paths['directories'] ?? [], true));
undo_assert('runtime manifest lists plugins', in_array('plugins', $paths['directories'] ?? [], true));
undo_assert('runtime manifest lists index.php', in_array('index.php', $paths['files'] ?? [], true));

undo_assert('undo not available on clean tree', !birkly_update_undo_available($root));

$tmp = sys_get_temp_dir() . '/birkly-undo-test-' . uniqid();
mkdir($tmp . '/data/update_undo/program', 0775, true);
file_put_contents($tmp . '/data/update_undo/program/.complete', '1');
birkly_update_undo_write_meta([
    'undo_available' => true,
    'backed_up_at' => gmdate('c'),
    'from_version' => '0.0.4',
    'to_version' => '0.0.5',
], $tmp);
undo_assert('undo available when meta + program snapshot exist', birkly_update_undo_available($tmp));

if ($failures > 0) {
    fwrite(STDERR, "version_update_undo_test failures: {$failures}\n");
    exit(1);
}

echo "version_update_undo_test: PASS\n";