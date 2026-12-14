<?php
/**
 * Anonymous public_submit must not attach a PrivateFile by raw file ID.
 */
declare(strict_types=1);

require_once __DIR__ . '/helpers/proc.php';

$root = dirname(__DIR__);
$errors = [];

function pfps_fail(string $msg): void
{
    global $errors;
    $errors[] = $msg;
}

function pfps_assert(bool $ok, string $msg): void
{
    if (!$ok) {
        pfps_fail($msg);
    }
}

function pfps_http_post(string $url, string $body, string $contentType = 'application/x-www-form-urlencoded'): array
{
    $context = stream_context_create([
        'http' => [
            'method' => 'POST',
            'header' => "Content-Type: {$contentType}\r\nContent-Length: " . strlen($body) . "\r\n",
            'content' => $body,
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

function pfps_recursive_remove(string $path): void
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
        pfps_recursive_remove($path . '/' . $entry);
    }
    @rmdir($path);
}

require_once $root . '/core/private_file_storage.php';

$slug = 'pf-public-submit-guard';
$collectionDir = $root . '/content/collections/' . $slug;
$secretFile = birkly_private_file_generate_id();
$fileBackup = [];
$meta = birkly_private_file_load_metadata();
if (isset($meta[$secretFile])) {
    $fileBackup[$secretFile] = $meta[$secretFile];
}
file_put_contents(birkly_private_file_blob_path($secretFile), 'TOP-SECRET');
$meta[$secretFile] = ['original_name' => 'secret.pdf', 'size' => 11, 'uploaded_at' => date('c')];
birkly_private_file_save_metadata($meta);

@mkdir($collectionDir . '/entries', 0755, true);
file_put_contents($collectionDir . '/collection.json', json_encode([
    'title' => 'Public submit guard test',
    'slug' => $slug,
    'entry_method' => 'public_api',
    'allow_public_read' => true,
    'api_settings' => [
        'allow_anonymous_submit' => true,
        'auto_publish' => true,
    ],
], JSON_PRETTY_PRINT));
file_put_contents($collectionDir . '/schema.json', json_encode([
    'fields' => [
        ['name' => 'title', 'type' => 'text', 'label' => 'Title', 'public_visible' => true, 'required' => true],
        ['name' => 'attachment', 'type' => 'privatefile', 'label' => 'Attachment', 'public_visible' => true],
    ],
], JSON_PRETTY_PRINT));

$port = 8810 + random_int(0, 40);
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
    pfps_assert(is_resource($server), 'built-in server started');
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
    pfps_assert($ready, 'server ready');

    $postBody = http_build_query([
        'collection' => $slug,
        'title' => 'Guest post',
        'attachment' => $secretFile,
    ]);
    [$submitStatus, $submitBody] = pfps_http_post($base . '/api/public_submit.php', $postBody);
    pfps_assert($submitStatus === 200, 'public_submit HTTP 200 (got ' . $submitStatus . ')');
    $submitJson = json_decode($submitBody, true);
    pfps_assert(is_array($submitJson) && ($submitJson['status'] ?? '') === 'ok', 'public_submit ok status');
    $entryId = (string) ($submitJson['data']['id'] ?? '');
    pfps_assert($entryId !== '', 'entry id returned');

    $entryPath = $collectionDir . '/entries/' . $entryId . '.json';
    pfps_assert(is_file($entryPath), 'entry file created');
    $stored = json_decode((string) file_get_contents($entryPath), true);
    pfps_assert(is_array($stored), 'entry json valid');
    pfps_assert(($stored['attachment'] ?? '') === '', 'attachment not stored from public submit');

    $listUrl = $base . '/api/public.php?action=get_entry&collection=' . rawurlencode($slug)
        . '&id=' . rawurlencode($entryId);
    $context = stream_context_create(['http' => ['ignore_errors' => true, 'timeout' => 10]]);
    $getBody = @file_get_contents($listUrl, false, $context);
    $getStatus = 0;
    foreach ($http_response_header ?? [] as $line) {
        if (preg_match('#HTTP/\S+\s+(\d+)#', $line, $match) === 1) {
            $getStatus = (int) $match[1];
        }
    }
    pfps_assert($getStatus === 200, 'get_entry for guest');
    $getJson = json_decode(is_string($getBody) ? $getBody : '', true);
    $guestAttachment = $getJson['data']['entry']['attachment'] ?? null;
    $grantUrl = is_array($guestAttachment) ? (string) ($guestAttachment['url'] ?? '') : '';
    pfps_assert($grantUrl === '', 'guest sees no private-file grant URL');

    birkly_test_proc_stop($server, $pipes ?? []);
    $server = null;
} finally {
    if (is_resource($server ?? null)) {
        birkly_test_proc_stop($server, $pipes ?? []);
    }
    pfps_recursive_remove($collectionDir);
    $meta = birkly_private_file_load_metadata();
    unset($meta[$secretFile]);
    foreach ($fileBackup as $id => $row) {
        $meta[$id] = $row;
    }
    birkly_private_file_save_metadata($meta);
    if (is_file(birkly_private_file_blob_path($secretFile))) {
        @unlink(birkly_private_file_blob_path($secretFile));
    }
}

echo count($errors) === 0
    ? "private_file_public_submit_http_test: PASS\n"
    : "private_file_public_submit_http_test: FAIL\n";
if ($errors !== []) {
    fwrite(STDERR, implode("\n", $errors) . "\n");
    exit(1);
}
exit(0);