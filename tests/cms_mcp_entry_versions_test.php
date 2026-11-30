<?php
/**
 * MCP entries.versions / entries.diff must read collection + entry_id from JSON body.
 */

declare(strict_types=1);

$root = dirname(__DIR__);
require_once $root . '/core/cms_mcp_admin.php';

function assert_true(string $label, bool $condition, string $detail = ''): void
{
    if (!$condition) {
        fwrite(STDERR, "FAIL: {$label}" . ($detail !== '' ? " — {$detail}" : '') . "\n");
        exit(1);
    }
    fwrite(STDOUT, "{$label}: PASS\n");
}

$slug = 'mcp-versions-' . bin2hex(random_bytes(3));
$entryId = 'entry-' . bin2hex(random_bytes(4));
$collDir = $root . '/content/collections/' . $slug;
@mkdir($collDir, 0755, true);
file_put_contents($collDir . '/collection.json', json_encode(['name' => 'MCP versions', 'slug' => $slug], JSON_PRETTY_PRINT) . "\n");
$base = $collDir . '/entries/' . $entryId;
@mkdir($base . '/versions', 0755, true);

$entry = [
    'id' => $entryId,
    'title' => 'Version probe',
    'status' => 'published',
    'version' => 2,
    'updated_at' => '2026-01-01 12:00:00',
];
file_put_contents($collDir . '/entries/' . $entryId . '.json', json_encode($entry, JSON_PRETTY_PRINT) . "\n");
file_put_contents($base . '/versions/v1.json', json_encode(array_merge($entry, ['version' => 1, 'title' => 'Old title']), JSON_PRETTY_PRINT) . "\n");

$aiUser = ['id' => 'mcp-versions', 'role' => 'admin', 'email' => 'admin@test.local', 'name' => 'Admin'];

try {
    $missing = cms_mcp_dispatch_admin('entries.versions', [], $aiUser);
    assert_true(
        'empty body returns required-field error',
        ($missing['status'] ?? '') === 'error'
            && str_contains((string) ($missing['message'] ?? ''), 'required')
    );

    $list = cms_mcp_dispatch_admin('entries.versions', [
        'collection' => $slug,
        'entry_id' => $entryId,
    ], $aiUser);
    assert_true('versions list succeeds', ($list['status'] ?? '') === 'ok', json_encode($list));
    assert_true('versions include current', count($list['versions'] ?? []) >= 1);

    $diff = cms_mcp_dispatch_admin('entries.diff', [
        'collection' => $slug,
        'entry_id' => $entryId,
        'version1' => '1',
        'version2' => 'current',
    ], $aiUser);
    assert_true('version diff succeeds', ($diff['status'] ?? '') === 'ok', json_encode($diff));
} finally {
    if (is_dir($collDir)) {
        $iter = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($collDir, RecursiveDirectoryIterator::SKIP_DOTS),
            RecursiveIteratorIterator::CHILD_FIRST
        );
        foreach ($iter as $item) {
            if ($item->isDir()) {
                @rmdir($item->getPathname());
            } else {
                @unlink($item->getPathname());
            }
        }
        @rmdir($collDir);
    }
}

fwrite(STDOUT, "cms_mcp_entry_versions_test: PASS\n");