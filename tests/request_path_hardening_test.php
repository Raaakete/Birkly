<?php

declare(strict_types=1);

/**
 * Request input → filesystem path hardening (public + admin families).
 */

$root = dirname(__DIR__);
require_once $root . '/core/request_path_guards.php';
require_once $root . '/core/media_storage.php';
require_once $root . '/core/cms_mcp_admin.php';

$failures = 0;

function rph_assert(string $label, bool $ok, string $detail = ''): void
{
    global $failures;
    if ($ok) {
        fwrite(STDOUT, "{$label}: PASS\n");
        return;
    }
    $failures++;
    fwrite(STDERR, "FAIL: {$label}" . ($detail !== '' ? " — {$detail}" : '') . "\n");
}

$evil = [
    '../settings',
    '..%2fsettings',
    '..\\settings',
    "foo\0bar",
    ['nested'],
];

foreach ($evil as $payload) {
    if (is_array($payload)) {
        rph_assert('scalar rejects array input', birkly_request_scalar_string($payload) === null);
        continue;
    }
    rph_assert('public collection rejects ' . json_encode($payload), !birkly_validate_public_collection_ref((string) $payload));
    rph_assert('content slug rejects ' . json_encode($payload), !birkly_validate_content_slug((string) $payload));
    rph_assert('entry id rejects ' . json_encode($payload), !birkly_validate_content_entry_id((string) $payload));
    rph_assert('media folder rejects ' . json_encode($payload), !birkly_validate_media_folder((string) $payload));
}

rph_assert('media resolve rejects traversal', birkly_resolve_media_folder_directory('../settings') === null);
rph_assert('media resolve allows nested', birkly_resolve_media_folder_directory('assets/logos') !== null);

$bait = $root . '/settings/rph_probe.json';
file_put_contents($bait, '{}');
$evilZip = $root . '/settings/rph_probe.json';
rph_assert('marketplace zip_path rejects outside cache', birkly_marketplace_resolve_explicit_zip_path($evilZip) === null);
@unlink($bait);

// admin_media createFolder (functions only)
$GLOBALS['__CMS_MCP_LOAD_FUNCTIONS_ONLY'] = true;
require_once $root . '/api/admin_media.php';
$_POST = ['name' => '../settings', '_csrf' => 'test'];
$GLOBALS['__CMS_MCP_DISPATCH'] = true;
$created = createFolder();
rph_assert('admin media createFolder rejects traversal', isset($created['error']));
unset($_POST, $GLOBALS['__CMS_MCP_DISPATCH']);

// admin_templates
$GLOBALS['__HARU_INTERNAL_CALL'] = true;
require_once $root . '/api/admin_templates.php';
$_GET = ['collection' => '../settings'];
$editor = getEntryEditorData();
rph_assert('admin templates rejects bad collection', ($editor['status'] ?? '') === 'error');
unset($_GET);

// ai_helpers context
require_once $root . '/api/ai_helpers.php';
$enriched = birkly_ai_enrich_page_context(['collection' => '../settings', 'entry_id' => '../x']);
rph_assert('ai context skips invalid collection', !isset($enriched['collection_name']));
@unlink($root . '/settings/' . 'rph_probe.json');

// MCP versions (regression)
$slug = 'rph-col-' . bin2hex(random_bytes(2));
$entryId = 'entry-' . bin2hex(random_bytes(2));
$collDir = $root . '/content/collections/' . $slug;
@mkdir($collDir . '/entries/' . $entryId . '/versions', 0755, true);
file_put_contents($collDir . '/collection.json', "{}");
file_put_contents($collDir . '/entries/' . $entryId . '.json', json_encode(['id' => $entryId, 'version' => 1]));
$aiUser = ['role' => 'admin', 'email' => 'a@test'];
$bad = cms_mcp_dispatch_admin('entries.versions', ['collection' => '../settings', 'entry_id' => 'x'], $aiUser);
rph_assert('MCP versions rejects bad collection', ($bad['status'] ?? '') === 'error');
$good = cms_mcp_dispatch_admin('entries.versions', ['collection' => $slug, 'entry_id' => $entryId], $aiUser);
rph_assert('MCP versions allows valid fixture', ($good['status'] ?? '') === 'ok');

// cleanup fixture
if (is_dir($collDir)) {
    $iter = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($collDir, RecursiveDirectoryIterator::SKIP_DOTS),
        RecursiveIteratorIterator::CHILD_FIRST
    );
    foreach ($iter as $item) {
        $item->isDir() ? @rmdir($item->getPathname()) : @unlink($item->getPathname());
    }
    @rmdir($collDir);
}

if ($failures > 0) {
    fwrite(STDERR, "request_path_hardening_test: {$failures} failure(s)\n");
    exit(1);
}

fwrite(STDOUT, "request_path_hardening_test: PASS\n");
exit(0);