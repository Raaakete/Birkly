<?php
/**
 * Private directories stay off HTTP. Public assets and the import cron URL stay available.
 */

declare(strict_types=1);

$root = dirname(__DIR__);
$errors = [];

require_once $root . '/core/project_site.php';
require_once $root . '/core/private_file_storage.php';
require_once $root . '/core/cli_only.php';
require_once $root . '/core/initial_admin.php';

function private_tree_fail(string $message, array &$errors): void
{
    $errors[] = $message;
}

$denied = [
    '/settings/security.json',
    '/Settings/hosting.json',
    '/users/abc.json',
    '/content/collections/blog/collection.json',
    '/private-files/files/deadbeef',
    birkly_private_files_http_path_prefix() . 'files/deadbeef',
    birkly_private_files_http_path_prefix() . '.metadata.json',
    '/data/plugins/commerce/encryption_key.txt',
    '/core/secret_box.php',
    '/cache/ssr/page.html',
    '/logs/php_errors.log',
    '/scripts/create-default-user.php',
    '/scripts/',
    '/backups/pre-update-demo/evil.php',
    '/temp/upload-probe.json',
    '/tests/private_tree_http_test.php',
    '/project/.git/config',
    '/project/.GIT/HEAD',
];
foreach ($denied as $uri) {
    if (!birkly_is_private_tree_uri($uri) && !birkly_is_git_metadata_path($uri)) {
        private_tree_fail('must refuse ' . $uri, $errors);
    }
}

$allowed = [
    '/birkly-client.js',
    '/admin/js/plugins-page.js',
    '/api/auth.php',
    '/media/photo.jpg',
    '/project/css/style.css',
    '/project/content/style.css',
    '/scripts/commerce-import-sync.php',
    '/site/demo',
    '/temp/fieldtypes-deadbeef.css',
    '/temp/fieldtypes-cafebabe-0.js',
    '/temp/fieldtypes-cafebabe-12.js',
];
foreach ($allowed as $uri) {
    if (birkly_is_private_tree_uri($uri) || birkly_is_git_metadata_path($uri)) {
        private_tree_fail('must allow ' . $uri, $errors);
    }
}

if (!birkly_is_cli_sapi('cli') || !birkly_is_cli_sapi('phpdbg')) {
    private_tree_fail('cli and phpdbg are maintenance sapis', $errors);
}
if (birkly_is_cli_sapi('fpm-fcgi') || birkly_is_cli_sapi('apache2handler')) {
    private_tree_fail('web sapis must not count as the shell', $errors);
}

$htaccess = (string) file_get_contents($root . '/.htaccess');
$nginxExample = (string) file_get_contents($root . '/nginx.conf.example');
$nginxDocker = (string) file_get_contents($root . '/docker/nginx-site.conf');
foreach (['core', 'settings', 'users', 'content', 'data', 'private-files', 'backups', 'scripts', 'tests', 'temp'] as $name) {
    if (!str_contains($htaccess, $name) || !str_contains($nginxExample, $name) || !str_contains($nginxDocker, $name)) {
        private_tree_fail('every server config must name ' . $name, $errors);
    }
}
if (!str_contains($htaccess, 'fieldtypes-')
    || !str_contains($nginxExample, 'fieldtypes-')
    || !str_contains($nginxDocker, 'fieldtypes-')) {
    private_tree_fail('server configs must allow generated fieldtype assets under temp/', $errors);
}
if (!str_contains($htaccess, 'commerce-import-sync.php')
    || !str_contains($nginxExample, 'commerce-import-sync.php')
    || !str_contains($nginxDocker, 'commerce-import-sync.php')) {
    private_tree_fail('the import cron URL must stay in every server config', $errors);
}

$createScript = (string) file_get_contents($root . '/scripts/create-default-user.php');
$resetScript = (string) file_get_contents($root . '/scripts/reset-admin-password.php');
if (!str_contains($createScript, 'birkly_require_cli') || !str_contains($resetScript, 'birkly_require_cli')) {
    private_tree_fail('password scripts must refuse HTTP', $errors);
}
if (preg_match("/password\\s*=\\s*'password'/", $createScript) === 1) {
    private_tree_fail('the first-admin script must not ship a shared password', $errors);
}

function private_tree_http(string $url): array
{
    $context = stream_context_create([
        'http' => ['ignore_errors' => true, 'timeout' => 3],
    ]);
    $body = file_get_contents($url, false, $context);
    $status = 0;
    foreach ($http_response_header ?? [] as $line) {
        if (preg_match('#HTTP/\\S+\\s+(\\d+)#', $line, $match) === 1) {
            $status = (int) $match[1];
        }
    }

    return [$status, is_string($body) ? $body : ''];
}

