<?php
/**
 * Single download endpoint for private files (share links, entry grants, admin mode).
 */
declare(strict_types=1);

error_reporting(E_ALL & ~E_NOTICE & ~E_WARNING);
ini_set('display_errors', '0');

require_once __DIR__ . '/../core/private_file_shares.php';
require_once __DIR__ . '/../core/private_file_serve.php';
require_once __DIR__ . '/../core/private_file_grant.php';
require_once __DIR__ . '/../core/private_file_access.php';
require_once __DIR__ . '/../core/request_client.php';
require_once __DIR__ . '/../core/public_current_user.php';
require_once __DIR__ . '/rate_limit.php';
require_once __DIR__ . '/log.php';
require_once __DIR__ . '/auth.php';
require_once __DIR__ . '/session.php';

$logOptions = ['omit_ip' => true];

$mode = (string) ($_GET['mode'] ?? 'share');

if ($mode === 'admin') {
    haru_secure_session_start();
    $adminUser = $_SESSION['user'] ?? null;
    $canAdminDownload = is_array($adminUser)
        && (checkPermission($adminUser, 'read_private_files') || checkPermission($adminUser, 'manage_private_files'));
    if (!$canAdminDownload) {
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

$grant = (string) ($_GET['g'] ?? '');
if ($grant !== '') {
    $bucket = birkly_request_client_rate_bucket('pf_share_fail_');
    $limiter = new RateLimiter($bucket, 30, 900);
    if (!$limiter->isAllowed()) {
        http_response_code(429);
        header('Content-Type: text/plain; charset=utf-8');
        header('Cache-Control: private, no-store');
        echo 'Too many requests';
        exit;
    }

    $decoded = birkly_private_file_grant_decode($grant);
    if ($decoded === null) {
        $limiter->recordFailure();
        log_security_event('private_file_grant_denied', ['reason' => 'bad_grant'], null, $logOptions);
        birkly_private_file_send_not_found();
        exit;
    }

    birkly_site_session_start();
    $siteUser = birkly_public_current_user();
    $boundUser = (string) ($decoded['site_user_id'] ?? '');
    $currentUserId = is_array($siteUser) ? (string) ($siteUser['id'] ?? '') : '';
    if ($boundUser !== $currentUserId) {
        $limiter->recordFailure();
        log_security_event('private_file_grant_denied', ['reason' => 'user_mismatch'], null, $logOptions);
        birkly_private_file_send_not_found();
        exit;
    }

    $lang = (string) ($decoded['language'] ?? '');
    if (!birkly_private_file_core_access_allowed(
        (string) $decoded['file_id'],
        (string) $decoded['collection'],
        (string) $decoded['entry_id'],
        (string) $decoded['field'],
        $lang !== '' ? $lang : null,
        $siteUser
    )) {
        $limiter->recordFailure();
        log_security_event('private_file_grant_denied', ['reason' => 'access_denied'], null, $logOptions);
        birkly_private_file_send_not_found();
        exit;
    }

    $blob = birkly_private_file_resolve_blob((string) $decoded['file_id']);
    if ($blob === null) {
        log_security_event('private_file_grant_denied', ['reason' => 'missing_file'], null, $logOptions);
        birkly_private_file_send_not_found();
        exit;
    }

    log_security_event('private_file_grant_served', [
        'collection' => (string) $decoded['collection'],
        'entry_id' => (string) $decoded['entry_id'],
        'field' => (string) $decoded['field'],
    ], null, $logOptions);
    birkly_private_file_stream_response($blob['path'], $blob['mime'], $blob['filename']);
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

$method = strtoupper((string) ($_SERVER['REQUEST_METHOD'] ?? 'GET'));
$confirmDownload = (string) ($_GET['download'] ?? '') === '1';

$resolvedPreview = $confirmDownload
    ? birkly_private_file_share_lookup_token($token)
    : birkly_private_file_share_resolve_token($token);
if (empty($resolvedPreview['ok'])) {
    $limiter->recordFailure();
    log_security_event('private_file_share_denied', [
        'reason' => (string) ($resolvedPreview['reason'] ?? 'bad_token'),
        'share_id' => (string) ($resolvedPreview['share_id'] ?? ''),
        'file_id' => (string) ($resolvedPreview['file_id'] ?? ''),
    ], null, $logOptions);
    birkly_private_file_send_not_found();
    exit;
}

$previewFileId = (string) $resolvedPreview['file_id'];
$previewBlob = birkly_private_file_resolve_blob($previewFileId);
if ($previewBlob === null) {
    log_security_event('private_file_share_denied', [
        'reason' => 'missing_file',
        'share_id' => (string) ($resolvedPreview['share_id'] ?? ''),
        'file_id' => $previewFileId,
    ], null, $logOptions);
    birkly_private_file_send_not_found();
    exit;
}

if ($method === 'HEAD') {
    birkly_private_file_send_download_headers(
        $previewBlob['path'],
        $previewBlob['mime'],
        $previewBlob['filename']
    );
    exit;
}

if (!$confirmDownload) {
    if ($method !== 'GET') {
        birkly_private_file_send_not_found();
        exit;
    }
    birkly_private_file_share_send_landing($previewBlob['filename'], $token);
    exit;
}

$fileSize = filesize($previewBlob['path']);
$fileSizeInt = is_int($fileSize) ? $fileSize : (int) $fileSize;
$parsedRange = $fileSizeInt > 0 ? birkly_private_file_parse_range_header($fileSizeInt) : null;
$shareRecord = is_array($resolvedPreview['record'] ?? null) ? $resolvedPreview['record'] : [];
$rangeContinuation = is_array($parsedRange)
    && $parsedRange['start'] > 0
    && birkly_private_file_share_download_session_allows_range($shareRecord);

if ($rangeContinuation) {
    $resolvedShare = $resolvedPreview;
} else {
    $resolvedShare = birkly_private_file_share_claim_download($token);
}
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