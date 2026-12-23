<?php
/**
 * AI Connections API
 * Manage AI provider connections (OpenAI, Anthropic, etc.)
 */

error_reporting(E_ALL & ~E_NOTICE & ~E_WARNING);
ini_set('display_errors', 0);
ini_set('log_errors', 1);
ini_set('error_log', __DIR__ . '/../logs/php_errors.log');

require_once 'session.php';
haru_secure_session_start();

if (!headers_sent() && !isset($GLOBALS['__HARU_INTERNAL_CALL'])) {
    header('Content-Type: application/json');
}

require_once 'storage.php';
require_once 'auth.php';
require_once 'validate.php';
require_once __DIR__ . '/../core/csrf.php';
require_once 'ai_helpers.php';
require_once __DIR__ . '/../core/ai_tool_registry.php';
require_once __DIR__ . '/../core/ai_permissions.php';

ensureEncryptionKeyBootstrapped();

// Include log.php but prevent it from executing its API endpoints
$GLOBALS['__HARU_INTERNAL_CALL'] = true;
require_once 'log.php';
unset($GLOBALS['__HARU_INTERNAL_CALL']);

// Start output buffering to catch any stray output
ob_start();

$storage = new Storage('../users');
$input = sanitize_input(json_decode(file_get_contents('php://input'), true));
$action = $input['action'] ?? $_GET['action'] ?? '';

// All actions require authentication (but not a specific permission)
requireAuth();

// Roles the current user may assign to a new or updated connection
if ($action === 'assignable_roles') {
    while (ob_get_level() > 0) {
        ob_end_clean();
    }
    if (!headers_sent()) {
        header('Content-Type: application/json');
    }
    $roles = birkly_ai_assignable_connection_roles_for_user($_SESSION['user'] ?? []);
    echo json_encode(['status' => 'ok', 'roles' => $roles]);
    exit;
}

// List AI connections
if ($action === 'list') {
    // Clear any output buffers to prevent corruption
    while (ob_get_level() > 0) {
        ob_end_clean();
    }
    
    $aiConnections = birkly_list_accessible_ai_connections_for_session_user($_SESSION['user'] ?? []);
    
    // Ensure clean JSON output - clear any buffers first
    while (ob_get_level() > 0) {
        ob_end_clean();
    }
    
    if (!headers_sent()) {
        header('Content-Type: application/json');
    }
    
    $response = [
        'status' => 'ok',
        'data' => ['connections' => $aiConnections]
    ];
    
    echo json_encode($response);
    exit;
}

