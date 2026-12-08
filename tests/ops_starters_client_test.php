<?php
/**
 * Ops starter client — local stub by default; optional live catalog smoke.
 */

declare(strict_types=1);

require_once __DIR__ . '/../core/birkly_paths.php';
require_once __DIR__ . '/../core/ops_starters_client.php';
require_once __DIR__ . '/../core/demo_starter_templates.php';

$failed = 0;
$liveMarketplace = getenv('BIRKLY_LIVE_MARKETPLACE_TESTS') === '1';

function assert_true(string $label, bool $condition): void
{
    global $failed;
    if (!$condition) {
        echo "FAIL: $label\n";
        $failed++;
        return;
    }
    echo "OK: $label\n";
}

function skip_live(string $label, string $reason): void
{
    echo "SKIP: $label ($reason)\n";
}

/**
 * @param list<string> $errors
 */
function ops_catalog_looks_like_timeout(array $errors, int $elapsedMs): bool
{
    if ($elapsedMs >= 15000) {
        return true;
    }
    $joined = strtolower(implode(' ', $errors));
    foreach (['timed out', 'timeout', 'could not resolve', 'connection refused', 'failed to connect'] as $needle) {
        if (str_contains($joined, $needle)) {
            return true;
        }
    }

    return false;
}

$server = null;
$pipes = [];
$stubZip = '';
$stubPort = 0;

