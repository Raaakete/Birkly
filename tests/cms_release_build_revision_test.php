<?php
/**
 * Release zip includes BUILD_REVISION for health.php deploy revision.
 * Run: php tests/cms_release_build_revision_test.php
 */

declare(strict_types=1);

$root = dirname(__DIR__);
if (DIRECTORY_SEPARATOR === '\\') {
    fwrite(STDOUT, "cms_release_build_revision_test: skipped on Windows (needs bash + git)\n");
    exit(0);
}

$out = sys_get_temp_dir() . '/birkly-release-test-' . bin2hex(random_bytes(4)) . '.zip';
$revision = 'test-rev-' . bin2hex(random_bytes(4));

putenv('OUT=' . $out);
putenv('BIRKLY_BUILD_REVISION=' . $revision);
$cmd = 'cd ' . escapeshellarg($root) . ' && bash scripts/build-cms-release.sh';
exec($cmd, $lines, $code);
if ($code !== 0 || !is_file($out)) {
    fwrite(STDERR, "FAIL: build-cms-release.sh failed\n");
    exit(1);
}

$zip = new ZipArchive();
if ($zip->open($out) !== true) {
    fwrite(STDERR, "FAIL: cannot open zip\n");
    exit(1);
}
$contents = $zip->getFromName('BUILD_REVISION');
$zip->close();
@unlink($out);

if (!is_string($contents) || trim($contents) !== $revision) {
    fwrite(STDERR, "FAIL: BUILD_REVISION missing or wrong in zip\n");
    exit(1);
}

fwrite(STDOUT, "release zip includes BUILD_REVISION: PASS\n");