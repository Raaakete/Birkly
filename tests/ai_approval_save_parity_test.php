<?php
/**
 * Golden parity for ai_approvals executeCreateEntry / executeUpdateEntry (C1-2-0).
 *
 * Run: php tests/ai_approval_save_parity_test.php
 * Refresh: UPDATE_GOLDENS=1 php tests/ai_approval_save_parity_test.php
 */
declare(strict_types=1);

const AAP_ROOT = __DIR__ . '/..';
const AAP_FIXTURE = __DIR__ . '/fixtures/ai_approval_save_parity';
const AAP_GOLDEN_DIR = AAP_FIXTURE . '/golden';

$aapFailures = 0;
$aapUpdateGoldens = getenv('UPDATE_GOLDENS') === '1';

function aap_fail(string $msg): void
{
    global $aapFailures;
    $aapFailures++;
    fwrite(STDERR, "FAIL: {$msg}\n");
}

function aap_pass(string $msg): void
{
    echo "PASS: {$msg}\n";
}

function aap_deep_ksort(mixed $value): mixed
{
    if (!is_array($value)) {
        return $value;
    }
    if (array_is_list($value)) {
        $out = [];
        foreach ($value as $item) {
            $out[] = aap_deep_ksort($item);
        }

        return $out;
    }
    ksort($value);
    foreach ($value as $key => $nested) {
        $value[$key] = aap_deep_ksort($nested);
    }

    return $value;
}

function aap_normalize_value(mixed $value, int $depth = 0): mixed
{
    if ($depth > 24) {
        return '<max_depth>';
    }
    if (is_array($value)) {
        $out = [];
        foreach ($value as $k => $v) {
            $key = is_int($k) ? $k : (string) $k;
            if (in_array($key, ['created_at', 'updated_at'], true)) {
                $out[$key] = '<timestamp>';
                continue;
            }
            if (($key === 'id' || $key === 'entry_id') && is_string($v) && preg_match('/^[a-f0-9]{16}$/i', $v)) {
                $out[$key] = '<entry_id>';
                continue;
            }
            if ($key === 'slug' && is_string($v) && preg_match('/^[a-f0-9]{16}$/i', $v)) {
                $out[$key] = '<entry_id>';
                continue;
            }
            $out[$key] = aap_normalize_value($v, $depth + 1);
        }

        return $out;
    }

    return $value;
}

function aap_copy_tree(string $src, string $dest): void
{
    if (!is_dir($dest)) {
        mkdir($dest, 0775, true);
    }
    $iterator = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($src, FilesystemIterator::SKIP_DOTS),
        RecursiveIteratorIterator::SELF_FIRST
    );
    foreach ($iterator as $item) {
        $target = $dest . DIRECTORY_SEPARATOR . $iterator->getSubPathName();
        if ($item->isDir()) {
            if (!is_dir($target)) {
                mkdir($target, 0775, true);
            }
        } else {
            $parent = dirname($target);
            if (!is_dir($parent)) {
                mkdir($parent, 0775, true);
            }
            copy($item->getPathname(), $target);
        }
    }
}

function aap_rrmdir(string $dir): void
{
    if (!is_dir($dir)) {
        return;
    }
    foreach (scandir($dir) ?: [] as $item) {
        if ($item === '.' || $item === '..') {
            continue;
        }
        $path = $dir . '/' . $item;
        is_dir($path) ? aap_rrmdir($path) : @unlink($path);
    }
    @rmdir($dir);
}

function aap_compare_golden(string $name, array $actual): void
{
    global $aapUpdateGoldens;
    $normalized = aap_deep_ksort(aap_normalize_value($actual));
    $path = AAP_GOLDEN_DIR . '/' . $name . '.json';
    $encoded = json_encode($normalized, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE) . "\n";

    if ($aapUpdateGoldens) {
        if (!is_dir(AAP_GOLDEN_DIR)) {
            mkdir(AAP_GOLDEN_DIR, 0775, true);
        }
        file_put_contents($path, $encoded);
        aap_pass("updated golden {$name}");

        return;
    }

    if (!is_array(json_decode((string) @file_get_contents($path), true))) {
        aap_fail("missing or invalid golden {$name}");

        return;
    }
    $expected = json_decode((string) file_get_contents($path), true);
    if ($expected === $normalized) {
        aap_pass($name);
    } else {
        $diffPath = sys_get_temp_dir() . '/aap-diff-' . $name . '.json';
        file_put_contents($diffPath, $encoded);
        aap_fail("{$name} mismatch (wrote {$diffPath})");
    }
}

