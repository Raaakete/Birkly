<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/core/public_read.php';

$failures = 0;

function se_assert(string $name, bool $ok, string $detail = ''): void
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

se_assert('missing status is not public', birkly_sub_entry_status_is_public(['title' => 'x']) === false);
se_assert('draft is not public', birkly_sub_entry_status_is_public(['status' => 'draft']) === false);
se_assert('published is public', birkly_sub_entry_status_is_public(['status' => 'published']) === true);

$tmp = sys_get_temp_dir() . '/birkly-se-status-' . bin2hex(random_bytes(3));
$prevRoot = $GLOBALS['__birkly_project_root'] ?? null;
$prevData = getenv('BIRKLY_DATA');
$GLOBALS['__birkly_project_root'] = $tmp;
@mkdir($tmp . '/data', 0755, true);
putenv('BIRKLY_DATA=' . $tmp . '/data');
require_once dirname(__DIR__) . '/core/birkly_data_paths.php';
birkly_data_paths_reset_cache();
$flagPath = birkly_sub_entry_status_migration_flag_path();
if (is_file($flagPath)) {
    @unlink($flagPath);
}
$subDir = $tmp . '/content/collections/blog/entries/e1/sub_entries/comments';
@mkdir($subDir, 0755, true);
$legacyFile = $subDir . '/c1.json';
file_put_contents($legacyFile, json_encode(['id' => 'c1', 'body' => 'hello'], JSON_THROW_ON_ERROR));

$count = birkly_migrate_sub_entry_missing_status_to_published();
se_assert('migration updates legacy sub-entry', $count === 1);
$after = json_decode((string) file_get_contents($legacyFile), true);
se_assert('migration sets published status', is_array($after) && ($after['status'] ?? '') === 'published');
se_assert('migration runs once', birkly_migrate_sub_entry_missing_status_to_published() === 0);

$filtered = birkly_filter_public_sub_entries([['body' => 'anon-hidden'], ['status' => 'published', 'body' => 'ok']]);
se_assert('filter hides missing status', count($filtered) === 1 && ($filtered[0]['body'] ?? '') === 'ok');

if ($prevRoot !== null) {
    $GLOBALS['__birkly_project_root'] = $prevRoot;
} else {
    unset($GLOBALS['__birkly_project_root']);
}
if ($prevData !== false) {
    putenv($prevData === '' ? 'BIRKLY_DATA' : 'BIRKLY_DATA=' . $prevData);
} else {
    putenv('BIRKLY_DATA');
}
birkly_data_paths_reset_cache();

function se_rmtree(string $dir): void
{
    if (!is_dir($dir)) {
        return;
    }
    foreach (scandir($dir) ?: [] as $item) {
        if ($item === '.' || $item === '..') {
            continue;
        }
        $path = $dir . '/' . $item;
        is_dir($path) ? se_rmtree($path) : @unlink($path);
    }
    @rmdir($dir);
}

se_rmtree($tmp);
if (is_file($flagPath)) {
    @unlink($flagPath);
}
@rmdir(dirname($flagPath));
@rmdir(dirname(dirname($flagPath)));

exit($failures > 0 ? 1 : 0);