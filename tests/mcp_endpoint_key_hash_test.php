<?php
/**
 * Inbound MCP endpoint keys are stored hashed; plain keys still authenticate until migrated.
 */

declare(strict_types=1);

$root = dirname(__DIR__);
require_once $root . '/core/birkly_paths.php';

$testRoot = sys_get_temp_dir() . '/birkly-mcp-key-hash-' . uniqid();
mkdir($testRoot . '/settings', 0755, true);
mkdir($testRoot . '/logs', 0755, true);
$GLOBALS['__birkly_project_root'] = $testRoot;

require_once $root . '/core/mcp_endpoints.php';

$failures = 0;

function mcp_key_assert(string $name, bool $ok, string $detail = ''): void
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

$plainLegacy = bin2hex(random_bytes(32));
file_put_contents(
    $testRoot . '/settings/mcp_endpoints.json',
    json_encode([
        'version' => 1,
        'legacy_dual_resolve_until' => null,
        'endpoints' => [[
            'id' => 'mcp_ep_legacy',
            'name' => 'Legacy',
            'role' => 'viewer',
            'status' => 'active',
            'mcp_api_key' => $plainLegacy,
            'previous_mcp_api_key' => null,
            'previous_key_expires_at' => null,
            'failed_auth_count' => 0,
            'locked_until' => null,
        ]],
    ], JSON_THROW_ON_ERROR)
);

$legacyEndpoint = birkly_mcp_find_endpoint('mcp_ep_legacy');
mcp_key_assert('legacy plain key still authenticates', birkly_mcp_key_matches_endpoint($legacyEndpoint ?? [], $plainLegacy));

$raw = json_decode((string) file_get_contents($testRoot . '/settings/mcp_endpoints.json'), true);
$stored = $raw['endpoints'][0] ?? [];
mcp_key_assert('legacy migrated to hash on load', !empty($stored['mcp_api_key_hash']));
mcp_key_assert('legacy plain removed from disk', empty($stored['mcp_api_key']));
mcp_key_assert('suffix stored', strlen((string) ($stored['mcp_api_key_suffix'] ?? '')) === 4);

$created = birkly_mcp_create_endpoint(['name' => 'New endpoint', 'role' => 'editor'], 'test');
$plainCreated = (string) ($created['mcp_api_key'] ?? '');
mcp_key_assert('create returns plain key once', strlen($plainCreated) === 64);

$list = birkly_mcp_list_endpoints();
$listed = null;
foreach ($list as $row) {
    if (($row['id'] ?? '') === ($created['id'] ?? '')) {
        $listed = $row;
        break;
    }
}
mcp_key_assert('list hides hash', $listed !== null && !isset($listed['mcp_api_key_hash']));
mcp_key_assert('list shows suffix', ($listed['mcp_api_key_suffix'] ?? '') === substr($plainCreated, -4));

$onDisk = json_decode((string) file_get_contents($testRoot . '/settings/mcp_endpoints.json'), true);
$onDiskEp = null;
foreach ($onDisk['endpoints'] as $row) {
    if (($row['id'] ?? '') === $created['id']) {
        $onDiskEp = $row;
        break;
    }
}
mcp_key_assert('disk stores hash not plain', $onDiskEp !== null && !empty($onDiskEp['mcp_api_key_hash']) && empty($onDiskEp['mcp_api_key']));
mcp_key_assert(
    'disk stores sha256 hash',
    $onDiskEp !== null && preg_match('/^[a-f0-9]{64}$/i', (string) ($onDiskEp['mcp_api_key_hash'] ?? '')) === 1
);
mcp_key_assert('auth works after hash', birkly_mcp_resolve_endpoint_by_key($plainCreated) !== null);

$bcryptPlain = bin2hex(random_bytes(32));
$bcryptHash = password_hash($bcryptPlain, PASSWORD_BCRYPT, ['cost' => 12]);
$onDisk = json_decode((string) file_get_contents($testRoot . '/settings/mcp_endpoints.json'), true);
$onDisk['endpoints'][] = [
    'id' => 'mcp_ep_bcrypt',
    'name' => 'Bcrypt legacy',
    'role' => 'viewer',
    'status' => 'active',
    'mcp_api_key_hash' => $bcryptHash,
    'mcp_api_key_suffix' => substr($bcryptPlain, -4),
    'previous_key_expires_at' => null,
    'failed_auth_count' => 0,
    'locked_until' => null,
];
file_put_contents($testRoot . '/settings/mcp_endpoints.json', json_encode($onDisk, JSON_THROW_ON_ERROR));
mcp_key_assert('bcrypt key still authenticates', birkly_mcp_resolve_endpoint_by_key($bcryptPlain) !== null);
$afterBcrypt = json_decode((string) file_get_contents($testRoot . '/settings/mcp_endpoints.json'), true);
$bcryptEp = null;
foreach (($afterBcrypt['endpoints'] ?? []) as $row) {
    if (($row['id'] ?? '') === 'mcp_ep_bcrypt') {
        $bcryptEp = $row;
        break;
    }
}
mcp_key_assert(
    'bcrypt upgraded to sha256 on success',
    $bcryptEp !== null
        && preg_match('/^[a-f0-9]{64}$/i', (string) ($bcryptEp['mcp_api_key_hash'] ?? '')) === 1
        && !str_starts_with((string) ($bcryptEp['mcp_api_key_hash'] ?? ''), '$2')
);

$rotated = birkly_mcp_rotate_endpoint_key((string) $created['id']);
$newPlain = (string) ($rotated['mcp_api_key'] ?? '');
mcp_key_assert('rotate returns new plain key', strlen($newPlain) === 64 && $newPlain !== $plainCreated);
mcp_key_assert('old key in grace period', birkly_mcp_resolve_endpoint_by_key($plainCreated) !== null);
mcp_key_assert('new key works', birkly_mcp_resolve_endpoint_by_key($newPlain) !== null);

// cleanup
$it = new RecursiveIteratorIterator(
    new RecursiveDirectoryIterator($testRoot, RecursiveDirectoryIterator::SKIP_DOTS),
    RecursiveIteratorIterator::CHILD_FIRST
);
foreach ($it as $file) {
    $file->isDir() ? rmdir($file->getRealPath()) : unlink($file->getRealPath());
}
rmdir($testRoot);

echo "\nmcp_endpoint_key_hash_test: " . ($failures === 0 ? "PASS\n" : "FAIL ($failures)\n");
exit($failures === 0 ? 0 : 1);