// Create AI connection
if ($action === 'create') {
    // Clear any output buffers to prevent corruption
    while (ob_get_level() > 0) {
        ob_end_clean();
    }
    
    $csrf = $input['_csrf'] ?? '';
    if (!validate_csrf_token($csrf)) {
        if (!headers_sent()) {
            header('Content-Type: application/json');
        }
        echo json_encode(['status' => 'error', 'message' => 'Invalid CSRF token']);
        exit;
    }
    
    $provider = $input['provider'] ?? '';
    $apiKey = $input['api_key'] ?? '';
    $role = $input['role'] ?? 'author';
    $name = $input['name'] ?? '';
    $model = $input['model'] ?? '';
    $apiUrl = $input['api_url'] ?? '';
    $shared = isset($input['shared']) && $input['shared'] === true;
    $sharedType = $input['shared_type'] ?? 'none'; // 'none', 'all', 'specific'
    $allowedUsers = $input['allowed_users'] ?? []; // Array of user IDs
    $requireApproval = isset($input['require_approval']) ? (bool)$input['require_approval'] : true;
    
    if (empty($provider)) {
        if (!headers_sent()) {
            header('Content-Type: application/json');
        }
        echo json_encode(['status' => 'error', 'message' => 'Provider is required']);
        exit;
    }
    
    $providers = getSupportedAiProviders();
    if (!isset($providers[$provider])) {
        if (!headers_sent()) {
            header('Content-Type: application/json');
        }
        echo json_encode(['status' => 'error', 'message' => 'Unsupported provider']);
        exit;
    }
    
    // For custom providers, API URL is required
    if ($provider === 'custom' && empty($apiUrl)) {
        if (!headers_sent()) {
            header('Content-Type: application/json');
        }
        echo json_encode(['status' => 'error', 'message' => 'API URL is required for custom providers']);
        exit;
    }
    
    // API key not required for Ollama
    if ($provider !== 'ollama' && empty($apiKey)) {
        if (!headers_sent()) {
            header('Content-Type: application/json');
        }
        echo json_encode(['status' => 'error', 'message' => 'API key is required']);
        exit;
    }

    $sessionUser = $_SESSION['user'] ?? [];
    if (!birkly_ai_user_can_assign_connection_role($sessionUser, (string) $role)) {
        if (!headers_sent()) {
            header('Content-Type: application/json');
        }
        echo json_encode(['status' => 'error', 'message' => 'You cannot assign this role to a connection']);
        exit;
    }

    if ($provider !== 'ollama' && !empty($apiKey)) {
        $validation = validateProviderConnection($provider, $apiKey, $apiUrl, $model);
        if (!$validation['valid']) {
            if (!headers_sent()) {
                header('Content-Type: application/json');
            }
            echo json_encode([
                'status' => 'error',
                'message' => 'API key validation failed: ' . $validation['message'],
                'data' => ['provider_error' => $validation['provider_error'] ?? $validation['message']],
            ]);
            exit;
        }
    }
    
    // Generate unique ID for AI user
    $aiId = 'ai_' . bin2hex(random_bytes(8));
    $email = $provider . '@ai.birkly';
    
    // Check if connection already exists
    $existingUsers = $storage->list('');
    foreach ($existingUsers as $userFile) {
        $user = $storage->read($userFile);
        if ($user && isset($user['type']) && $user['type'] === 'ai' && 
            isset($user['provider']) && $user['provider'] === $provider &&
            isset($user['created_by']) && $user['created_by'] === $_SESSION['user']['id']) {
            if (!headers_sent()) {
                header('Content-Type: application/json');
            }
            echo json_encode(['status' => 'error', 'message' => 'Connection for this provider already exists']);
            exit;
        }
    }
    
    // Create AI user (outbound BYOAI — MCP keys are managed separately)
    $aiUser = [
        'id' => $aiId,
        'email' => $email,
        'type' => 'ai',
        'name' => $name ?: $providers[$provider]['name'],
        'role' => $role,
        'provider' => $provider,
        'api_key_encrypted' => encryptApiKey($apiKey),
        'api_url' => $apiUrl ?: ($providers[$provider]['api_url'] ?? ''),
        'model' => $model ?: birkly_ai_default_model($provider),
        'shared' => $sharedType !== 'none',
        'shared_type' => $sharedType,
        'allowed_users' => $sharedType === 'specific' ? $allowedUsers : [],
        'require_approval' => $requireApproval,
        'created_at' => date('c'),
        'created_by' => $_SESSION['user']['id'],
        'status' => 'active'
    ];
    
    // Clear output buffers before writing
    while (ob_get_level() > 0) {
        ob_end_clean();
    }
    
    $result = $storage->write($aiId . '.json', $aiUser);
    
    log_security_event('ai_connection_created', [
        'provider' => $provider,
        'ai_user_id' => $aiId,
        'created_by' => $_SESSION['user']['id']
    ]);
    
    // Prepare response data (don't send sensitive info)
    $responseData = $aiUser;
    unset($responseData['api_key_encrypted']);
    
    // Ensure clean JSON output - clear any buffers first
    while (ob_get_level() > 0) {
        ob_end_clean();
    }
    
    if (!headers_sent()) {
        header('Content-Type: application/json');
    }
    
    $response = [
        'status' => $result ? 'ok' : 'error',
        'message' => $result ? 'AI connection created' : 'Failed to create connection',
        'data' => ['connection' => $responseData]
    ];
    
    echo json_encode($response);
    exit;
}

