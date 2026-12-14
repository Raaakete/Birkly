<?php
/**
 * POST /api/public/collections.php — API key submissions and private file guard.
 */
declare(strict_types=1);

require_once __DIR__ . '/helpers/proc.php';

$root = dirname(__DIR__);
$errors = [];

function pc_http_fail(string $msg): void
{
    global $errors;
    $errors[] = $msg;
}

function pc_http_assert(bool $ok, string $msg): void
{
    if (!$ok) {
        pc_http_fail($msg);
    }
}

/**
 * @return array{int, string}
 */
function pc_http_json_post(string $url, array $body, array $headers = []): array
{
    $payload = json_encode($body);
    $headerLines = array_merge(['Content-Type: application/json'], $headers);
    $context = stream_context_create([
        'http' => [
            'method' => 'POST',
            'header' => implode("\r\n", $headerLines) . "\r\nContent-Length: " . strlen((string) $payload),
            'content' => $payload,
            'ignore_errors' => true,
            'timeout' => 15,
        ],
    ]);
    $response = @file_get_contents($url, false, $context);
    $status = 0;
    foreach ($http_response_header ?? [] as $line) {
        if (preg_match('#HTTP/\S+\s+(\d+)#', $line, $match) === 1) {
            $status = (int) $match[1];
        }
    }

    return [$status, is_string($response) ? $response : ''];
}

function pc_recursive_remove(string $path): void
{
    if (!file_exists($path)) {
        return;
    }
    if (is_file($path) || is_link($path)) {
        @unlink($path);
        return;
    }
    foreach (scandir($path) ?: [] as $entry) {
        if ($entry === '.' || $entry === '..') {
            continue;
        }
        pc_recursive_remove($path . '/' . $entry);
    }
    @rmdir($path);
}

require_once $root . '/core/private_file_storage.php';

$slug = 'pf-public-collections-api';
$folder = 'pf_api_dir';
$apiKey = 'test-collection-api-key-8077';
$collectionDir = $root . '/content/collections/' . $folder;
$slugDir = $root . '/content/collections/' . $slug;
$autoSlug = 'pf-public-collections-auto';
$autoDir = $root . '/content/collections/pf_api_auto';
$autoSlugDir = $root . '/content/collections/' . $autoSlug;

foreach ([$slugDir, $autoSlugDir] as $stale) {
    pc_recursive_remove($stale);
}

$secretFile = birkly_private_file_generate_id();
$metaBackup = birkly_private_file_load_metadata();
file_put_contents(birkly_private_file_blob_path($secretFile), 'SECRET-BLOB');
$meta = $metaBackup;
$meta[$secretFile] = ['original_name' => 'secret.pdf', 'size' => 10, 'uploaded_at' => date('c')];
birkly_private_file_save_metadata($meta);

@mkdir($collectionDir . '/entries', 0755, true);
file_put_contents($collectionDir . '/collection.json', json_encode([
    'title' => 'Public API collections test',
    'slug' => $slug,
    'entry_method' => 'public_api',
    'api_key' => $apiKey,
    'allow_public_read' => true,
    'api_settings' => [
        'auto_publish' => false,
        'rate_limit' => 1000,
    ],
], JSON_PRETTY_PRINT));
file_put_contents($collectionDir . '/schema.json', json_encode([
    'fields' => [
        ['name' => 'title', 'type' => 'text', 'label' => 'Title', 'required' => true, 'public_visible' => true],
        ['name' => 'attachment', 'type' => 'privatefile', 'label' => 'Attachment', 'public_visible' => true],
    ],
], JSON_PRETTY_PRINT));

@mkdir($autoDir . '/entries', 0755, true);
file_put_contents($autoDir . '/collection.json', json_encode([
    'title' => 'Public API auto publish',
    'slug' => $autoSlug,
    'entry_method' => 'public_api',
    'api_key' => $apiKey,
    'api_settings' => ['auto_publish' => true, 'rate_limit' => 1000],
], JSON_PRETTY_PRINT));
file_put_contents($autoDir . '/schema.json', json_encode([
    'fields' => [
        ['name' => 'title', 'type' => 'text', 'label' => 'Title', 'required' => true, 'public_visible' => true],
    ],
], JSON_PRETTY_PRINT));

