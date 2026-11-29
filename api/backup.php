<?php
error_reporting(E_ALL & ~E_NOTICE & ~E_WARNING);
ini_set('display_errors', 0);
ini_set('log_errors', 1);
ini_set('error_log', __DIR__ . '/../logs/php_errors.log');
header('Content-Type: application/json');
require_once 'auth.php';
requireAuth('admin');
require_once 'validate.php';
require_once __DIR__ . '/../core/csrf.php';
require_once __DIR__ . '/../core/backup.php';
require_once 'log.php';

$action = $_GET['action'] ?? $_POST['action'] ?? '';

function backup_api_json_error(int $status, string $message): void
{
    http_response_code($status);
    header('Content-Type: application/json');
    echo json_encode(['status' => 'error', 'message' => $message]);
    exit;
}

// Create backup zip
if ($action === 'backup') {
    $backupFile = birkly_backup_temp_zip_path();
    $created = birkly_backup_create_zip(dirname(__DIR__), $backupFile);
    if (empty($created['ok'])) {
        backup_api_json_error(500, $created['error'] ?? 'Could not create backup file');
    }

    $zipPath = (string) ($created['path'] ?? $backupFile);
    if (!is_file($zipPath)) {
        @unlink($zipPath);
        backup_api_json_error(500, 'Backup file was not created');
    }
    $size = filesize($zipPath);
    if ($size === false || $size < 1) {
        @unlink($zipPath);
        backup_api_json_error(500, 'Backup file is empty');
    }

    header('Content-Type: application/zip');
    header('Content-Length: ' . $size);
    header('Content-Disposition: attachment; filename="' . basename($zipPath) . '"');
    readfile($zipPath);
    @unlink($zipPath);
    log_security_event('backup_created', ['user' => $_SESSION['user']['email'] ?? 'unknown']);
    exit;
}

// Restore from backup zip
if ($action === 'restore' && $_SERVER['REQUEST_METHOD'] === 'POST') {
    $csrf = $_POST['_csrf'] ?? '';
    if (!validate_csrf_token($csrf)) {
        log_security_event('permission_denied', ['action' => 'backup_restore', 'reason' => 'invalid CSRF']);
        echo json_encode(['status' => 'error', 'message' => 'Invalid CSRF token']);
        exit;
    }
    if (!isset($_FILES['backup'])) {
        echo json_encode(['status' => 'error', 'message' => 'No backup file uploaded']);
        exit;
    }
    $file = $_FILES['backup']['tmp_name'];
    if (!is_uploaded_file($file) || !is_file($file) || filesize($file) < 1) {
        backup_api_json_error(400, 'Invalid or empty backup upload');
    }
    $restored = birkly_backup_restore_zip($file, dirname(__DIR__));
    if (empty($restored['ok'])) {
        backup_api_json_error(400, $restored['error'] ?? 'Invalid backup file');
    }
    log_security_event('backup_restored', ['user' => $_SESSION['user']['email'] ?? 'unknown']);
    echo json_encode(['status' => 'ok', 'message' => 'Backup restored']);
    exit;
}

echo json_encode(['status' => 'error', 'message' => 'Invalid action']);