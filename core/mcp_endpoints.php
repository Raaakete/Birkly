<?php
/**
 * Standalone inbound MCP endpoint profiles (P4-M3).
 * Storage: settings/mcp_endpoints.json
 */

require_once __DIR__ . '/birkly_paths.php';
require_once __DIR__ . '/../api/storage.php';
require_once __DIR__ . '/ai_tool_registry.php';

define('BIRKLY_MCP_LEGACY_GRACE_DAYS', 90);
define('BIRKLY_MCP_ROTATION_GRACE_HOURS', 24);
define('BIRKLY_MCP_RATE_LIMIT_PER_MINUTE', 120);
define('BIRKLY_MCP_AUTH_LOCKOUT_ATTEMPTS', 10);
define('BIRKLY_MCP_AUTH_LOCKOUT_SECONDS', 900);

function birkly_mcp_endpoints_storage(): Storage
{
    return new Storage(birkly_project_root() . '/settings');
}

function birkly_mcp_default_store(): array
{
    return [
        'version' => 1,
        'legacy_dual_resolve_until' => null,
        'endpoints' => [],
    ];
}

function birkly_mcp_load_store(): array
{
    $storage = birkly_mcp_endpoints_storage();
    $data = $storage->read('mcp_endpoints.json');
    if (!is_array($data)) {
        return birkly_mcp_default_store();
    }
    if (!isset($data['endpoints']) || !is_array($data['endpoints'])) {
        $data['endpoints'] = [];
    }
    if (birkly_mcp_migrate_store_key_hashes($data)) {
        birkly_mcp_save_store($data);
    }
    return $data;
}

function birkly_mcp_save_store(array $store): bool
{
    $storage = birkly_mcp_endpoints_storage();
    return (bool) $storage->write('mcp_endpoints.json', $store);
}

function birkly_mcp_scrub_endpoint(array $endpoint): array
{
    unset(
        $endpoint['mcp_api_key'],
        $endpoint['previous_mcp_api_key'],
        $endpoint['mcp_api_key_hash'],
        $endpoint['previous_mcp_api_key_hash']
    );
    if (($endpoint['oauth_client_id'] ?? '') === '') {
        unset($endpoint['oauth_client_id']);
    }
    return $endpoint;
}

function birkly_mcp_key_suffix(string $apiKey): string
{
    $apiKey = trim($apiKey);
    if (strlen($apiKey) < 4) {
        return '****';
    }

    return substr($apiKey, -4);
}

function birkly_mcp_hash_api_key(string $plainKey): string
{
    return hash('sha256', $plainKey);
}

function birkly_mcp_is_bcrypt_key_hash(string $hash): bool
{
    return str_starts_with($hash, '$2y$')
        || str_starts_with($hash, '$2a$')
        || str_starts_with($hash, '$2b$');
}

function birkly_mcp_is_sha256_key_hash(string $hash): bool
{
    return (bool) preg_match('/^[a-f0-9]{64}$/i', $hash);
}

function birkly_mcp_apply_hashed_key(array &$endpoint, string $fieldPrefix, string $plainKey): void
{
    $hashKey = $fieldPrefix . '_hash';
    $suffixKey = $fieldPrefix . '_suffix';
    $plainField = $fieldPrefix;

    $endpoint[$hashKey] = birkly_mcp_hash_api_key($plainKey);
    $endpoint[$suffixKey] = birkly_mcp_key_suffix($plainKey);
    unset($endpoint[$plainField]);
}

function birkly_mcp_migrate_endpoint_key_hashes(array &$endpoint): bool
{
    $changed = false;
    if (!empty($endpoint['mcp_api_key']) && empty($endpoint['mcp_api_key_hash'])) {
        birkly_mcp_apply_hashed_key($endpoint, 'mcp_api_key', (string) $endpoint['mcp_api_key']);
        $changed = true;
    }
    if (!empty($endpoint['previous_mcp_api_key']) && empty($endpoint['previous_mcp_api_key_hash'])) {
        birkly_mcp_apply_hashed_key($endpoint, 'previous_mcp_api_key', (string) $endpoint['previous_mcp_api_key']);
        $changed = true;
    }

    return $changed;
}

function birkly_mcp_migrate_store_key_hashes(array &$store): bool
{
    $changed = false;
    foreach ($store['endpoints'] as &$endpoint) {
        if (!is_array($endpoint)) {
            continue;
        }
        if (birkly_mcp_migrate_endpoint_key_hashes($endpoint)) {
            $changed = true;
        }
    }
    unset($endpoint);

    return $changed;
}

