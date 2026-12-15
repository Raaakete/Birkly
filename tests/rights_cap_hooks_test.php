<?php

declare(strict_types=1);

$root = dirname(__DIR__);
require_once $root . '/api/storage.php';
require_once $root . '/api/auth.php';
require_once $root . '/api/ai_helpers.php';
require_once $root . '/core/plugins.php';
require_once $root . '/core/roles.php';
require_once $root . '/core/plugin_role_permissions.php';
require_once $root . '/core/core_support.php';
require_once $root . '/core/rights_cap_hooks.php';

function c33_assert(bool $ok, string $label): void
{
    if (!$ok) {
        fwrite(STDERR, "FAIL: {$label}\n");
        exit(1);
    }
    echo "OK: {$label}\n";
}

class C33WriteFailStorage
{
    public function __construct(private Storage $inner)
    {
    }

    public function write(string $file, mixed $data): bool
    {
        return false;
    }

    public function delete(string $file): bool
    {
        return false;
    }

    public function read(string $file): mixed
    {
        return $this->inner->read($file);
    }
}

$tmpdir = sys_get_temp_dir() . '/birkly-c33-' . bin2hex(random_bytes(4));
mkdir($tmpdir . '/users', 0755, true);
mkdir($tmpdir . '/settings', 0755, true);
$GLOBALS['__birkly_project_root'] = $tmpdir;
$GLOBALS['birkly_plugins'] = [];
$GLOBALS['birkly_hooks'] = [];

$c33ContextAdmin = [
    'actor' => ['id' => 'admin-1', 'email' => 'admin@test', 'role' => 'admin'],
    'channel' => 'admin',
];

$storage = new Storage($tmpdir . '/users');

$human = [
    'id' => md5('author@test.example'),
    'email' => 'author@test.example',
    'name' => 'Author',
    'role' => 'author',
    'password' => password_hash('secret', PASSWORD_DEFAULT),
    'created_at' => '2026-01-01T00:00:00+00:00',
];
file_put_contents($tmpdir . '/users/' . $human['id'] . '.json', json_encode($human, JSON_THROW_ON_ERROR));

c33_assert(birkly_core_supports('rights_cap_hooks'), 'feature marker rights_cap_hooks');
c33_assert(!birkly_core_supports('unknown_feature_xyz'), 'unknown feature false');

$snap = birkly_rights_cap_user_snapshot(array_merge($human, ['password' => 'x', 'two_factor_secret' => 'nope']));
c33_assert(birkly_rights_cap_assert_snapshot_allowlist($snap), 'snapshot allowlist passes');
c33_assert(!isset($snap['password']), 'snapshot strips password');
c33_assert(!birkly_rights_cap_assert_snapshot_allowlist(array_merge($snap, ['password' => 'leak'])), 'snapshot allowlist rejects extra keys');

$events = [];
register_hook('birkly_user_role_changed', static function (...$args) use (&$events): void {
    $events[] = ['event' => 'role_changed', 'args' => $args];
});
register_hook('birkly_user_deleted', static function (...$args) use (&$events): void {
    $events[] = ['event' => 'user_deleted', 'args' => $args];
});
register_hook('birkly_role_changed', static function (...$args) use (&$events): void {
    $events[] = ['event' => 'role_changed_role', 'args' => $args];
});

// Admin path: role change fires once
$events = [];
$userBefore = $storage->read($human['id'] . '.json');
$userAfter = $userBefore;
$userAfter['role'] = 'editor';
c33_assert(
    birkly_human_user_persist($storage, $human['id'], $userAfter, $userBefore, $c33ContextAdmin),
    'persist role change ok'
);
c33_assert(count($events) === 1 && $events[0]['event'] === 'role_changed', 'role change fires once');
c33_assert($events[0]['args'][0] === $human['id'], 'role change user id');
c33_assert($events[0]['args'][1] === 'author' && $events[0]['args'][2] === 'editor', 'role change old/new');
c33_assert($events[0]['args'][3]['channel'] === 'admin', 'role change channel');

// Email-only update fires nothing
$events = [];
$userBefore = $storage->read($human['id'] . '.json');
$userAfter = $userBefore;
$userAfter['email'] = 'author2@test.example';
c33_assert(birkly_human_user_persist($storage, $human['id'], $userAfter, $userBefore, $c33ContextAdmin), 'persist email ok');
c33_assert($events === [], 'email-only update fires no hook');

