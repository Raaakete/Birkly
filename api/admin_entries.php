<?php
// Prevent double execution
if (defined('ADMIN_ENTRIES_PHP_EXECUTED')) {
    // Clear any output and exit immediately
    while (ob_get_level() > 0) {
        ob_end_clean();
    }
    exit;
}
define('ADMIN_ENTRIES_PHP_EXECUTED', true);

$__cmsMcpFunctionsOnly = !empty($GLOBALS['__CMS_MCP_LOAD_FUNCTIONS_ONLY']);

// CRITICAL: Check authentication FIRST before any other logic
require_once __DIR__ . '/auth.php';
require_once __DIR__ . '/../core/cache.php';
require_once __DIR__ . '/../core/csrf.php';
require_once __DIR__ . '/../core/entry_slug.php';
require_once __DIR__ . '/../core/entry_validation.php';
require_once __DIR__ . '/../core/entry_multilang.php';
require_once __DIR__ . '/../core/entry_storage.php';
require_once __DIR__ . '/../core/entry_ownership.php';
require_once __DIR__ . '/../core/entry_save.php';
require_once __DIR__ . '/../core/fieldtype_virtual.php';
require_once __DIR__ . '/validate.php';
require_once __DIR__ . '/log.php';
require_once __DIR__ . '/../core/plugins.php';
if (function_exists('load_plugins')) {
    load_plugins();
}
if (!$__cmsMcpFunctionsOnly) {
    haru_secure_session_start();
    if (!isset($_SESSION['user'])) {
        while (ob_get_level() > 0) { ob_end_clean(); }
        http_response_code(401);
        if (!headers_sent()) {
            header('Content-Type: application/json');
        }
        echo json_encode(['status' => 'error', 'message' => 'Unauthorized']);
        exit;
    }
}

// Only set headers if this file is being called directly (not included)
// When included via admin/index.php, headers are already sent, so skip
if (!headers_sent() && !isset($GLOBALS['__HARU_INTERNAL_CALL'])) {
    header('Content-Type: application/json');
    
    // SECURITY FIX: Replace wildcard CORS with origin whitelist
    require_once __DIR__ . '/../core/cors.php';
    set_cors_headers('admin');
}

if (!$__cmsMcpFunctionsOnly && $_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
    exit(0);
}

if ($__cmsMcpFunctionsOnly) {
    require_once __DIR__ . '/../core/cms_mcp_request.php';
    goto CMS_MCP_ADMIN_ENTRIES_FUNCTIONS;
}

// Start output buffering to avoid stray output breaking JSON
ob_start();

// Suppress deprecation warnings for now (they'll still be logged)
// E_STRICT is deprecated in PHP 8.0+, so don't use it
// Use E_ALL without E_DEPRECATED (E_STRICT is deprecated so we ignore it)
$oldErrorReporting = error_reporting(E_ALL & ~E_DEPRECATED);
$oldDisplayErrors = ini_get('display_errors');
ini_set('display_errors', '0');

// CRITICAL: Check if there's any output before our code
$outputBeforeCode = ob_get_contents();
if (!empty($outputBeforeCode)) {
    ob_end_clean();
    error_reporting($oldErrorReporting);
    ini_set('display_errors', $oldDisplayErrors);
    http_response_code(500);
    if (!headers_sent()) {
        header('Content-Type: application/json');
    }
    echo json_encode([
        'status' => 'error',
        'message' => 'Output detected before code execution',
        'debug' => [
            'output_before_code' => $outputBeforeCode,
            'output_length' => strlen($outputBeforeCode)
        ]
    ]);
    exit;
}

// Get action from REQUEST_URI query string (most reliable for POST requests)
$action = 'save'; // Default

// Parse REQUEST_URI for action parameter
if (isset($_SERVER['REQUEST_URI'])) {
    $requestUri = $_SERVER['REQUEST_URI'];
    $queryStart = strpos($requestUri, '?');
    if ($queryStart !== false) {
        $queryString = substr($requestUri, $queryStart + 1);
        parse_str($queryString, $queryParams);
        if (isset($queryParams['action']) && is_string($queryParams['action']) && $queryParams['action'] !== '') {
            $action = trim(strtolower((string)$queryParams['action']));
        }
    }
}

// Fall back to $_GET or $_POST if still default
if ($action === 'save') {
    if (isset($_GET['action']) && is_string($_GET['action']) && $_GET['action'] !== '') {
        $action = trim(strtolower((string)$_GET['action']));
    } elseif (isset($_POST['action']) && is_string($_POST['action']) && $_POST['action'] !== '') {
        $action = trim(strtolower((string)$_POST['action']));
    }
}

// Debug: Log the parsed action

// Normalize: 'create' and 'update' both map to 'save'
// Only normalize if action is empty, create, or update - don't override valid actions like 'bulk'
if ($action === 'create' || $action === 'update') {
    $action = 'save';
} elseif ($action === '' || $action === null) {
    $action = 'save';
}

// Validate action is in allowed list
$validActions = ['save', 'delete', 'restore', 'duplicate', 'list', 'versions', 'list_versions', 'restore_version', 'review', 'bulk', 'bulk_field_edit', 'find_replace', 'diff'];
if (!in_array($action, $validActions, true)) {
    // This should never happen, but just in case...
    while (ob_get_level() > 0) {
        ob_end_clean();
    }
    error_reporting($oldErrorReporting);
    ini_set('display_errors', $oldDisplayErrors);
    http_response_code(400);
    if (!headers_sent()) {
        header('Content-Type: application/json');
    }
    echo json_encode([
        'status' => 'error',
        'message' => 'Invalid action - failed validation',
        'debug' => [
            'action' => $action,
            'action_type' => gettype($action),
            'valid_actions' => $validActions,
            'request_uri' => $_SERVER['REQUEST_URI'] ?? 'not set',
            'get_action' => $_GET['action'] ?? 'not set',
            'post_action' => $_POST['action'] ?? 'not set',
            'action_in_array' => in_array($action, $validActions, true)
        ]
    ]);
    exit;
}

// SECURITY: enforce permissions per action
// - list/versions/diff: read-only
// - save/restore_version/bulk publish/unpublish: write
// - delete/bulk delete: delete
if (in_array($action, ['save', 'restore', 'duplicate', 'restore_version', 'bulk_field_edit', 'find_replace'], true)) {
    requireAuth('write');
} elseif ($action === 'delete') {
    requireAuth('delete');
} elseif ($action === 'bulk') {
    // bulk permission is determined inside performBulkOperation() (depends on bulk action)
    requireAuth('write');
} elseif (in_array($action, ['list', 'versions', 'list_versions', 'diff'], true)) {
    requireAuth('read');
}

