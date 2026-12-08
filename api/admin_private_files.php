<?php
/**
 * Admin API for the private files library.
 */
declare(strict_types=1);

error_reporting(E_ALL & ~E_NOTICE & ~E_WARNING);
ini_set('display_errors', '0');

require_once __DIR__ . '/../core/csrf.php';
require_once __DIR__ . '/auth.php';
require_once __DIR__ . '/../core/private_file_storage.php';
require_once __DIR__ . '/../core/private_file_upload.php';
require_once __DIR__ . '/../core/private_file_shares.php';
require_once __DIR__ . '/../core/private_file_health.php';
require_once __DIR__ . '/../core/private_file_serve.php';

if (PHP_SAPI === 'cli') {
    return;
}

require_once __DIR__ . '/../core/cors.php';
set_cors_headers('admin');
require_once __DIR__ . '/session.php';
haru_secure_session_start();

$action = (string) ($_GET['action'] ?? $_POST['action'] ?? 'list');

function birkly_admin_private_files_require_read(): void
{
    global $_SESSION;
    if (!isset($_SESSION['user']) || !is_array($_SESSION['user'])) {
        http_response_code(401);
        echo json_encode(['status' => 'error', 'message' => 'Unauthorized']);
        exit;
    }
    $user = $_SESSION['user'];
    if (!checkPermission($user, 'read_private_files') && !checkPermission($user, 'manage_private_files')) {
        http_response_code(403);
        echo json_encode(['status' => 'error', 'message' => 'Forbidden']);
        exit;
    }
}

function birkly_admin_private_files_require_manage(): void
{
    requireAuth('manage_private_files');
}

if ($action === 'download') {
    birkly_admin_private_files_require_read();
    $fileId = (string) ($_GET['id'] ?? '');
    $resolved = birkly_private_file_resolve_blob($fileId);
    if ($resolved === null) {
        birkly_private_file_send_not_found();
        exit;
    }
    birkly_private_file_stream_response($resolved['path'], $resolved['mime'], $resolved['filename']);
    exit;
}

header('Content-Type: application/json');

if ($action === 'http_exposure_check') {
    birkly_admin_private_files_require_read();
    echo json_encode(['status' => 'ok', 'data' => birkly_private_files_http_exposure_check()]);
    exit;
}

$writeActions = ['upload', 'delete', 'create_share', 'revoke_share'];
if (in_array($action, $writeActions, true)) {
    birkly_admin_private_files_require_manage();
    $blocked = birkly_private_files_http_operations_blocked();
    if ($blocked !== null && in_array($action, ['upload', 'create_share'], true)) {
        http_response_code(503);
        echo json_encode(['status' => 'error', 'message' => $blocked]);
        exit;
    }
    if (!validate_csrf_token((string) ($_POST['_csrf'] ?? ''))) {
        http_response_code(403);
        echo json_encode(['status' => 'error', 'message' => 'Invalid CSRF token']);
        exit;
    }
} else {
    birkly_admin_private_files_require_read();
}

$userLabel = (string) ($_SESSION['user']['email'] ?? $_SESSION['user']['name'] ?? $_SESSION['user']['id'] ?? 'Admin');

switch ($action) {
    case 'list':
        $exposure = birkly_private_files_http_exposure_load();
        if (($exposure['status'] ?? '') === 'unknown' && empty($_GET['skip_exposure_probe'])) {
            $exposure = birkly_private_files_http_exposure_check();
        }
        $search = strtolower(trim((string) ($_GET['search'] ?? '')));
        $metadata = birkly_private_file_load_metadata();
        $items = [];
        foreach ($metadata as $record) {
            if (!is_array($record)) {
                continue;
            }
            if ($search !== '') {
                $hay = strtolower((string) ($record['original_name'] ?? '') . ' ' . ($record['note'] ?? ''));
                if (!str_contains($hay, $search)) {
                    continue;
                }
            }
            $fileId = (string) ($record['id'] ?? '');
            if ($fileId === '' || birkly_private_file_resolve_blob($fileId) === null) {
                continue;
            }
            $items[] = birkly_private_file_admin_list_item($record);
        }
        usort($items, static fn ($a, $b) => strcmp((string) ($b['created_at'] ?? ''), (string) ($a['created_at'] ?? '')));
        echo json_encode([
            'status' => 'ok',
            'data' => [
                'files' => $items,
                'http_exposure' => $exposure,
            ],
        ]);
        break;

    case 'upload':
        $note = trim((string) ($_POST['note'] ?? ''));
        if (!isset($_FILES['file'])) {
            echo json_encode(['status' => 'error', 'message' => 'No file uploaded.']);
            break;
        }
        $result = birkly_private_file_store_upload($_FILES['file'], $userLabel, $note);
        if (!$result['ok']) {
            echo json_encode(['status' => 'error', 'message' => $result['message'] ?? 'Upload failed.']);
            break;
        }
        echo json_encode([
            'status' => 'ok',
            'data' => birkly_private_file_admin_list_item($result['data']),
        ]);
        break;

    case 'delete':
        $fileId = (string) ($_POST['id'] ?? '');
        if (!birkly_private_file_delete($fileId)) {
            echo json_encode(['status' => 'error', 'message' => 'Could not delete file.']);
            break;
        }
        echo json_encode(['status' => 'ok']);
        break;

    case 'list_shares':
        $fileId = (string) ($_GET['file_id'] ?? '');
        echo json_encode([
            'status' => 'ok',
            'data' => ['shares' => birkly_private_file_shares_for_file($fileId)],
        ]);
        break;

    case 'create_share':
        $fileId = (string) ($_POST['file_id'] ?? '');
        $preset = (string) ($_POST['expiry_preset'] ?? '7');
        $customDate = trim((string) ($_POST['expiry_date'] ?? ''));
        $maxDownloads = (int) ($_POST['max_downloads'] ?? 0);
        $note = trim((string) ($_POST['note'] ?? ''));

        $expiresAt = 0;
        if ($preset === 'custom' && $customDate !== '') {
            $ts = strtotime($customDate . ' 23:59:59 UTC');
            $expiresAt = $ts !== false ? $ts : 0;
        } elseif ($preset === '1') {
            $expiresAt = time() + 86400;
        } elseif ($preset === '7') {
            $expiresAt = time() + 7 * 86400;
        } elseif ($preset === '30') {
            $expiresAt = time() + 30 * 86400;
        } elseif ($preset === 'never') {
            $expiresAt = 0;
        }

        $created = birkly_private_file_share_create($fileId, $userLabel, $expiresAt, $maxDownloads, $note);
        if (!$created['ok']) {
            echo json_encode(['status' => 'error', 'message' => $created['message'] ?? 'Could not create share link.']);
            break;
        }
        $payload = $created['data'];
        unset($payload['token']);
        echo json_encode(['status' => 'ok', 'data' => $created['data']]);
        break;

    case 'revoke_share':
        $shareId = (string) ($_POST['share_id'] ?? '');
        if (!birkly_private_file_share_revoke($shareId)) {
            echo json_encode(['status' => 'error', 'message' => 'Could not revoke share link.']);
            break;
        }
        echo json_encode(['status' => 'ok']);
        break;

    default:
        http_response_code(400);
        echo json_encode(['status' => 'error', 'message' => 'Invalid action']);
}