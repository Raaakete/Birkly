<?php

declare(strict_types=1);

$root = dirname(__DIR__);
require_once $root . '/api/auth.php';
require_once $root . '/api/ai_helpers.php';
require_once $root . '/core/ai_permissions.php';

$aiPermCheckCount = 0;

function ai_perm_assert(bool $ok, string $label): void
{
    global $aiPermCheckCount;
    $aiPermCheckCount++;
    if (!$ok) {
        fwrite(STDERR, "FAIL: {$label}\n");
        exit(1);
    }
    echo "OK: {$label}\n";
}

$viewer = ['id' => 'viewer_user', 'email' => 'viewer@test.example', 'role' => 'viewer'];
$author = ['id' => 'author_user', 'email' => 'author@test.example', 'role' => 'author'];
$admin = ['id' => 'admin_user', 'email' => 'admin@test.example', 'role' => 'admin'];

ai_perm_assert(
    !birkly_ai_user_can_assign_connection_role($viewer, 'admin'),
    'viewer cannot assign admin connection role'
);
ai_perm_assert(
    birkly_ai_user_can_assign_connection_role($viewer, 'viewer'),
    'viewer can assign viewer connection role'
);
ai_perm_assert(
    birkly_ai_user_can_assign_connection_role($admin, 'admin'),
    'admin can assign any connection role'
);
ai_perm_assert(
    birkly_ai_user_can_assign_connection_role($author, 'author'),
    'author can assign author connection role'
);
ai_perm_assert(
    !birkly_ai_user_can_assign_connection_role($author, 'admin'),
    'author cannot assign admin connection role'
);

$adminConnection = [
    'id' => 'ai_admin_conn',
    'type' => 'ai',
    'role' => 'admin',
    'created_by' => 'someone_else',
    'shared_type' => 'all',
];
ai_perm_assert(
    birkly_ai_user_can_access_connection($adminConnection, $viewer['id'], $viewer),
    'viewer may use shared-to-all admin connection for chat'
);
$privateConnection = [
    'id' => 'ai_private',
    'type' => 'ai',
    'role' => 'author',
    'created_by' => 'other_user',
    'shared_type' => 'none',
];
ai_perm_assert(
    !birkly_ai_user_can_access_connection($privateConnection, $viewer['id'], $viewer),
    'viewer cannot queue approvals for a private connection they do not own'
);

$deniedViewerAdminUser = birkly_ai_enforce_dual_action_permission(
    ['id' => 'ai_x', 'role' => 'admin'],
    'update_user',
    $viewer
);
ai_perm_assert($deniedViewerAdminUser !== null, 'viewer blocked from update_user via admin connection');

$deniedSharedAdmin = birkly_ai_enforce_dual_action_permission(
    $adminConnection,
    'update_user',
    $viewer
);
ai_perm_assert($deniedSharedAdmin !== null, 'viewer blocked on shared admin connection for update_user');

$deniedDirectChat = birkly_ai_enforce_dual_action_permission(
    ['id' => 'ai_owned', 'role' => 'admin', 'require_approval' => false],
    'create_collection',
    $viewer
);
ai_perm_assert($deniedDirectChat !== null, 'viewer direct chat execution blocked for create_collection');

$allowedAdmin = birkly_ai_enforce_dual_action_permission(
    ['id' => 'ai_admin_owned', 'role' => 'admin'],
    'update_user',
    $admin
);
ai_perm_assert($allowedAdmin === null, 'admin may run update_user through admin connection');

$allowedAuthor = birkly_ai_enforce_dual_action_permission(
    ['id' => 'ai_author_owned', 'role' => 'author'],
    'create_entry',
    $author
);
ai_perm_assert($allowedAuthor === null, 'author may run create_entry through author connection');

// executeAiAction uses session + dual check
$tmpdir = sys_get_temp_dir() . '/birkly-ai-perm-' . bin2hex(random_bytes(4));
mkdir($tmpdir . '/users', 0755, true);
$GLOBALS['__birkly_project_root'] = $tmpdir;

$targetId = 'viewer_user';
file_put_contents($tmpdir . '/users/' . $targetId . '.json', json_encode([
    'id' => $targetId,
    'email' => 'viewer@test.example',
    'role' => 'viewer',
], JSON_THROW_ON_ERROR));

if (session_status() !== PHP_SESSION_ACTIVE) {
    session_start();
}
$_SESSION['user'] = $viewer;

$GLOBALS['__HARU_INTERNAL_CALL'] = true;
require_once $root . '/api/ai_approvals.php';

$execDenied = executeAiAction([
    'action_type' => 'update_user',
    'action_data' => ['id' => $targetId, 'role' => 'admin'],
    'ai_user_id' => 'ai_admin_conn',
    'ai_user' => $adminConnection,
]);
ai_perm_assert(($execDenied['success'] ?? true) === false, 'executeAiAction refuses viewer self role elevation');

$stored = json_decode((string) file_get_contents($tmpdir . '/users/' . $targetId . '.json'), true);
ai_perm_assert(($stored['role'] ?? '') === 'viewer', 'viewer role unchanged after blocked approval');

$_SESSION['user'] = $admin;
$execAllowed = executeAiAction([
    'action_type' => 'update_user',
    'action_data' => ['id' => $targetId, 'role' => 'author'],
    'ai_user_id' => 'ai_admin_owned',
    'ai_user' => ['id' => 'ai_admin_owned', 'role' => 'admin'],
]);
ai_perm_assert(($execAllowed['success'] ?? false) === true, 'admin executeAiAction update_user succeeds');

$assignable = birkly_ai_assignable_connection_roles_for_user($viewer);
$assignableIds = array_map(static fn ($r) => (string) ($r['id'] ?? ''), $assignable);
ai_perm_assert(!in_array('admin', $assignableIds, true), 'assignable roles for viewer exclude admin');
ai_perm_assert(in_array('viewer', $assignableIds, true), 'assignable roles for viewer include viewer');

echo "ai_action_dual_permission_test: PASS ({$aiPermCheckCount} checks)\n";