$temp = sys_get_temp_dir() . '/birkly-initial-admin-' . bin2hex(random_bytes(4));
mkdir($temp, 0755, true);
$GLOBALS['__birkly_project_root'] = $temp;
$first = birkly_create_initial_admin('admin@localhost', 'InitialAdmin123!');
if (($first['status'] ?? '') !== 'created') {
    private_tree_fail('first admin must be created on an empty install: ' . json_encode($first), $errors);
}
$second = birkly_create_initial_admin('other@example.com', 'InitialAdmin123!');
if (($second['status'] ?? '') !== 'exists') {
    private_tree_fail('a second known account must not be added: ' . json_encode($second), $errors);
}
$files = glob($temp . '/users/*.json') ?: [];
if (count($files) !== 1) {
    private_tree_fail('exactly one account file should exist', $errors);
}
unset($GLOBALS['__birkly_project_root']);
foreach ($files as $file) {
    @unlink($file);
}
@rmdir($temp . '/users');
@rmdir($temp);

$bridge = (string) file_get_contents($root . '/mcp-bridge.js');
if (str_contains($bridge, "searchParams.set('api_key'")) {
    private_tree_fail('the MCP bridge must not put the API key in the URL', $errors);
}
if (!str_contains($bridge, 'X-MCP-API-Key')) {
    private_tree_fail('the MCP bridge must send the API key header', $errors);
}

