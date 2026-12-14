<?php
/**
 * Guests without a site session cookie must not get Set-Cookie or Cache-Control from
 * page_bundle or secure_public when the User plugin is off (matches main).
 */
declare(strict_types=1);

require_once __DIR__ . '/helpers/proc.php';

$root = dirname(__DIR__);
$errors = [];
$tempCollections = [];
$tempFileIds = [];

function prgsh_fail(string $msg): void
{
    global $errors;
    $errors[] = $msg;
}

function prgsh_assert(bool $ok, string $msg): void
{
    if (!$ok) {
        prgsh_fail($msg);
    }
}

/**
 * @return array{headers: array<string, string>, status: int, body: string}
 */
function prgsh_http(string $root, string $path): array
{
    if (!function_exists('proc_open')) {
        prgsh_fail('proc_open unavailable');
        return ['headers' => [], 'status' => 0, 'body' => ''];
    }

    $host = '127.0.0.1';
    $port = 8400 + random_int(0, 150);
    $descriptors = [
        0 => ['pipe', 'r'],
        1 => ['pipe', 'w'],
        2 => ['pipe', 'w'],
    ];
    $proc = @proc_open(
        [
            PHP_BINARY,
            '-S',
            $host . ':' . $port,
            '-t',
            $root,
            $root . '/server-router.php',
        ],
        $descriptors,
        $pipes,
        $root
    );
    if (!is_resource($proc)) {
        prgsh_fail('php -S failed to start');
        return ['headers' => [], 'status' => 0, 'body' => ''];
    }
    fclose($pipes[0]);
    stream_set_blocking($pipes[1], false);
    stream_set_blocking($pipes[2], false);

    for ($i = 0; $i < 40; $i++) {
        usleep(50000);
        $conn = @fsockopen($host, $port, $errno, $errstr, 0.2);
        if ($conn) {
            fclose($conn);
            break;
        }
    }

    $req = "GET {$path} HTTP/1.0\r\nHost: {$host}:{$port}\r\nConnection: close\r\n\r\n";
    $fp = @fsockopen($host, $port, $errno, $errstr, 3);
    if (!$fp) {
        birkly_test_proc_stop($proc, $pipes ?? []);
        prgsh_fail('HTTP request failed');
        return ['headers' => [], 'status' => 0, 'body' => ''];
    }
    fwrite($fp, $req);
    $raw = stream_get_contents($fp);
    fclose($fp);
    birkly_test_proc_stop($proc, $pipes ?? []);

    if (!is_string($raw)) {
        return ['headers' => [], 'status' => 0, 'body' => ''];
    }

    $lines = preg_split("/\r\n|\n|\r/", $raw) ?: [];
    $headers = [];
    $status = 0;
    $body = '';
    $inBody = false;
    foreach ($lines as $line) {
        if ($inBody) {
            $body .= $line . "\n";
            continue;
        }
        if ($line === '') {
            $inBody = true;
            continue;
        }
        if (stripos($line, 'HTTP/') === 0 && preg_match('/HTTP\/\d\.\d\s+(\d+)/', $line, $m)) {
            $status = (int) $m[1];
            continue;
        }
        $pos = strpos($line, ':');
        if ($pos === false) {
            continue;
        }
        $name = strtolower(trim(substr($line, 0, $pos)));
        $value = trim(substr($line, $pos + 1));
        $headers[$name] = ($headers[$name] ?? '') === '' ? $value : ($headers[$name] . ', ' . $value);
    }

    return ['headers' => $headers, 'status' => $status, 'body' => $body];
}

function prgsh_bundle_query(array $requests): string
{
    $encoded = rtrim(strtr(base64_encode(json_encode($requests, JSON_THROW_ON_ERROR)), '+/', '-_'), '=');

    return '/api/page_bundle.php?language=en&requests=' . rawurlencode($encoded);
}

function prgsh_assert_no_session_cache_headers(array $headers, string $label): void
{
    prgsh_assert(!isset($headers['set-cookie']), $label . ' has no Set-Cookie');
    prgsh_assert(!isset($headers['cache-control']), $label . ' has no Cache-Control');
    prgsh_assert(!isset($headers['pragma']), $label . ' has no Pragma');
    prgsh_assert(!isset($headers['expires']), $label . ' has no Expires');
}

function prgsh_rm_tree(string $path): void
{
    if (!is_dir($path)) {
        return;
    }
    foreach (scandir($path) ?: [] as $item) {
        if ($item === '.' || $item === '..') {
            continue;
        }
        $child = $path . '/' . $item;
        is_dir($child) ? prgsh_rm_tree($child) : @unlink($child);
    }
    @rmdir($path);
}

$suffix = 'gh' . getmypid();
$plainSlug = 'guest-hdr-plain-' . $suffix;
$docsSlug = 'guest-hdr-docs-' . $suffix;
$plainEntryId = str_repeat('a', 32);
$docEntryId = str_repeat('b', 32);
$docFileId = str_repeat('c', 32);