// Update AI connection
if ($action === 'update') {
    $csrf = $input['_csrf'] ?? '';
    if (!validate_csrf_token($csrf)) {
        echo json_encode(['status' => 'error', 'message' => 'Invalid CSRF token']);
        exit;
    }
    
    $aiId = $input['id'] ?? '';
    $updates = $input['updates'] ?? [];
    
    error_log("AI Connection Update: ID=$aiId, Updates=" . json_encode($updates));
    
    if (empty($aiId)) {
        echo json_encode(['status' => 'error', 'message' => 'AI connection ID required']);
        exit;
    }
    
    $aiUser = $storage->read($aiId . '.json');
    if (!$aiUser || !isset($aiUser['type']) || $aiUser['type'] !== 'ai') {
        echo json_encode(['status' => 'error', 'message' => 'AI connection not found']);
        exit;
    }

    $currentUserId = $_SESSION['user']['id'] ?? '';
    if (!birkly_ai_user_can_manage_connection($aiUser, $currentUserId, $_SESSION['user'] ?? [])) {
        echo json_encode(['status' => 'error', 'message' => 'You do not have permission to update this connection']);
        exit;
    }
    
    error_log("AI Connection Update: Before update, require_approval=" . var_export($aiUser['require_approval'] ?? 'not set', true));
    
    // Update allowed fields
    $allowedFields = ['name', 'role', 'model', 'status', 'shared', 'shared_type', 'allowed_users', 'require_approval', 'api_url'];
    foreach ($allowedFields as $field) {
        if (array_key_exists($field, $updates)) {
            // Ensure require_approval is stored as boolean
            if ($field === 'require_approval') {
                // Handle various input types: boolean, string 'true'/'false', '1'/'0', etc.
                $value = $updates[$field];
                error_log("AI Connection Update: require_approval raw value: " . var_export($value, true) . " (type: " . gettype($value) . ")");
                
                if (is_bool($value)) {
                    $aiUser[$field] = $value;
                } elseif (is_string($value)) {
                    // Empty string should be treated as false
                    if ($value === '') {
                        $aiUser[$field] = false;
                    } else {
                        $aiUser[$field] = ($value === '1' || $value === 'true' || $value === 'yes' || $value === 'on');
                    }
                } elseif (is_null($value)) {
                    $aiUser[$field] = false;
                } else {
                    $aiUser[$field] = (bool)$value;
                }
                error_log("AI Connection Update: Setting require_approval to " . var_export($aiUser[$field], true) . " (from " . var_export($value, true) . ")");
            } elseif ($field === 'role') {
                $newRole = (string) $updates[$field];
                if (!birkly_ai_user_can_assign_connection_role($_SESSION['user'] ?? [], $newRole)) {
                    echo json_encode(['status' => 'error', 'message' => 'You cannot assign this role to a connection']);
                    exit;
                }
                $aiUser[$field] = $newRole;
                error_log("AI Connection Update: Setting $field to " . var_export($newRole, true));
            } else {
                $aiUser[$field] = $updates[$field];
                error_log("AI Connection Update: Setting $field to " . var_export($updates[$field], true));
            }
        } else {
            error_log("AI Connection Update: Field $field not in updates array");
        }
    }
    
    // Always ensure require_approval is set (default to true if not provided)
    if (!array_key_exists('require_approval', $updates)) {
        // If not in updates, keep existing value or default to true
        if (!isset($aiUser['require_approval'])) {
            $aiUser['require_approval'] = true;
            error_log("AI Connection Update: require_approval not in updates, defaulting to true");
        } else {
            error_log("AI Connection Update: require_approval not in updates, keeping existing value: " . var_export($aiUser['require_approval'], true));
        }
    }
    
    // Update shared flag based on shared_type
    if (isset($updates['shared_type'])) {
        $aiUser['shared'] = $updates['shared_type'] !== 'none';
    }
    
    // Update API key if provided
    if (!empty($updates['api_key'])) {
        $aiUser['api_key_encrypted'] = encryptApiKey($updates['api_key']);
    }
    
    $aiUser['updated_at'] = date('c');
    $aiUser['updated_by'] = $_SESSION['user']['id'];
    
    error_log("AI Connection Update: After update, require_approval=" . var_export($aiUser['require_approval'] ?? 'not set', true));
    
    $result = $storage->write($aiId . '.json', $aiUser);
    
    error_log("AI Connection Update: Write result=" . ($result ? 'success' : 'failed'));
    
    log_security_event('ai_connection_updated', [
        'ai_user_id' => $aiId,
        'updated_by' => $_SESSION['user']['id']
    ]);
    
    unset($aiUser['api_key_encrypted']);
    echo json_encode([
        'status' => $result ? 'ok' : 'error',
        'message' => $result ? 'AI connection updated' : 'Failed to update connection',
        'data' => ['connection' => $aiUser]
    ]);
    exit;
}

