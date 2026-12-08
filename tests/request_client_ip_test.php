<?php
/**
 * Client IP resolution for rate limits (trusted proxy X-Forwarded-For).
 * Run: php tests/request_client_ip_test.php
 */
declare(strict_types=1);

$root = dirname(__DIR__);
$errors = [];

function rcip_fail(string $msg): void
{
    global $errors;
    $errors[] = $msg;
}

function rcip_assert(bool $ok, string $msg): void
{
    if (!$ok) {
        rcip_fail($msg);
    }
}

function rcip_probe(array $serverVars, bool $trustForwarded): string
{
    global $root;
    $settingsDir = $root . '/settings';
    @mkdir($settingsDir, 0755, true);
    $settingsFile = $settingsDir . '/security.json';
    $backup = is_file($settingsFile) ? (string) file_get_contents($settingsFile) : null;
    file_put_contents($settingsFile, json_encode(['trust_forwarded_proto' => $trustForwarded]));

    $env = '';
    foreach ($serverVars as $k => $v) {
        $env .= '$_SERVER[' . var_export($k, true) . '] = ' . var_export($v, true) . ';';
    }
    $probe = '<?php ' . $env . ' require ' . var_export($root . '/core/request_client.php', true) . '; echo birkly_request_client_ip();';
    $tmp = sys_get_temp_dir() . '/birkly-rcip-' . bin2hex(random_bytes(3)) . '.php';
    file_put_contents($tmp, $probe);
    $out = trim((string) shell_exec(PHP_BINARY . ' ' . escapeshellarg($tmp)));
    @unlink($tmp);
    if ($backup !== null) {
        file_put_contents($settingsFile, $backup);
    } else {
        @unlink($settingsFile);
    }

    return $out;
}

rcip_assert(
    rcip_probe(['REMOTE_ADDR' => '203.0.113.9'], false) === '203.0.113.9',
    'uses REMOTE_ADDR when trust_forwarded_proto is off'
);

rcip_assert(
    rcip_probe([
        'REMOTE_ADDR' => '10.0.0.1',
        'HTTP_X_FORWARDED_FOR' => '198.51.100.2, 203.0.113.44',
    ], true) === '203.0.113.44',
    'trusted proxy uses last X-Forwarded-For hop'
);

rcip_assert(
    rcip_probe([
        'REMOTE_ADDR' => '10.0.0.1',
        'HTTP_X_FORWARDED_FOR' => '203.0.113.55',
    ], true) === '203.0.113.55',
    'single forwarded client IP'
);

echo count($errors) === 0 ? "request_client_ip_test: PASS\n" : "request_client_ip_test: FAIL\n";
foreach ($errors as $e) {
    echo "  - $e\n";
}
exit(count($errors) === 0 ? 0 : 1);