function aap_list_version_basenames(string $sandbox, string $collection, string $entryId): array
{
    $dir = $sandbox . '/content/collections/' . $collection . '/entries/' . $entryId . '/versions';
    if (!is_dir($dir)) {
        return [];
    }
    $names = [];
    foreach (glob($dir . '/v*.json') ?: [] as $file) {
        $names[] = basename($file);
    }
    sort($names);

    return $names;
}

function aap_reset_observability(): void
{
    $GLOBALS['__aap_hook_log'] = [];
    $GLOBALS['__aap_birkly_entry_saved'] = [];
    $GLOBALS['__birkly_webhook_test_log'] = [];
}

$sandbox = sys_get_temp_dir() . '/birkly-aap-' . getmypid();
aap_rrmdir($sandbox);
mkdir($sandbox . '/content/collections', 0775, true);
mkdir($sandbox . '/settings', 0775, true);
mkdir($sandbox . '/logs', 0775, true);
file_put_contents($sandbox . '/settings/plugins.json', '{}');
aap_copy_tree(AAP_FIXTURE . '/collections', $sandbox . '/content/collections');

$existingId = 'aapentry0000000001';
$entryDir = $sandbox . '/content/collections/aap_blog/entries';
mkdir($entryDir, 0775, true);
file_put_contents($entryDir . '/' . $existingId . '.json', json_encode([
    'id' => $existingId,
    'title' => 'Seed post',
    'body' => 'Original body',
    'slug' => 'seed-post',
    'status' => 'unpublished',
    'version' => 1,
    'created_at' => '2020-01-01T00:00:00+00:00',
    'updated_at' => '2020-01-01T00:00:00+00:00',
], JSON_PRETTY_PRINT));

$GLOBALS['__birkly_project_root'] = $sandbox;
putenv('BIRKLY_DATA=' . $sandbox);

require_once AAP_ROOT . '/core/plugins.php';

$GLOBALS['__aap_hook_log'] = [];
$GLOBALS['__aap_birkly_entry_saved'] = [];
$GLOBALS['__birkly_webhook_test_log'] = [];
$logHook = static function (string $name) {
    return static function (...$args) use ($name) {
        $GLOBALS['__aap_hook_log'][] = ['name' => $name, 'args' => $args];
    };
};
register_hook('before_entry_create', $logHook('before_entry_create'), 1);
add_filter('before_entry_create', static function ($data, string $collection) {
    $GLOBALS['__aap_hook_log'][] = ['name' => 'before_entry_create_filter', 'args' => [$data, $collection]];

    return $data;
}, 1);
add_filter('before_entry_save', static function ($data, string $collection) {
    $GLOBALS['__aap_hook_log'][] = ['name' => 'before_entry_save_filter', 'args' => [$data, $collection]];

    return $data;
}, 1);
register_hook('after_entry_save', $logHook('after_entry_save'), 1);
register_hook('birkly_entry_saved', static function ($payload): void {
    $GLOBALS['__aap_birkly_entry_saved'][] = $payload;
}, 1);

$GLOBALS['__HARU_INTERNAL_CALL'] = true;
require_once AAP_ROOT . '/api/ai_approvals.php';

$adminActor = ['id' => 'aap-admin-01', 'role' => 'admin', 'email' => 'admin@aap.test'];
$aiUser = ['id' => 'ai-bot-01', 'role' => 'ai', 'email' => 'ai@aap.test'];
$approvalId = 'aapapproval00000001';

// Approved create (real approval id → ai_approval origin)
aap_reset_observability();
$createResult = executeCreateEntry([
    'collection' => 'aap_blog',
    'title' => 'AI draft',
    'body' => 'Created by approval',
], $aiUser, $adminActor['id'], $approvalId);

$createId = (string) ($createResult['data']['entry_id'] ?? '');
$createStored = $createId !== ''
    ? json_decode((string) file_get_contents($entryDir . '/' . $createId . '.json'), true)
    : null;