// Delete AI connection
if ($action === 'delete') {
    // Clear output buffers
    while (ob_get_level() > 0) {
        ob_end_clean();
    }
    
    $csrf = $input['_csrf'] ?? '';
    if (!validate_csrf_token($csrf)) {
        if (!headers_sent()) {
            header('Content-Type: application/json');
        }
        echo json_encode(['status' => 'error', 'message' => 'Invalid CSRF token']);
        exit;
    }
    
    $aiId = $input['id'] ?? '';
    if (empty($aiId)) {
        if (!headers_sent()) {
            header('Content-Type: application/json');
        }
        echo json_encode(['status' => 'error', 'message' => 'AI connection ID required']);
        exit;
    }
    
    $aiUser = $storage->read($aiId . '.json');
    if (!$aiUser || !isset($aiUser['type']) || $aiUser['type'] !== 'ai') {
        if (!headers_sent()) {
            header('Content-Type: application/json');
        }
        echo json_encode(['status' => 'error', 'message' => 'AI connection not found']);
        exit;
    }

    $currentUserId = $_SESSION['user']['id'] ?? '';
    if (!birkly_ai_user_can_manage_connection($aiUser, $currentUserId, $_SESSION['user'] ?? [])) {
        if (!headers_sent()) {
            header('Content-Type: application/json');
        }
        echo json_encode(['status' => 'error', 'message' => 'You do not have permission to delete this connection']);
        exit;
    }
    
    $result = $storage->delete($aiId . '.json');
    
    log_security_event('ai_connection_deleted', [
        'ai_user_id' => $aiId,
        'deleted_by' => $_SESSION['user']['id']
    ]);
    
    if (!headers_sent()) {
        header('Content-Type: application/json');
    }
    echo json_encode([
        'status' => $result ? 'ok' : 'error',
        'message' => $result ? 'AI connection deleted' : 'Failed to delete connection'
    ]);
    exit;
}

// Get AI connection details
if ($action === 'get') {
    // Clear output buffers
    while (ob_get_level() > 0) {
        ob_end_clean();
    }
    
    $aiId = $_GET['id'] ?? '';
    if (empty($aiId)) {
        if (!headers_sent()) {
            header('Content-Type: application/json');
        }
        echo json_encode(['status' => 'error', 'message' => 'AI connection ID required']);
        exit;
    }
    
    $aiUser = $storage->read($aiId . '.json');
    if (!$aiUser || !isset($aiUser['type']) || $aiUser['type'] !== 'ai') {
        if (!headers_sent()) {
            header('Content-Type: application/json');
        }
        echo json_encode(['status' => 'error', 'message' => 'AI connection not found']);
        exit;
    }

    $currentUserId = $_SESSION['user']['id'] ?? '';
    if (!birkly_ai_user_can_access_connection($aiUser, $currentUserId)) {
        if (!headers_sent()) {
            header('Content-Type: application/json');
        }
        echo json_encode(['status' => 'error', 'message' => 'You do not have access to this connection']);
        exit;
    }
    
    unset($aiUser['api_key_encrypted']);
    // MCP keys are one-time reveal only (create/rotate). Never return plain or hash on read.
    require_once __DIR__ . '/../core/mcp_endpoints.php';
    if (birkly_mcp_migrate_ai_user_key_hashes($aiUser)) {
        $storage->write($aiId . '.json', $aiUser);
    }
    $aiUser = birkly_mcp_scrub_ai_user_keys($aiUser);
    $aiUser['capabilities'] = birkly_ai_connection_capabilities($aiUser);
    if (!headers_sent()) {
        header('Content-Type: application/json');
    }
    echo json_encode([
        'status' => 'ok',
        'data' => ['connection' => $aiUser]
    ]);
    exit;
}

