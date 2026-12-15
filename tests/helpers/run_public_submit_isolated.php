<?php
/**
 * CLI harness: run api/public_submit.php against an isolated content tree.
 *
 * argv[1] = JSON envelope:
 *   sandbox_root: absolute path with content/ and api symlink/layout
 *   post: fields for application/x-www-form-urlencoded POST
 *   ip: REMOTE_ADDR (optional)
 *   session_save_path: optional
 */
declare(strict_types=1);

if ($argc < 2) {
    fwrite(STDERR, "usage: run_public_submit_isolated.php '<json>'\n");
    exit(2);
}

$envelope = json_decode((string) $argv[1], true);
if (!is_array($envelope)) {
    fwrite(STDERR, "invalid json envelope\n");
    exit(2);
}

$sandboxRoot = (string) ($envelope['sandbox_root'] ?? '');
if ($sandboxRoot === '' || !is_dir($sandboxRoot . '/api')) {
    fwrite(STDERR, "sandbox_root must contain api/\n");
    exit(2);
}

$post = is_array($envelope['post'] ?? null) ? $envelope['post'] : [];
$ip = (string) ($envelope['ip'] ?? '127.0.0.1');

$sessionPath = (string) ($envelope['session_save_path'] ?? $sandboxRoot . '/sessions');
if (!is_dir($sessionPath)) {
    mkdir($sessionPath, 0775, true);
}
session_save_path($sessionPath);

$obsLog = (string) ($envelope['obs_log'] ?? ($sandboxRoot . '/psp_observability.json'));
putenv('BIRKLY_PSP_OBS_LOG=' . $obsLog);
putenv('BIRKLY_PSP_PROJECT_ROOT=' . $sandboxRoot);
require __DIR__ . '/psp_observability_bootstrap.php';

chdir($sandboxRoot . '/api');

$_SERVER['REQUEST_METHOD'] = 'POST';
$_SERVER['CONTENT_TYPE'] = 'application/x-www-form-urlencoded';
$_SERVER['REMOTE_ADDR'] = $ip;
$_SERVER['HTTP_HOST'] = 'psp-test.local';
$_GET = [];
$_FILES = [];
$_POST = $post;

if (isset($envelope['session']) && is_array($envelope['session'])) {
    $_SESSION = $envelope['session'];
}

// public_submit reads php://input only for JSON; form POST uses $_POST.
foreach (['HTTP_ORIGIN', 'HTTP_REFERER', 'HTTP_USER_AGENT'] as $k) {
    if (isset($envelope['server'][$k])) {
        $_SERVER[$k] = (string) $envelope['server'][$k];
    }
}

if ($obsLog !== '') {
    register_shutdown_function(static function () use ($obsLog): void {
        $status = (int) http_response_code();
        if ($status < 100) {
            $status = 200;
        }
        $state = json_decode((string) @file_get_contents($obsLog), true);
        if (!is_array($state)) {
            $state = ['hooks' => [], 'birkly_entry_saved' => [], 'enqueue' => [], 'webhooks' => [], 'http_status' => $status];
        }
        $state['http_status'] = $status;
        file_put_contents($obsLog, json_encode($state));
    });
}

ob_start();
require 'public_submit.php';
$body = ob_get_clean();
fwrite(STDOUT, $body);
exit(0);