switch ($action) {
    case 'save':
        // Action is 'save', proceed with saving
        try {
            $result = saveEntry();
        } catch (Throwable $e) {
            // Catch any errors in saveEntry
            while (ob_get_level() > 0) {
                ob_end_clean();
            }
            error_reporting($oldErrorReporting);
            ini_set('display_errors', $oldDisplayErrors);
            http_response_code(400);
            if (!headers_sent()) {
                header('Content-Type: application/json');
            }
            echo json_encode([
                'status' => 'error',
                'message' => 'Error in saveEntry: ' . $e->getMessage(),
                'debug' => [
                    'file' => $e->getFile(),
                    'line' => $e->getLine(),
                    'trace' => $e->getTraceAsString()
                ]
            ]);
            exit;
        }
        // Clean output buffer completely - remove any warnings or errors
        while (ob_get_level() > 0) {
            ob_end_clean();
        }
        ob_start();
        
        // Restore error reporting for clean output
        error_reporting($oldErrorReporting);
        ini_set('display_errors', $oldDisplayErrors);
        
        // Set appropriate HTTP status code only if error
        if (isset($result['status']) && $result['status'] === 'error') {
            http_response_code(400);
        } else if (isset($result['error'])) {
            http_response_code(400);
            $result = ['status' => 'error', 'message' => $result['error']];
        } else {
            // Success - ensure 200 status
            http_response_code(200);
        }
        header('Content-Type: application/json');
        echo json_encode($result);
        ob_end_flush();
        exit;
        break;
    case 'delete':
        try {
            $result = deleteEntry();
        } catch (Exception $e) {
            error_log("Error in deleteEntry: " . $e->getMessage());
            error_log("Stack trace: " . $e->getTraceAsString());
            $result = ['status' => 'error', 'message' => 'Failed to delete entry: ' . $e->getMessage()];
        }
        ob_clean();
        error_reporting($oldErrorReporting);
        ini_set('display_errors', $oldDisplayErrors);
        if (!headers_sent()) {
            header('Content-Type: application/json');
        }
        echo json_encode($result);
        ob_end_flush();
        exit;
        break;
    case 'restore':
        $result = restoreEntry();
        while (ob_get_level() > 0) { ob_end_clean(); }
        ob_start();
        error_reporting($oldErrorReporting);
        ini_set('display_errors', $oldDisplayErrors);
        header('Content-Type: application/json');
        echo json_encode($result);
        ob_end_flush();
        exit;
        break;
    case 'duplicate':
        $result = duplicateEntry();
        while (ob_get_level() > 0) { ob_end_clean(); }
        ob_start();
        error_reporting($oldErrorReporting);
        ini_set('display_errors', $oldDisplayErrors);
        header('Content-Type: application/json');
        echo json_encode($result);
        ob_end_flush();
        exit;
        break;
    case 'list':
        $result = listEntries();
        while (ob_get_level() > 0) { ob_end_clean(); }
        ob_start();
        error_reporting($oldErrorReporting);
        ini_set('display_errors', $oldDisplayErrors);
        header('Content-Type: application/json');
        echo json_encode($result);
        ob_end_flush();
        exit;
        break;
    case 'versions':
        $result = getVersionHistory();
        while (ob_get_level() > 0) { ob_end_clean(); }
        ob_start();
        error_reporting($oldErrorReporting);
        ini_set('display_errors', $oldDisplayErrors);
        header('Content-Type: application/json');
        echo json_encode($result);
        ob_end_flush();
        exit;
        break;
    case 'list_versions':
        $result = getVersionHistory();
        while (ob_get_level() > 0) { ob_end_clean(); }
        ob_start();
        error_reporting($oldErrorReporting);
        ini_set('display_errors', $oldDisplayErrors);
        header('Content-Type: application/json');
        echo json_encode($result);
        ob_end_flush();
        exit;
        break;
    case 'restore_version':
        $result = restoreVersion();
        while (ob_get_level() > 0) { ob_end_clean(); }
        ob_start();
        error_reporting($oldErrorReporting);
        ini_set('display_errors', $oldDisplayErrors);
        header('Content-Type: application/json');
        echo json_encode($result);
        ob_end_flush();
        exit;
        break;
    case 'review':
        $result = processReviewAction();
        while (ob_get_level() > 0) { ob_end_clean(); }
        ob_start();
        error_reporting($oldErrorReporting);
        ini_set('display_errors', $oldDisplayErrors);
        header('Content-Type: application/json');
        echo json_encode($result);
        ob_end_flush();
        exit;
        break;
    case 'bulk':
        // Clean output buffers
        while (ob_get_level() > 0) { 
            ob_end_clean(); 
        }
        
        // Call the function
        $result = performBulkOperation();
        
        // Clean output buffers again
        while (ob_get_level() > 0) { 
            ob_end_clean(); 
        }
        
        // Restore error reporting
        error_reporting($oldErrorReporting);
        ini_set('display_errors', $oldDisplayErrors);
        
        // Ensure result is an array
        if (!is_array($result)) {
            $result = ['status' => 'error', 'message' => 'Invalid response from bulk operation'];
        }
        
        // Set HTTP status
        $statusCode = (isset($result['status']) && $result['status'] === 'error') ? 400 : 200;
        http_response_code($statusCode);
        
        // Send headers - must be before any output
        if (!headers_sent()) {
            header('Content-Type: application/json; charset=utf-8');
        }
        
        // Encode and send response
        $json = json_encode($result, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        if ($json === false) {
            $json = json_encode(['status' => 'error', 'message' => 'JSON encoding failed: ' . json_last_error_msg()]);
        }
        
        // Send response
        echo $json;
        
        // Exit immediately - no code after this
        exit(0);
        break;
    case 'find_replace':
        $result = entriesFindReplace();
        while (ob_get_level() > 0) {
            ob_end_clean();
        }
        error_reporting($oldErrorReporting);
        ini_set('display_errors', $oldDisplayErrors);
        header('Content-Type: application/json');
        echo json_encode($result);
        exit;
    case 'bulk_field_edit':
        $result = bulkFieldEdit();
        while (ob_get_level() > 0) { ob_end_clean(); }
        ob_start();
        error_reporting($oldErrorReporting);
        ini_set('display_errors', $oldDisplayErrors);
        header('Content-Type: application/json');
        echo json_encode($result, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        ob_end_flush();
        exit;
        break;
    case 'diff':
        $result = getVersionDiff();
        while (ob_get_level() > 0) { ob_end_clean(); }
        ob_start();
        error_reporting($oldErrorReporting);
        ini_set('display_errors', $oldDisplayErrors);
        header('Content-Type: application/json');
        echo json_encode($result);
        ob_end_flush();
        exit;
        break;
    default:
        // This should never be reached because we validate before the switch
        // But just in case, output debug info
        while (ob_get_level() > 0) { ob_end_clean(); }
        error_reporting($oldErrorReporting);
        ini_set('display_errors', $oldDisplayErrors);
        http_response_code(400);
        if (!headers_sent()) {
            header('Content-Type: application/json');
        }
        echo json_encode([
            'status' => 'error',
            'message' => 'Invalid action (reached default case)',
            'debug' => [
                'switch_action' => $action,
                'switch_action_type' => gettype($action),
                'valid_actions' => $validActions ?? []
            ]
        ]);
        exit;
}

CMS_MCP_ADMIN_ENTRIES_FUNCTIONS:

function saveEntry() {
    $collectionSlug = $_POST['collection'] ?? '';
    $entryId = $_POST['entry_id'] ?? '';

    // SECURITY: saving entries requires write permission
    requireAuth('write');
    
    // Validate collection slug immediately
    if (empty($collectionSlug)) {
        return ['status' => 'error', 'message' => 'Collection slug is required'];
    }
    
    // Handle both direct POST fields and nested entry array
    if (isset($_POST['entry']) && is_array($_POST['entry'])) {
        $entryData = $_POST['entry'];
    } else {
        // Collect all POST fields except system fields
        $entryData = $_POST;
        unset($entryData['collection'], $entryData['entry_id'], $entryData['action'], $entryData['_csrf']);
    }

    require_once __DIR__ . '/../core/entry_multilang_field_mode.php';
    $entryData = birkly_entry_data_normalize_multilang_post_keys($entryData);
    
    // SECURITY FIX: Sanitize collection slug and entry ID to prevent path traversal
    require_once __DIR__ . '/validate.php';
    $collectionSlug = sanitize_identifier($collectionSlug);
    if ($collectionSlug === false) {
        return ['status' => 'error', 'message' => 'Invalid collection identifier'];
    }
    
    if (!empty($entryId)) {
        $entryId = sanitize_identifier($entryId);
        if ($entryId === false) {
            return ['status' => 'error', 'message' => 'Invalid entry identifier'];
        }
    }

    return birkly_entry_save(
        $collectionSlug,
        $entryData,
        is_array($_SESSION['user'] ?? null) ? $_SESSION['user'] : [],
        [
            'entry_id' => (string) $entryId,
            'on_slug_conflict' => 'update',
        ]
    );
}


function deleteEntry() {
    // SECURITY: deleting entries requires delete permission
    requireAuth('delete');

    $input = readJsonRequestBody();
    $collectionSlug = (string) ($input['collection'] ?? $_POST['collection'] ?? '');
    $entryId = (string) ($input['entry_id'] ?? $_POST['entry_id'] ?? '');
    $csrf = (string) ($input['_csrf'] ?? $_POST['_csrf'] ?? '');

    if (!validateStateChangeCsrfToken($csrf, 'trash_entry')) {
        return ['status' => 'error', 'message' => 'Invalid CSRF token'];
    }
    
    if (empty($collectionSlug) || empty($entryId)) {
        return ['status' => 'error', 'message' => 'Collection slug and entry ID are required'];
    }

    $entryData = loadEntryRecord($collectionSlug, $entryId);
    if ($entryData === null) {
        return ['status' => 'error', 'message' => 'Entry not found'];
    }

    try {
        if (function_exists('do_action_strict')) {
            do_action_strict('before_entry_delete', $collectionSlug, $entryId, $entryData);
        }
    } catch (Exception $e) {
        return ['status' => 'error', 'message' => $e->getMessage()];
    }
    
    saveVersionHistory($collectionSlug, $entryId, $entryData);
    $entryData['status'] = 'trashed';
    $entryData['version'] = intval($entryData['version'] ?? 1) + 1;
    $entryData['updated_at'] = date('Y-m-d H:i:s');
    $entryData['deleted_at'] = date('c');
    $currentUserId = (string) ($_SESSION['user']['id'] ?? '');
    if ($currentUserId !== '') {
        $entryData['updated_by'] = $currentUserId;
    }

    if (!persistEntryRecord($collectionSlug, $entryId, $entryData)) {
        return ['status' => 'error', 'message' => 'Failed to move entry to trash'];
    }

    require_once __DIR__ . '/../core/sub_entries.php';
    birkly_sub_entries_delete_all_for_parent($collectionSlug, $entryId);

    log_security_event('trash_entry', ['collection' => $collectionSlug, 'entry_id' => $entryId]);

    return [
        'status' => 'ok',
        'message' => 'Entry moved to trash',
        'data' => [
            'id' => $entryId,
            'status' => 'trashed',
        ],
    ];
}

function restoreEntry() {
    requireAuth('write');

    $input = readJsonRequestBody();
    $collectionSlug = (string) ($input['collection'] ?? $_POST['collection'] ?? '');
    $entryId = (string) ($input['entry_id'] ?? $_POST['entry_id'] ?? '');
    $csrf = (string) ($input['_csrf'] ?? $_POST['_csrf'] ?? '');

    if (!validateStateChangeCsrfToken($csrf, 'restore_entry')) {
        return ['status' => 'error', 'message' => 'Invalid CSRF token'];
    }

    if ($collectionSlug === '' || $entryId === '') {
        return ['status' => 'error', 'message' => 'Collection slug and entry ID are required'];
    }

    $entryData = loadEntryRecord($collectionSlug, $entryId);
    if ($entryData === null) {
        return ['status' => 'error', 'message' => 'Entry not found'];
    }

    saveVersionHistory($collectionSlug, $entryId, $entryData);
    $entryData['status'] = 'unpublished';
    $entryData['version'] = intval($entryData['version'] ?? 1) + 1;
    $entryData['updated_at'] = date('Y-m-d H:i:s');
    unset($entryData['deleted_at']);
    $currentUserId = (string) ($_SESSION['user']['id'] ?? '');
    if ($currentUserId !== '') {
        $entryData['updated_by'] = $currentUserId;
    }

    if (!persistEntryRecord($collectionSlug, $entryId, $entryData)) {
        return ['status' => 'error', 'message' => 'Failed to restore entry'];
    }

    log_security_event('restore_entry', ['collection' => $collectionSlug, 'entry_id' => $entryId]);

    return [
        'status' => 'ok',
        'message' => 'Entry restored successfully',
        'data' => [
            'id' => $entryId,
            'status' => 'unpublished',
        ],
    ];
}

function generateSlug($title) {
    return birkly_generate_slug((string)$title);
}

function readJsonRequestBody(): array {
    if (!function_exists('cms_mcp_read_json_body')) {
        require_once __DIR__ . '/../core/cms_mcp_request.php';
    }
    return cms_mcp_read_json_body();
}

function adminEntriesRequestParam(string $key): string
{
    $fromQuery = $_GET[$key] ?? null;
    if ($fromQuery !== null && $fromQuery !== '') {
        return is_scalar($fromQuery) ? (string) $fromQuery : '';
    }

    $body = readJsonRequestBody();
    if (!array_key_exists($key, $body) || $body[$key] === null || $body[$key] === '') {
        return '';
    }

    return is_scalar($body[$key]) ? (string) $body[$key] : '';
}

function adminEntriesStrictIdentifier(string $value): ?string
{
    require_once __DIR__ . '/../core/request_path_guards.php';
    $strict = birkly_strict_request_identifier($value);
    if ($strict === null) {
        return null;
    }

    $sanitized = sanitize_identifier($value);
    if ($sanitized === false || $sanitized !== $strict) {
        return null;
    }

    return $strict;
}

function adminEntriesParseVersionRef(string $value): ?string
{
    if ($value === 'current') {
        return 'current';
    }

    if (preg_match('/^\d+$/', $value) === 1) {
        return $value;
    }

    return null;
}

/**
 * @return array{status: 'ok', entry_file: string, versions_dir: string}|array{status: 'error', message: string}
 */
function adminEntriesResolveEntryPaths(string $collectionRaw, string $entryIdRaw): array
{
    $collectionSlug = adminEntriesStrictIdentifier($collectionRaw);
    $entryId = adminEntriesStrictIdentifier($entryIdRaw);
    if ($collectionSlug === null || $entryId === null) {
        return ['status' => 'error', 'message' => 'Invalid collection or entry identifier'];
    }

    $paths = getCollectionPaths($collectionSlug);
    if ($paths === null) {
        return ['status' => 'error', 'message' => 'Collection not found'];
    }

    $entryFile = $paths['entries_dir'] . '/' . $entryId . '.json';
    $versionsDir = $paths['entries_dir'] . '/' . $entryId . '/versions';

    $collectionsRoot = realpath(birkly_project_root() . '/content/collections');
    if ($collectionsRoot === false) {
        return ['status' => 'error', 'message' => 'Content storage unavailable'];
    }

    $collectionsNorm = str_replace('\\', '/', $collectionsRoot);
    $entryParent = realpath(dirname($entryFile));
    if ($entryParent === false) {
        $constructedParent = str_replace('\\', '/', dirname($entryFile));
        if (!str_starts_with($constructedParent, $collectionsNorm . '/')) {
            return ['status' => 'error', 'message' => 'Invalid collection or entry identifier'];
        }
    } elseif (!str_starts_with(str_replace('\\', '/', $entryParent), $collectionsNorm . '/')) {
        return ['status' => 'error', 'message' => 'Invalid collection or entry identifier'];
    }

    $entryFileReal = realpath($entryFile);
    if ($entryFileReal !== false) {
        $entryNorm = str_replace('\\', '/', $entryFileReal);
        if (!str_starts_with($entryNorm, $collectionsNorm . '/')) {
            return ['status' => 'error', 'message' => 'Invalid collection or entry identifier'];
        }
    }

    $versionsParent = realpath(dirname($versionsDir));
    if ($versionsParent !== false) {
        $versionsParentNorm = str_replace('\\', '/', $versionsParent);
        if (!str_starts_with($versionsParentNorm, $collectionsNorm . '/')) {
            return ['status' => 'error', 'message' => 'Invalid collection or entry identifier'];
        }
    }

    return [
        'status' => 'ok',
        'entry_file' => $entryFile,
        'versions_dir' => $versionsDir,
    ];
}

function validateStateChangeCsrfToken(string $csrf, string $actionName): bool {
    if (!function_exists('cms_mcp_csrf_valid')) {
        require_once __DIR__ . '/../core/cms_mcp_request.php';
    }
    return cms_mcp_csrf_valid($csrf, $actionName);
}

function getCollectionPaths(string $collectionSlug): ?array {
    $collectionSlug = sanitize_identifier($collectionSlug);
    if ($collectionSlug === false || $collectionSlug === '') {
        return null;
    }

    if (!birkly_entry_collection_exists($collectionSlug)) {
        return null;
    }

    return [
        'slug' => $collectionSlug,
        'collection_dir' => birkly_project_root() . '/content/collections/' . $collectionSlug,
        'entries_dir' => birkly_project_root() . '/content/collections/' . $collectionSlug . '/entries',
        'storage_key' => birkly_entry_collection_storage_key($collectionSlug),
    ];
}

function getEntryFilePath(string $collectionSlug, string $entryId): ?string {
    $paths = getCollectionPaths($collectionSlug);
    if ($paths === null) {
        return null;
    }

    $entryId = sanitize_identifier($entryId);
    if ($entryId === false || $entryId === '') {
        return null;
    }

    return $paths['entries_dir'] . '/' . $entryId . '.json';
}

function loadEntryRecord(string $collectionSlug, string $entryId): ?array {
    $collectionSlug = sanitize_identifier($collectionSlug);
    $entryId = sanitize_identifier($entryId);
    if ($collectionSlug === false || $entryId === false || $collectionSlug === '' || $entryId === '') {
        return null;
    }

    return birkly_entry_read_record($collectionSlug, $entryId);
}

function persistEntryRecord(string $collectionSlug, string $entryId, array $entryData): bool {
    $collectionSlug = sanitize_identifier($collectionSlug);
    $entryId = sanitize_identifier($entryId);
    if ($collectionSlug === false || $entryId === false || $collectionSlug === '' || $entryId === '') {
        return false;
    }

    return birkly_entry_write_record($collectionSlug, $entryId, $entryData);
}

function ensureUniqueEntrySlug(string $collectionSlug, string $baseSlug, ?string $ignoreEntryId = null): string {
    $paths = getCollectionPaths($collectionSlug);
    if ($paths === null) {
        return $baseSlug;
    }

    $baseSlug = birkly_normalize_slug($baseSlug);
    if ($baseSlug === '') {
        $baseSlug = uniqid();
    }

    $candidate = $baseSlug;
    $suffix = 2;
    $existingSlugs = [];
    foreach (birkly_entry_list_records($collectionSlug) as $entry) {
        $entryId = (string) ($entry['id'] ?? '');
        if ($ignoreEntryId !== null && $entryId === $ignoreEntryId) {
            continue;
        }

        $existingSlug = birkly_normalize_slug((string) ($entry['slug'] ?? ''));
        if ($existingSlug !== '') {
            $existingSlugs[$existingSlug] = true;
        }
    }

    while (isset($existingSlugs[$candidate])) {
        $candidate = $baseSlug . '-' . $suffix;
        $suffix++;
    }

    return $candidate;
}

function duplicateEntry(): array {
    requireAuth('write');

    $input = readJsonRequestBody();
    $collectionSlug = (string) ($input['collection'] ?? $_POST['collection'] ?? '');
    $entryId = (string) ($input['entry_id'] ?? $_POST['entry_id'] ?? '');
    $csrf = (string) ($input['_csrf'] ?? $_POST['_csrf'] ?? '');

    if (!validateStateChangeCsrfToken($csrf, 'duplicate_entry')) {
        return ['status' => 'error', 'message' => 'Invalid CSRF token'];
    }

    if ($collectionSlug === '' || $entryId === '') {
        return ['status' => 'error', 'message' => 'Collection slug and entry ID are required'];
    }

    $sourceEntry = loadEntryRecord($collectionSlug, $entryId);
    if ($sourceEntry === null) {
        return ['status' => 'error', 'message' => 'Entry not found'];
    }

    $newEntryId = uniqid();
    $baseTitle = trim((string) ($sourceEntry['title'] ?? $entryId));
    $copyTitle = $baseTitle !== '' ? $baseTitle . ' (copy)' : $newEntryId . ' (copy)';
    $baseSlug = trim((string) ($sourceEntry['slug'] ?? ''));
    if ($baseSlug === '') {
        $baseSlug = birkly_generate_slug($copyTitle);
    }
    $copySlug = ensureUniqueEntrySlug($collectionSlug, $baseSlug . '-copy');

    $duplicatedEntry = $sourceEntry;
    $duplicatedEntry['id'] = $newEntryId;
    $duplicatedEntry['title'] = $copyTitle;
    $duplicatedEntry['slug'] = $copySlug;
    $duplicatedEntry['status'] = 'unpublished';
    $duplicatedEntry['version'] = 1;
    $duplicatedEntry['created_at'] = date('Y-m-d H:i:s');
    $duplicatedEntry['updated_at'] = date('Y-m-d H:i:s');

    foreach (['reviewed_at', 'reviewed_by', 'submitted_at', 'review_notes', 'deleted_at'] as $key) {
        unset($duplicatedEntry[$key]);
    }

    $currentUserId = (string) ($_SESSION['user']['id'] ?? '');
    if ($currentUserId !== '') {
        $duplicatedEntry['created_by'] = $currentUserId;
        $duplicatedEntry['updated_by'] = $currentUserId;
        if (empty($duplicatedEntry['author_id']) && empty($duplicatedEntry['author_user_id'])) {
            $duplicatedEntry['author_id'] = $currentUserId;
        }
    }

    if (!persistEntryRecord($collectionSlug, $newEntryId, $duplicatedEntry)) {
        return ['status' => 'error', 'message' => 'Failed to duplicate entry'];
    }

    log_security_event('duplicate_entry', [
        'collection' => $collectionSlug,
        'entry_id' => $entryId,
        'new_entry_id' => $newEntryId,
    ]);

    return [
        'status' => 'ok',
        'message' => 'Entry duplicated successfully',
        'data' => [
            'id' => $newEntryId,
            'slug' => $copySlug,
            'title' => $copyTitle,
        ],
    ];
}

function listEntries() {
    require_once __DIR__ . '/../core/request_path_guards.php';
    $collectionSlug = trim((string) ($_GET['collection'] ?? ''));
    if ($collectionSlug === '' || birkly_strict_request_identifier($collectionSlug) === null) {
        return ['status' => 'error', 'message' => 'Collection slug is required'];
    }
    $resolved = birkly_resolve_collection_directories($collectionSlug);
    if (!($resolved['ok'] ?? false)) {
        return ['status' => 'error', 'message' => (string) ($resolved['message'] ?? 'Invalid collection slug')];
    }

    $GLOBALS['__HARU_INTERNAL_CALL'] = true;
    require_once __DIR__ . '/admin_templates.php';

    if (!function_exists('getEntriesData')) {
        return ['status' => 'error', 'message' => 'Entries list loader is unavailable'];
    }

    $data = getEntriesData();
    if (isset($data['error'])) {
        return ['status' => 'error', 'message' => (string) $data['error']];
    }

    return [
        'status' => 'ok',
        'data' => [
            'entries' => $data['entries'] ?? [],
            'total' => (int) ($data['entries_total'] ?? 0),
            'page' => (int) ($data['entries_page'] ?? 1),
            'per_page' => (int) ($data['entries_per_page'] ?? 20),
            'total_pages' => (int) ($data['entries_total_pages'] ?? 1),
        ],
    ];
}

/**
 * Perform bulk operation on entries
 */
function performBulkOperation() {
    try {
        // SECURITY: bulk operations are state-changing
        // Permission depends on action:
        // - publish/unpublish: write
        // - delete: delete
        requireAuth('write');

        $input = readJsonRequestBody();
        
        if (!$input) {
            return ['status' => 'error', 'message' => 'Invalid request data'];
        }
        
        $collectionSlug = $input['collection'] ?? '';
        $action = $input['action'] ?? '';
        $entryIds = $input['entry_ids'] ?? $input['ids'] ?? $input['entryIds'] ?? [];
        
    } catch (Exception $e) {
        return ['status' => 'error', 'message' => 'Error reading request: ' . $e->getMessage()];
    }
    
    if (empty($collectionSlug)) {
        return ['status' => 'error', 'message' => 'Collection slug is required'];
    }
    
    if (empty($action)) {
        return ['status' => 'error', 'message' => 'Action is required'];
    }
    
    // Now that we know the bulk action, enforce the correct permission
    if ($action === 'delete') {
        requireAuth('delete');
    } else {
        requireAuth('write');
    }

    if (empty($entryIds) || !is_array($entryIds)) {
        return ['status' => 'error', 'message' => 'Entry IDs are required'];
    }
    
    // Validate CSRF token
    $csrf = $input['_csrf'] ?? '';
    if (!validateStateChangeCsrfToken($csrf, 'bulk_operation')) {
        log_security_event('permission_denied', ['action' => 'bulk_operation', 'reason' => 'invalid CSRF']);
        return ['status' => 'error', 'message' => 'Invalid CSRF token'];
    }
    
    // Validate collection exists
    if (!birkly_entry_collection_exists($collectionSlug)) {
        return ['status' => 'error', 'message' => 'Invalid collection'];
    }
    
    // Initialize cache for invalidation
    $cache = new Cache();
    
    $successCount = 0;
    $errorCount = 0;
    $errors = [];
    
    foreach ($entryIds as $entryId) {
        
        $entryData = loadEntryRecord($collectionSlug, $entryId);
        if ($entryData === null) {
            $errorCount++;
            $errors[] = "Entry $entryId not found";
            continue;
        }
        
        try {
            switch ($action) {
                case 'publish':
                    saveVersionHistory($collectionSlug, $entryId, $entryData);
                    $entryData['status'] = 'published';
                    $entryData['version'] = intval($entryData['version'] ?? 1) + 1;
                    $entryData['updated_at'] = date('Y-m-d H:i:s');
                    break;
                    
                case 'unpublish':
                    saveVersionHistory($collectionSlug, $entryId, $entryData);
                    $entryData['status'] = 'unpublished';
                    $entryData['version'] = intval($entryData['version'] ?? 1) + 1;
                    $entryData['updated_at'] = date('Y-m-d H:i:s');
                    break;
                    
                case 'delete':
                    saveVersionHistory($collectionSlug, $entryId, $entryData);
                    $entryData['status'] = 'trashed';
                    $entryData['version'] = intval($entryData['version'] ?? 1) + 1;
                    $entryData['deleted_at'] = date('c');
                    $entryData['updated_at'] = date('Y-m-d H:i:s');
                    break;
                case 'restore':
                    saveVersionHistory($collectionSlug, $entryId, $entryData);
                    $entryData['status'] = 'unpublished';
                    $entryData['version'] = intval($entryData['version'] ?? 1) + 1;
                    unset($entryData['deleted_at']);
                    $entryData['updated_at'] = date('Y-m-d H:i:s');
                    break;
                    
                default:
                    $errorCount++;
                    $errors[] = "Unknown action: $action";
                    continue 2;
            }
            
            if (persistEntryRecord($collectionSlug, $entryId, $entryData)) {
                $successCount++;
            } else {
                $errorCount++;
                $errors[] = "Failed to save entry $entryId";
            }
        } catch (Exception $e) {
            $errorCount++;
            $errors[] = "Error processing entry $entryId: " . $e->getMessage();
        } catch (Throwable $e) {
            $errorCount++;
            $errors[] = "Fatal error processing entry $entryId: " . $e->getMessage();
        }
    }
    
    // Invalidate cache after bulk operation (non-blocking)
    try {
        $cache->invalidateCollection($collectionSlug);
    } catch (Exception $e) {
        // Don't fail the operation if cache invalidation fails
    } catch (Throwable $e) {
        // Don't fail the operation if cache invalidation fails
    }
    
    // Build and return result
    $result = [
        'status' => ($errorCount > 0 && $successCount === 0) ? 'error' : 'ok',
        'message' => $errorCount > 0 && $successCount === 0 
            ? 'All operations failed' 
            : "Successfully processed $successCount entr" . ($successCount === 1 ? 'y' : 'ies'),
        'count' => $successCount,
        'errors' => $errors,
        'error_count' => $errorCount
    ];
    
    return $result;
}

function entriesFindReplace(): array
{
    requireAuth('write');
    require_once __DIR__ . '/../core/entries_find_replace.php';

    $input = readJsonRequestBody();
    $collectionSlug = trim((string) ($input['collection'] ?? ''));
    $find = (string) ($input['find'] ?? '');
    $replace = (string) ($input['replace'] ?? '');
    $dryRun = !array_key_exists('dry_run', $input) || !empty($input['dry_run']);
    $csrf = (string) ($input['_csrf'] ?? '');

    if (!$dryRun && !validateStateChangeCsrfToken($csrf, 'find_replace')) {
        return ['status' => 'error', 'message' => 'Invalid CSRF token'];
    }

    $entryIds = $input['entry_ids'] ?? null;
    if ($entryIds !== null && !is_array($entryIds)) {
        $entryIds = null;
    }

    $actor = [
        'updated_by' => (string) ($_SESSION['user']['id'] ?? ''),
        'version_author' => (string) ($_SESSION['user']['email'] ?? $_SESSION['user']['name'] ?? ''),
    ];
    $result = birkly_entries_find_replace_collection($collectionSlug, $find, $replace, $dryRun, $entryIds, $actor);
    if (($result['status'] ?? '') === 'ok' && !$dryRun) {
        log_security_event('entries_find_replace', [
            'collection' => $collectionSlug,
            'updated' => $result['updated'] ?? 0,
            'find' => $find,
        ]);
    }

    return $result;
}

function bulkFieldEdit(): array {
    requireAuth('write');

    $input = readJsonRequestBody();
    $collectionSlug = (string) ($input['collection'] ?? '');
    $entryIds = $input['entry_ids'] ?? [];
    $fieldName = trim((string) ($input['field_name'] ?? ''));
    $value = $input['value'] ?? '';
    $csrf = (string) ($input['_csrf'] ?? '');

    if (!validateStateChangeCsrfToken($csrf, 'bulk_field_edit')) {
        return ['status' => 'error', 'message' => 'Invalid CSRF token'];
    }

    if ($collectionSlug === '' || !is_array($entryIds) || $entryIds === [] || $fieldName === '') {
        return ['status' => 'error', 'message' => 'Collection, entry IDs, and field name are required'];
    }

    $paths = getCollectionPaths($collectionSlug);
    if ($paths === null) {
        return ['status' => 'error', 'message' => 'Invalid collection'];
    }

    $schema = birkly_entry_read_schema($collectionSlug);

    $fieldDefinition = null;
    if ($fieldName === 'title') {
        $fieldDefinition = [
            'name' => 'title',
            'type' => 'text',
            'label' => 'Title',
            'required' => false,
            'options' => [],
        ];
    } else {
        foreach (($schema['fields'] ?? []) as $field) {
            if (($field['name'] ?? '') === $fieldName) {
                $fieldDefinition = $field;
                break;
            }
        }
    }

    if ($fieldDefinition === null) {
        return ['status' => 'error', 'message' => 'Unknown field'];
    }

    $processedValue = $value;
    if (is_string($processedValue)) {
        $trimmed = trim($processedValue);
        if (($trimmed !== '') && (($trimmed[0] ?? '') === '[' || ($trimmed[0] ?? '') === '{')) {
            $decoded = json_decode($trimmed, true);
            if (json_last_error() === JSON_ERROR_NONE) {
                $processedValue = $decoded;
            }
        }
    }

    $fieldType = (string) ($fieldDefinition['type'] ?? '');
    if ($fieldType !== '') {
        if (!function_exists('getFieldtypeClass')) {
            $GLOBALS['__HARU_INTERNAL_CALL'] = true;
            require_once __DIR__ . '/admin_fieldtypes.php';
        }
        $className = getFieldtypeClass($fieldType);
        if ($className && class_exists($className)) {
            try {
                $ft = new $className([
                    'name' => $fieldName,
                    'label' => $fieldDefinition['label'] ?? $fieldName,
                    'value' => $processedValue,
                    'required' => $fieldDefinition['required'] ?? false,
                    'options' => $fieldDefinition['options'] ?? [],
                ]);
                if (method_exists($ft, 'processValue') && is_string($processedValue)) {
                    $processedValue = $ft->processValue($processedValue);
                }
            } catch (Throwable $e) {
                error_log('bulkFieldEdit fieldtype processing failed: ' . $e->getMessage());
            }
        }
    }

    $successCount = 0;
    $errors = [];
    $currentUserId = (string) ($_SESSION['user']['id'] ?? '');

    foreach ($entryIds as $rawEntryId) {
        $entryId = sanitize_identifier((string) $rawEntryId);
        if ($entryId === false || $entryId === '') {
            $errors[] = 'Invalid entry identifier';
            continue;
        }

        $entryData = loadEntryRecord($collectionSlug, $entryId);
        if ($entryData === null) {
            $errors[] = "Entry {$entryId} not found";
            continue;
        }

        $beforeEdit = $entryData;
        $entryData[$fieldName] = $processedValue;
        require_once __DIR__ . '/../core/private_file_entry_guard.php';
        birkly_private_file_entry_enforce_write_guard($collectionSlug, $entryId, $entryData);
        if ($entryData == $beforeEdit) {
            continue;
        }

        saveVersionHistory($collectionSlug, $entryId, $beforeEdit);
        $entryData['version'] = intval($beforeEdit['version'] ?? 1) + 1;
        $entryData['updated_at'] = date('Y-m-d H:i:s');
        if ($currentUserId !== '') {
            $entryData['updated_by'] = $currentUserId;
        }

        if (!persistEntryRecord($collectionSlug, $entryId, $entryData)) {
            $errors[] = "Failed to save entry {$entryId}";
            continue;
        }

        $successCount++;
    }

    log_security_event('bulk_field_edit', [
        'collection' => $collectionSlug,
        'field_name' => $fieldName,
        'count' => $successCount,
    ]);

    return [
        'status' => ($successCount > 0 || $errors === []) ? 'ok' : 'error',
        'message' => $successCount > 0
            ? "Updated {$successCount} entr" . ($successCount === 1 ? 'y' : 'ies')
            : 'No entries were updated',
        'count' => $successCount,
        'errors' => $errors,
    ];
}

/**
 * Save version history
 */
function saveVersionHistory($collectionSlug, $entryId, $entryData) {
    $version = (int) ($entryData['version'] ?? 1);

    if (session_status() === PHP_SESSION_NONE) {
        session_start();
    }
    $author = $_SESSION['user']['email'] ?? $_SESSION['user']['name'] ?? 'Unknown';

    $versionData = array_merge($entryData, [
        'author' => $author,
        'created_at' => date('Y-m-d H:i:s'),
    ]);

    birkly_entry_write_version($collectionSlug, $entryId, $version, $versionData);
}

/**
 * Get version history
 */
function getVersionHistory() {
    $collectionSlug = adminEntriesRequestParam('collection');
    $entryId = adminEntriesRequestParam('entry_id');
    
    if (empty($collectionSlug) || empty($entryId)) {
        return ['status' => 'error', 'message' => 'Collection slug and entry ID are required'];
    }

    $resolved = adminEntriesResolveEntryPaths($collectionSlug, $entryId);
    if ($resolved['status'] !== 'ok') {
        return ['status' => 'error', 'message' => $resolved['message']];
    }

    $entryFile = $resolved['entry_file'];
    $versionsDir = $resolved['versions_dir'];
    $versions = [];
    
    if (file_exists($entryFile)) {
        $currentEntry = json_decode(file_get_contents($entryFile), true);
        if ($currentEntry) {
            $currentEntry['version'] = $currentEntry['version'] ?? 1;
            $currentEntry['author'] = 'Current';
            $currentEntry['created_at'] = $currentEntry['updated_at'] ?? $currentEntry['created_at'] ?? date('Y-m-d H:i:s');
            $versions[] = $currentEntry;
        }
    }
    
    // Get historical versions
    if (is_dir($versionsDir)) {
        $versionFiles = glob("$versionsDir/v*.json");
        usort($versionFiles, function($a, $b) {
            return filemtime($b) - filemtime($a); // Newest first
        });
        
        foreach ($versionFiles as $versionFile) {
            $versionData = json_decode(file_get_contents($versionFile), true);
            if ($versionData) {
                // Extract version number from filename
                preg_match('/v(\d+)\.json$/', basename($versionFile), $matches);
                if ($matches) {
                    $versionData['version'] = intval($matches[1]);
                }
                $versions[] = $versionData;
            }
        }
    }
    
    // Sort by version number descending
    usort($versions, function($a, $b) {
        return ($b['version'] ?? 0) - ($a['version'] ?? 0);
    });
    
    return ['status' => 'ok', 'versions' => $versions];
}

/**
 * Get diff between two versions
 */
function getVersionDiff() {
    $collectionSlug = adminEntriesRequestParam('collection');
    $entryId = adminEntriesRequestParam('entry_id');
    $version1 = adminEntriesRequestParam('version1');
    $version2 = adminEntriesRequestParam('version2');
    
    if (empty($collectionSlug) || empty($entryId)) {
        return ['status' => 'error', 'message' => 'Collection slug and entry ID are required'];
    }
    
    if (empty($version1) || empty($version2)) {
        return ['status' => 'error', 'message' => 'Both versions are required'];
    }

    $version1Ref = adminEntriesParseVersionRef($version1);
    $version2Ref = adminEntriesParseVersionRef($version2);
    if ($version1Ref === null || $version2Ref === null) {
        return ['status' => 'error', 'message' => 'Invalid version reference'];
    }

    $resolved = adminEntriesResolveEntryPaths($collectionSlug, $entryId);
    if ($resolved['status'] !== 'ok') {
        return ['status' => 'error', 'message' => $resolved['message']];
    }

    $entryFile = $resolved['entry_file'];
    $versionsDir = $resolved['versions_dir'];
    
    // Load version 1
    $version1Data = null;
    if ($version1Ref === 'current') {
        if (file_exists($entryFile)) {
            $version1Data = json_decode(file_get_contents($entryFile), true);
        }
    } else {
        $version1File = "$versionsDir/v{$version1Ref}.json";
        if (file_exists($version1File)) {
            $version1Data = json_decode(file_get_contents($version1File), true);
        }
    }
    
    // Load version 2
    $version2Data = null;
    if ($version2Ref === 'current') {
        if (file_exists($entryFile)) {
            $version2Data = json_decode(file_get_contents($entryFile), true);
        }
    } else {
        $version2File = "$versionsDir/v{$version2Ref}.json";
        if (file_exists($version2File)) {
            $version2Data = json_decode(file_get_contents($version2File), true);
        }
    }
    
    if (!$version1Data || !$version2Data) {
        return ['status' => 'error', 'message' => 'One or both versions not found'];
    }
    
    // Calculate diff
    $diff = calculateDiff($version1Data, $version2Data);
    
    return [
        'status' => 'ok',
        'version1' => $version1Data,
        'version2' => $version2Data,
        'diff' => $diff
    ];
}

/**
 * Calculate diff between two data structures
 */
function calculateDiff($old, $new, $path = '') {
    $diff = [];
    
    // Get all keys from both versions
    $allKeys = array_unique(array_merge(array_keys($old), array_keys($new)));
    
    // Skip internal fields
    $skipFields = ['author', 'created_at', 'updated_at', 'version'];
    
    foreach ($allKeys as $key) {
        if (in_array($key, $skipFields)) {
            continue;
        }
        
        $currentPath = $path ? "$path.$key" : $key;
        $oldValue = $old[$key] ?? null;
        $newValue = $new[$key] ?? null;
        
        // Check if values are different
        if ($oldValue !== $newValue) {
            if (!isset($old[$key])) {
                // Added
                $diff[] = [
                    'path' => $currentPath,
                    'type' => 'added',
                    'old' => null,
                    'new' => formatValue($newValue)
                ];
            } elseif (!isset($new[$key])) {
                // Removed
                $diff[] = [
                    'path' => $currentPath,
                    'type' => 'removed',
                    'old' => formatValue($oldValue),
                    'new' => null
                ];
            } elseif (is_array($oldValue) && is_array($newValue)) {
                // Recursively diff arrays
                $nestedDiff = calculateDiff($oldValue, $newValue, $currentPath);
                $diff = array_merge($diff, $nestedDiff);
            } else {
                // Modified
                $diff[] = [
                    'path' => $currentPath,
                    'type' => 'modified',
                    'old' => formatValue($oldValue),
                    'new' => formatValue($newValue)
                ];
            }
        }
    }
    
    return $diff;
}

/**
 * Format value for display
 */
function formatValue($value) {
    if (is_array($value)) {
        return json_encode($value, JSON_PRETTY_PRINT);
    } elseif (is_bool($value)) {
        return $value ? 'true' : 'false';
    } elseif (is_null($value)) {
        return 'null';
    } else {
        return (string)$value;
    }
}

/**
 * Restore version
 */
function restoreVersion() {
    // SECURITY: restoring a version changes content
    requireAuth('write');

    $input = readJsonRequestBody();
    
    $collectionSlug = $input['collection'] ?? '';
    $entryId = $input['entry_id'] ?? '';
    $versionToRestore = $input['version'] ?? '';
    $csrf = (string) ($input['_csrf'] ?? '');

    if (!validateStateChangeCsrfToken($csrf, 'restore_entry_version')) {
        return ['status' => 'error', 'message' => 'Invalid CSRF token'];
    }
    
    if (empty($collectionSlug) || empty($entryId) || empty($versionToRestore)) {
        return ['status' => 'error', 'message' => 'Missing required parameters'];
    }

    $versionToRestore = (string) $versionToRestore;
    if (adminEntriesParseVersionRef($versionToRestore) === null) {
        return ['status' => 'error', 'message' => 'Invalid version reference'];
    }

    $resolved = adminEntriesResolveEntryPaths($collectionSlug, $entryId);
    if ($resolved['status'] !== 'ok') {
        return ['status' => 'error', 'message' => $resolved['message']];
    }

    $entryFile = $resolved['entry_file'];
    $versionFile = $resolved['versions_dir'] . '/v' . $versionToRestore . '.json';
    
    // Load current entry to save as new version
    $currentEntryVersion = 1;
    if (file_exists($entryFile)) {
        $currentEntry = json_decode(file_get_contents($entryFile), true);
        if ($currentEntry) {
            saveVersionHistory($collectionSlug, $entryId, $currentEntry);
            $currentEntryVersion = intval($currentEntry['version'] ?? 1) + 1;
        }
    }
    
    // Load version to restore
    if (!file_exists($versionFile)) {
        return ['status' => 'error', 'message' => 'Version not found'];
    }
    
    $versionData = json_decode(file_get_contents($versionFile), true);
    if (!$versionData) {
        return ['status' => 'error', 'message' => 'Failed to load version data'];
    }
    
    // Update version number and timestamps
    $versionData['version'] = $currentEntryVersion;
    $versionData['updated_at'] = date('Y-m-d H:i:s');
    $currentUserId = (string) ($_SESSION['user']['id'] ?? '');
    if ($currentUserId !== '') {
        $versionData['updated_by'] = $currentUserId;
    }
    unset($versionData['author']); // Remove author from main entry
    
    // Restore entry
    if (persistEntryRecord($collectionSlug, $entryId, $versionData)) {
        log_security_event('restore_entry_version', [
            'collection' => $collectionSlug,
            'entry_id' => $entryId,
            'version' => $versionToRestore,
        ]);
        return ['status' => 'ok', 'message' => 'Version restored successfully'];
    } else {
        return ['status' => 'error', 'message' => 'Failed to restore version'];
    }
}

/**
 * Process review action (approve/reject/request changes)
 */
function processReviewAction() {
    require_once __DIR__ . '/auth.php';
    require_once __DIR__ . '/log.php';
    
    // Check authentication
    if (!isset($_SESSION['user'])) {
        return ['status' => 'error', 'message' => 'Authentication required'];
    }
    
    // Check permissions (admin or editor can review)
    $userRole = $_SESSION['user']['role'] ?? 'viewer';
    if (!in_array($userRole, ['admin', 'editor'])) {
        return ['status' => 'error', 'message' => 'Insufficient permissions'];
    }
    
    $input = readJsonRequestBody();
    
    $collectionSlug = $input['collection'] ?? '';
    $entryId = $input['entry_id'] ?? '';
    $action = $input['action'] ?? ''; // 'approved', 'rejected', or 'draft' (for request changes)
    $reviewer = $input['reviewer'] ?? '';
    $notes = $input['notes'] ?? '';
    
    if (empty($collectionSlug) || empty($entryId) || empty($action)) {
        return ['status' => 'error', 'message' => 'Missing required parameters'];
    }

    $resolved = adminEntriesResolveEntryPaths($collectionSlug, $entryId);
    if ($resolved['status'] !== 'ok') {
        return ['status' => 'error', 'message' => $resolved['message']];
    }

    $entryFile = $resolved['entry_file'];
    
    if (!file_exists($entryFile)) {
        return ['status' => 'error', 'message' => 'Entry not found'];
    }
    
    $entry = json_decode(file_get_contents($entryFile), true);
    if (!$entry) {
        return ['status' => 'error', 'message' => 'Failed to load entry'];
    }
    
    // Get current user info
    $currentUser = $_SESSION['user'];
    $reviewedBy = $currentUser['email'] ?? $currentUser['name'] ?? 'Unknown';
    
    // Update entry with review information
    $entry['status'] = $action;
    $entry['reviewed_by'] = $reviewedBy;
    $entry['reviewed_at'] = date('Y-m-d H:i:s');
    $entry['updated_at'] = date('Y-m-d H:i:s');
    
    if ($reviewer) {
        $entry['reviewer'] = $reviewer;
    }
    
    if ($notes) {
        $entry['review_notes'] = $notes;
    }
    
    // If approved, optionally auto-publish (you can configure this behavior)
    if ($action === 'approved' && isset($entry['auto_publish_on_approval']) && $entry['auto_publish_on_approval']) {
        $entry['status'] = 'published';
    }
    
    // Save entry
    if (file_put_contents($entryFile, json_encode($entry, JSON_PRETTY_PRINT))) {
        // Log review action
        log_security_event('review_action', [
            'collection' => $collectionSlug,
            'entry_id' => $entryId,
            'action' => $action,
            'reviewer' => $reviewedBy,
            'notes' => $notes
        ]);
        
        return ['status' => 'ok', 'message' => 'Review action processed successfully'];
    } else {
        return ['status' => 'error', 'message' => 'Failed to save entry'];
    }
}
?> 