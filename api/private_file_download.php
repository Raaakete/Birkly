<?php
/**
 * Single download endpoint for private files (share links and admin mode).
 */
declare(strict_types=1);

error_reporting(E_ALL & ~E_NOTICE & ~E_WARNING);
ini_set('display_errors', '0');

require_once __DIR__ . '/../core/private_file_shares.php';
require_once __DIR__ . '/../core/private_file_serve.php';
require_once __DIR__ . '/../core/request_client.php';
require_once __DIR__ . '/rate_limit.php';
require_once __DIR__ . '/log.php';
require_once __DIR__ . '/auth.php';
require_once __DIR__ . '/session.php';

$logOptions = ['omit_ip' => true];

$mode = (string) ($_GET['mode'] ?? 'share');

if ($mode === 'admin') {
    haru_secure_session_start();
    if (!isset($_SESSION['user']) || !checkPermission($_SESSION['user'], 'manage_private_files')) {
        birkly_private_file_send_not_found();
        exit;
    }
    $fileId = (string) ($_GET['id'] ?? '');
    $resolved = birkly_private_file_resolve_blob($fileId);
    if ($resolved === null) {
        birkly_private_file_send_not_found();
        exit;
    }
    birkly_private_file_stream_response($resolved['path'], $resolved['mime'], $resolved['filename']);
    exit;
}

$token = (string) ($_GET['t'] ?? '');
$bucket = birkly_request_client_rate_bucket('pf_share_fail_');
$limiter = new RateLimiter($bucket, 30, 900);

if ($token === '') {
    if (!$limiter->isAllowed()) {
        http_response_code(429);
        header('Content-Type: text/plain; charset=utf-8');
        header('Cache-Control: private, no-store');
        echo 'Too many requests';
        exit;
    }
    $limiter->recordFailure();
    birkly_private_file_send_not_found();
    exit;
}

if (!$limiter->isAllowed()) {
    http_response_code(429);
    header('Content-Type: text/plain; charset=utf-8');
    header('Cache-Control: private, no-store');
    echo 'Too many requests';
    exit;
}

$resolvedShare = birkly_private_file_share_claim_download($token);
if (empty($resolvedShare['ok'])) {
    $limiter->recordFailure();
    log_security_event('private_file_share_denied', [
        'reason' => (string) ($resolvedShare['reason'] ?? 'bad_token'),
        'share_id' => (string) ($resolvedShare['share_id'] ?? ''),
        'file_id' => (string) ($resolvedShare['file_id'] ?? ''),
    ], null, $logOptions);
    birkly_private_file_send_not_found();
    exit;
}

$shareId = (string) $resolvedShare['share_id'];
$fileId = (string) $resolvedShare['file_id'];

$blob = birkly_private_file_resolve_blob($fileId);
if ($blob === null) {
    log_security_event('private_file_share_denied', [
        'reason' => 'missing_file',
        'share_id' => $shareId,
        'file_id' => $fileId,
    ], null, $logOptions);
    birkly_private_file_send_not_found();
    exit;
}

log_security_event('private_file_share_served', [
    'share_id' => $shareId,
    'file_id' => $fileId,
], null, $logOptions);

birkly_private_file_stream_response($blob['path'], $blob['mime'], $blob['filename']);