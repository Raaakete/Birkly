<?php

declare(strict_types=1);

$testRoot = sys_get_temp_dir() . '/birkly-ai-pf-update-' . uniqid();
mkdir($testRoot . '/content/collections/demo/entries', 0755, true);
mkdir($testRoot . '/content/collections/member-assets/entries', 0755, true);
mkdir($testRoot . '/content/collections/data/entries', 0755, true);
mkdir($testRoot . '/data/private-files/files', 0750, true);
mkdir($testRoot . '/settings', 0755, true);
file_put_contents($testRoot . '/settings/plugins.json', '{}');

$root = dirname(__DIR__);
require_once $root . '/core/private_file_storage.php';

$GLOBALS['__birkly_project_root'] = $testRoot;
$GLOBALS['__birkly_data_root'] = null;
putenv('BIRKLY_DATA');
birkly_private_files_ensure_storage();

$publicFile = birkly_private_file_generate_id();
$secretFile = birkly_private_file_generate_id();
file_put_contents(birkly_private_file_blob_path($publicFile), 'public');
file_put_contents(birkly_private_file_blob_path($secretFile), 'secret');
birkly_private_file_save_metadata([
    $publicFile => ['original_name' => 'public.txt', 'size' => 6, 'uploaded_at' => date('c')],
    $secretFile => ['original_name' => 'secret.txt', 'size' => 6, 'uploaded_at' => date('c')],
]);

file_put_contents($testRoot . '/content/collections/demo/collection.json', json_encode([
    'name' => 'Demo',
    'slug' => 'demo',
    'allow_public_read' => true,
], JSON_PRETTY_PRINT));
file_put_contents($testRoot . '/content/collections/demo/schema.json', json_encode([
    'fields' => [
        ['name' => 'title', 'type' => 'text', 'label' => 'Title'],
        ['name' => 'attachment', 'type' => 'privatefile', 'label' => 'File'],
    ],
], JSON_PRETTY_PRINT));

file_put_contents($testRoot . '/content/collections/member-assets/collection.json', json_encode([
    'name' => 'Member assets',
    'slug' => 'member-assets',
    'allow_public_read' => true,
], JSON_PRETTY_PRINT));
file_put_contents($testRoot . '/content/collections/member-assets/schema.json', json_encode([
    'fields' => [
        ['name' => 'title', 'type' => 'text', 'label' => 'Title'],
    ],
], JSON_PRETTY_PRINT));

file_put_contents($testRoot . '/content/collections/data/collection.json', json_encode([
    'name' => 'Data',
    'slug' => 'data-store',
    'allow_public_read' => true,
], JSON_PRETTY_PRINT));
file_put_contents($testRoot . '/content/collections/data/schema.json', json_encode([
    'fields' => [
        ['name' => 'title', 'type' => 'text', 'label' => 'Title'],
    ],
], JSON_PRETTY_PRINT));

$entryId = str_repeat('c', 32);
file_put_contents($testRoot . '/content/collections/demo/entries/' . $entryId . '.json', json_encode([
    'id' => $entryId,
    'slug' => 'demo-entry',
    'title' => 'Demo',
    'status' => 'published',
    'attachment' => $publicFile,
    'created_at' => '2026-01-01T00:00:00+00:00',
    'updated_at' => '2026-01-01T00:00:00+00:00',
], JSON_PRETTY_PRINT));

$memberId = str_repeat('d', 32);
file_put_contents($testRoot . '/content/collections/member-assets/entries/' . $memberId . '.json', json_encode([
    'id' => $memberId,
    'slug' => 'member-entry',
    'title' => 'Before',
    'status' => 'published',
    'created_at' => '2026-01-01T00:00:00+00:00',
    'updated_at' => '2026-01-01T00:00:00+00:00',
], JSON_PRETTY_PRINT));

$dataId = str_repeat('e', 32);
file_put_contents($testRoot . '/content/collections/data/entries/' . $dataId . '.json', json_encode([
    'id' => $dataId,
    'slug' => 'data-entry',
    'title' => 'Data before',
    'status' => 'published',
    'created_at' => '2026-01-01T00:00:00+00:00',
    'updated_at' => '2026-01-01T00:00:00+00:00',
], JSON_PRETTY_PRINT));

$GLOBALS['__HARU_INTERNAL_CALL'] = true;
require_once $root . '/api/ai_helpers.php';
require_once $root . '/api/ai_approvals.php';

