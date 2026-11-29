<?php

declare(strict_types=1);

/**
 * Phase 2.1: path traversal contract across safe_path, project, media, backup, community users.
 */

$root = dirname(__DIR__);
require_once $root . '/core/storage/safe_path.php';
require_once $root . '/core/storage/FlatFileStorage.php';
require_once $root . '/core/project_site_filesystem.php';
require_once $root . '/core/media_storage.php';
require_once $root . '/core/backup.php';
require_once $root . '/core/community_user_files.php';

$failures = 0;

function sp_assert(string $name, bool $ok, string $detail = ''): void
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

$payloads = [
    '../etc/passwd',
    '..%2fetc%2fpasswd',
    '/etc/passwd',
    "foo\0bar",
    '....//....//etc/passwd',
    '..\\settings\\admin.json',
];

foreach ($payloads as $payload) {
    sp_assert('sanitize rejects ' . json_encode($payload), birkly_path_sanitize_relative($payload) === null);
}

sp_assert('sanitize allows normal nested path', birkly_path_sanitize_relative('pages/about.html') === 'pages/about.html');

$tmp = sys_get_temp_dir() . '/birkly-safe-path-' . bin2hex(random_bytes(3));
@mkdir($tmp . '/project/pages', 0755, true);
file_put_contents($tmp . '/project/pages/ok.html', '<p>ok</p>');
@mkdir($tmp . '/media', 0755, true);
@mkdir($tmp . '/settings', 0755, true);
file_put_contents($tmp . '/settings/secret.json', '{}');

$fs = new ProjectSiteFileSystem($tmp . '/project');
sp_assert('project read rejects traversal', $fs->readFile('../settings/secret.json') === null);
sp_assert('project read rejects encoded traversal', $fs->readFile('..%2f..%2fsettings%2fsecret.json') === null);
sp_assert('project read ok file', ($r = $fs->readFile('pages/ok.html')) !== null && str_contains($r['content'], 'ok'));

foreach ($payloads as $payload) {
    if ($payload === "foo\0bar") {
        continue;
    }
    sp_assert('media folder rejects ' . json_encode($payload), !birkly_validate_media_folder($payload));
}
sp_assert('media folder allows assets', birkly_validate_media_folder('assets/logos'));
$badMedia = birkly_ensure_media_folder('..%2f..%2fsettings');
sp_assert('ensure_media_folder rejects traversal', ($badMedia['ok'] ?? true) === false);

$goodMedia = birkly_ensure_media_folder('uploads');
sp_assert('ensure_media_folder allows normal folder', ($goodMedia['ok'] ?? false) === true);
$mediaResolved = birkly_path_resolve_under_base(birkly_media_dir(), 'uploads');
sp_assert(
    'media resolved path stays under media root',
    is_string($mediaResolved)
        && str_starts_with(str_replace('\\', '/', $mediaResolved), str_replace('\\', '/', birkly_media_dir()))
);

$storage = new FlatFileStorage($tmp);
@mkdir($tmp . '/content/collections/blog/entries', 0755, true);
file_put_contents($tmp . '/content/secret.txt', 'x');
sp_assert(
    'FlatFileStorage rejects traversal read',
    $storage->read('collections/../../secret.txt') === null
);

sp_assert('backup zip rejects traversal entry', birkly_backup_entry_relative('../settings/admin.json') === null);
sp_assert('backup zip rejects encoded dotdot', birkly_backup_entry_relative('content%2f..%2fsettings/x') === null);
sp_assert('backup zip allows content tree', birkly_backup_entry_relative('content/collections/blog/x.json') === 'content/collections/blog/x.json');

$entriesDir = $tmp . '/community';
@mkdir($entriesDir, 0755, true);
sp_assert('community user id rejects traversal', community_users_entry_file($entriesDir, '../secret') === null);

// Symlink escape under project/
$linkTarget = $tmp . '/settings';
$linkPath = $tmp . '/project/pages/evil-link.html';
if (@symlink($linkTarget, $linkPath)) {
    sp_assert('project read rejects symlink escape', $fs->readFile('pages/evil-link.html') === null);
    @unlink($linkPath);
}

$adminProbe = tempnam(sys_get_temp_dir(), 'spidx');
if ($adminProbe !== false) {
    $probeFile = $adminProbe . '.php';
    rename($adminProbe, $probeFile);
    file_put_contents($probeFile, <<<'PHP'
<?php
$_SERVER['HTTP_HOST'] = 'localhost';
$_SERVER['REQUEST_METHOD'] = 'GET';
$_GET['action'] = 'read';
$_GET['path'] = $argv[1];
$GLOBALS['__birkly_project_root'] = $argv[2];
ob_start();
try {
    require $argv[3];
} catch (Throwable $e) {
    echo 'error';
}
echo ob_get_clean();
PHP);
    $out = [];
    $code = 0;
    $envRoot = $tmp;
    exec(
        escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($probeFile) . ' '
        . escapeshellarg('..%2f..%2fsettings%2fsecret.json') . ' '
        . escapeshellarg($envRoot) . ' '
        . escapeshellarg($root . '/api/project_site.php') . ' 2>&1',
        $out,
        $code
    );
    $body = implode("\n", $out);
    $decoded = json_decode($body, true);
    $blocked = !is_array($decoded)
        || ($decoded['status'] ?? '') !== 'ok'
        || !isset($decoded['data']['content']);
    sp_assert('project_site API blocks traversal read', $blocked, $body);
    @unlink($probeFile);
}

// cleanup
function sp_rmtree(string $dir): void
{
    if (!is_dir($dir)) {
        return;
    }
    foreach (scandir($dir) ?: [] as $item) {
        if ($item === '.' || $item === '..') {
            continue;
        }
        $path = $dir . '/' . $item;
        if (is_dir($path)) {
            sp_rmtree($path);
        } else {
            unlink($path);
        }
    }
    rmdir($dir);
}
sp_rmtree($tmp);

if ($failures > 0) {
    fwrite(STDERR, "safe_path_traversal_test: {$failures} failure(s)\n");
    exit(1);
}

echo "safe_path_traversal_test: PASS\n";
exit(0);