// Failed write fires nothing
$events = [];
$failStorage = new C33WriteFailStorage($storage);
$userBefore = $storage->read($human['id'] . '.json');
$userAfter = $userBefore;
$userAfter['role'] = 'viewer';
c33_assert(!birkly_human_user_persist($failStorage, $human['id'], $userAfter, $userBefore, $c33ContextAdmin), 'failed persist');
c33_assert($events === [], 'failed write fires no hook');
c33_assert(($storage->read($human['id'] . '.json')['role'] ?? '') === 'editor', 'failed write leaves file unchanged');

// Delete user
$events = [];
$userBefore = $storage->read($human['id'] . '.json');
c33_assert(birkly_human_user_remove($storage, $human['id'], $userBefore, $c33ContextAdmin), 'delete user');
c33_assert(count($events) === 1 && $events[0]['event'] === 'user_deleted', 'delete fires once');
$deletedSnap = $events[0]['args'][1];
c33_assert(birkly_rights_cap_assert_snapshot_allowlist($deletedSnap), 'delete snapshot allowlist');
c33_assert($deletedSnap['email'] === 'author2@test.example', 'delete snapshot email');

// AI agent user: no hooks
file_put_contents($tmpdir . '/users/ai_deadbeef.json', json_encode([
    'id' => 'ai_deadbeef',
    'type' => 'ai',
    'email' => 'bot@ai.birkly',
    'role' => 'admin',
    'password' => 'not-used',
], JSON_THROW_ON_ERROR));
$events = [];
$agentBefore = $storage->read('ai_deadbeef.json');
$agentAfter = $agentBefore;
$agentAfter['role'] = 'viewer';
c33_assert(birkly_human_user_persist($storage, 'ai_deadbeef', $agentAfter, $agentBefore, $c33ContextAdmin), 'agent persist file');
c33_assert($events === [], 'agent role change does not fire hook');

// Role update with permission change
$roles = birkly_default_roles();
$roles[] = [
    'id' => 'custom-c33',
    'name' => 'Custom',
    'permissions' => ['collections' => ['view', 'edit']],
];
$rolesStorage = new Storage($tmpdir . '/settings');
$rolesStorage->write('roles.json', $roles);

$events = [];
$before = null;
foreach ($roles as $r) {
    if (($r['id'] ?? '') === 'custom-c33') {
        $before = $r;
        break;
    }
}
$after = $before;
$after['permissions'] = ['collections' => ['view']];
$roles[4] = $after;
c33_assert($rolesStorage->write('roles.json', $roles), 'roles write');
birkly_rights_cap_after_role_saved('custom-c33', $before, $after, $c33ContextAdmin);
c33_assert(count($events) === 1, 'role permissions change fires once');
$roleArgs = $events[0]['args'];
c33_assert($roleArgs[0] === 'custom-c33', 'role hook id');
c33_assert(!array_key_exists('description', $roleArgs[1] ?? []) && !array_key_exists('description', $roleArgs[2] ?? []), 'role hook slices omit description');
c33_assert(isset($roleArgs[1]['permissions']) && isset($roleArgs[2]['permissions']), 'role hook has permission slices');
c33_assert($roleArgs[3]['channel'] === 'admin', 'role hook context channel');

// Role description-only: no hook
$events = [];
$afterName = $after;
$afterName['description'] = 'still custom';
birkly_rights_cap_after_role_saved('custom-c33', $after, $afterName, $c33ContextAdmin);
c33_assert($events === [], 'role non-permission change silent');

// Live-like roles: UI-shaped no-op save (missing plugin_access vs explicit mode all)
foreach (birkly_default_roles() as $defaultRole) {
    $events = [];
    $existing = $defaultRole;
    $incoming = $existing;
    $incoming['plugin_access'] = ['mode' => 'all'];
    $sanitized = birkly_sanitize_role_for_save($incoming, $existing);
    birkly_rights_cap_after_role_saved(
        (string) $existing['id'],
        $existing,
        $sanitized,
        $c33ContextAdmin
    );
    c33_assert($events === [], 'no-op save for default role ' . ($existing['id'] ?? ''));
}