$failures = 0;
function pf_ai_assert(bool $ok, string $msg): void
{
    global $failures;
    echo $msg . ': ' . ($ok ? "PASS\n" : "FAIL\n");
    if (!$ok) {
        $failures++;
    }
}

function pf_ai_collection_dirs(string $root): array
{
  return array_values(array_filter(scandir($root . '/content/collections') ?: [], static function (string $name): bool {
      return $name !== '.' && $name !== '..';
  }));
}

$editorAi = ['id' => 'ai_editor', 'role' => 'editor'];
$payload = [
    'collection' => 'demo',
    'id' => $entryId,
    'data' => ['attachment' => $secretFile, 'title' => 'Demo renamed'],
];
$result = executeUpdateEntry(birkly_ai_normalize_action_data('update_entry', $payload), $editorAi, null);
pf_ai_assert(($result['success'] ?? false) === true, 'executeUpdateEntry succeeds for non-capability AI user');
$responseAttachment = $result['data']['entry']['attachment'] ?? 'MISSING';
$stored = json_decode(
    (string) file_get_contents($testRoot . '/content/collections/demo/entries/' . $entryId . '.json'),
    true
);
pf_ai_assert(
    is_array($stored) && ($stored['attachment'] ?? '') === $publicFile,
    'stored attachment unchanged without manage_private_files'
);
pf_ai_assert(($stored['title'] ?? '') === 'Demo renamed', 'other fields still update');
pf_ai_assert(
    $responseAttachment === '' || $responseAttachment === null
        || (is_string($responseAttachment) && $responseAttachment === $publicFile),
    'response does not surface secret file id'
);

$beforeDirs = pf_ai_collection_dirs($testRoot);
$byName = executeUpdateEntry(
    birkly_ai_normalize_action_data('update_entry', [
        'collection' => 'Member assets',
        'id' => $memberId,
        'data' => ['title' => 'By display name'],
    ]),
    $editorAi,
    null
);
pf_ai_assert(($byName['success'] ?? false) === true, 'update by collection display name succeeds');
$memberStored = json_decode(
    (string) file_get_contents($testRoot . '/content/collections/member-assets/entries/' . $memberId . '.json'),
    true
);
pf_ai_assert(is_array($memberStored) && ($memberStored['title'] ?? '') === 'By display name', 'member entry updated by name');
pf_ai_assert(pf_ai_collection_dirs($testRoot) === $beforeDirs, 'display name update creates no stray collection folder');

$byCaps = executeUpdateEntry(
    birkly_ai_normalize_action_data('update_entry', [
        'collection' => 'MEMBER-ASSETS',
        'id' => $memberId,
        'data' => ['title' => 'By caps slug'],
    ]),
    $editorAi,
    null
);
pf_ai_assert(($byCaps['success'] ?? false) === true, 'update by different-capital slug succeeds');
$memberStored2 = json_decode(
    (string) file_get_contents($testRoot . '/content/collections/member-assets/entries/' . $memberId . '.json'),
    true
);
pf_ai_assert(is_array($memberStored2) && ($memberStored2['title'] ?? '') === 'By caps slug', 'member entry updated by caps');
pf_ai_assert(pf_ai_collection_dirs($testRoot) === $beforeDirs, 'caps slug update creates no stray collection folder');

$byDataDir = executeUpdateEntry(
    birkly_ai_normalize_action_data('update_entry', [
        'collection' => 'Data',
        'id' => $dataId,
        'data' => ['title' => 'Data updated'],
    ]),
    $editorAi,
    null
);
pf_ai_assert(($byDataDir['success'] ?? false) === true, 'update for collection folder named data succeeds');
$dataStored = json_decode(
    (string) file_get_contents($testRoot . '/content/collections/data/entries/' . $dataId . '.json'),
    true
);
pf_ai_assert(is_array($dataStored) && ($dataStored['title'] ?? '') === 'Data updated', 'data folder entry updated');
pf_ai_assert(pf_ai_collection_dirs($testRoot) === $beforeDirs, 'data nested folder update creates no stray collection folder');

unset($GLOBALS['__birkly_project_root'], $GLOBALS['__HARU_INTERNAL_CALL'], $GLOBALS['__birkly_data_root']);

echo $failures === 0
    ? "private_file_ai_update_entry_test: PASS\n"
    : "private_file_ai_update_entry_test: FAIL ($failures)\n";
exit($failures === 0 ? 0 : 1);