// Test API key without creating a connection (BYOAI wizard)
if ($action === 'test') {
    while (ob_get_level() > 0) {
        ob_end_clean();
    }

    $csrf = $input['_csrf'] ?? '';
    if (!validate_csrf_token($csrf)) {
        echo json_encode(['status' => 'error', 'message' => 'Invalid CSRF token']);
        exit;
    }

    $provider = $input['provider'] ?? '';
    $apiKey = $input['api_key'] ?? '';
    $apiUrl = $input['api_url'] ?? '';
    $model = $input['model'] ?? '';

    if (empty($provider)) {
        echo json_encode(['status' => 'error', 'message' => 'Provider is required']);
        exit;
    }

    $providers = getSupportedAiProviders();
    if (!isset($providers[$provider])) {
        echo json_encode(['status' => 'error', 'message' => 'Unsupported provider']);
        exit;
    }

    if ($provider === 'ollama') {
        $validation = validateProviderConnection('ollama', '', $apiUrl);
        echo json_encode([
            'status' => $validation['valid'] ? 'ok' : 'error',
            'message' => $validation['message'],
            'data' => $validation,
        ]);
        exit;
    }

    if (empty($apiKey)) {
        echo json_encode(['status' => 'error', 'message' => 'API key is required']);
        exit;
    }

    $validation = validateProviderConnection($provider, $apiKey, $apiUrl, $model);
    echo json_encode([
        'status' => $validation['valid'] ? 'ok' : 'error',
        'message' => $validation['message'],
        'data' => $validation,
    ]);
    exit;
}

// List models from provider API (on demand)
if ($action === 'list_models') {
    while (ob_get_level() > 0) {
        ob_end_clean();
    }

    $connectionId = $input['id'] ?? $input['connection_id'] ?? '';
    $provider = $input['provider'] ?? $_GET['provider'] ?? '';
    $apiKey = $input['api_key'] ?? '';
    $apiUrl = $input['api_url'] ?? $_GET['api_url'] ?? '';

    if ($connectionId !== '') {
        $aiUser = $storage->read($connectionId . '.json');
        if (!$aiUser || ($aiUser['type'] ?? '') !== 'ai') {
            echo json_encode(['status' => 'error', 'message' => 'AI connection not found']);
            exit;
        }
        $currentUserId = $_SESSION['user']['id'] ?? '';
        if (!birkly_ai_user_can_access_connection($aiUser, $currentUserId)) {
            echo json_encode(['status' => 'error', 'message' => 'You do not have access to this connection']);
            exit;
        }
        $provider = (string) ($aiUser['provider'] ?? '');
        $apiUrl = (string) ($aiUser['api_url'] ?? '');
        if (!empty($aiUser['api_key_encrypted'])) {
            $apiKey = decryptApiKey($aiUser['api_key_encrypted']) ?: '';
        }
    }

    if ($provider === '') {
        echo json_encode(['status' => 'error', 'message' => 'Provider is required']);
        exit;
    }

    $result = birkly_ai_fetch_provider_models((string) $provider, (string) $apiKey, (string) $apiUrl);
    echo json_encode([
        'status' => $result['ok'] ? 'ok' : 'error',
        'message' => $result['message'],
        'data' => [
            'models' => $result['models'],
            'default_model' => $result['default_model'] ?? birkly_ai_default_model((string) $provider),
        ],
    ]);
    exit;
}

