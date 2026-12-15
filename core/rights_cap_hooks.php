<?php
/**
 * C3-3: rights-cap hooks for user/role mutations (Automation A8 listens).
 */
declare(strict_types=1);

require_once __DIR__ . '/birkly_users.php';

/** @var list<string> */
const BIRKLY_RIGHTS_CAP_USER_SNAPSHOT_KEYS = ['id', 'email', 'name', 'role', 'created_at'];

/** @var list<string> */
const BIRKLY_RIGHTS_CAP_ROLE_HOOK_KEYS = ['id', 'name', 'permissions', 'plugin_access', 'plugin_role_permissions'];

/**
 * @param array<string, mixed> $userRecord
 * @return array<string, mixed>
 */
function birkly_rights_cap_user_snapshot(array $userRecord): array
{
    $snap = [];
    foreach (BIRKLY_RIGHTS_CAP_USER_SNAPSHOT_KEYS as $key) {
        if (array_key_exists($key, $userRecord)) {
            $snap[$key] = $userRecord[$key];
        }
    }
    if (!isset($snap['id']) && isset($userRecord['id'])) {
        $snap['id'] = $userRecord['id'];
    }

    return $snap;
}

/**
 * @param array<string, mixed> $userRecord
 */
function birkly_rights_cap_assert_snapshot_allowlist(array $userRecord): bool
{
    foreach (array_keys($userRecord) as $key) {
        if (!in_array($key, BIRKLY_RIGHTS_CAP_USER_SNAPSHOT_KEYS, true)) {
            return false;
        }
    }

    return true;
}

/**
 * @param array<string, mixed>|null $role
 * @return array<string, mixed>|null
 */
function birkly_rights_cap_role_hook_slice(?array $role): ?array
{
    if ($role === null) {
        return null;
    }
    $slice = [];
    foreach (BIRKLY_RIGHTS_CAP_ROLE_HOOK_KEYS as $key) {
        if (array_key_exists($key, $role)) {
            $slice[$key] = $role[$key];
        }
    }
    $slice['id'] = (string) ($role['id'] ?? $slice['id'] ?? '');

    return $slice;
}

/**
 * @param mixed $value
 * @return mixed
 */
function birkly_rights_cap_sort_structure(mixed $value): mixed
{
    if (!is_array($value)) {
        return $value;
    }
    if ($value === []) {
        return [];
    }
    if (array_is_list($value)) {
        $items = [];
        foreach ($value as $item) {
            $items[] = birkly_rights_cap_sort_structure($item);
        }
        sort($items);

        return $items;
    }
    $sorted = [];
    ksort($value);
    foreach ($value as $key => $item) {
        $sorted[$key] = birkly_rights_cap_sort_structure($item);
    }

    return $sorted;
}

/**
 * @param mixed $permissions
 * @return array<string, mixed>
 */
function birkly_rights_cap_normalize_role_permissions(mixed $permissions): array
{
    if (!is_array($permissions)) {
        return [];
    }

    $normalized = birkly_rights_cap_sort_structure($permissions);

    return is_array($normalized) ? $normalized : [];
}

/**
 * @param mixed $access
 * @return array<string, mixed>
 */
function birkly_rights_cap_normalize_role_plugin_access(mixed $access): array
{
    if (!is_array($access) || $access === []) {
        return ['mode' => 'all'];
    }
    $mode = (string) ($access['mode'] ?? 'all');
    if ($mode === 'only') {
        $allow = array_values(array_unique(array_map(
            'strval',
            is_array($access['allow'] ?? null) ? $access['allow'] : []
        )));
        sort($allow);

        return ['mode' => 'only', 'allow' => $allow];
    }
    $deny = array_values(array_unique(array_map(
        'strval',
        is_array($access['deny'] ?? null) ? $access['deny'] : []
    )));
    sort($deny);
    if ($deny === []) {
        return ['mode' => 'all'];
    }

    return ['mode' => 'all_except', 'deny' => $deny];
}

/**
 * @param mixed $permissions
 * @return array<string, array<string, bool>>
 */
function birkly_rights_cap_normalize_role_plugin_role_permissions(mixed $permissions): array
{
    if (!is_array($permissions) || $permissions === []) {
        return [];
    }
    $out = [];
    ksort($permissions);
    foreach ($permissions as $pluginId => $caps) {
        if (!is_array($caps)) {
            continue;
        }
        $pluginId = (string) $pluginId;
        ksort($caps);
        foreach ($caps as $capId => $granted) {
            $out[$pluginId][(string) $capId] = (bool) $granted;
        }
    }

    return $out;
}

