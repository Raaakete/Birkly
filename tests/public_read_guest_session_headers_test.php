<?php
/**
 * Guests without a site session cookie must not get Set-Cookie or Cache-Control from
 * page_bundle or secure_public when the User plugin is off (matches main).
 */
declare(strict_types=1);

$root = dirname(__DIR__);
$errors = [];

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

function prgsh_http_headers(string $root, string $path, string $sandboxRoot): array
{
    if (!function_exists('proc_open')) {
        prgsh_fail('proc_open unavailable');
        return [];
    }

    $host = '127.0.0.1';
    $port = 8400 + random_int(0, 150);
    $prepend = sys_get_temp_dir() . '/birkly-guest-prepend-' . getmypid() . '.php';
    file_put_contents($prepend, '<?php $GLOBALS["__birkly_project_root"] = ' . var_export($sandboxRoot, true) . ';' . "\n");

    $descriptors = [
        0 => ['pipe', 'r'],
        1 => ['pipe', 'w'],
        2 => ['pipe', 'w'],
    ];
    $proc = @proc_open(
        [
            PHP_BINARY,
            '-d',
            'auto_prepend_file=' . $prepend,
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
        return [];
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
        proc_terminate($proc);
        proc_close($proc);
        prgsh_fail('HTTP request failed');
        return [];
    }
    fwrite($fp, $req);
    $raw = stream_get_contents($fp);
    fclose($fp);
    proc_terminate($proc);
    proc_close($proc);

    if (!is_string($raw)) {
        return [];
    }

    $lines = preg_split("/\r\n|\n|\r/", $raw) ?: [];
    $headers = [];
    foreach ($lines as $line) {
        if ($line === '') {
            break;
        }
        if (stripos($line, 'HTTP/') === 0) {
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

    return $headers;
}

$sandbox = sys_get_temp_dir() . '/birkly-guest-sess-' . getmypid();
@mkdir($sandbox . '/content/collections/posts/entries', 0775, true);
@mkdir($sandbox . '/settings', 0775, true);
file_put_contents($sandbox . '/settings/plugins.json', '{}');
$entryId = str_repeat('b', 32);
file_put_contents($sandbox . '/content/collections/posts/collection.json', json_encode([
    'slug' => 'posts',
    'id' => 'posts',
    'allow_public_read' => true,
]));
file_put_contents($sandbox . '/content/collections/posts/schema.json', json_encode([
    'fields' => [['name' => 'body', 'type' => 'text', 'label' => 'Body']],
]));
file_put_contents($sandbox . '/content/collections/posts/entries/' . $entryId . '.json', json_encode([
    'id' => $entryId,
    'slug' => 'hello',
    'title' => 'Hello',
    'status' => 'published',
    'body' => 'World',
]));

$prevRoot = $GLOBALS['__birkly_project_root'] ?? null;
$GLOBALS['__birkly_project_root'] = $sandbox;
putenv('BIRKLY_DATA=' . $sandbox);

$bundlePath = '/api/page_bundle.php?language=en&requests=' . rawurlencode(json_encode([
    ['action' => 'list_entries', 'collection' => 'posts'],
]));
$bundleHeaders = prgsh_http_headers($root, $bundlePath, $sandbox);
prgsh_assert(!isset($bundleHeaders['set-cookie']), 'guest page_bundle has no Set-Cookie');
prgsh_assert(!isset($bundleHeaders['cache-control']), 'guest page_bundle has no Cache-Control');

$securePath = '/api/secure_public.php?action=list_entries&collection=posts';
$secureHeaders = prgsh_http_headers($root, $securePath, $sandbox);
prgsh_assert(!isset($secureHeaders['set-cookie']), 'guest secure_public has no Set-Cookie');
prgsh_assert(!isset($secureHeaders['cache-control']), 'guest secure_public has no Cache-Control');

if ($prevRoot !== null) {
    $GLOBALS['__birkly_project_root'] = $prevRoot;
} else {
    unset($GLOBALS['__birkly_project_root']);
}

echo count($errors) === 0 ? "public_read_guest_session_headers_test: PASS\n" : "public_read_guest_session_headers_test: FAIL\n";
if ($errors !== []) {
    fwrite(STDERR, implode("\n", $errors) . "\n");
    exit(1);
}