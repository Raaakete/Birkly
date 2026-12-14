<?php
/**
 * migrate-mcp-endpoints migrates AI users that already have hashed MCP keys
 * (e.g. after Settings → AI hashed plain keys on load).
 */

declare(strict_types=1);

$root = dirname(__DIR__);
require_once $root . '/core/birkly_paths.php';

$testRoot = sys_get_temp_dir() . '/birkly-mcp-migrate-hashed-' . uniqid();
mkdir($testRoot . '/settings', 0755, true);
mkdir($testRoot . '/users', 0755, true);
mkdir($testRoot . '/logs', 0755, true);
$GLOBALS['__birkly_project_root'] = $testRoot;

require_once $root . '/core/mcp_endpoints.php';

$failures = 0;

function mig_hash_assert(string $name, bool $ok, string $detail = ''): void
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

$plainKey = bin2hex(random_bytes(32));
$aiId = 'ai_hashed_mig';

// Simulate "open AI settings" hashing the plain key first.
$user = [
    'id' => $aiId,
    'type' => 'ai',
    'name' => 'Hashed AI',
    'role' => 'editor',
    'status' => 'active',
    'provider' => 'openai',
    'mcp_api_key' => $plainKey,
];
birkly_mcp_migrate_ai_user_key_hashes($user);
mig_hash_assert('precondition: user hashed on load', empty($user['mcp_api_key']) && !empty($user['mcp_api_key_hash']));
file_put_contents($testRoot . '/users/' . $aiId . '.json', json_encode($user, JSON_THROW_ON_ERROR));

file_put_contents(
    $testRoot . '/settings/mcp_endpoints.json',
    json_encode([
        'version' => 1,
        'legacy_dual_resolve_until' => null,
        'endpoints' => [],
    ], JSON_THROW_ON_ERROR)
);

$result = birkly_mcp_migrate_from_ai_connections();
mig_hash_assert('migrated hashed AI user', ($result['migrated'] ?? 0) === 1, json_encode($result));

$store = birkly_mcp_load_store();
$ep = $store['endpoints'][0] ?? null;
mig_hash_assert(
    'endpoint stores same hash',
    is_array($ep)
        && hash_equals(strtolower((string) $ep['mcp_api_key_hash']), strtolower((string) $user['mcp_api_key_hash']))
        && empty($ep['mcp_api_key'])
);
mig_hash_assert(
    'endpoint keeps suffix',
    is_array($ep) && ($ep['mcp_api_key_suffix'] ?? '') === ($user['mcp_api_key_suffix'] ?? '')
);

// End grace so dual-resolve cannot mask a missing endpoint.
$store['legacy_dual_resolve_until'] = date('c', time() - 3600);
birkly_mcp_save_store($store);
mig_hash_assert('dual resolve inactive', birkly_mcp_legacy_dual_resolve_active() === false);

$resolved = birkly_mcp_resolve_actor_by_key($plainKey);
mig_hash_assert(
    'old key connects through new endpoint',
    is_array($resolved) && ($resolved['id'] ?? '') === ($ep['id'] ?? 'missing')
);

$again = birkly_mcp_migrate_from_ai_connections();
mig_hash_assert('re-run skips already migrated hash', ($again['migrated'] ?? -1) === 0 && ($again['skipped'] ?? 0) >= 1);

// cleanup
$it = new RecursiveIteratorIterator(
    new RecursiveDirectoryIterator($testRoot, RecursiveDirectoryIterator::SKIP_DOTS),
    RecursiveIteratorIterator::CHILD_FIRST
);
foreach ($it as $file) {
    $file->isDir() ? rmdir($file->getRealPath()) : unlink($file->getRealPath());
}
rmdir($testRoot);

echo "\nmcp_migrate_hashed_ai_user_test: " . ($failures === 0 ? "PASS\n" : "FAIL ($failures)\n");
exit($failures === 0 ? 0 : 1);
