<?php

declare(strict_types=1);

$root = dirname(__DIR__);
require_once $root . '/core/settings_secret_redaction.php';

$failures = 0;

function assert_true(bool $cond, string $label): void
{
    global $failures;
    if ($cond) {
        echo "OK  $label\n";
        return;
    }
    echo "FAIL $label\n";
    $failures++;
}

function run_admin_templates(string $root, array $query, string $method = 'GET', string $body = '', ?array $sessionUser = null): string
{
    $script = tempnam(sys_get_temp_dir(), 'adm_tpl');
    if ($script === false) {
        throw new RuntimeException('tempnam failed');
    }
    $runner = $script . '.php';
    rename($script, $runner);
    $queryExport = var_export($query, true);
    $rootExport = var_export($root, true);
    $methodExport = var_export($method, true);
    $bodyExport = var_export($body, true);
    $sessionExport = var_export($sessionUser, true);
    file_put_contents($runner, <<<PHP
<?php
\$_GET = {$queryExport};
\$_POST = [];
\$_SERVER['REQUEST_METHOD'] = {$methodExport};
\$_SERVER['SCRIPT_NAME'] = '/api/admin_templates.php';
\$GLOBALS['__admin_templates_test_body'] = {$bodyExport};
require_once {$rootExport} . '/api/session.php';
haru_secure_session_start();
if (is_array({$sessionExport})) {
    \$_SESSION['user'] = {$sessionExport};
    \$_SESSION['last_activity'] = time();
}
require {$rootExport} . '/api/admin_templates.php';
PHP);
    $descriptors = [['pipe', 'r'], ['pipe', 'w'], ['pipe', 'w']];
    $proc = proc_open([PHP_BINARY, $runner], $descriptors, $pipes, $root);
    if (!is_resource($proc)) {
        @unlink($runner);
        throw new RuntimeException('proc_open failed');
    }
    if ($method === 'POST' && $body !== '') {
        fwrite($pipes[0], $body);
    }
    fclose($pipes[0]);
    $out = stream_get_contents($pipes[1]) . stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    proc_close($proc);
    @unlink($runner);

    return is_string($out) ? $out : '';
}

$redacted = birkly_redact_settings_for_response([
    'security' => ['encryption_key' => 'abc', 'session_timeout' => 3600],
    'platform' => ['feedback_relay_secret' => 'secret', 'name' => 'x'],
    'git' => ['github_token' => 'ghp_test'],
    'commerce' => ['stripe' => ['license_key' => 'lic-123', 'publishable_key' => 'pk_test', 'private_key' => 'priv']],
]);
assert_true(($redacted['security']['encryption_key'] ?? '') === '[redacted]', 'encryption_key redacted');
assert_true(($redacted['security']['session_timeout'] ?? 0) === 3600, 'non-secret setting preserved');
assert_true(($redacted['git']['github_token'] ?? '') === '[redacted]', 'github_token redacted');
assert_true(($redacted['commerce']['stripe']['license_key'] ?? '') === '[redacted]', 'nested license_key redacted');
assert_true(($redacted['commerce']['stripe']['publishable_key'] ?? '') === 'pk_test', 'nested publishable_key preserved');
assert_true(($redacted['commerce']['stripe']['private_key'] ?? '') === '[redacted]', 'nested private_key redacted');

$user = birkly_redact_user_for_admin_response([
    'email' => 'a@b.c',
    'password' => 'hash',
    '2fa' => ['secret' => 'TOP', 'enabled' => true],
    'mcp_sessions' => [['access_token' => 'tok']],
]);
assert_true(!isset($user['password']), 'password removed');
assert_true(!isset($user['2fa']['secret']), '2fa secret removed');
assert_true(!isset($user['mcp_sessions'][0]['access_token']), 'session token removed');

function admin_templates_anonymous_probe(string $probeRoot): void
{
    foreach (['get_page_data', 'list_templates'] as $act) {
        $out = run_admin_templates($probeRoot, ['action' => $act, 'page' => 'settings']);
        assert_true(str_contains($out, 'Unauthorized') || str_contains($out, 'Forbidden'), "anonymous $act blocked");
    }
    foreach (['create_template', 'save_template', 'delete_template'] as $act) {
        $out = run_admin_templates($probeRoot, ['action' => $act], 'POST', json_encode(['_csrf' => 'bad']) ?: '');
        assert_true(str_contains($out, 'Unauthorized') || str_contains($out, 'Forbidden') || str_contains($out, 'CSRF'), "anonymous $act blocked");
    }
}

require_once $root . '/core/api_setup_gate.php';
if (birkly_api_has_admin_users()) {
    admin_templates_anonymous_probe($root);
} else {
    echo "NOTE dev tree has no user files; running anonymous admin_templates probes anyway\n";
    admin_templates_anonymous_probe($root);
}

$viewer = [
    'id' => 'viewer-test',
    'role' => 'viewer',
    'permissions' => ['read', 'read_media'],
    'email' => 'viewer@test.local',
];
foreach (['settings', 'users', 'roles', 'webhooks'] as $page) {
    $out = run_admin_templates($root, ['action' => 'get_page_data', 'page' => $page], 'GET', '', $viewer);
    assert_true(str_contains($out, 'Forbidden'), "viewer blocked for page=$page");
}

exit($failures === 0 ? 0 : 1);