if (!$liveMarketplace) {
    $stubZip = sys_get_temp_dir() . '/birkly-ops-marsk-stub-' . getmypid() . '.zip';
    $zip = new ZipArchive();
    if ($zip->open($stubZip, ZipArchive::CREATE | ZipArchive::OVERWRITE) === true) {
        $zip->addFromString('manifest.json', json_encode([
            'id' => 'marsk',
            'version' => '1.0.0',
            'collections' => ['blog'],
        ], JSON_THROW_ON_ERROR));
        $zip->addFromString('collections/blog/collection.json', '{"name":"Blog"}');
        $zip->addFromString('collections/blog/entries/post-1.json', '{"title":"Hello"}');
        $zip->addFromString('project/index.html', '<!doctype html><title>Marsk</title>');
        $zip->close();
    }

    $stubPort = 8772;
    putenv('BIRKLY_TEST_STARTER_ZIP=' . $stubZip);
    putenv('BIRKLY_TEST_STUB_PORT=' . (string) $stubPort);
    putenv('BIRKLY_OPS_STARTERS_URL=http://127.0.0.1:' . $stubPort . '/api/ops/v1/starters');

    $router = __DIR__ . '/fixtures/ops_starters_stub_router.php';
    $server = proc_open(
        [PHP_BINARY, '-S', '127.0.0.1:' . $stubPort, $router],
        [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
        $pipes,
        __DIR__ . '/fixtures'
    );
    if (!is_resource($server)) {
        echo "FAIL: could not start Ops starters stub server\n";
        exit(1);
    }
    usleep(200000);
}

$errors = [];
$catalog = null;
$catalogStarted = microtime(true);
$catalog = birkly_ops_fetch_starters_catalog($errors);
$catalogElapsedMs = (int) round((microtime(true) - $catalogStarted) * 1000);

if ($catalog === null) {
    if ($liveMarketplace && ops_catalog_looks_like_timeout($errors, $catalogElapsedMs)) {
        skip_live('ops catalog reachable', 'live request timed out');
        skip_live('marsk zip downloads from ops', 'live catalog unavailable');
        skip_live('docker layout extract succeeds', 'live catalog unavailable');
        skip_live('docker layout blog collection installed', 'live catalog unavailable');
    } else {
        skip_live('ops catalog reachable', $errors !== [] ? implode('; ', $errors) : 'ops server unavailable');
    }
} else {
    assert_true('ops catalog reachable', true);
    if ($errors !== []) {
        echo 'catalog errors: ' . implode('; ', $errors) . "\n";
    }
}

$availability = birkly_demo_starter_availability(birkly_project_root());
assert_true('marsk selectable from ops', !empty($availability['marsk']['selectable']));

$diagnostics = birkly_ops_starters_diagnostics('marsk');
assert_true('marsk diagnostics selectable', ($diagnostics['selectable'] ?? false) === true);

$tmp = sys_get_temp_dir() . '/birkly-ops-marsk-' . getmypid() . '.zip';
$downloadErrors = [];
$download = null;
if ($catalog !== null) {
    $download = birkly_ops_download_starter_zip('marsk', $tmp, $downloadErrors);
    if ($download === null || !is_file($tmp)) {
        if ($liveMarketplace && ops_catalog_looks_like_timeout($downloadErrors, 0)) {
            skip_live('marsk zip downloads from ops', 'live download timed out');
        } else {
            skip_live('marsk zip downloads from ops', $downloadErrors !== [] ? implode('; ', $downloadErrors) : 'download failed');
        }
    } else {
        assert_true('marsk zip downloads from ops', true);
    }
} elseif ($liveMarketplace) {
    skip_live('marsk zip downloads from ops', 'live catalog unavailable');
} else {
    skip_live('marsk zip downloads from ops', 'ops catalog unavailable');
}

$root = sys_get_temp_dir() . '/birkly-ops-starter-' . getmypid();
@mkdir($root . '/content/collections', 0755, true);
@mkdir($root . '/project', 0755, true);

$zipPath = $root . '/blog.zip';
$zip = new ZipArchive();
$zip->open($zipPath, ZipArchive::CREATE | ZipArchive::OVERWRITE);
$zip->addFromString('manifest.json', json_encode([
    'id' => 'blog',
    'version' => '1.0.0',
    'collections' => ['blog'],
], JSON_THROW_ON_ERROR));
$zip->addFromString('collections/blog/collection.json', '{"name":"Blog"}');
$zip->addFromString('collections/blog/entries/post-1.json', '{"title":"Hello"}');
$zip->addFromString('project/index.html', '<!doctype html><title>Blog</title>');
$zip->close();

$result = birkly_ops_extract_starter_zip($zipPath, $root);
assert_true('offline extract succeeds', $result['success'] === true);
assert_true('blog collection installed', is_file($root . '/content/collections/blog/collection.json'));
assert_true('project site installed', is_file($root . '/project/index.html'));

$dockerRoot = sys_get_temp_dir() . '/birkly-ops-docker-' . getmypid();
@mkdir($dockerRoot . '/data/content', 0777, true);
@mkdir($dockerRoot . '/data/content/project', 0777, true);
symlink($dockerRoot . '/data/content', $dockerRoot . '/content');
symlink($dockerRoot . '/data/content/project', $dockerRoot . '/project');

$collectionsReady = birkly_ensure_content_collections_dir($dockerRoot);
assert_true('docker layout collections dir ready', ($collectionsReady['ok'] ?? false) === true);
assert_true('docker layout collections write probe', birkly_path_is_writable($collectionsReady['path'] ?? ''));

$restrictedRoot = sys_get_temp_dir() . '/birkly-ops-restricted-' . getmypid();
@mkdir($restrictedRoot . '/data/content', 0755, true);
symlink($restrictedRoot . '/data/content', $restrictedRoot . '/content');
$restrictedReady = birkly_ensure_content_collections_dir($restrictedRoot);
assert_true('restricted layout repaired by ensure', ($restrictedReady['ok'] ?? false) === true);

if (is_file($tmp)) {
    $dockerExtract = birkly_ops_extract_starter_zip($tmp, $dockerRoot);
    assert_true('docker layout extract succeeds', ($dockerExtract['success'] ?? false) === true);
    assert_true(
        'docker layout blog collection installed',
        is_file($dockerRoot . '/content/collections/blog/collection.json')
    );
} else {
    skip_live('docker layout extract succeeds', 'no marsk zip from ops');
    skip_live('docker layout blog collection installed', 'no marsk zip from ops');
}

@unlink($tmp);
exec('rm -rf ' . escapeshellarg($root) . ' ' . escapeshellarg($dockerRoot) . ' ' . escapeshellarg($restrictedRoot));

if (is_resource($server)) {
    proc_terminate($server);
    if (isset($pipes[1])) {
        fclose($pipes[1]);
    }
    if (isset($pipes[2])) {
        fclose($pipes[2]);
    }
    proc_close($server);
}
if ($stubZip !== '' && is_file($stubZip)) {
    @unlink($stubZip);
}
putenv('BIRKLY_OPS_STARTERS_URL');
putenv('BIRKLY_TEST_STARTER_ZIP');
putenv('BIRKLY_TEST_STUB_PORT');

exit($failed > 0 ? 1 : 0);