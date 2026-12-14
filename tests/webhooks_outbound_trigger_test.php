<?php
/**
 * Outbound triggerWebhook() reads listed webhook files, POSTs payload+signature,
 * and uses a short timeout so unreachable URLs cannot hang entry saves.
 */

declare(strict_types=1);

$root = dirname(__DIR__);
require_once $root . '/core/birkly_paths.php';
require_once $root . '/api/storage.php';
require_once $root . '/api/log.php';

$failures = 0;

function wh_out_assert(string $name, bool $ok, string $detail = ''): void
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

$webhooksDir = $root . '/data/webhooks';
if (!is_dir($webhooksDir)) {
    mkdir($webhooksDir, 0755, true);
}

$receiverDir = sys_get_temp_dir() . '/birkly-webhook-receiver-' . uniqid();
mkdir($receiverDir, 0755, true);
$captureFile = $receiverDir . '/last.json';
$routerFile = $receiverDir . '/router.php';
file_put_contents($routerFile, '<?php
$capture = ' . var_export($captureFile, true) . ';
$raw = file_get_contents("php://input");
$headers = [];
foreach ($_SERVER as $k => $v) {
    if (str_starts_with($k, "HTTP_")) {
        $headers[$k] = $v;
    }
}
file_put_contents($capture, json_encode([
    "method" => $_SERVER["REQUEST_METHOD"] ?? "",
    "body" => $raw,
    "headers" => $headers,
], JSON_THROW_ON_ERROR));
http_response_code(200);
header("Content-Type: application/json");
echo "{\"ok\":true}";
');

$port = null;
$serverCmd = null;
$serverProc = null;
for ($try = 0; $try < 20; $try++) {
    $port = random_int(18000, 18999);
    $serverCmd = [
        PHP_BINARY,
        '-S',
        '127.0.0.1:' . $port,
        $routerFile,
    ];
    $descriptors = [
        0 => ['pipe', 'r'],
        1 => ['file', $receiverDir . '/server.log', 'a'],
        2 => ['file', $receiverDir . '/server.log', 'a'],
    ];
    $serverProc = proc_open($serverCmd, $descriptors, $pipes, $receiverDir, null);
    if (!is_resource($serverProc)) {
        continue;
    }
    usleep(200000);
    $status = proc_get_status($serverProc);
    if (($status['running'] ?? false) === true) {
        break;
    }
    proc_close($serverProc);
    $serverProc = null;
    $port = null;
}

wh_out_assert('local receiver started', is_resource($serverProc) && $port !== null);

$secret = bin2hex(random_bytes(16));
$webhookId = 'wh_outbound_test_' . bin2hex(random_bytes(4));
$webhookPath = $webhooksDir . '/' . $webhookId . '.json';
$webhook = [
    'id' => $webhookId,
    'url' => 'http://127.0.0.1:' . $port . '/hook',
    'events' => ['entry.created'],
    'collections' => ['*'],
    'secret' => $secret,
    'active' => true,
    'created_at' => date('c'),
    'created_by' => 'test',
];
file_put_contents($webhookPath, json_encode($webhook, JSON_PRETTY_PRINT));

$GLOBALS['__HARU_INTERNAL_CALL'] = true;
require_once $root . '/api/webhooks.php';

$entryData = [
    'collection' => 'posts',
    'id' => 'entry_test_1',
    'title' => 'Webhook probe',
];
$results = triggerWebhook('entry.created', $entryData);
wh_out_assert('trigger returns a result row', is_array($results) && count($results) >= 1);
$match = null;
foreach ($results as $row) {
    if (($row['id'] ?? '') === $webhookId) {
        $match = $row;
        break;
    }
}
wh_out_assert('matching webhook was triggered', is_array($match));
wh_out_assert('webhook POST succeeded', is_array($match) && ($match['success'] ?? false) === true, json_encode($match));

$captured = null;
for ($i = 0; $i < 20; $i++) {
    if (is_file($captureFile)) {
        $captured = json_decode((string) file_get_contents($captureFile), true);
        if (is_array($captured)) {
            break;
        }
    }
    usleep(100000);
}
wh_out_assert('receiver got a POST body', is_array($captured) && ($captured['method'] ?? '') === 'POST');
$body = json_decode((string) ($captured['body'] ?? ''), true);
wh_out_assert(
    'payload has event and entry data',
    is_array($body)
        && ($body['event'] ?? '') === 'entry.created'
        && ($body['data']['id'] ?? '') === 'entry_test_1'
);
$sigHeader = '';
foreach (($captured['headers'] ?? []) as $hk => $hv) {
    if (strcasecmp((string) $hk, 'HTTP_X_BIRKLY_SIGNATURE') === 0) {
        $sigHeader = (string) $hv;
        break;
    }
}
$expectedSig = generateWebhookSignature($secret, $body ?? []);
wh_out_assert('signature header matches', $sigHeader !== '' && hash_equals($expectedSig, $sigHeader), $sigHeader);

// Unreachable URL must fail fast (short timeout), not hang entry saves.
$slowId = 'wh_outbound_slow_' . bin2hex(random_bytes(4));
$slowPath = $webhooksDir . '/' . $slowId . '.json';
file_put_contents($slowPath, json_encode([
    'id' => $slowId,
    'url' => 'http://127.0.0.1:1/nope',
    'events' => ['entry.created'],
    'collections' => ['*'],
    'secret' => 'deadbeef',
    'active' => true,
], JSON_PRETTY_PRINT));
$t0 = microtime(true);
$slowResults = triggerWebhook('entry.created', ['collection' => 'posts', 'id' => 'x']);
$elapsed = microtime(true) - $t0;
$slowRow = null;
foreach ($slowResults as $row) {
    if (($row['id'] ?? '') === $slowId) {
        $slowRow = $row;
        break;
    }
}
wh_out_assert('unreachable webhook reported failure', is_array($slowRow) && ($slowRow['success'] ?? true) === false);
wh_out_assert('unreachable webhook timed out quickly', $elapsed < 6.0, 'elapsed=' . round($elapsed, 3) . 's');

// cleanup
@unlink($webhookPath);
@unlink($slowPath);
if (is_resource($serverProc)) {
    $status = proc_get_status($serverProc);
    if (!empty($status['pid'])) {
        posix_kill((int) $status['pid'], 15);
    }
    proc_close($serverProc);
}
$it = new RecursiveIteratorIterator(
    new RecursiveDirectoryIterator($receiverDir, RecursiveDirectoryIterator::SKIP_DOTS),
    RecursiveIteratorIterator::CHILD_FIRST
);
foreach ($it as $file) {
    $file->isDir() ? @rmdir($file->getRealPath()) : @unlink($file->getRealPath());
}
@rmdir($receiverDir);

echo "\nwebhooks_outbound_trigger_test: " . ($failures === 0 ? "PASS\n" : "FAIL ($failures)\n");
exit($failures === 0 ? 0 : 1);
