<?php

declare(strict_types=1);

$testRoot = sys_get_temp_dir() . '/birkly-mcp-ml-write-' . uniqid();
mkdir($testRoot . '/content/collections/legal-pages/entries', 0755, true);

file_put_contents($testRoot . '/content/collections/legal-pages/collection.json', json_encode([
    'name' => 'Legal Pages',
    'slug' => 'legal-pages',
    'entry_method' => 'admin_only',
    'multilanguage' => [
        'enabled' => true,
        'languages' => ['en', 'de'],
    ],
], JSON_PRETTY_PRINT));

file_put_contents($testRoot . '/content/collections/legal-pages/schema.json', json_encode([
    'fields' => [
        ['name' => 'title', 'type' => 'text', 'label' => 'Title'],
        ['name' => 'body', 'type' => 'textarea', 'label' => 'Body'],
    ],
], JSON_PRETTY_PRINT));

$entryId = '21e42b1c6d5a80ab';
file_put_contents($testRoot . "/content/collections/legal-pages/entries/{$entryId}.json", json_encode([
    'id' => $entryId,
    'title' => 'Privacy policy',
    'slug' => 'privacy-policy',
    'status' => 'published',
    'version' => 1,
    'created_at' => '2026-01-01T00:00:00+00:00',
    'updated_at' => '2026-01-01T00:00:00+00:00',
    'en' => [
        'title' => 'Privacy policy',
        'body' => 'English body',
    ],
    'body' => 'stray-top-level-body',
], JSON_PRETTY_PRINT));

$GLOBALS['__birkly_project_root'] = $testRoot;
$GLOBALS['__HARU_INTERNAL_CALL'] = true;

require_once dirname(__DIR__) . '/api/ai_helpers.php';
require_once dirname(__DIR__) . '/api/ai_approvals.php';
require_once dirname(__DIR__) . '/core/cms_mcp_admin.php';
require_once dirname(__DIR__) . '/core/entry_storage.php';

$failures = 0;
$assert = static function (string $label, bool $ok, string $detail = '') use (&$failures): void {
    fwrite(STDOUT, $label . ': ' . ($ok ? "PASS\n" : "FAIL\n"));
    if (!$ok) {
        $failures++;
        if ($detail !== '') {
            fwrite(STDERR, '  ' . $detail . "\n");
        }
    }
};

$aiUser = ['id' => 'mcp_test', 'role' => 'admin', 'require_approval' => false];

$reject = executeUpdateEntry(
    birkly_ai_normalize_action_data('update_entry', [
        'collection' => 'legal-pages',
        'id' => $entryId,
        'body' => '',
    ]),
    $aiUser,
    null
);
$assert('top-level body rejected', ($reject['success'] ?? true) === false);

$ok = executeUpdateEntry(
    birkly_ai_normalize_action_data('update_entry', [
        'collection' => 'legal-pages',
        'id' => $entryId,
        'en' => ['body' => 'Updated EN body'],
    ]),
    $aiUser,
    null
);
$assert('language block update succeeds', ($ok['success'] ?? false) === true, json_encode($ok));
$written = $ok['data']['entry'] ?? [];
$assert('en body updated', ($written['en']['body'] ?? '') === 'Updated EN body');
$assert('no top-level body after en update', !array_key_exists('body', $written));

$versions = birkly_entry_list_version_numbers('legal-pages', $entryId);
$assert('version snapshot saved', $versions !== [] && in_array(1, $versions, true));

$unset = executeUpdateEntry(
    birkly_ai_normalize_action_data('update_entry', [
        'collection' => 'legal-pages',
        'id' => $entryId,
        'unset_fields' => ['body'],
    ]),
    $aiUser,
    null
);
$unsetEntry = $unset['data']['entry'] ?? [];
$assert('unset_fields removes stray top-level field', ($unset['success'] ?? false) === true && !array_key_exists('body', $unsetEntry));

$findReplace = cms_mcp_dispatch_admin('entries.find_replace', [
    'collection' => 'legal-pages',
    'find' => 'Updated',
    'replace' => 'Patched',
    'dry_run' => true,
], $aiUser);
$assert('find_replace dry-run via MCP', ($findReplace['status'] ?? '') === 'ok');

fwrite(STDOUT, "\ncms_mcp_multilang_entry_writes_test: " . ($failures === 0 ? "PASS\n" : "FAIL ($failures)\n"));
exit($failures === 0 ? 0 : 1);