$port = 8820 + random_int(0, 30);
$docRoot = str_replace('\\', '/', $root);
$server = proc_open(
    [PHP_BINARY, '-S', '127.0.0.1:' . $port, '-t', $docRoot, $docRoot . '/server-router.php'],
    [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
    $pipes,
    $root,
    ['BIRKLY_HEALTH_SKIP_MARKETPLACE' => '1']
);
$base = 'http://127.0.0.1:' . $port;

try {
    pc_http_assert(is_resource($server), 'built-in server started');
    $ready = false;
    for ($i = 0; $i < 50; $i++) {
        $conn = @fsockopen('127.0.0.1', $port, $errno, $errstr, 0.2);
        if ($conn) {
            fclose($conn);
            $ready = true;
            break;
        }
        usleep(100000);
    }
    pc_http_assert($ready, 'server ready');

    $submitUrl = $base . '/api/public/collections.php?collection=' . rawurlencode($slug);

    [$badStatus] = pc_http_json_post($submitUrl, ['title' => 'Nope'], ['X-API-Key: wrong-key']);
    pc_http_assert($badStatus === 401, 'wrong API key returns 401 (got ' . $badStatus . ')');

    [$okStatus, $okBody] = pc_http_json_post(
        $submitUrl,
        ['title' => 'Via API', 'attachment' => $secretFile],
        ['X-API-Key: ' . $apiKey]
    );
    pc_http_assert($okStatus === 200, 'valid API key returns 200 (got ' . $okStatus . ')');
    $okJson = json_decode($okBody, true);
    $entryId = (string) ($okJson['data']['entry_id'] ?? '');
    pc_http_assert($entryId !== '', 'entry_id in response');
    $entryPath = $collectionDir . '/entries/' . $entryId . '.json';
    pc_http_assert(is_file($entryPath), 'entry stored under resolved collection folder');
    $stored = json_decode((string) file_get_contents($entryPath), true);
    pc_http_assert(is_array($stored) && ($stored['status'] ?? '') === 'draft', 'default submission is draft');
    pc_http_assert(($stored['attachment'] ?? '') === '', 'private file id not stored');

    $autoUrl = $base . '/api/public/collections.php?collection=' . rawurlencode($autoSlug);
    [$autoStatus, $autoBody] = pc_http_json_post(
        $autoUrl,
        ['title' => 'Published'],
        ['X-API-Key: ' . $apiKey]
    );
    pc_http_assert($autoStatus === 200, 'auto_publish collection accepts submission');
    $autoJson = json_decode($autoBody, true);
    $autoId = (string) ($autoJson['data']['entry_id'] ?? '');
    $autoPath = $autoDir . '/entries/' . $autoId . '.json';
    pc_http_assert(is_file($autoPath), 'auto_publish entry file exists');
    $autoStored = json_decode((string) file_get_contents($autoPath), true);
    pc_http_assert(($autoStored['status'] ?? '') === 'published', 'auto_publish stores published status');

    birkly_test_proc_stop($server, $pipes ?? []);
    $server = null;
} finally {
    if (is_resource($server ?? null)) {
        birkly_test_proc_stop($server, $pipes ?? []);
    }
    pc_recursive_remove($collectionDir);
    pc_recursive_remove($autoDir);
    pc_recursive_remove($slugDir);
    pc_recursive_remove($autoSlugDir);
    $meta = birkly_private_file_load_metadata();
    unset($meta[$secretFile]);
    birkly_private_file_save_metadata($meta);
    if (is_file(birkly_private_file_blob_path($secretFile))) {
        @unlink(birkly_private_file_blob_path($secretFile));
    }
}

echo count($errors) === 0 ? "public_collections_http_test: PASS\n" : "public_collections_http_test: FAIL\n";
if ($errors !== []) {
    fwrite(STDERR, implode("\n", $errors) . "\n");
    exit(1);
}
exit(0);