// Unknown role id update must not fire (before null)
$events = [];
$ghostAfter = [
    'id' => 'does-not-exist',
    'name' => 'Ghost',
    'permissions' => ['collections' => ['view']],
    'plugin_access' => ['mode' => 'all'],
];
birkly_rights_cap_after_role_saved('does-not-exist', null, $ghostAfter, $c33ContextAdmin);
c33_assert($events === [], 'update missing role does not fire hook');

// Role delete
$events = [];
birkly_rights_cap_after_role_saved('custom-c33', $after, null, $c33ContextAdmin);
c33_assert(count($events) === 1 && $events[0]['args'][2] === null, 'role delete after null');

// Throwing listener does not break persist
$human2 = [
    'id' => md5('editor@test.example'),
    'email' => 'editor@test.example',
    'name' => 'Editor',
    'role' => 'editor',
    'password' => password_hash('secret', PASSWORD_DEFAULT),
    'created_at' => '2026-01-01T00:00:00+00:00',
];
file_put_contents($tmpdir . '/users/' . $human2['id'] . '.json', json_encode($human2, JSON_THROW_ON_ERROR));
register_hook('birkly_user_role_changed', static function (): void {
    throw new RuntimeException('listener boom');
});
$userBefore = $storage->read($human2['id'] . '.json');
$userAfter = $userBefore;
$userAfter['role'] = 'viewer';
c33_assert(birkly_human_user_persist($storage, $human2['id'], $userAfter, $userBefore, $c33ContextAdmin), 'persist survives throwing listener');
c33_assert(($storage->read($human2['id'] . '.json')['role'] ?? '') === 'viewer', 'file saved despite listener throw');

// Permission helper
require_once $root . '/tests/fixtures/c3_fixture/plugin.php';
$fixtureDir = $root . '/tests/fixtures/c3_fixture';
$fixtureMeta = json_decode((string) file_get_contents($fixtureDir . '/plugin.json'), true);
$GLOBALS['birkly_plugins'] = [
    'c3_fixture' => [
        'id' => 'c3_fixture',
        'path' => $fixtureDir,
        'name' => 'C3 fixture',
        'active' => true,
        'role_permissions' => $fixtureMeta['role_permissions'],
    ],
];
file_put_contents($tmpdir . '/settings/roles.json', json_encode(array_merge(birkly_default_roles(), [[
    'id' => 'custom-cap',
    'name' => 'Cap custom',
    'permissions' => ['collections' => ['view', 'edit', 'create', 'delete']],
    'plugin_role_permissions' => [
        'c3_fixture' => [
            'c3_fixture.view' => true,
            'c3_fixture.edit' => false,
        ],
    ],
]]), JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT));
file_put_contents($tmpdir . '/users/' . md5('cap@test.example') . '.json', json_encode([
    'id' => md5('cap@test.example'),
    'email' => 'cap@test.example',
    'name' => 'Cap',
    'role' => 'custom-cap',
    'password' => password_hash('x', PASSWORD_DEFAULT),
], JSON_THROW_ON_ERROR));

$check = birkly_user_permission_check(md5('cap@test.example'), ['c3_fixture.view', 'c3_fixture.edit', 'manage_content']);
c33_assert($check['c3_fixture.view'] === true, 'helper view cap true');
c33_assert($check['c3_fixture.edit'] === false, 'helper edit cap false explicit');
c33_assert(!isset($check['_user_missing']), 'helper existing user');
$missing = birkly_user_permission_check('not-a-user', ['read']);
c33_assert($missing['_user_missing'] === true && $missing['read'] === false, 'helper missing user');

$userPermId = md5('directperm@test.example');
file_put_contents($tmpdir . '/users/' . $userPermId . '.json', json_encode([
    'id' => $userPermId,
    'email' => 'directperm@test.example',
    'name' => 'Direct perm',
    'role' => 'viewer',
    'permissions' => ['manage_content'],
    'password' => password_hash('x', PASSWORD_DEFAULT),
], JSON_THROW_ON_ERROR));
$direct = birkly_user_permission_check($userPermId, ['manage_content', 'manage_users']);
c33_assert($direct['manage_content'] === true, 'helper user-level permission grant');
c33_assert($direct['manage_users'] === false, 'helper user-level does not grant unrelated');