// Get supported providers
if ($action === 'providers') {
    // Clear output buffers
    while (ob_get_level() > 0) {
        ob_end_clean();
    }
    
    if (!headers_sent()) {
        header('Content-Type: application/json');
    }
    echo json_encode([
        'status' => 'ok',
        'data' => ['providers' => birkly_ai_providers_for_client()]
    ]);
    exit;
}

// Get users list (for user selection)
if ($action === 'get_users') {
    // Clear output buffers
    while (ob_get_level() > 0) {
        ob_end_clean();
    }

    $canManageSettings = isset($_SESSION['user'])
        && checkPermission($_SESSION['user'], 'manage_settings');
    
    $userList = [];
    
    if (is_dir($storage->basePath)) {
        $users = $storage->list('');
        
        foreach ($users as $userFile) {
            $user = $storage->read($userFile);
            if ($user && (!isset($user['type']) || $user['type'] !== 'ai')) {
                // Only return human users, not AI users
                unset($user['password']);
                $row = [
                    'id' => $user['id'] ?? md5($user['email'] ?? ''),
                    'name' => $user['name'] ?? $user['email'] ?? '',
                ];
                if ($canManageSettings) {
                    $row['email'] = $user['email'] ?? '';
                    $row['role'] = $user['role'] ?? 'viewer';
                }
                $userList[] = $row;
            }
        }
    }
    
    if (!headers_sent()) {
        header('Content-Type: application/json');
    }
    echo json_encode([
        'status' => 'ok',
        'data' => ['users' => $userList]
    ]);
    exit;
}

if ($action === 'rotate_mcp_key') {
    while (ob_get_level() > 0) {
        ob_end_clean();
    }

    $csrf = $input['_csrf'] ?? '';
    if (!validate_csrf_token($csrf)) {
        echo json_encode(['status' => 'error', 'message' => 'Invalid CSRF token']);
        exit;
    }

    $aiId = $input['id'] ?? '';
    if (empty($aiId)) {
        echo json_encode(['status' => 'error', 'message' => 'AI connection ID required']);
        exit;
    }

    $aiUser = $storage->read($aiId . '.json');
    if (!$aiUser || !isset($aiUser['type']) || $aiUser['type'] !== 'ai') {
        echo json_encode(['status' => 'error', 'message' => 'AI connection not found']);
        exit;
    }

    $currentUserId = $_SESSION['user']['id'] ?? '';
    if (!birkly_ai_user_can_manage_connection($aiUser, $currentUserId, $_SESSION['user'] ?? [])) {
        echo json_encode(['status' => 'error', 'message' => 'You do not have permission to rotate this MCP key']);
        exit;
    }

    require_once __DIR__ . '/../core/mcp_endpoints.php';
    $newKey = birkly_mcp_generate_key();
    birkly_mcp_apply_hashed_key($aiUser, 'mcp_api_key', $newKey);
    $aiUser['mcp_url'] = $aiUser['mcp_url'] ?? birkly_ai_mcp_server_url();
    $aiUser['updated_at'] = date('c');
    $aiUser['updated_by'] = $currentUserId;

    $result = $storage->write($aiId . '.json', $aiUser);

    log_security_event('ai_mcp_key_rotated', [
        'ai_user_id' => $aiId,
        'rotated_by' => $currentUserId,
    ]);

    unset($aiUser['api_key_encrypted']);
    $aiUser = birkly_mcp_scrub_ai_user_keys($aiUser);
    echo json_encode([
        'status' => $result ? 'ok' : 'error',
        'message' => $result ? 'MCP API key rotated' : 'Failed to rotate MCP key',
        'data' => [
            'connection' => $aiUser,
            'mcp_api_key' => $newKey,
        ],
    ]);
    exit;
}

echo json_encode(['status' => 'error', 'message' => 'Unknown action']);

