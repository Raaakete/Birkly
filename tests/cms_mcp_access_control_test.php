<?php

declare(strict_types=1);

/**
 * MCP CMS admin: viewer cannot run write actions; path segments cannot traverse.
 */

require_once dirname(__DIR__) . '/core/cms_mcp_admin.php';

$failures = 0;

function assert_true(string $name, bool $ok, string $detail = ''): void
{
    global $failures;
    echo $name . ': ' . ($ok ? "PASS\n" : "FAIL\n");
    if (!$ok) {
        $failures++;
        if ($detail !== '') {
            echo '  ' . $detail . "\n";
        }
    }
}

$viewer = [
    'id' => 'viewer-mcp-test',
    'role' => 'viewer',
    'email' => 'viewer@test.local',
    'name' => 'Viewer',
];

$admin = [
    'id' => 'admin-mcp-test',
    'role' => 'admin',
    'email' => 'admin@test.local',
    'name' => 'Admin',
];

$catalogActions = [];
foreach (cms_mcp_admin_action_catalog() as $group) {
    foreach ($group['actions'] as $row) {
        $catalogActions[$row['action']] = true;
    }
}
$meta = cms_mcp_admin_action_meta();
assert_true(
    'admin action meta covers full catalog',
    count($meta) === count($catalogActions)
        && array_diff_key($catalogActions, $meta) === []
        && array_diff_key($meta, $catalogActions) === []
);

$roles = [
    'viewer' => $viewer,
    'editor' => [
        'id' => 'editor-mcp-test',
        'role' => 'editor',
        'email' => 'editor@test.local',
        'name' => 'Editor',
    ],
    'author' => [
        'id' => 'author-mcp-test',
        'role' => 'author',
        'email' => 'author@test.local',
        'name' => 'Author',
    ],
    'admin' => $admin,
];

$matrixMismatches = [];
foreach ($meta as $action => $row) {
    $required = cms_mcp_permissions_for_action($action);
    if ($required === null) {
        $matrixMismatches[] = "$action:missing-required";
        continue;
    }
    foreach ($roles as $roleName => $user) {
        $viaAction = cms_mcp_user_can_admin_action($user, $action);
        $viaPerms = cms_mcp_user_can($user, $required);
        if ($viaAction !== $viaPerms) {
            $matrixMismatches[] = "$roleName:$action";
        }
    }
}
assert_true(
    'permission matrix matches cms_mcp_user_can_admin_action',
    $matrixMismatches === [],
    implode(', ', array_slice($matrixMismatches, 0, 8))
);

$writeDenied = 0;
$writeChecked = 0;
foreach ($meta as $action => $row) {
    if (empty($row['write'])) {
        continue;
    }
    $writeChecked++;
    $result = cms_mcp_dispatch_admin($action, [], $viewer);
  if (($result['status'] ?? '') === 'error' && str_contains((string) ($result['message'] ?? ''), 'Permission denied')) {
        $writeDenied++;
    }
}
assert_true(
    'viewer denied all write-flagged catalog actions',
    $writeChecked > 0 && $writeDenied === $writeChecked,
    "denied $writeDenied of $writeChecked"
);

assert_true(
    'viewer cannot marketplace.install',
    ($viewerInstall = cms_mcp_dispatch_admin('marketplace.install', ['slug' => 'commerce'], $viewer))['status'] === 'error'
    && str_contains((string) ($viewerInstall['message'] ?? ''), 'Permission denied')
);

assert_true(
    'viewer cannot project_git.connect',
    ($gitConnect = cms_mcp_dispatch_admin('project_git.connect', [], $viewer))['status'] === 'error'
    && str_contains((string) ($gitConnect['message'] ?? ''), 'Permission denied')
);

$readOk = cms_mcp_dispatch_admin('search.admin_search', ['query' => 'test', 'limit' => 1], $viewer);
assert_true(
    'viewer may still run read-only admin search',
    ($readOk['status'] ?? '') === 'ok'
);

$traversal = cms_mcp_dispatch_admin('content.set_entry_order', [
    'collection' => '../outside',
    'order' => ['a'],
], $admin);
assert_true(
    'set_entry_order rejects traversal collection slug',
    ($traversal['status'] ?? '') === 'error'
    && str_contains((string) ($traversal['message'] ?? ''), 'Invalid collection slug')
);

$subTraversal = cms_mcp_dispatch_admin('sub_entries.set_order', [
    'collection' => 'blog',
    'entry_id' => '../etc',
    'sub_collection' => 'comments',
    'order' => ['x'],
], $admin);
assert_true(
    'sub_entries.set_order rejects traversal entry_id',
    ($subTraversal['status'] ?? '') === 'error'
    && str_contains((string) ($subTraversal['message'] ?? ''), 'Invalid entry id')
);

$bulkTraversal = cms_mcp_dispatch_admin('sub_entries.bulk', [
    'collection' => 'blog',
    'entry_id' => '../etc',
    'sub_collection' => 'comments',
    'bulk_action' => 'delete',
    'sub_entry_ids' => ['x'],
], $admin);
assert_true(
    'sub_entries.bulk rejects traversal entry_id',
    ($bulkTraversal['status'] ?? '') === 'error'
    && str_contains((string) ($bulkTraversal['message'] ?? ''), 'Invalid entry id')
);

$countTraversal = cms_mcp_dispatch_admin('sub_entries.count', [
    'collection' => 'blog',
    'entry_id' => '../etc',
    'sub_collection' => 'comments',
], $admin);
assert_true(
    'sub_entries.count rejects traversal entry_id',
    ($countTraversal['status'] ?? '') === 'error'
    && str_contains((string) ($countTraversal['message'] ?? ''), 'Invalid entry id')
);

require_once dirname(__DIR__) . '/core/ai_tool_registry.php';
$toolDenied = birkly_ai_dispatch_tool_call('cms_admin_action', [
    'action' => 'entries.save',
    'payload' => [],
], $viewer, 'mcp');
$toolText = $toolDenied['content'][0]['text'] ?? '';
assert_true(
    'cms_admin_action tool denies viewer before write dispatch',
    !empty($toolDenied['isError']) && str_contains($toolText, 'Permission denied')
);

assert_true(
    'manage_plugins supersets exclude read',
    !in_array('read', cms_mcp_permission_supersets('manage_plugins'), true)
);

$editor = $roles['editor'];
$editorList = cms_mcp_dispatch_admin('entries.list', ['collection' => 'blog'], $editor);
assert_true(
    'editor not permission-denied for entries.list dispatch',
    !str_contains((string) ($editorList['message'] ?? ''), 'Permission denied')
);

$editorSettings = cms_mcp_dispatch_admin('settings.save', ['category' => 'site', 'settings' => []], $editor);
assert_true(
    'editor denied settings.save over REST dispatch',
    ($editorSettings['status'] ?? '') === 'error'
    && str_contains((string) ($editorSettings['message'] ?? ''), 'Permission denied')
);

$restDenied = birkly_ai_dispatch_tool_call('cms_admin_action', [
    'action' => 'settings.save',
    'payload' => ['category' => 'site', 'settings' => []],
], $editor, 'mcp');
$restText = $restDenied['content'][0]['text'] ?? '';
assert_true(
    'REST cms_admin_action denies editor settings.save',
    !empty($restDenied['isError']) && str_contains($restText, 'Permission denied')
);

exit($failures > 0 ? 1 : 0);