<?php
/**
 * Release zip ships manifest-allowlisted scripts/ paths (MCP desktop, builds, fixtures).
 */

declare(strict_types=1);

$root = dirname(__DIR__);
if (DIRECTORY_SEPARATOR === '\\') {
    fwrite(STDOUT, "cms_release_shipped_scripts_test: skipped on Windows (needs bash + git)\n");
    exit(0);
}

$out = sys_get_temp_dir() . '/birkly-release-scripts-test-' . bin2hex(random_bytes(4)) . '.zip';

$required = [
    'scripts/birkly-mcp-desktop-install.php',
    'scripts/birkly-mcp-desktop.php',
    'scripts/build-cms-release.sh',
    'scripts/build-plugin-zip.sh',
    'scripts/create-default-user.php',
    'scripts/reset-admin-password.php',
    'scripts/migrate-mcp-endpoints.php',
    'scripts/fixtures/demo-page-snapshots.json',
    'scripts/fixtures/kekaba-embed-excludes.txt',
    'scripts/windows-php-common.ps1',
];

putenv('OUT=' . $out);
$cmd = 'cd ' . escapeshellarg($root) . ' && bash scripts/build-cms-release.sh';
exec($cmd, $lines, $code);
if ($code !== 0 || !is_file($out)) {
    fwrite(STDERR, "FAIL: build-cms-release.sh failed\n" . implode("\n", $lines) . "\n");
    exit(1);
}

$zip = new ZipArchive();
if ($zip->open($out) !== true) {
    fwrite(STDERR, "FAIL: cannot open zip\n");
    exit(1);
}

$missing = [];
foreach ($required as $path) {
    if ($zip->locateName($path) === false) {
        $missing[] = $path;
    }
}

for ($i = 0; $i < $zip->numFiles; $i++) {
    $name = $zip->getNameIndex($i);
  if (is_string($name) && (str_starts_with($name, 'backups/') || $name === 'backups')) {
      $zip->close();
      @unlink($out);
      fwrite(STDERR, "FAIL: backups/ must not ship in release zip: $name\n");
      exit(1);
  }
}

$zip->close();
@unlink($out);

if ($missing !== []) {
    fwrite(STDERR, "FAIL: release zip missing required scripts paths:\n  " . implode("\n  ", $missing) . "\n");
    exit(1);
}

fwrite(STDOUT, "release zip ships allowlisted scripts and no backups/: PASS\n");