/**
 * @return array{matched: bool, needs_upgrade: bool}
 */
function birkly_mcp_stored_key_match_info(string $apiKey, array $endpoint, string $fieldPrefix): array
{
    $hashKey = $fieldPrefix . '_hash';
    $plainField = $fieldPrefix;

    $hash = $endpoint[$hashKey] ?? null;
    if (is_string($hash) && $hash !== '') {
        if (birkly_mcp_is_sha256_key_hash($hash)) {
            return [
                'matched' => hash_equals(strtolower($hash), birkly_mcp_hash_api_key($apiKey)),
                'needs_upgrade' => false,
            ];
        }
        if (birkly_mcp_is_bcrypt_key_hash($hash)) {
            $ok = password_verify($apiKey, $hash);
            return ['matched' => $ok, 'needs_upgrade' => $ok];
        }
        // Unknown hash format — treat as opaque compare of sha256 digest if length matches.
        return [
            'matched' => hash_equals($hash, birkly_mcp_hash_api_key($apiKey)),
            'needs_upgrade' => false,
        ];
    }

    $plain = $endpoint[$plainField] ?? null;
    if (is_string($plain) && $plain !== '') {
        $ok = hash_equals($plain, $apiKey);
        return ['matched' => $ok, 'needs_upgrade' => $ok];
    }

    return ['matched' => false, 'needs_upgrade' => false];
}

function birkly_mcp_stored_key_matches(string $apiKey, array $endpoint, string $fieldPrefix): bool
{
    return birkly_mcp_stored_key_match_info($apiKey, $endpoint, $fieldPrefix)['matched'];
}

function birkly_mcp_normalize_auth_mode(string $mode): string
{
    $mode = strtolower(trim($mode));
    return in_array($mode, ['api_key', 'oauth', 'both'], true) ? $mode : 'api_key';
}

function birkly_mcp_list_endpoints(bool $includeRevoked = false): array
{
    $endpoints = birkly_mcp_load_store()['endpoints'];
    if (!$includeRevoked) {
        $endpoints = array_values(array_filter(
            $endpoints,
            static fn(array $endpoint): bool => ($endpoint['status'] ?? 'active') !== 'revoked'
        ));
    }

    return array_values(array_map('birkly_mcp_scrub_endpoint', $endpoints));
}

function birkly_mcp_find_endpoint(string $id): ?array
{
    foreach (birkly_mcp_load_store()['endpoints'] as $endpoint) {
        if (($endpoint['id'] ?? '') === $id) {
            return $endpoint;
        }
    }
    return null;
}

function birkly_mcp_generate_key(): string
{
    return bin2hex(random_bytes(32));
}

/**
 * @throws InvalidArgumentException When the human may not assign this endpoint role.
 */
function birkly_mcp_assert_human_can_assign_endpoint_role(array $human, string $role): void
{
    require_once __DIR__ . '/ai_permissions.php';
    if (!birkly_ai_user_can_assign_connection_role($human, $role)) {
        throw new InvalidArgumentException('You cannot assign this role to an MCP endpoint');
    }
}

function birkly_mcp_endpoint_to_ai_user(array $endpoint): array
{
    return [
        'id' => $endpoint['id'],
        'type' => 'mcp_endpoint',
        'name' => $endpoint['name'] ?? 'MCP Endpoint',
        'role' => $endpoint['role'] ?? 'viewer',
        'require_approval' => $endpoint['require_approval'] ?? true,
        'email' => ($endpoint['id'] ?? 'mcp') . '@mcp.birkly',
        'provider' => 'mcp',
    ];
}

function birkly_mcp_create_endpoint(array $input, string $createdBy): array
{
    $name = trim($input['name'] ?? '');
    $role = $input['role'] ?? 'viewer';
    if ($name === '') {
        throw new InvalidArgumentException('Endpoint name is required');
    }

    $store = birkly_mcp_load_store();
    $id = 'mcp_ep_' . bin2hex(random_bytes(8));
    $key = birkly_mcp_generate_key();

    $endpoint = [
        'id' => $id,
        'name' => $name,
        'role' => $role,
        'require_approval' => array_key_exists('require_approval', $input)
            ? (bool) $input['require_approval']
            : false,
        'auth_mode' => birkly_mcp_normalize_auth_mode($input['auth_mode'] ?? 'api_key'),
        'oauth_client_id' => trim((string) ($input['oauth_client_id'] ?? '')),
        'previous_key_expires_at' => null,
        'status' => 'active',
        'created_at' => date('c'),
        'created_by' => $createdBy,
        'rotated_at' => null,
        'revoked_at' => null,
        'failed_auth_count' => 0,
        'locked_until' => null,
        'mcp_url' => birkly_ai_mcp_server_url(),
    ];
    birkly_mcp_apply_hashed_key($endpoint, 'mcp_api_key', $key);

    $store['endpoints'][] = $endpoint;
    birkly_mcp_save_store($store);

    $endpoint['mcp_api_key'] = $key;
    return $endpoint;
}