/**
 * Compare hook-relevant role fields using effective defaults (missing plugin_access = all, etc.).
 *
 * @param array<string, mixed> $slice
 * @return array<string, mixed>
 */
function birkly_rights_cap_normalize_role_hook_slice(array $slice): array
{
    return [
        'id' => (string) ($slice['id'] ?? ''),
        'name' => (string) ($slice['name'] ?? ''),
        'permissions' => birkly_rights_cap_normalize_role_permissions($slice['permissions'] ?? []),
        'plugin_access' => birkly_rights_cap_normalize_role_plugin_access($slice['plugin_access'] ?? null),
        'plugin_role_permissions' => birkly_rights_cap_normalize_role_plugin_role_permissions(
            $slice['plugin_role_permissions'] ?? null
        ),
    ];
}

/**
 * @param array<string, mixed>|null $before
 * @param array<string, mixed>|null $after
 */
function birkly_rights_cap_role_hook_payload_changed(?array $before, ?array $after): bool
{
    if ($before === null && $after === null) {
        return false;
    }
    $normalizedBefore = $before !== null ? birkly_rights_cap_normalize_role_hook_slice($before) : null;
    $normalizedAfter = $after !== null ? birkly_rights_cap_normalize_role_hook_slice($after) : null;

    return json_encode($normalizedBefore) !== json_encode($normalizedAfter);
}

/**
 * @param array<string, mixed>|null $sessionUser
 * @return array<string, mixed>
 */
function birkly_rights_cap_actor_from_user(?array $sessionUser): array
{
    if (!is_array($sessionUser) || ($sessionUser['id'] ?? '') === '') {
        return ['type' => 'system'];
    }

    return [
        'id' => (string) ($sessionUser['id'] ?? ''),
        'email' => (string) ($sessionUser['email'] ?? ''),
        'role' => (string) ($sessionUser['role'] ?? ''),
    ];
}

/**
 * @return array{actor: array<string, mixed>, channel: string}
 */
function birkly_rights_cap_context_admin(): array
{
    $user = $_SESSION['user'] ?? null;

    return [
        'actor' => birkly_rights_cap_actor_from_user(is_array($user) ? $user : null),
        'channel' => 'admin',
    ];
}

/**
 * @return array{actor: array<string, mixed>, channel: string}
 */
function birkly_rights_cap_context_mcp(array $aiUser): array
{
    $sessionUser = $_SESSION['user'] ?? null;
    $actor = is_array($sessionUser) && ($sessionUser['id'] ?? '') !== ''
        ? birkly_rights_cap_actor_from_user($sessionUser)
        : birkly_rights_cap_actor_from_user($aiUser);

    return [
        'actor' => $actor,
        'channel' => 'mcp',
    ];
}

/**
 * @return array{actor: array<string, mixed>, channel: string}
 */
function birkly_rights_cap_context_ai_approval(): array
{
    $approver = $_SESSION['user'] ?? null;

    return [
        'actor' => birkly_rights_cap_actor_from_user(is_array($approver) ? $approver : null),
        'channel' => 'ai_approval',
    ];
}

/**
 * @return array{actor: array<string, mixed>, channel: string}
 */
function birkly_rights_cap_context_system(): array
{
    return [
        'actor' => ['type' => 'system'],
        'channel' => 'system',
    ];
}

/**
 * @param array<string, mixed> $context
 */
function birkly_rights_cap_emit(string $event, array $context, mixed ...$args): void
{
    if (!function_exists('register_hook')) {
        require_once __DIR__ . '/plugins.php';
    }

    global $birkly_hooks;
    if (!isset($birkly_hooks[$event]) || $birkly_hooks[$event] === []) {
        return;
    }

    foreach ($birkly_hooks[$event] as $hook_data) {
        $callback = $hook_data['callback'];
        $plugin_id = $hook_data['plugin_id'];

        $should_execute = true;
        if ($plugin_id !== null) {
            $plugin = get_all_plugins()[$plugin_id] ?? null;
            if ($plugin && !($plugin['active'] ?? false)) {
                $should_execute = false;
            }
        }

        if (!$should_execute) {
            continue;
        }

        try {
            call_user_func_array($callback, $args);
        } catch (Throwable $e) {
            error_log("Rights-cap hook error in event '{$event}' from plugin '{$plugin_id}': " . $e->getMessage());
            if (!function_exists('log_security_event')) {
                require_once dirname(__DIR__) . '/api/log.php';
            }
            if (function_exists('log_security_event')) {
                log_security_event('rights_cap_hook_failed', [
                    'hook' => $event,
                    'plugin_id' => $plugin_id ?? '',
                    'message' => $e->getMessage(),
                    'channel' => (string) ($context['channel'] ?? ''),
                ], 'system', ['omit_ip' => true]);
            }
        }
    }
}

