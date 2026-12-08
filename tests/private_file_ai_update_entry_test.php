<?php

declare(strict_types=1);

$testRoot = sys_get_temp_dir() . '/birkly-ai-pf-update-' . uniqid();
mkdir($testRoot . '/content/collections/demo/entries', 0755, true);
mkdir($testRoot . '/private-files/files', 0750, true);
mkdir($testRoot . '/settings', 0755, true);
file_put_contents($testRoot . '/settings/plugins.json', '{}');

$root = dirname(__DIR__);
require_once $root . '/core/private_file_storage.php';

$GLOBALS['__birkly_project_root'] = $testRoot;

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

unset($GLOBALS['__birkly_project_root'], $GLOBALS['__HARU_INTERNAL_CALL']);

echo $failures === 0
    ? "private_file_ai_update_entry_test: PASS\n"
    : "private_file_ai_update_entry_test: FAIL ($failures)\n";
exit($failures === 0 ? 0 : 1);