function birkly_mcp_update_endpoint(string $id, array $input): ?array
{
    $store = birkly_mcp_load_store();
    $updated = null;

    foreach ($store['endpoints'] as &$endpoint) {
        if (($endpoint['id'] ?? '') !== $id) {
            continue;
        }
        if (($endpoint['status'] ?? 'active') === 'revoked') {
            throw new RuntimeException('Cannot update a revoked endpoint');
        }
        if (isset($input['name'])) {
            $endpoint['name'] = trim((string) $input['name']);
        }
        if (isset($input['role'])) {
            $endpoint['role'] = (string) $input['role'];
        }
        if (array_key_exists('require_approval', $input)) {
            $endpoint['require_approval'] = (bool) $input['require_approval'];
        }
        if (isset($input['auth_mode'])) {
            $endpoint['auth_mode'] = birkly_mcp_normalize_auth_mode($input['auth_mode']);
        }
        if (array_key_exists('oauth_client_id', $input)) {
            $endpoint['oauth_client_id'] = trim((string) $input['oauth_client_id']);
        }
        $endpoint['updated_at'] = date('c');
        $updated = $endpoint;
        break;
    }
    unset($endpoint);

    if ($updated === null) {
        return null;
    }

    birkly_mcp_save_store($store);
    return $updated;
}

function birkly_mcp_rotate_endpoint_key(string $id): ?array
{
    $store = birkly_mcp_load_store();
    $updated = null;

    foreach ($store['endpoints'] as &$endpoint) {
        if (($endpoint['id'] ?? '') !== $id) {
            continue;
        }
        if (($endpoint['status'] ?? 'active') === 'revoked') {
            throw new RuntimeException('Cannot rotate a revoked endpoint');
        }
        $newKey = birkly_mcp_generate_key();
        $endpoint['previous_key_expires_at'] = date('c', time() + (BIRKLY_MCP_ROTATION_GRACE_HOURS * 3600));
        if (!empty($endpoint['mcp_api_key_hash'])) {
            $endpoint['previous_mcp_api_key_hash'] = $endpoint['mcp_api_key_hash'];
            $endpoint['previous_mcp_api_key_suffix'] = $endpoint['mcp_api_key_suffix'] ?? null;
            unset($endpoint['previous_mcp_api_key']);
        } elseif (!empty($endpoint['mcp_api_key'])) {
            birkly_mcp_apply_hashed_key($endpoint, 'previous_mcp_api_key', (string) $endpoint['mcp_api_key']);
        } else {
            $endpoint['previous_mcp_api_key_hash'] = null;
            $endpoint['previous_mcp_api_key_suffix'] = null;
        }
        birkly_mcp_apply_hashed_key($endpoint, 'mcp_api_key', $newKey);
        $endpoint['rotated_at'] = date('c');
        $updated = $endpoint;
        $updated['_plain_mcp_api_key'] = $newKey;
        break;
    }
    unset($endpoint);

    if ($updated === null) {
        return null;
    }

    birkly_mcp_save_store($store);
    if ($updated !== null && isset($updated['_plain_mcp_api_key'])) {
        $updated['mcp_api_key'] = $updated['_plain_mcp_api_key'];
        unset($updated['_plain_mcp_api_key']);
    }
    return $updated;
}

function birkly_mcp_revoke_endpoint(string $id): bool
{
    $store = birkly_mcp_load_store();
    $found = false;

    foreach ($store['endpoints'] as &$endpoint) {
        if (($endpoint['id'] ?? '') !== $id) {
            continue;
        }
        $endpoint['status'] = 'revoked';
        $endpoint['revoked_at'] = date('c');
        $endpoint['previous_mcp_api_key'] = null;
        $endpoint['previous_mcp_api_key_hash'] = null;
        $endpoint['previous_mcp_api_key_suffix'] = null;
        $endpoint['previous_key_expires_at'] = null;
        unset($endpoint['mcp_api_key_hash'], $endpoint['mcp_api_key_suffix'], $endpoint['mcp_api_key']);
        $found = true;
        break;
    }
    unset($endpoint);

    if (!$found) {
        return false;
    }

    return birkly_mcp_save_store($store);
}