$plainBase = $root . '/content/collections/' . $plainSlug;
$docsBase = $root . '/content/collections/' . $docsSlug;
$tempCollections[] = $plainBase;
$tempCollections[] = $docsBase;

@mkdir($plainBase . '/entries', 0775, true);
file_put_contents($plainBase . '/collection.json', json_encode([
    'slug' => $plainSlug,
    'id' => $plainSlug,
    'allow_public_read' => true,
]));
file_put_contents($plainBase . '/schema.json', json_encode([
    'fields' => [['name' => 'body', 'type' => 'text', 'label' => 'Body']],
]));
file_put_contents($plainBase . '/entries/' . $plainEntryId . '.json', json_encode([
    'id' => $plainEntryId,
    'slug' => 'hello',
    'title' => 'Hello',
    'status' => 'published',
    'body' => 'World',
]));

require_once $root . '/core/private_file_storage.php';
@mkdir($root . '/private-files/files', 0750, true);
file_put_contents(birkly_private_file_blob_path($docFileId), 'pdf-bytes');
$tempFileIds[] = $docFileId;
$meta = birkly_private_file_load_metadata();
$meta[$docFileId] = ['original_name' => 'doc.pdf', 'size' => 9, 'uploaded_at' => gmdate('c')];
birkly_private_file_save_metadata($meta);

@mkdir($docsBase . '/entries', 0775, true);
file_put_contents($docsBase . '/collection.json', json_encode([
    'slug' => $docsSlug,
    'id' => $docsSlug,
    'allow_public_read' => true,
]));
file_put_contents($docsBase . '/schema.json', json_encode([
    'fields' => [
        ['name' => 'title', 'type' => 'text', 'label' => 'Title'],
        ['name' => 'attachment', 'type' => 'privatefile', 'label' => 'File'],
    ],
]));
file_put_contents($docsBase . '/entries/' . $docEntryId . '.json', json_encode([
    'id' => $docEntryId,
    'slug' => 'brochure',
    'title' => 'Brochure',
    'status' => 'published',
    'visibility' => 'public',
    'attachment' => $docFileId,
]));

try {
    $cases = [
        'guest page_bundle list_entries (plain)' => prgsh_bundle_query([
            ['type' => 'list_entries', 'collection' => $plainSlug, 'into' => 'plainList'],
        ]),
        'guest page_bundle get_entry (plain)' => prgsh_bundle_query([
            ['type' => 'get_entry', 'collection' => $plainSlug, 'slug' => 'hello', 'into' => 'plainOne'],
        ]),
        'guest secure_public list_entries (plain)' => '/api/secure_public.php?action=list_entries&collection=' . rawurlencode($plainSlug),
        'guest secure_public get_entry (plain)' => '/api/secure_public.php?action=get_entry&collection=' . rawurlencode($plainSlug) . '&slug=hello',
        'guest page_bundle list_entries (private file, plugin off)' => prgsh_bundle_query([
            ['type' => 'list_entries', 'collection' => $docsSlug, 'into' => 'docsList'],
        ]),
        'guest page_bundle get_entry (private file, plugin off)' => prgsh_bundle_query([
            ['type' => 'get_entry', 'collection' => $docsSlug, 'slug' => 'brochure', 'into' => 'docsOne'],
        ]),
        'guest secure_public list_entries (private file, plugin off)' => '/api/secure_public.php?action=list_entries&collection=' . rawurlencode($docsSlug),
        'guest secure_public get_entry (private file, plugin off)' => '/api/secure_public.php?action=get_entry&collection=' . rawurlencode($docsSlug) . '&slug=brochure',
    ];

    foreach ($cases as $label => $path) {
        $res = prgsh_http($root, $path);
        prgsh_assert(($res['status'] ?? 0) === 200, $label . ' returns HTTP 200 (got ' . ($res['status'] ?? 0) . ')');
        prgsh_assert_no_session_cache_headers($res['headers'], $label);
        if (str_contains($label, 'private file')) {
            $json = json_decode($res['body'], true);
            if (!is_array($json)) {
                prgsh_fail($label . ' returns JSON');
                continue;
            }
            prgsh_assert(
                !str_contains($res['body'], '/download/file?g='),
                $label . ' does not expose grant download URL for guest'
            );
        }
    }
} finally {
    foreach ($tempCollections as $dir) {
        prgsh_rm_tree($dir);
    }
    $meta = birkly_private_file_load_metadata();
    foreach ($tempFileIds as $fid) {
        unset($meta[$fid]);
        @unlink(birkly_private_file_blob_path($fid));
    }
    birkly_private_file_save_metadata($meta);
}

echo count($errors) === 0 ? "public_read_guest_session_headers_test: PASS\n" : "public_read_guest_session_headers_test: FAIL\n";
if ($errors !== []) {
    fwrite(STDERR, implode("\n", $errors) . "\n");
    exit(1);
}