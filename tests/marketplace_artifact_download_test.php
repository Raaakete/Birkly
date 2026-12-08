<?php
/**
 * Artifact downloads use a local stub by default; optional live marketplace smoke.
 */

declare(strict_types=1);

$root = dirname(__DIR__);
require_once $root . '/core/marketplace.php';
require_once $root . '/core/marketplace/install.php';

$errors = [];
$liveMarketplace = getenv('BIRKLY_LIVE_MARKETPLACE_TESTS') === '1';
$cloudUrl = 'https://marketplace.birkly.cloud/api/v1/artifacts/birkly-automation/1.1.31/download';

/**
 * @param array{ok?:bool,error?:string} $result
 */
function marketplace_download_looks_like_timeout(array $result, int $elapsedMs): bool
{
    if (!empty($result['ok'])) {
        return false;
    }
    $error = strtolower((string) ($result['error'] ?? ''));
    foreach (['timed out', 'timeout', 'could not resolve', 'connection refused', 'failed to connect'] as $needle) {
        if (str_contains($error, $needle)) {
            return true;
        }
    }

    return $elapsedMs >= 15000;
}

$server = null;
$pipes = [];

try {
    if ($liveMarketplace) {
        $_SERVER['HTTP_HOST'] = 'localhost:8080';
        $start = microtime(true);
        $result = birkly_marketplace_download_artifact($cloudUrl, null);
        $elapsedMs = (int) round((microtime(true) - $start) * 1000);
        unset($_SERVER['HTTP_HOST']);

        if (marketplace_download_looks_like_timeout($result, $elapsedMs)) {
            echo "SKIP: live marketplace artifact download (timeout after {$elapsedMs}ms)\n";
            exit(0);
        }

        if (empty($result['ok']) || empty($result['path'])) {
            $errors[] = 'Live artifact download failed: ' . ($result['error'] ?? 'unknown error');
        } elseif ($elapsedMs > 15000) {
            $errors[] = 'Live artifact download took too long: ' . $elapsedMs . 'ms';
        }

        if (!empty($result['path']) && is_file($result['path'])) {
            @unlink($result['path']);
        }
    } else {
        $fixtureDir = __DIR__ . '/fixtures';
        $zipPath = sys_get_temp_dir() . '/birkly-artifact-stub-' . getmypid() . '.zip';
        $zip = new ZipArchive();
        if ($zip->open($zipPath, ZipArchive::CREATE | ZipArchive::OVERWRITE) !== true) {
            throw new RuntimeException('Cannot create artifact stub zip');
        }
        $zip->addFromString('plugin.json', json_encode(['id' => 'automation', 'version' => '1.1.31'], JSON_THROW_ON_ERROR));
        $zip->close();

        $port = 8771;
        putenv('BIRKLY_TEST_ARTIFACT_ZIP=' . $zipPath);
        putenv('BIRKLY_MARKETPLACE_URL=http://127.0.0.1:' . $port);
        birkly_marketplace_settings_reset();

        $router = $fixtureDir . '/marketplace_artifact_stub_router.php';
        $server = proc_open(
            [PHP_BINARY, '-S', '127.0.0.1:' . $port, $router],
            [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
            $fixtureDir
        );
        if (!is_resource($server)) {
            throw new RuntimeException('Could not start marketplace artifact stub server');
        }

        usleep(200000);
        $_SERVER['HTTP_HOST'] = 'localhost:8080';
        $start = microtime(true);
        $result = birkly_marketplace_download_artifact($cloudUrl, null);
        $elapsedMs = (int) round((microtime(true) - $start) * 1000);
        unset($_SERVER['HTTP_HOST']);

        if (empty($result['ok']) || empty($result['path'])) {
            $errors[] = 'Stub artifact download failed: ' . ($result['error'] ?? 'unknown error');
        }
        if ($elapsedMs > 15000) {
            $errors[] = 'Stub artifact download should be fast, took ' . $elapsedMs . 'ms';
        }

        if (!empty($result['path']) && is_file($result['path'])) {
            @unlink($result['path']);
        }
        @unlink($zipPath);
    }
} finally {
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
    putenv('BIRKLY_MARKETPLACE_URL');
    putenv('BIRKLY_TEST_ARTIFACT_ZIP');
    birkly_marketplace_settings_reset();
}

if ($errors !== []) {
    fwrite(STDERR, implode(PHP_EOL, $errors) . PHP_EOL);
    exit(1);
}

echo "marketplace_artifact_download_test: OK\n";