/**
 * @return array{matched: bool, upgrade_field: ?string}
 */
function birkly_mcp_key_match_detail(array $endpoint, string $apiKey): array
{
    if (($endpoint['status'] ?? 'active') !== 'active') {
        return ['matched' => false, 'upgrade_field' => null];
    }

    if (!empty($endpoint['locked_until']) && strtotime($endpoint['locked_until']) > time()) {
        return ['matched' => false, 'upgrade_field' => null];
    }

    $current = birkly_mcp_stored_key_match_info($apiKey, $endpoint, 'mcp_api_key');
    if ($current['matched']) {
        return [
            'matched' => true,
            'upgrade_field' => $current['needs_upgrade'] ? 'mcp_api_key' : null,
        ];
    }

    if (!empty($endpoint['previous_key_expires_at']) && strtotime($endpoint['previous_key_expires_at']) >= time()) {
        $previous = birkly_mcp_stored_key_match_info($apiKey, $endpoint, 'previous_mcp_api_key');
        if ($previous['matched']) {
            return [
                'matched' => true,
                'upgrade_field' => $previous['needs_upgrade'] ? 'previous_mcp_api_key' : null,
            ];
        }
    }

    return ['matched' => false, 'upgrade_field' => null];
}

function birkly_mcp_key_matches_endpoint(array $endpoint, string $apiKey): bool
{
    return birkly_mcp_key_match_detail($endpoint, $apiKey)['matched'];
}

function birkly_mcp_resolve_endpoint_by_key(string $apiKey): ?array
{
    $store = birkly_mcp_load_store();
    foreach ($store['endpoints'] as $index => $endpoint) {
        if (!is_array($endpoint)) {
            continue;
        }
        $detail = birkly_mcp_key_match_detail($endpoint, $apiKey);
        if (!$detail['matched']) {
            continue;
        }
        if ($detail['upgrade_field'] !== null) {
            birkly_mcp_apply_hashed_key($store['endpoints'][$index], $detail['upgrade_field'], $apiKey);
            birkly_mcp_save_store($store);
            $endpoint = $store['endpoints'][$index];
        }

        return $endpoint;
    }
    return null;
}

function birkly_mcp_legacy_dual_resolve_active(): bool
{
    $until = birkly_mcp_load_store()['legacy_dual_resolve_until'] ?? null;
    if (!$until) {
        return false;
    }
    return strtotime($until) >= time();
}

function birkly_mcp_set_legacy_dual_resolve_until(string $isoDate): void
{
    $store = birkly_mcp_load_store();
    $store['legacy_dual_resolve_until'] = $isoDate;
    birkly_mcp_save_store($store);
}

/**
 * Hash a legacy AI connection MCP key in place (same shape as endpoint keys).
 * Returns true when the user record was changed.
 */
function birkly_mcp_migrate_ai_user_key_hashes(array &$user): bool
{
    if (($user['type'] ?? '') !== 'ai') {
        return false;
    }
    if (!empty($user['mcp_api_key']) && empty($user['mcp_api_key_hash'])) {
        birkly_mcp_apply_hashed_key($user, 'mcp_api_key', (string) $user['mcp_api_key']);
        return true;
    }
    return false;
}

/**
 * Persist hashed MCP key fields for every legacy AI user that still has a plain key.
 */
function birkly_mcp_migrate_all_legacy_ai_user_keys(): int
{
    $usersStorage = new Storage(birkly_project_root() . '/users');
    $changed = 0;
    foreach ($usersStorage->list('') as $userFile) {
        $user = $usersStorage->read($userFile);
        if (!is_array($user) || ($user['type'] ?? '') !== 'ai') {
            continue;
        }
        if (birkly_mcp_migrate_ai_user_key_hashes($user)) {
            $usersStorage->write($userFile, $user);
            $changed++;
        }
    }
    return $changed;
}

/** Strip MCP secret fields from an AI connection before API responses. */
function birkly_mcp_scrub_ai_user_keys(array $user): array
{
    unset($user['mcp_api_key'], $user['mcp_api_key_hash'], $user['previous_mcp_api_key'], $user['previous_mcp_api_key_hash']);
    return $user;
}