aap_compare_golden('approved_create_entry', [
    'result_success' => (bool) ($createResult['success'] ?? false),
    'stored' => is_array($createStored) ? $createStored : null,
    'hooks' => $GLOBALS['__aap_hook_log'],
    'birkly_entry_saved' => $GLOBALS['__aap_birkly_entry_saved'],
    'webhooks' => $GLOBALS['__birkly_webhook_test_log'],
    'version_files' => $createId !== '' ? aap_list_version_basenames($sandbox, 'aap_blog', $createId) : [],
]);

// Approved update
aap_reset_observability();
$updateResult = executeUpdateEntry([
    'collection' => 'aap_blog',
    'id' => $existingId,
    'body' => 'Updated by approval',
    'title' => 'Seed post edited',
], $aiUser, $adminActor['id'], $approvalId);

$updateStored = json_decode((string) file_get_contents($entryDir . '/' . $existingId . '.json'), true);
$updateHooks = $GLOBALS['__aap_hook_log'];
$updateSaved = $GLOBALS['__aap_birkly_entry_saved'];
$updateWebhooks = $GLOBALS['__birkly_webhook_test_log'];

aap_compare_golden('approved_update_entry', [
    'result_success' => (bool) ($updateResult['success'] ?? false),
    'stored' => is_array($updateStored) ? $updateStored : null,
    'hooks' => $updateHooks,
    'birkly_entry_saved' => $updateSaved,
    'webhooks' => $updateWebhooks,
    'version_files' => aap_list_version_basenames($sandbox, 'aap_blog', $existingId),
]);

// Approved flat multilang create
aap_reset_observability();
$i18nCreateResult = executeCreateEntry([
    'collection' => 'aap_i18n',
    'title' => 'AI approved post',
    'excerpt' => 'Flat excerpt for default language',
    'content' => 'Flat body for default language',
    'status' => 'unpublished',
], $aiUser, $adminActor['id'], $approvalId);

$i18nId = (string) ($i18nCreateResult['data']['entry_id'] ?? '');
$i18nStored = $i18nId !== ''
    ? json_decode((string) file_get_contents($sandbox . '/content/collections/aap_i18n/entries/' . $i18nId . '.json'), true)
    : null;

aap_compare_golden('approved_create_multilang_flat_fields', [
    'result_success' => (bool) ($i18nCreateResult['success'] ?? false),
    'stored' => is_array($i18nStored) ? $i18nStored : null,
]);

// Direct MCP create (no approval id)
aap_reset_observability();
$mcpCreateResult = executeCreateEntry([
    'collection' => 'aap_blog',
    'title' => 'MCP direct draft',
    'body' => 'Created via MCP write path',
    'status' => 'unpublished',
], $aiUser, $adminActor['id'], '', ['write_origin' => ['type' => 'mcp']]);

$mcpId = (string) ($mcpCreateResult['data']['entry_id'] ?? '');
$mcpStored = $mcpId !== ''
    ? json_decode((string) file_get_contents($entryDir . '/' . $mcpId . '.json'), true)
    : null;

aap_compare_golden('mcp_create_entry', [
    'result_success' => (bool) ($mcpCreateResult['success'] ?? false),
    'stored' => is_array($mcpStored) ? $mcpStored : null,
    'hooks' => $GLOBALS['__aap_hook_log'],
    'birkly_entry_saved' => $GLOBALS['__aap_birkly_entry_saved'],
    'webhooks' => $GLOBALS['__birkly_webhook_test_log'],
]);

// MCP validation message when required field missing on multilang collection
$mcpMissingContent = executeCreateEntry([
    'collection' => 'aap_i18n',
    'title' => 'Missing body',
    'excerpt' => 'Only excerpt',
    'status' => 'unpublished',
], $aiUser, $adminActor['id'], '', ['write_origin' => ['type' => 'mcp']]);

$expectedMissing = 'Missing required fields: content (en)';
if (($mcpMissingContent['success'] ?? true) !== false) {
    aap_fail('MCP create without content should fail');
} elseif (($mcpMissingContent['message'] ?? '') !== $expectedMissing) {
    aap_fail('MCP validation message expected "' . $expectedMissing . '", got "' . ($mcpMissingContent['message'] ?? '') . '"');
} else {
    aap_pass('mcp_missing_required_field_message');
}

if ($aapFailures > 0) {
    fwrite(STDERR, "\n{$aapFailures} ai_approval_save_parity failure(s)\n");
    exit(1);
}

echo "\nAll ai_approval_save_parity_test scenarios passed.\n";
exit(0);