// MCP + ai_approval channel wiring via handlers
$events = [];
$GLOBALS['birkly_hooks'] = [];
register_hook('birkly_user_role_changed', static function (...$args) use (&$events): void {
    $events[] = $args;
});
require_once $root . '/core/cms_mcp_handlers.php';
$_SESSION['user'] = ['id' => 'mcp-admin', 'email' => 'mcp@test', 'role' => 'admin'];
$aiUser = ['id' => 'mcp-admin', 'email' => 'mcp@test', 'role' => 'admin'];
$targetId = md5('mcp-target@test.example');
file_put_contents($tmpdir . '/users/' . $targetId . '.json', json_encode([
    'id' => $targetId,
    'email' => 'mcp-target@test.example',
    'name' => 'MCP Target',
    'role' => 'author',
    'password' => password_hash('x', PASSWORD_DEFAULT),
], JSON_THROW_ON_ERROR));
$resp = cms_mcp_handler_users('update', ['id' => $targetId, 'updates' => ['role' => 'viewer']], $aiUser);
c33_assert(($resp['status'] ?? '') === 'ok', 'mcp update user ok');
c33_assert(count($events) === 1 && $events[0][3]['channel'] === 'mcp', 'mcp update fires once');

$events = [];
$GLOBALS['birkly_hooks']['birkly_user_deleted'] = [];
register_hook('birkly_user_deleted', static function (...$args) use (&$events): void {
    $events[] = $args;
});
$target2 = md5('mcp-target2@test.example');
file_put_contents($tmpdir . '/users/' . $target2 . '.json', json_encode([
    'id' => $target2,
    'email' => 'mcp-target2@test.example',
    'name' => 'MCP Target 2',
    'role' => 'author',
    'password' => password_hash('x', PASSWORD_DEFAULT),
], JSON_THROW_ON_ERROR));
cms_mcp_handler_users('delete', ['id' => $target2], $aiUser);
c33_assert(count($events) === 1 && $events[0][2]['channel'] === 'mcp', 'mcp delete fires once');

// ai_approval execute path
$_SESSION['user'] = ['id' => 'approver', 'email' => 'approver@test', 'role' => 'admin'];
$events = [];
$GLOBALS['birkly_hooks'] = [];
register_hook('birkly_user_role_changed', static function (...$args) use (&$events): void {
    $events[] = $args;
});
$GLOBALS['__HARU_INTERNAL_CALL'] = true;
require_once $root . '/api/ai_approvals.php';
$approvalUser = md5('approval@test.example');
file_put_contents($tmpdir . '/users/' . $approvalUser . '.json', json_encode([
    'id' => $approvalUser,
    'email' => 'approval@test.example',
    'name' => 'Approval',
    'role' => 'viewer',
    'password' => password_hash('x', PASSWORD_DEFAULT),
], JSON_THROW_ON_ERROR));
$exec = executeUpdateUser(['id' => $approvalUser, 'role' => 'author'], null, null);
c33_assert(($exec['success'] ?? false) === true, 'ai approval update user');
c33_assert(count($events) === 1 && $events[0][3]['channel'] === 'ai_approval', 'ai approval channel');

// AI agent records: approvals still mutate; hooks stay silent
$events = [];
$GLOBALS['birkly_hooks'] = [];
register_hook('birkly_user_role_changed', static function (...$args) use (&$events): void {
    $events[] = $args;
});
register_hook('birkly_user_deleted', static function (...$args) use (&$events): void {
    $events[] = $args;
});
$agentUpdate = executeUpdateUser(['id' => 'ai_deadbeef', 'name' => 'Renamed bot'], null, null);
c33_assert(($agentUpdate['success'] ?? false) === true, 'ai approval updates agent user');
c33_assert($events === [], 'ai approval agent update fires no hook');
$agentDelete = executeDeleteUser(['id' => 'ai_deadbeef'], null, null);
c33_assert(($agentDelete['success'] ?? false) === true, 'ai approval deletes agent user');
c33_assert($events === [], 'ai approval agent delete fires no hook');
c33_assert($storage->read('ai_deadbeef.json') === null, 'agent file removed');

echo "rights_cap_hooks_test: PASS\n";