function birkly_mcp_find_legacy_ai_user_by_key(string $apiKey): ?array
{
    if (!birkly_mcp_legacy_dual_resolve_active()) {
        return null;
    }

    $usersStorage = new Storage(birkly_project_root() . '/users');
    foreach ($usersStorage->list('') as $userFile) {
        $user = $usersStorage->read($userFile);
        if (!is_array($user) || ($user['type'] ?? '') !== 'ai') {
            continue;
        }

        // Convert plain keys as soon as the legacy path loads them.
        if (birkly_mcp_migrate_ai_user_key_hashes($user)) {
            $usersStorage->write($userFile, $user);
        }

        $info = birkly_mcp_stored_key_match_info($apiKey, $user, 'mcp_api_key');
        if (!$info['matched']) {
            continue;
        }

        if ($info['needs_upgrade']) {
            birkly_mcp_apply_hashed_key($user, 'mcp_api_key', $apiKey);
            $usersStorage->write($userFile, $user);
        }

        return $user;
    }
    return null;
}

function birkly_mcp_resolve_actor_by_key(string $apiKey): ?array
{
    $endpoint = birkly_mcp_resolve_endpoint_by_key($apiKey);
    if ($endpoint) {
        return birkly_mcp_endpoint_to_ai_user($endpoint);
    }

    $legacy = birkly_mcp_find_legacy_ai_user_by_key($apiKey);
    if ($legacy) {
        return $legacy;
    }

    return null;
}

function birkly_mcp_record_failed_auth(string $apiKey): void
{
    $store = birkly_mcp_load_store();
    $changed = false;

    foreach ($store['endpoints'] as &$endpoint) {
        $matched = birkly_mcp_stored_key_matches($apiKey, $endpoint, 'mcp_api_key')
            || birkly_mcp_stored_key_matches($apiKey, $endpoint, 'previous_mcp_api_key');
        if (!$matched) {
            continue;
        }
        $endpoint['failed_auth_count'] = (int) ($endpoint['failed_auth_count'] ?? 0) + 1;
        if ($endpoint['failed_auth_count'] >= BIRKLY_MCP_AUTH_LOCKOUT_ATTEMPTS) {
            $endpoint['locked_until'] = date('c', time() + BIRKLY_MCP_AUTH_LOCKOUT_SECONDS);
            $endpoint['failed_auth_count'] = 0;
        }
        $changed = true;
        break;
    }
    unset($endpoint);

    if ($changed) {
        birkly_mcp_save_store($store);
    }
}

function birkly_mcp_reset_failed_auth(string $endpointId): void
{
    $store = birkly_mcp_load_store();
    foreach ($store['endpoints'] as &$endpoint) {
        if (($endpoint['id'] ?? '') === $endpointId) {
            $endpoint['failed_auth_count'] = 0;
            $endpoint['locked_until'] = null;
            break;
        }
    }
    unset($endpoint);
    birkly_mcp_save_store($store);
}

function birkly_mcp_rate_limit_dir(): string
{
    $dir = __DIR__ . '/../data/mcp_rate';
    if (!is_dir($dir)) {
        mkdir($dir, 0755, true);
    }
    return $dir;
}

function birkly_mcp_check_rate_limit(string $endpointId): bool
{
    $file = birkly_mcp_rate_limit_dir() . '/' . preg_replace('/[^a-zA-Z0-9_\-]/', '', $endpointId) . '.json';
    $window = (int) floor(time() / 60);
    $data = ['window' => $window, 'count' => 0];
    if (is_file($file)) {
        $decoded = json_decode((string) file_get_contents($file), true);
        if (is_array($decoded)) {
            $data = $decoded;
        }
    }
    if ((int) ($data['window'] ?? 0) !== $window) {
        $data = ['window' => $window, 'count' => 0];
    }
    $data['count'] = (int) ($data['count'] ?? 0) + 1;
    file_put_contents($file, json_encode($data));
    return $data['count'] <= BIRKLY_MCP_RATE_LIMIT_PER_MINUTE;
}

function birkly_mcp_audit_log(string $endpointId, string $method, string $toolName = '', bool $success = true): void
{
    $dir = __DIR__ . '/../data/mcp_audit';
    if (!is_dir($dir)) {
        mkdir($dir, 0755, true);
    }
    $entry = [
        'timestamp' => date('c'),
        'endpoint_id' => $endpointId,
        'method' => $method,
        'tool' => $toolName,
        'success' => $success,
        'ip' => $_SERVER['REMOTE_ADDR'] ?? '',
    ];
    $file = $dir . '/' . date('Y-m-d') . '.jsonl';
    file_put_contents($file, json_encode($entry) . "\n", FILE_APPEND | LOCK_EX);
}

