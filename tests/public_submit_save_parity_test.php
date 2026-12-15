<?php
/**
 * Golden parity for api/public_submit.php write paths (C1-2-0).
 *
 * Run: php tests/public_submit_save_parity_test.php
 * Refresh: UPDATE_GOLDENS=1 php tests/public_submit_save_parity_test.php
 */
declare(strict_types=1);

const PSP_ROOT = __DIR__ . '/..';
const PSP_FIXTURE = __DIR__ . '/fixtures/public_submit_save_parity';
const PSP_GOLDEN_DIR = PSP_FIXTURE . '/golden';
const PSP_RUNNER = __DIR__ . '/helpers/run_public_submit_isolated.php';

$pspFailures = 0;
$pspUpdateGoldens = getenv('UPDATE_GOLDENS') === '1';

function psp_fail(string $msg): void
{
    global $pspFailures;
    $pspFailures++;
    fwrite(STDERR, "FAIL: {$msg}\n");
}

function psp_pass(string $msg): void
{
    echo "PASS: {$msg}\n";
}

function psp_deep_ksort(mixed $value): mixed
{
    if (!is_array($value)) {
        return $value;
    }
    if (array_is_list($value)) {
        $out = [];
        foreach ($value as $item) {
            $out[] = psp_deep_ksort($item);
        }

        return $out;
    }
    ksort($value);
    foreach ($value as $key => $nested) {
        $value[$key] = psp_deep_ksort($nested);
    }

    return $value;
}

function psp_normalize_value(mixed $value, int $depth = 0): mixed
{
    if ($depth > 24) {
        return '<max_depth>';
    }
    if (is_array($value)) {
        $out = [];
        foreach ($value as $k => $v) {
            $key = is_int($k) ? $k : (string) $k;
            if (in_array($key, ['created_at', 'updated_at'], true)) {
                $out[$key] = '<timestamp>';
                continue;
            }
            if ($key === 'retry_after') {
                $out[$key] = '<retry_after>';
                continue;
            }
            if (($key === 'id' || $key === 'entry_id') && is_string($v) && preg_match('/^[a-f0-9]{13}$/i', $v)) {
                $out[$key] = '<entry_id>';
                continue;
            }
            if ($key === 'member_id' && is_string($v) && str_starts_with($v, 'mem_')) {
                $out[$key] = '<member_id>';
                continue;
            }
            if ($key === 'password' && is_string($v) && (str_starts_with($v, '$2y$') || str_starts_with($v, '$argon2'))) {
                $out[$key] = '<password_hash>';
                continue;
            }
            $out[$key] = psp_normalize_value($v, $depth + 1);
        }

        return $out;
    }

    return $value;
}

function psp_normalize_snapshot(array $snap): array
{
    return psp_deep_ksort(psp_normalize_value($snap));
}

function psp_rrmdir(string $dir): void
{
    if (!is_dir($dir)) {
        return;
    }
    foreach (scandir($dir) ?: [] as $item) {
        if ($item === '.' || $item === '..') {
            continue;
        }
        $path = $dir . '/' . $item;
        is_dir($path) ? psp_rrmdir($path) : @unlink($path);
    }
    @rmdir($dir);
}

function psp_seed_sandbox_code(string $sandbox): void
{
    psp_copy_tree(PSP_ROOT . '/api', $sandbox . '/api');
    psp_copy_tree(PSP_ROOT . '/core', $sandbox . '/core');
    psp_copy_tree(PSP_ROOT . '/fieldtypes', $sandbox . '/fieldtypes');
    copy(PSP_FIXTURE . '/stub_webhooks.php', $sandbox . '/api/webhooks.php');
}

function psp_copy_tree(string $src, string $dest): void
{
    if (!is_dir($dest)) {
        mkdir($dest, 0775, true);
    }
    $iterator = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($src, FilesystemIterator::SKIP_DOTS),
        RecursiveIteratorIterator::SELF_FIRST
    );
    foreach ($iterator as $item) {
        $target = $dest . DIRECTORY_SEPARATOR . $iterator->getSubPathName();
        if ($item->isDir()) {
            if (!is_dir($target)) {
                mkdir($target, 0775, true);
            }
        } else {
            $parent = dirname($target);
            if (!is_dir($parent)) {
                mkdir($parent, 0775, true);
            }
            copy($item->getPathname(), $target);
        }
    }
}