$port = 8766;
$server = proc_open(
    [PHP_BINARY, '-S', '127.0.0.1:' . $port, '-t', $root, $root . '/server-router.php'],
    [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
    $pipes,
    $root
);
if (!is_resource($server)) {
    private_tree_fail('could not start the built-in server', $errors);
} else {
    $ready = false;
    for ($i = 0; $i < 50; $i++) {
        [$probeStatus, $probeBody] = private_tree_http('http://127.0.0.1:' . $port . '/birkly-client.js');
        if ($probeStatus === 200
            && $probeBody !== ''
            && (str_starts_with($probeBody, '/**') || str_starts_with($probeBody, '!function'))) {
            $ready = true;
            break;
        }
        usleep(100000);
    }
    if (!$ready) {
        private_tree_fail('built-in server did not serve birkly-client.js', $errors);
    } else {
        $leakDir = $root . '/data/plugins/http-leak-probe';
        if (!is_dir($leakDir)) {
            mkdir($leakDir, 0755, true);
        }
        file_put_contents($leakDir . '/secret.txt', 'leak-probe-secret');
        $denyProbe = [
            '/data/plugins/http-leak-probe/secret.txt',
            '/settings/plugins/probe/secret.txt',
            '/content/api/probe/secret.txt',
        ];
        foreach ($denyProbe as $path) {
            [$probeStatus, $probeBody] = private_tree_http('http://127.0.0.1:' . $port . $path);
            if ($probeStatus !== 403 || $probeBody !== "Forbidden\n") {
                private_tree_fail($path . ' must be forbidden on built-in server: ' . $probeStatus . ' ' . $probeBody, $errors);
            }
        }
        $dotTraversalDeny = [
            '/./settings/security.json',
            '/admin/../settings/security.json',
            '/%2e/settings/security.json',
            '/admin/%2e%2e/settings/security.json',
            '/plugins/../data/plugins/http-leak-probe/secret.txt',
        ];
        foreach ($dotTraversalDeny as $path) {
            [$probeStatus, $probeBody] = private_tree_http('http://127.0.0.1:' . $port . $path);
            if ($probeStatus !== 403 || $probeBody !== "Forbidden\n") {
                private_tree_fail($path . ' must be forbidden after dot normalization: ' . $probeStatus . ' ' . $probeBody, $errors);
            }
        }
        @unlink($leakDir . '/secret.txt');
        @rmdir($leakDir);

        $officialPluginAsset = $root . '/plugins/http-probe-public.js';
        file_put_contents($officialPluginAsset, 'window.__birkly_plugin_probe = true;');
        [$pluginStatus] = private_tree_http('http://127.0.0.1:' . $port . '/plugins/http-probe-public.js');
        @unlink($officialPluginAsset);
        if ($pluginStatus !== 200) {
            private_tree_fail('official plugin asset must load on built-in server: ' . $pluginStatus, $errors);
        }

        $tempDir = $root . '/temp';
        if (!is_dir($tempDir)) {
            mkdir($tempDir, 0755, true);
        }
        $fieldCss = $tempDir . '/fieldtypes-aaaaaaaa.css';
        $fieldJs = $tempDir . '/fieldtypes-aaaaaaaa-0.js';
        file_put_contents($fieldCss, '.birkly-fieldtype-probe{color:red}');
        file_put_contents($fieldJs, 'window.__birkly_fieldtype_probe = true;');
        [$fieldCssStatus, $fieldCssBody] = private_tree_http('http://127.0.0.1:' . $port . '/temp/fieldtypes-aaaaaaaa.css');
        [$fieldJsStatus, $fieldJsBody] = private_tree_http('http://127.0.0.1:' . $port . '/temp/fieldtypes-aaaaaaaa-0.js');
        if ($fieldCssStatus !== 200 || !str_contains($fieldCssBody, 'birkly-fieldtype-probe')) {
            private_tree_fail('generated fieldtype CSS must load on built-in server: ' . $fieldCssStatus, $errors);
        }
        if ($fieldJsStatus !== 200 || !str_contains($fieldJsBody, '__birkly_fieldtype_probe')) {
            private_tree_fail('generated fieldtype JS must load on built-in server: ' . $fieldJsStatus, $errors);
        }
        [$tempLeakStatus, $tempLeakBody] = private_tree_http('http://127.0.0.1:' . $port . '/temp/upload-probe.json');
        if ($tempLeakStatus !== 403 || $tempLeakBody !== "Forbidden\n") {
            private_tree_fail('other temp files must stay forbidden on built-in server: ' . $tempLeakStatus, $errors);
        }
        file_put_contents($tempDir . '/upload-probe.json', '{"leak":true}');
        [$tempLeakStatus2, $tempLeakBody2] = private_tree_http('http://127.0.0.1:' . $port . '/temp/upload-probe.json');
        @unlink($tempDir . '/upload-probe.json');
        if ($tempLeakStatus2 !== 403 || $tempLeakBody2 !== "Forbidden\n") {
            private_tree_fail('existing temp files other than fieldtypes must stay forbidden: ' . $tempLeakStatus2, $errors);
        }
        [$backupStatus, $backupBody] = private_tree_http('http://127.0.0.1:' . $port . '/backups/pre-update-demo/evil.php');
        if ($backupStatus !== 403 || $backupBody !== "Forbidden\n") {
            private_tree_fail('backups must stay forbidden on built-in server: ' . $backupStatus, $errors);
        }
        @unlink($fieldCss);
        @unlink($fieldJs);

        [$settingsStatus, $settingsBody] = private_tree_http('http://127.0.0.1:' . $port . '/settings/hosting.json');
        if ($settingsStatus !== 403 || $settingsBody !== "Forbidden\n") {
            private_tree_fail('settings JSON must be forbidden on the built-in server: ' . $settingsStatus . ' ' . $settingsBody, $errors);
        }
        [$scriptStatus, $scriptBody] = private_tree_http('http://127.0.0.1:' . $port . '/scripts/create-default-user.php');
        if ($scriptStatus !== 403 || $scriptBody !== "Forbidden\n") {
            private_tree_fail('create-default-user.php must be forbidden over HTTP: ' . $scriptStatus . ' ' . $scriptBody, $errors);
        }
        [, $cronBody] = private_tree_http('http://127.0.0.1:' . $port . '/scripts/commerce-import-sync.php');
        if ($cronBody === "Forbidden\n") {
            private_tree_fail('the import cron URL must still reach its script', $errors);
        }
        [$downloadStatus] = private_tree_http('http://127.0.0.1:' . $port . '/download/file');
        if ($downloadStatus !== 404) {
            private_tree_fail('download route must reach handler (missing token 404): ' . $downloadStatus, $errors);
        }
        birkly_private_files_ensure_storage();
        $probeName = birkly_private_file_generate_id();
        $probePath = birkly_private_file_blob_path($probeName);
        file_put_contents($probePath, 'probe-secret');
        $metaPath = birkly_private_files_metadata_path();
        if (is_file($metaPath)) {
            $metaProbe = 'http://127.0.0.1:' . $port . birkly_private_files_http_path_prefix() . '.metadata.json';
            [$metaStatus, $metaBody] = private_tree_http($metaProbe);
            if ($metaStatus !== 403 || $metaBody !== "Forbidden\n") {
                private_tree_fail('private files metadata must be forbidden: ' . $metaStatus, $errors);
            }
        }
        $blobProbe = 'http://127.0.0.1:' . $port . birkly_private_files_http_path_prefix() . 'files/' . rawurlencode($probeName);
        [$blobStatus, $blobBody] = private_tree_http($blobProbe);
        if ($blobStatus !== 403 || $blobBody !== "Forbidden\n") {
            private_tree_fail('private file blobs must be forbidden: ' . $blobStatus, $errors);
        }
        @unlink($probePath);
    }
    proc_terminate($server);
    fclose($pipes[1]);
    fclose($pipes[2]);
    proc_close($server);
}

if ($errors !== []) {
    fwrite(STDERR, implode("\n", $errors) . "\n");
    exit(1);
}

echo "private_tree_http_test ok\n";
