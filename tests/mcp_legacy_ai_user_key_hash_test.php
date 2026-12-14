<?php
/**
 * Legacy AI-user MCP keys (users/*.json type=ai) are stored hashed like endpoint keys.
 * Plain keys still authenticate during dual-resolve, then the file holds only the hash.
 */

declare(strict_types=1);

$root = dirname(__DIR__);
require_once $root . '/core/birkly_paths.php';

$testRoot = sys_get_temp_dir() . '/birkly-mcp-legacy-ai-key-' . uniqid();
mkdir($testRoot . '/settings', 0755, true);
mkdir($testRoot . '/users', 0755, true);
mkdir($testRoot . '/logs', 0755, true);
$GLOBALS['__birkly_project_root'] = $testRoot;

require_once $root . '/core/mcp_endpoints.php';

$failures = 0;

function legacy_ai_key_assert(string $name, bool $ok, string $detail = ''): void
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
$aiId = 'ai_legacy_plain';
file_put_contents(
    $testRoot . '/users/' . $aiId . '.json',
    json_encode([
        'id' => $aiId,
        'type' => 'ai',
        'name' => 'Legacy AI',
        'role' => 'viewer',
        'status' => 'active',
        'mcp_api_key' => $plainKey,
        'provider' => 'openai',
    ], JSON_THROW_ON_ERROR)
);

file_put_contents(
    $testRoot . '/settings/mcp_endpoints.json',
    json_encode([
        'version' => 1,
        'legacy_dual_resolve_until' => date('c', time() + 86400),
        'endpoints' => [],
    ], JSON_THROW_ON_ERROR)
);

legacy_ai_key_assert('dual resolve active', birkly_mcp_legacy_dual_resolve_active() === true);

$resolved = birkly_mcp_resolve_actor_by_key($plainKey);
legacy_ai_key_assert('plain-key AI user still connects', is_array($resolved) && ($resolved['id'] ?? '') === $aiId);

$onDisk = json_decode((string) file_get_contents($testRoot . '/users/' . $aiId . '.json'), true);
legacy_ai_key_assert(
    'disk stores hash not plain after connect',
    is_array($onDisk)
        && empty($onDisk['mcp_api_key'])
        && !empty($onDisk['mcp_api_key_hash'])
        && preg_match('/^[a-f0-9]{64}$/i', (string) $onDisk['mcp_api_key_hash']) === 1
);
legacy_ai_key_assert(
    'suffix stored',
    is_array($onDisk) && ($onDisk['mcp_api_key_suffix'] ?? '') === substr($plainKey, -4)
);

$resolvedAgain = birkly_mcp_resolve_actor_by_key($plainKey);
legacy_ai_key_assert(
    'hashed key still authenticates',
    is_array($resolvedAgain) && ($resolvedAgain['id'] ?? '') === $aiId
);

$scrubbed = birkly_mcp_scrub_ai_user_keys($onDisk);
legacy_ai_key_assert('scrub removes plain', !isset($scrubbed['mcp_api_key']));
legacy_ai_key_assert('scrub removes hash', !isset($scrubbed['mcp_api_key_hash']));
legacy_ai_key_assert('scrub keeps suffix', ($scrubbed['mcp_api_key_suffix'] ?? '') === substr($plainKey, -4));

// Rotate path: apply hashed key helper (mirrors api/ai_connections.php rotate_mcp_key)
$rotatedPlain = birkly_mcp_generate_key();
birkly_mcp_apply_hashed_key($onDisk, 'mcp_api_key', $rotatedPlain);
file_put_contents($testRoot . '/users/' . $aiId . '.json', json_encode($onDisk, JSON_THROW_ON_ERROR));

legacy_ai_key_assert('old key rejected after rotate', birkly_mcp_resolve_actor_by_key($plainKey) === null);
legacy_ai_key_assert('rotated key connects', birkly_mcp_resolve_actor_by_key($rotatedPlain) !== null);

$afterRotate = json_decode((string) file_get_contents($testRoot . '/users/' . $aiId . '.json'), true);
legacy_ai_key_assert(
    'rotate leaves no plain key on disk',
    is_array($afterRotate) && empty($afterRotate['mcp_api_key']) && !empty($afterRotate['mcp_api_key_hash'])
);

// Eager migrate helper
$plain2 = bin2hex(random_bytes(32));
file_put_contents(
    $testRoot . '/users/ai_eager.json',
    json_encode([
        'id' => 'ai_eager',
        'type' => 'ai',
        'name' => 'Eager',
        'role' => 'viewer',
        'status' => 'active',
        'mcp_api_key' => $plain2,
    ], JSON_THROW_ON_ERROR)
);
$migratedCount = birkly_mcp_migrate_all_legacy_ai_user_keys();
legacy_ai_key_assert('eager migrate converts remaining plain keys', $migratedCount >= 1);
$eagerDisk = json_decode((string) file_get_contents($testRoot . '/users/ai_eager.json'), true);
legacy_ai_key_assert(
    'eager migrate leaves hash only',
    is_array($eagerDisk) && empty($eagerDisk['mcp_api_key']) && !empty($eagerDisk['mcp_api_key_hash'])
);

// Storage list('') must return the storage root (needed for legacy AI user scans).
$usersStorage = new Storage($testRoot . '/users');
$listed = $usersStorage->list('');
legacy_ai_key_assert(
    'storage list root includes AI user files',
    in_array($aiId . '.json', $listed, true) && in_array('ai_eager.json', $listed, true)
);

// AI connection create (BYOAI) does not mint an MCP key — inbound keys live on endpoints.
$createSrc = (string) file_get_contents($root . '/api/ai_connections.php');
legacy_ai_key_assert(
    'AI connection create does not set mcp_api_key',
    str_contains($createSrc, 'MCP keys are managed separately')
        && preg_match("/action === 'create'.*?\\\$aiUser = \\[(.*?)\\];/s", $createSrc, $m) === 1
        && !str_contains($m[1], 'mcp_api_key')
);

// cleanup
$it = new RecursiveIteratorIterator(
    new RecursiveDirectoryIterator($testRoot, RecursiveDirectoryIterator::SKIP_DOTS),
    RecursiveIteratorIterator::CHILD_FIRST
);
foreach ($it as $file) {
    $file->isDir() ? rmdir($file->getRealPath()) : unlink($file->getRealPath());
}
rmdir($testRoot);

echo "\nmcp_legacy_ai_user_key_hash_test: " . ($failures === 0 ? "PASS\n" : "FAIL ($failures)\n");
exit($failures === 0 ? 0 : 1);
