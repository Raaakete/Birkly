<?php

declare(strict_types=1);

/**
 * Role matrix checks for tightened admin API permissions (delete / manage_settings).
 */

$root = dirname(__DIR__);
$errors = [];

// Fresh checkouts may not define BIRKLY_SECRETS_KEY; secret_box warnings would pollute API stdout.
putenv('BIRKLY_SECRETS_KEY=' . bin2hex(random_bytes(32)));

function arm_fail(string $message, array &$errors): void
{
    $errors[] = $message;
    fwrite(STDERR, "FAIL $message\n");
}

/**
 * @param array<string, mixed>|null $user
 */
function arm_run_api(
    string $root,
    string $scriptRel,
    array $get,
    string $body,
    ?array $user,
    ?string $projectRoot = null
): string
{
    $runner = tempnam(sys_get_temp_dir(), 'arm_api');
    if ($runner === false) {
        throw new RuntimeException('tempnam failed');
    }
    $script = $runner . '.php';
    rename($runner, $script);
    $rootExport = var_export($root, true);
    $getExport = var_export($get, true);
    $bodyExport = var_export($body, true);
    $userExport = var_export($user, true);
    $scriptExport = var_export($scriptRel, true);
    $basename = basename($scriptRel);
    $bodyGlobal = match ($basename) {
        'discovery.php' => '__birkly_discovery_test_raw_body',
        'webmcp.php' => '__birkly_webmcp_test_raw_body',
        'content.php' => '__birkly_content_test_raw_body',
        default => '',
    };
    $bodyGlobalExport = var_export($bodyGlobal, true);
    $componentsBody = $basename === 'components.php'
        ? "\$GLOBALS['__components_test_raw_body'] = {$bodyExport};"
        : '';
    $projectExport = var_export($projectRoot, true);
    $projectBootstrap = $projectRoot !== null
        ? "\$GLOBALS['__birkly_project_root'] = {$projectExport};"
        : '';

    file_put_contents($script, <<<PHP
<?php
\$_GET = {$getExport};
\$_POST = [];
\$_SERVER['REQUEST_METHOD'] = 'POST';
\$_SERVER['SCRIPT_NAME'] = '/api/' . basename({$scriptExport});
\$root = {$rootExport};
{$projectBootstrap}
require_once \$root . '/api/session.php';
haru_secure_session_start();
\$user = {$userExport};
if (is_array(\$user)) {
    \$_SESSION['user'] = \$user;
    \$_SESSION['csrf_token'] = 'arm-csrf';
    \$_SESSION['last_activity'] = time();
}
\$bodyGlobal = {$bodyGlobalExport};
if (\$bodyGlobal !== '') {
    \$GLOBALS[\$bodyGlobal] = {$bodyExport};
}
{$componentsBody}
require \$root . '/' . {$scriptExport};
PHP);

    $descriptors = [['pipe', 'r'], ['pipe', 'w'], ['pipe', 'w']];
    $proc = proc_open([PHP_BINARY, $script], $descriptors, $pipes, $root . '/api');
    if (!is_resource($proc)) {
        @unlink($script);
        throw new RuntimeException('proc_open failed');
    }
    if ($body !== '') {
        fwrite($pipes[0], $body);
    }
    fclose($pipes[0]);
    $out = stream_get_contents($pipes[1]) . stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    proc_close($proc);
    @unlink($script);

    return is_string($out) ? $out : '';
}

function arm_forbidden(string $output): bool
{
    return stripos($output, 'Forbidden') !== false
        || stripos($output, 'Unauthorized') !== false;
}

/**
 * @return array<string, mixed>|null
 */
function arm_decode_json(string $output): ?array
{
    $trim = trim($output);
    if ($trim === '') {
        return null;
    }
    $decoded = json_decode($trim, true);
    if (is_array($decoded)) {
        return $decoded;
    }
    if (preg_match('/\{[\s\S]*\}\s*$/', $trim, $matches) === 1) {
        $decoded = json_decode($matches[0], true);

        return is_array($decoded) ? $decoded : null;
    }

    return null;
}

$viewer = [
    'id' => 'arm-viewer',
    'email' => 'viewer@test.local',
    'role' => 'viewer',
    'permissions' => ['read', 'read_media'],
];
$author = [
    'id' => 'arm-author',
    'email' => 'author@test.local',
    'role' => 'author',
    'permissions' => ['read', 'read_media', 'manage_content'],
];
$editor = [
    'id' => 'arm-editor',
    'email' => 'editor@test.local',
    'role' => 'editor',
    'permissions' => ['read', 'read_media', 'manage_content', 'delete', 'manage_plugins'],
];
$admin = [
    'id' => 'arm-admin',
    'email' => 'admin@test.local',
    'role' => 'admin',
    'permissions' => ['*'],
];

$project = sys_get_temp_dir() . '/birkly-arm-settings-' . bin2hex(random_bytes(4));
mkdir($project . '/settings', 0755, true);