/**
 * Whether an endpoint already stores the same MCP key hash (or matches a plain key).
 */
function birkly_mcp_endpoint_has_key_hash(array $endpoint, string $hash, ?string $plainKey = null): bool
{
    $epHash = $endpoint['mcp_api_key_hash'] ?? null;
    if (is_string($epHash) && $epHash !== '' && hash_equals(strtolower($epHash), strtolower($hash))) {
        return true;
    }
    if ($plainKey !== null && $plainKey !== '' && birkly_mcp_stored_key_matches($plainKey, $endpoint, 'mcp_api_key')) {
        return true;
    }
    return false;
}

/**
 * Migrate legacy AI-user MCP credentials into endpoint profiles.
 * Supports plain mcp_api_key and already-hashed mcp_api_key_hash (+ suffix).
 */
function birkly_mcp_migrate_from_ai_connections(): array
{
    require_once __DIR__ . '/../api/ai_helpers.php';

    $usersStorage = new Storage(birkly_project_root() . '/users');
    $store = birkly_mcp_load_store();
    $migrated = 0;
    $skipped = 0;

    foreach ($usersStorage->list('') as $userFile) {
        $user = $usersStorage->read($userFile);
        if (!$user || ($user['type'] ?? '') !== 'ai') {
            continue;
        }

        $plainKey = !empty($user['mcp_api_key']) ? (string) $user['mcp_api_key'] : null;
        $hash = !empty($user['mcp_api_key_hash']) ? (string) $user['mcp_api_key_hash'] : null;
        $suffix = isset($user['mcp_api_key_suffix']) ? (string) $user['mcp_api_key_suffix'] : null;

        if ($plainKey === null && ($hash === null || $hash === '')) {
            continue;
        }

        if ($plainKey !== null && ($hash === null || $hash === '')) {
            $hash = birkly_mcp_hash_api_key($plainKey);
            $suffix = birkly_mcp_key_suffix($plainKey);
        }

        $already = false;
        foreach ($store['endpoints'] as $ep) {
            if (!is_array($ep)) {
                continue;
            }
            if (birkly_mcp_endpoint_has_key_hash($ep, (string) $hash, $plainKey)) {
                $already = true;
                break;
            }
        }
        if ($already) {
            $skipped++;
            continue;
        }

        $userId = (string) ($user['id'] ?? pathinfo((string) $userFile, PATHINFO_FILENAME));
        $migratedEndpoint = [
            'id' => 'mcp_ep_mig_' . substr($userId !== '' ? $userId : bin2hex(random_bytes(8)), 0, 16),
            'name' => ($user['name'] ?? 'Migrated MCP') . ' (migrated)',
            'role' => $user['role'] ?? 'viewer',
            'require_approval' => $user['require_approval'] ?? true,
            'previous_key_expires_at' => null,
            'status' => ($user['status'] ?? 'active') === 'active' ? 'active' : 'revoked',
            'created_at' => $user['created_at'] ?? date('c'),
            'created_by' => $user['created_by'] ?? 'migration',
            'migrated_from_ai_connection' => $userId,
            'mcp_url' => birkly_ai_mcp_server_url(),
            'failed_auth_count' => 0,
            'locked_until' => null,
        ];
        if ($plainKey !== null) {
            birkly_mcp_apply_hashed_key($migratedEndpoint, 'mcp_api_key', $plainKey);
        } else {
            $migratedEndpoint['mcp_api_key_hash'] = $hash;
            $migratedEndpoint['mcp_api_key_suffix'] = ($suffix !== null && $suffix !== '') ? $suffix : '****';
            unset($migratedEndpoint['mcp_api_key']);
        }
        $store['endpoints'][] = $migratedEndpoint;
        $migrated++;
    }

    if ($migrated > 0 || empty($store['legacy_dual_resolve_until'])) {
        $store['legacy_dual_resolve_until'] = date('c', time() + (BIRKLY_MCP_LEGACY_GRACE_DAYS * 86400));
    }

    birkly_mcp_save_store($store);

    return ['migrated' => $migrated, 'skipped' => $skipped, 'legacy_until' => $store['legacy_dual_resolve_until']];
}