function psp_prepare_sandbox(): string
{
    $sandbox = sys_get_temp_dir() . '/birkly-psp-' . getmypid();
    psp_rrmdir($sandbox);
    mkdir($sandbox . '/content/collections', 0775, true);
    mkdir($sandbox . '/settings', 0775, true);
    mkdir($sandbox . '/logs', 0775, true);
    mkdir($sandbox . '/plugins', 0775, true);
    mkdir($sandbox . '/data', 0775, true);
    file_put_contents($sandbox . '/settings/plugins.json', '{}');
    psp_copy_tree(PSP_FIXTURE . '/collections', $sandbox . '/content/collections');
    psp_seed_sandbox_code($sandbox);

    return $sandbox;
}

function psp_run_submit(string $sandbox, array $post, array $extra = []): array
{
    $obsLog = $sandbox . '/psp_observability.json';
    @unlink($obsLog);
    $envelope = array_merge([
        'sandbox_root' => $sandbox,
        'post' => $post,
        'ip' => '203.0.113.10',
        'obs_log' => $obsLog,
    ], $extra);

    $payload = json_encode($envelope, JSON_UNESCAPED_UNICODE);
    $descriptors = [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']];
    $command = [PHP_BINARY, PSP_RUNNER, $payload];
    $proc = proc_open($command, $descriptors, $pipes, PSP_ROOT, null, ['bypass_shell' => true]);
    $output = is_resource($proc) ? (string) stream_get_contents($pipes[1]) : '';
    $stderr = is_resource($proc) ? (string) stream_get_contents($pipes[2]) : '';
    if (is_resource($proc)) {
        fclose($pipes[0]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        proc_close($proc);
    }
    if ($output === '' && $stderr !== '') {
        $output = $stderr;
    }
    $obs = json_decode((string) @file_get_contents($obsLog), true);
    if (!is_array($obs)) {
        $obs = ['hooks' => [], 'birkly_entry_saved' => [], 'enqueue' => [], 'webhooks' => [], 'http_status' => 200];
    }
    if (!is_string($output) || $output === '') {
        return [
            'http' => ['status' => 0, 'json' => null, 'raw' => ''],
            'obs' => $obs,
        ];
    }
    $json = json_decode($output, true);

    return [
        'http' => ['status' => 200, 'json' => is_array($json) ? $json : null, 'raw' => $output],
        'obs' => $obs,
    ];
}

function psp_list_entries(string $sandbox, string $collection): array
{
    $dir = $sandbox . '/content/collections/' . $collection . '/entries';
    if (!is_dir($dir)) {
        return [];
    }
    $out = [];
    foreach (glob($dir . '/*.json') ?: [] as $file) {
        $data = json_decode((string) file_get_contents($file), true);
        if (is_array($data)) {
            $out[basename($file, '.json')] = $data;
        }
    }

    return $out;
}

function psp_compare_golden(string $name, array $actual): void
{
    global $pspUpdateGoldens;
    $path = PSP_GOLDEN_DIR . '/' . $name . '.json';
    $normalized = psp_normalize_snapshot($actual);
    $encoded = json_encode($normalized, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE) . "\n";

    if ($pspUpdateGoldens) {
        if (!is_dir(PSP_GOLDEN_DIR)) {
            mkdir(PSP_GOLDEN_DIR, 0775, true);
        }
        file_put_contents($path, $encoded);
        psp_pass("updated golden {$name}");

        return;
    }

    if (!is_file($path)) {
        psp_fail("missing golden {$name}");

        return;
    }
    $expected = json_decode((string) file_get_contents($path), true);
    if (!is_array($expected)) {
        psp_fail("invalid golden {$name}");

        return;
    }
    if ($expected === $normalized) {
        psp_pass($name);
    } else {
        $diffPath = sys_get_temp_dir() . '/psp-diff-' . $name . '.json';
        file_put_contents($diffPath, $encoded);
        psp_fail("{$name} mismatch (wrote {$diffPath})");
    }
}

foreach (glob(sys_get_temp_dir() . '/birkly_rate_limit/public_submit_*.json') ?: [] as $rateFile) {
    @unlink($rateFile);
}

$sandbox = psp_prepare_sandbox();
$sessionPath = $sandbox . '/sessions';
mkdir($sessionPath, 0775, true);

// 1) Visitor create
$res = psp_run_submit($sandbox, [
    'collection' => 'psp_contact',
    'title' => 'Hello',
    'email' => 'visitor@example.com',
    'message' => 'Need help',
], ['session_save_path' => $sessionPath, 'session' => [], 'ip' => '203.0.113.10']);
$entries = psp_list_entries($sandbox, 'psp_contact');
$stored = count($entries) === 1 ? reset($entries) : null;
$entryId = is_array($stored) ? (string) ($stored['id'] ?? '') : '';
psp_compare_golden('visitor_create', [
    'http_status' => (int) ($res['obs']['http_status'] ?? 200),
    'response' => $res['http']['json'],
    'stored' => $stored,
    'hooks' => $res['obs']['hooks'] ?? [],
    'birkly_entry_saved' => $res['obs']['birkly_entry_saved'] ?? [],
    'enqueue' => $res['obs']['enqueue'] ?? [],
    'webhooks' => $res['obs']['webhooks'] ?? [],
    'entry_count' => count($entries),
]);

// 2) Required field error
$beforeCount = count(psp_list_entries($sandbox, 'psp_contact'));
$missing = psp_run_submit($sandbox, [
    'collection' => 'psp_contact',
    'title' => 'No email',
    'message' => 'Body only',
], ['session_save_path' => $sessionPath, 'ip' => '203.0.113.11']);
$afterCount = count(psp_list_entries($sandbox, 'psp_contact'));
psp_compare_golden('required_field_error', [
    'http_status' => (int) ($missing['obs']['http_status'] ?? 200),
    'response' => $missing['http']['json'],
    'hooks' => $missing['obs']['hooks'] ?? [],
    'enqueue' => $missing['obs']['enqueue'] ?? [],
    'webhooks' => $missing['obs']['webhooks'] ?? [],
    'entry_count_before' => $beforeCount,
    'entry_count_after' => $afterCount,
]);

// 3) Honeypot rejection
$honeypot = psp_run_submit($sandbox, [
    'collection' => 'psp_contact',
    'title' => 'Spam',
    'email' => 'spam@evil.com',
    'message' => 'Buy',
    'website' => 'http://spam.test',
], ['session_save_path' => $sessionPath, 'ip' => '203.0.113.12']);
psp_compare_golden('honeypot_rejection', [
    'http_status' => (int) ($honeypot['obs']['http_status'] ?? 200),
    'response' => $honeypot['http']['json'],
    'hooks' => $honeypot['obs']['hooks'] ?? [],
    'enqueue' => $honeypot['obs']['enqueue'] ?? [],
    'webhooks' => $honeypot['obs']['webhooks'] ?? [],
]);

// 4) Rate limit rejection
$rateIp = '198.51.100.44';
$rateKey = preg_replace('/[^a-zA-Z0-9_\-]/', '', 'public_submit_' . $rateIp . '_psp_contact');
$rateDir = sys_get_temp_dir() . '/birkly_rate_limit';
if (!is_dir($rateDir)) {
    mkdir($rateDir, 0775, true);
}
file_put_contents($rateDir . '/' . $rateKey . '.json', json_encode(['count' => 5, 'start' => time()], JSON_THROW_ON_ERROR));
$limited = psp_run_submit($sandbox, [
    'collection' => 'psp_contact',
    'title' => 'Rate',
    'email' => 'rate@example.com',
    'message' => 'Too many',
], ['ip' => $rateIp, 'session_save_path' => $sessionPath]);
psp_compare_golden('rate_limit_rejection', [
    'http_status' => (int) ($limited['obs']['http_status'] ?? 200),
    'response' => $limited['http']['json'],
    'hooks' => $limited['obs']['hooks'] ?? [],
    'enqueue' => $limited['obs']['enqueue'] ?? [],
    'webhooks' => $limited['obs']['webhooks'] ?? [],
]);
@unlink($rateDir . '/' . $rateKey . '.json');

// 5) Member signup stub via before_entry_create
$signupSandbox = sys_get_temp_dir() . '/birkly-psp-signup-' . getmypid();
psp_rrmdir($signupSandbox);
mkdir($signupSandbox . '/settings', 0775, true);
mkdir($signupSandbox . '/logs', 0775, true);
mkdir($signupSandbox . '/plugins', 0775, true);
mkdir($signupSandbox . '/data', 0775, true);
file_put_contents($signupSandbox . '/settings/plugins.json', '{}');
psp_copy_tree(PSP_FIXTURE . '/collections', $signupSandbox . '/content/collections');
psp_seed_sandbox_code($signupSandbox);
$signupSessions = $signupSandbox . '/sessions';
mkdir($signupSessions, 0775, true);
$signup = psp_run_submit($signupSandbox, [
    'collection' => 'psp_signup',
    'email' => 'Member@Example.COM',
    'display_name' => 'New Member',
], ['session_save_path' => $signupSessions, 'session' => ['user' => ['id' => 'site-member-1', 'role' => 'viewer']], 'ip' => '203.0.113.20']);
$signupEntries = psp_list_entries($signupSandbox, 'psp_signup');
$signupStored = count($signupEntries) === 1 ? reset($signupEntries) : null;
$membersSandbox = sys_get_temp_dir() . '/birkly-psp-members-' . getmypid();
psp_rrmdir($membersSandbox);
mkdir($membersSandbox . '/content/collections', 0775, true);
mkdir($membersSandbox . '/settings', 0775, true);
mkdir($membersSandbox . '/data', 0775, true);
file_put_contents($membersSandbox . '/settings/plugins.json', '{}');
psp_copy_tree(PSP_FIXTURE . '/collections/psp_members', $membersSandbox . '/content/collections/psp_members');
mkdir($membersSandbox . '/content/collections/psp_members/entries', 0775, true);
psp_seed_sandbox_code($membersSandbox);
$plainMemberPassword = 'Signup-Plain-Pass-9!';
$memberSubmit = psp_run_submit($membersSandbox, [
    'collection' => 'psp_members',
    'title' => 'Member User',
    'email' => 'member-password@test.local',
    'password' => $plainMemberPassword,
], ['ip' => '203.0.113.44']);
$memberEntries = psp_list_entries($membersSandbox, 'psp_members');
$memberStored = count($memberEntries) === 1 ? reset($memberEntries) : null;
if (($memberSubmit['obs']['http_status'] ?? 0) !== 200) {
    psp_fail('member signup with password should return HTTP 200');
} elseif (!is_array($memberStored)) {
    psp_fail('member signup should create one entry');
} elseif (trim((string) ($memberStored['password'] ?? '')) === $plainMemberPassword) {
    psp_fail('stored entry must not retain plain password');
} elseif (!is_array($memberStored['account'] ?? null) || trim((string) ($memberStored['account']['member_id'] ?? '')) === '') {
    psp_fail('member signup should create account.member_id');
}
psp_compare_golden('member_signup_password_account', [
    'http_status' => (int) ($memberSubmit['obs']['http_status'] ?? 200),
    'response' => $memberSubmit['http']['json'],
    'stored' => $memberStored,
    'hooks' => $memberSubmit['obs']['hooks'] ?? [],
    'birkly_entry_saved' => $memberSubmit['obs']['birkly_entry_saved'] ?? [],
    'webhooks' => $memberSubmit['obs']['webhooks'] ?? [],
]);

psp_compare_golden('member_signup_before_entry_create', [
    'http_status' => (int) ($signup['obs']['http_status'] ?? 200),
    'response' => $signup['http']['json'],
    'stored' => $signupStored,
    'hooks' => $signup['obs']['hooks'] ?? [],
    'birkly_entry_saved' => $signup['obs']['birkly_entry_saved'] ?? [],
    'enqueue' => $signup['obs']['enqueue'] ?? [],
    'webhooks' => $signup['obs']['webhooks'] ?? [],
]);

$duplicateSignup = psp_run_submit($signupSandbox, [
    'collection' => 'psp_signup',
    'email' => 'member@example.com',
    'display_name' => 'Duplicate',
], ['session_save_path' => $signupSessions, 'session' => ['user' => ['id' => 'site-member-2', 'role' => 'viewer']], 'ip' => '203.0.113.21']);
$signupEntriesAfterDup = psp_list_entries($signupSandbox, 'psp_signup');
psp_compare_golden('member_signup_duplicate_hook_rejected', [
    'http_status' => (int) ($duplicateSignup['obs']['http_status'] ?? 200),
    'response' => $duplicateSignup['http']['json'],
    'hooks' => $duplicateSignup['obs']['hooks'] ?? [],
    'webhooks' => $duplicateSignup['obs']['webhooks'] ?? [],
    'entry_count' => count($signupEntriesAfterDup),
]);

if ($pspFailures > 0) {
    fwrite(STDERR, "\n{$pspFailures} public_submit_save_parity failure(s)\n");
    exit(1);
}

echo "\nAll public_submit_save_parity_test scenarios passed.\n";
exit(0);