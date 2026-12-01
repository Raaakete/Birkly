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
    'sub_collections' => [[
        'slug' => 'comments',
        'schema' => [
            'fields' => [
                ['name' => 'message', 'type' => 'textarea'],
                ['name' => 'name', 'type' => 'text'],
            ],
        ],
    ]],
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
require_once dirname(__DIR__) . '/core/entry_multilang.php';
require_once dirname(__DIR__) . '/core/sub_entry_save.php';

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

$fallbackFields = [
    ['name' => 'message', 'type' => 'textarea'],
    ['name' => 'name', 'type' => 'text'],
];
$fallback = birkly_entry_apply_multilang_fields(
    ['id' => 'x1'],
    ['title' => 'C', 'message' => 'Hi', 'name' => 'Ana'],
    $fallbackFields,
    ['en', 'da'],
    null,
    'x1'
);
$assert('primary-lang top-level fallback: en.message', ($fallback['en']['message'] ?? '') === 'Hi');
$assert('primary-lang top-level fallback: en.name', ($fallback['en']['name'] ?? '') === 'Ana');

mkdir($testRoot . '/content/collections/guestbook/entries', 0755, true);
file_put_contents($testRoot . '/content/collections/guestbook/collection.json', json_encode([
    'name' => 'Guestbook',
    'slug' => 'guestbook',
    'entry_method' => 'admin_only',
    'multilanguage' => ['enabled' => true, 'languages' => ['en', 'de']],
], JSON_PRETTY_PRINT));
file_put_contents($testRoot . '/content/collections/guestbook/schema.json', json_encode([
    'fields' => [
        ['name' => 'title', 'type' => 'text'],
        ['name' => 'message', 'type' => 'textarea'],
        ['name' => 'name', 'type' => 'text'],
    ],
], JSON_PRETTY_PRINT));

$parentId = 'parent_ml_01';
file_put_contents($testRoot . "/content/collections/legal-pages/entries/{$parentId}.json", json_encode([
    'id' => $parentId,
    'title' => 'Parent',
    'slug' => 'parent',
    'status' => 'published',
    'version' => 1,
    'created_at' => '2026-01-01T00:00:00+00:00',
    'updated_at' => '2026-01-01T00:00:00+00:00',
    'en' => ['title' => 'Parent'],
], JSON_PRETTY_PRINT));

$subPrepared = birkly_sub_entry_prepare_save_data(
    'legal-pages',
    'comments',
    $parentId,
    ['title' => 'Comment', 'name' => 'Ana', 'message' => 'Hello from public form', 'status' => 'published'],
    []
);
$assert('public sub-entry create maps top-level localized fields', ($subPrepared['en']['message'] ?? '') === 'Hello from public form');
$assert('public sub-entry create maps name', ($subPrepared['en']['name'] ?? '') === 'Ana');

$createMl = executeCreateEntry(
    birkly_ai_normalize_action_data('create_entry', [
        'collection' => 'guestbook',
        'title' => 'MCP comment',
        'message' => 'MCP top-level body',
        'name' => 'Bot',
        'status' => 'draft',
    ]),
    $aiUser,
    null
);
$created = $createMl['data']['entry'] ?? [];
$assert('MCP create_entry succeeds with top-level fields', ($createMl['success'] ?? false) === true, json_encode($createMl));
$assert('MCP create_entry stores en.message', ($created['en']['message'] ?? '') === 'MCP top-level body');
$assert('MCP create_entry stores en.name', ($created['en']['name'] ?? '') === 'Bot');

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

$unsetSlug = executeUpdateEntry(
    birkly_ai_normalize_action_data('update_entry', [
        'collection' => 'legal-pages',
        'id' => $entryId,
        'unset_fields' => ['slug'],
    ]),
    $aiUser,
    null
);
$assert('unset_fields refuses slug', ($unsetSlug['success'] ?? true) === false);

$unsetLang = executeUpdateEntry(
    birkly_ai_normalize_action_data('update_entry', [
        'collection' => 'legal-pages',
        'id' => $entryId,
        'unset_fields' => ['en'],
    ]),
    $aiUser,
    null
);
$assert('unset_fields refuses language block en', ($unsetLang['success'] ?? true) === false);
$afterLangAttempt = json_decode(
    (string) file_get_contents($testRoot . "/content/collections/legal-pages/entries/{$entryId}.json"),
    true
);
$assert('unset_fields never drops en block', is_array($afterLangAttempt['en'] ?? null));

$findReplace = cms_mcp_dispatch_admin('entries.find_replace', [
    'collection' => 'legal-pages',
    'find' => 'Updated',
    'replace' => 'Patched',
    'dry_run' => true,
], $aiUser);
$assert('find_replace dry-run via MCP', ($findReplace['status'] ?? '') === 'ok');

fwrite(STDOUT, "\ncms_mcp_multilang_entry_writes_test: " . ($failures === 0 ? "PASS\n" : "FAIL ($failures)\n"));
exit($failures === 0 ? 0 : 1);