/**
 * @param array<string, mixed> $before
 * @param array<string, mixed> $after
 * @param array{actor: array<string, mixed>, channel: string} $context
 */
function birkly_rights_cap_after_human_user_saved(
    string $userId,
    array $before,
    array $after,
    array $context
): void {
    if (!birkly_is_human_user_record($before)) {
        return;
    }

    $oldRole = (string) ($before['role'] ?? '');
    $newRole = (string) ($after['role'] ?? '');
    if ($oldRole === $newRole) {
        return;
    }

    birkly_rights_cap_emit(
        'birkly_user_role_changed',
        $context,
        $userId,
        $oldRole,
        $newRole,
        $context
    );
}

/**
 * @param array<string, mixed> $userBefore
 * @param array{actor: array<string, mixed>, channel: string} $context
 */
function birkly_rights_cap_after_human_user_deleted(
    string $userId,
    array $userBefore,
    array $context
): void {
    if (!birkly_is_human_user_record($userBefore)) {
        return;
    }

    $snapshot = birkly_rights_cap_user_snapshot($userBefore);
    if (!isset($snapshot['id'])) {
        $snapshot['id'] = $userId;
    }

    birkly_rights_cap_emit(
        'birkly_user_deleted',
        $context,
        $userId,
        $snapshot,
        $context
    );
}

/**
 * @param array<string, mixed>|null $beforeRole
 * @param array<string, mixed>|null $afterRole
 * @param array{actor: array<string, mixed>, channel: string} $context
 */
function birkly_rights_cap_after_role_saved(
    string $roleId,
    ?array $beforeRole,
    ?array $afterRole,
    array $context
): void {
    if ($afterRole === null) {
        if ($beforeRole === null) {
            return;
        }
    } elseif ($beforeRole === null) {
        return;
    }

    $beforeSlice = birkly_rights_cap_role_hook_slice($beforeRole);
    $afterSlice = birkly_rights_cap_role_hook_slice($afterRole);

    if ($afterRole !== null && $beforeRole !== null) {
        if (!birkly_rights_cap_role_hook_payload_changed($beforeSlice, $afterSlice)) {
            return;
        }
    }

    birkly_rights_cap_emit(
        'birkly_role_changed',
        $context,
        $roleId,
        $beforeSlice,
        $afterSlice,
        $context
    );
}

/**
 * @param array<string, mixed> $previousUser
 * @param array{actor: array<string, mixed>, channel: string} $context
 */
function birkly_human_user_remove($storage, string $userId, array $previousUser, array $context): bool
{
    $ok = $storage->delete($userId . '.json');
    if ($ok) {
        birkly_rights_cap_after_human_user_deleted($userId, $previousUser, $context);
    }

    return $ok;
}

/**
 * @param array<string, mixed> $previousUser
 * @param array<string, mixed> $user
 * @param array{actor: array<string, mixed>, channel: string} $context
 */
function birkly_human_user_persist(
    $storage,
    string $userId,
    array $user,
    array $previousUser,
    array $context
): bool {
    $ok = $storage->write($userId . '.json', $user);
    if ($ok) {
        birkly_rights_cap_after_human_user_saved($userId, $previousUser, $user, $context);
    }

    return $ok;
}

/**
 * @param list<string> $permissionIds
 * @return array<string, bool>
 */
function birkly_user_permission_check(string $userId, array $permissionIds): array
{
    $result = [];
    foreach ($permissionIds as $permId) {
        $result[(string) $permId] = false;
    }

    if (!birkly_is_human_user_id($userId)) {
        $result['_user_missing'] = true;

        return $result;
    }

    require_once dirname(__DIR__) . '/api/storage.php';
    $storage = new Storage(birkly_users_write_dir());
    $user = $storage->read($userId . '.json');
    if (!is_array($user) || !birkly_is_human_user_record($user)) {
        $result['_user_missing'] = true;

        return $result;
    }

    if (!function_exists('checkPermission')) {
        require_once dirname(__DIR__) . '/api/auth.php';
    }

    $principal = $user;
    unset($principal['password'], $principal['password_hash']);

    foreach ($permissionIds as $permId) {
        $permId = (string) $permId;
        $result[$permId] = checkPermission($principal, $permId);
    }

    return $result;
}