try {
    // delete_collection — author denied, editor allowed past auth (may 404 without data)
    $authorDeleteCol = arm_run_api(
        $root,
        'api/content.php',
        ['action' => 'delete_collection'],
        json_encode(['action' => 'delete_collection', '_csrf' => 'arm-csrf', 'id' => 'col-missing'], JSON_THROW_ON_ERROR),
        $author
    );
    if (!arm_forbidden($authorDeleteCol)) {
        arm_fail('author delete_collection must be forbidden: ' . $authorDeleteCol, $errors);
    }

    $editorDeleteCol = arm_run_api(
        $root,
        'api/content.php',
        ['action' => 'delete_collection'],
        json_encode(['action' => 'delete_collection', '_csrf' => 'arm-csrf', 'id' => 'col-missing'], JSON_THROW_ON_ERROR),
        $editor
    );
    if (arm_forbidden($editorDeleteCol)) {
        arm_fail('editor delete_collection must pass delete gate: ' . $editorDeleteCol, $errors);
    }

    // components delete — author denied
    $authorCompDelete = arm_run_api(
        $root,
        'api/components.php',
        ['action' => 'delete', 'slug' => 'nope'],
        json_encode(['slug' => 'nope', '_csrf' => 'arm-csrf'], JSON_THROW_ON_ERROR),
        $author
    );
    if (!arm_forbidden($authorCompDelete)) {
        arm_fail('author components delete must be forbidden: ' . $authorCompDelete, $errors);
    }

    // discovery save — viewer/author denied; admin allowed (temp project root)
    foreach (['viewer' => $viewer, 'author' => $author] as $label => $user) {
        $out = arm_run_api(
            $root,
            'api/discovery.php',
            [],
            json_encode([
                'action' => 'save_pack',
                '_csrf' => 'arm-csrf',
                'pack' => 'agent_guide',
                'patch' => ['delivery' => ['mode' => 'manual']],
            ], JSON_THROW_ON_ERROR),
            $user,
            $project
        );
        if (!arm_forbidden($out)) {
            arm_fail("$label discovery save_pack must be forbidden: $out", $errors);
        }
    }

    $adminDiscSave = arm_run_api(
        $root,
        'api/discovery.php',
        [],
        json_encode([
            'action' => 'save_pack',
            '_csrf' => 'arm-csrf',
            'pack' => 'agent_guide',
            'patch' => ['delivery' => ['mode' => 'manual']],
        ], JSON_THROW_ON_ERROR),
        $admin,
        $project
    );
    $adminDiscJson = arm_decode_json($adminDiscSave);
    if (!is_array($adminDiscJson) || ($adminDiscJson['status'] ?? '') !== 'ok') {
        arm_fail('admin discovery save_pack should succeed: ' . $adminDiscSave, $errors);
    }

    // webmcp save — viewer denied, admin ok
    $viewerWmSave = arm_run_api(
        $root,
        'api/webmcp.php',
        [],
        json_encode(['action' => 'save', '_csrf' => 'arm-csrf', 'config' => ['enabled' => true]], JSON_THROW_ON_ERROR),
        $viewer
    );
    if (!arm_forbidden($viewerWmSave)) {
        arm_fail('viewer webmcp save must be forbidden: ' . $viewerWmSave, $errors);
    }

    // domain list — author denied
    $authorDomain = arm_run_api(
        $root,
        'api/domain_management.php',
        ['action' => 'list_domains'],
        json_encode(['action' => 'list_domains'], JSON_THROW_ON_ERROR),
        $author
    );
    if (!arm_forbidden($authorDomain)) {
        arm_fail('author domain_management list must be forbidden: ' . $authorDomain, $errors);
    }

    // cloud_account unlink — viewer denied
    $viewerUnlink = arm_run_api(
        $root,
        'api/cloud_account.php',
        ['action' => 'unlink'],
        json_encode(['action' => 'unlink', '_csrf' => 'arm-csrf'], JSON_THROW_ON_ERROR),
        $viewer
    );
    if (!arm_forbidden($viewerUnlink)) {
        arm_fail('viewer cloud_account unlink must be forbidden: ' . $viewerUnlink, $errors);
    }

    // get_users — viewer rows omit email/role when humans exist
    $usersDir = $root . '/users';
    $probeUserFile = $usersDir . '/arm-probe-human.json';
    $hadProbe = !is_file($probeUserFile);
    if ($hadProbe) {
        if (!is_dir($usersDir)) {
            mkdir($usersDir, 0755, true);
        }
        file_put_contents($probeUserFile, json_encode([
            'id' => 'arm-human-1',
            'email' => 'human@arm.test',
            'name' => 'ARM Human',
            'role' => 'editor',
            'password' => 'hashed',
        ], JSON_THROW_ON_ERROR));
    }
    $viewerUsers = arm_run_api($root, 'api/ai_connections.php', ['action' => 'get_users'], '', $viewer);
    $viewerUsersJson = arm_decode_json($viewerUsers);
    $firstUser = $viewerUsersJson['data']['users'][0] ?? null;
    if (!is_array($viewerUsersJson) || ($viewerUsersJson['status'] ?? '') !== 'ok' || !is_array($firstUser)) {
        arm_fail('viewer get_users should succeed: ' . $viewerUsers, $errors);
    } elseif (array_key_exists('email', $firstUser) || array_key_exists('role', $firstUser)) {
        arm_fail('viewer get_users must not include email or role', $errors);
    }

    $adminUsers = arm_run_api($root, 'api/ai_connections.php', ['action' => 'get_users'], '', $admin);
    $adminUsersJson = arm_decode_json($adminUsers);
    $adminFirst = $adminUsersJson['data']['users'][0] ?? null;
    if (!is_array($adminFirst) || !array_key_exists('email', $adminFirst) || !array_key_exists('role', $adminFirst)) {
        arm_fail('admin get_users should include email and role: ' . $adminUsers, $errors);
    }
    if ($hadProbe && is_file($probeUserFile)) {
        unlink($probeUserFile);
    }
} finally {
    if (is_dir($project)) {
        $iterator = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($project, FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::CHILD_FIRST
        );
        foreach ($iterator as $item) {
            if ($item->isDir()) {
                @rmdir($item->getPathname());
            } else {
                @unlink($item->getPathname());
            }
        }
        @rmdir($project);
    }
}

if ($errors !== []) {
    fwrite(STDERR, count($errors) . " failure(s)\n");
    exit(1);
}

echo "api_role_matrix_permissions_test ok\n";