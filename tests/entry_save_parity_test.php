<?php
/**
 * Golden parity tests for admin saveEntry() — records stored JSON, hooks, and webhooks.
 *
 * Run: php tests/entry_save_parity_test.php
 * Refresh goldens: UPDATE_GOLDENS=1 php tests/entry_save_parity_test.php
 */
declare(strict_types=1);

const ESP_ROOT = __DIR__ . '/..';
const ESP_FIXTURE = __DIR__ . '/fixtures/entry_save_parity';
const ESP_GOLDEN_DIR = ESP_FIXTURE . '/golden';

$espFailures = 0;
$espUpdateGoldens = getenv('UPDATE_GOLDENS') === '1';

function esp_fail(string $msg): void
{
    global $espFailures;
    $espFailures++;
    fwrite(STDERR, "FAIL: {$msg}\n");
}

function esp_pass(string $msg): void
{
    echo "PASS: {$msg}\n";
}

function esp_normalize_value(mixed $value, int $depth = 0): mixed
{
    if ($depth > 24) {
        return '<max_depth>';
    }
    if (is_array($value)) {
        $out = [];
        foreach ($value as $k => $v) {
            $key = is_int($k) ? $k : (string) $k;
            if (in_array($key, [
                'created_at', 'updated_at', 'submitted_at', 'published_at', 'expires_at', 'deleted_at',
            ], true)) {
                $out[$key] = '<timestamp>';
                continue;
            }
            if (($key === 'id' || $key === 'entry_id') && is_string($v) && preg_match('/^[a-f0-9]{8,}$/i', $v)) {
                $out[$key] = '<entry_id>';
                continue;
            }
            if ($key === 'slug' && is_string($v) && preg_match('/^[a-f0-9]{8,}$/i', $v)) {
                $out[$key] = '<entry_id>';
                continue;
            }
            $out[$key] = esp_normalize_value($v, $depth + 1);
        }

        return $out;
    }
    if (is_string($value) && preg_match('/^\d{4}-\d{2}-\d{2}[T ]\d{2}:\d{2}/', $value)) {
        return '<timestamp>';
    }

    return $value;
}

function esp_normalize_snapshot(array $snap): array
{
    $snap = esp_normalize_value($snap);
    if (isset($snap['entry_id']) && is_string($snap['entry_id']) && preg_match('/^[a-f0-9]{8,}$/i', $snap['entry_id'])) {
        $snap['entry_id'] = '<entry_id>';
    }

    return $snap;
}

function esp_rrmdir(string $dir): void
{
    if (!is_dir($dir)) {
        return;
    }
    $items = scandir($dir);
    if ($items === false) {
        return;
    }
    foreach ($items as $item) {
        if ($item === '.' || $item === '..') {
            continue;
        }
        $path = $dir . '/' . $item;
        if (is_dir($path)) {
            esp_rrmdir($path);
        } else {
            @unlink($path);
        }
    }
    @rmdir($dir);
}

function esp_copy_tree(string $src, string $dest): void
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

function esp_install_collections(string $sandbox): void
{
    $src = ESP_FIXTURE . '/collections';
    $dest = $sandbox . '/content/collections';
    esp_copy_tree($src, $dest);
}

function esp_seed_entry(string $sandbox, string $collection, string $entryId, array $entry): void
{
    $dir = $sandbox . '/content/collections/' . $collection . '/entries';
    if (!is_dir($dir)) {
        mkdir($dir, 0775, true);
    }
    file_put_contents($dir . '/' . $entryId . '.json', json_encode($entry, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));
}

function esp_read_entry(string $collection, string $entryId): ?array
{
    $record = birkly_entry_read_record($collection, $entryId);
    return is_array($record) ? $record : null;
}

function esp_list_version_files(string $sandbox, string $collection, string $entryId): array
{
    $base = $sandbox . '/content/collections/' . $collection . '/entries/' . $entryId . '/versions';
    if (!is_dir($base)) {
        return [];
    }
    $files = glob($base . '/v*.json') ?: [];
    sort($files);
    $out = [];
    foreach ($files as $file) {
        $name = basename($file);
        $decoded = json_decode((string) file_get_contents($file), true);
        $out[$name] = is_array($decoded) ? $decoded : null;
    }

    return $out;
}

function esp_hook_recorder(string $name, string $kind): callable
{
    return static function (...$args) use ($name, $kind) {
        if (!isset($GLOBALS['__esp_hook_log']) || !is_array($GLOBALS['__esp_hook_log'])) {
            $GLOBALS['__esp_hook_log'] = [];
        }
        $payload = ['name' => $name, 'kind' => $kind, 'args' => $args];
        $GLOBALS['__esp_hook_log'][] = $payload;
        if ($kind === 'filter' || $kind === 'filter_strict') {
            return $args[0];
        }

        return null;
    };
}

function esp_reset_hook_registrations(): void
{
    $GLOBALS['birkly_hooks'] = [];
    $GLOBALS['birkly_filters'] = [];
}

function esp_register_parity_recorders(): void
{
    if (!function_exists('add_filter')) {
        return;
    }
    add_filter('before_entry_create', esp_hook_recorder('before_entry_create', 'filter_strict'), 1);
    register_hook('before_entry_create', esp_hook_recorder('before_entry_create', 'action_strict'), 1);
    add_filter('before_entry_save', esp_hook_recorder('before_entry_save', 'filter'), 1);
    register_hook('after_entry_save', esp_hook_recorder('after_entry_save', 'action'), 1);
    register_hook('birkly_entry_saved', esp_hook_recorder('birkly_entry_saved', 'action'), 1);
}

function esp_session_user(string $role): array
{
    return [
        'id' => 'esp-user-' . $role,
        'role' => $role,
        'email' => 'esp-' . $role . '@parity.test',
        'name' => 'ESP ' . ucfirst($role),
    ];
}

function esp_bootstrap_private_files(string $sandbox): array
{
    $GLOBALS['__birkly_project_root'] = $sandbox;
    $GLOBALS['__birkly_data_root'] = null;
    putenv('BIRKLY_DATA=' . $sandbox);
    if (!function_exists('birkly_private_files_ensure_storage')) {
        require_once $sandbox . '/core/private_file_storage.php';
    }
    birkly_private_files_ensure_storage();
    $publicId = str_repeat('a', 32);
    $secretId = str_repeat('b', 32);
    file_put_contents(birkly_private_file_blob_path($publicId), 'public-bytes');
    file_put_contents(birkly_private_file_blob_path($secretId), 'secret-bytes');
    birkly_private_file_save_metadata([
        $publicId => ['original_name' => 'public.txt', 'size' => 12, 'uploaded_at' => '2020-01-01T00:00:00+00:00'],
        $secretId => ['original_name' => 'secret.txt', 'size' => 12, 'uploaded_at' => '2020-01-01T00:00:00+00:00'],
    ]);

    return ['public' => $publicId, 'secret' => $secretId];
}

function esp_prepare_sandbox(): string
{
    static $sandbox = null;
    if ($sandbox !== null && is_dir($sandbox)) {
        return $sandbox;
    }

    $sandbox = sys_get_temp_dir() . '/birkly-esp-' . getmypid();
    esp_rrmdir($sandbox);
    esp_copy_tree(ESP_ROOT, $sandbox);

    $stub = file_get_contents(ESP_FIXTURE . '/stub_webhooks.php');
    if ($stub === false) {
        throw new RuntimeException('missing stub_webhooks.php');
    }
    file_put_contents($sandbox . '/api/webhooks.php', $stub);

    @mkdir($sandbox . '/settings', 0775, true);
    file_put_contents($sandbox . '/settings/plugins.json', '{}');
    @mkdir($sandbox . '/data/webhooks', 0775, true);

    esp_install_collections($sandbox);

    $GLOBALS['__birkly_project_root'] = $sandbox;
    $GLOBALS['__birkly_plugin_state_settings_dir'] = $sandbox . '/settings';
    putenv('BIRKLY_DATA=' . $sandbox);

    return $sandbox;
}

function esp_load_admin_save(): void
{
    static $loaded = false;
    if ($loaded) {
        return;
    }
    $sandbox = esp_prepare_sandbox();
    $GLOBALS['__CMS_MCP_LOAD_FUNCTIONS_ONLY'] = true;
    $GLOBALS['__HARU_INTERNAL_CALL'] = true;
    require_once $sandbox . '/api/admin_entries.php';
    unset($GLOBALS['__CMS_MCP_LOAD_FUNCTIONS_ONLY']);
    if (!function_exists('saveEntry')) {
        throw new RuntimeException('saveEntry not loaded');
    }
    $loaded = true;
}

function esp_invoke_save(array $post, array $user): array
{
    esp_load_admin_save();
    esp_reset_hook_registrations();
    esp_register_parity_recorders();

    $GLOBALS['__esp_hook_log'] = [];
    $GLOBALS['__esp_webhook_log'] = [];

    $_POST = $post;
    $_SESSION = [
        'user' => $user,
        'last_activity' => time(),
        'session_version' => 0,
    ];

    $response = saveEntry();

    return [
        'response' => $response,
        'hooks' => $GLOBALS['__esp_hook_log'] ?? [],
        'webhooks' => $GLOBALS['__esp_webhook_log'] ?? [],
    ];
}

function esp_build_snapshot(
    string $sandbox,
    array $invoke,
    string $collection,
    ?string $entryId
): array {
    $stored = null;
    $versions = [];
    if ($entryId !== null && $entryId !== '') {
        $stored = esp_read_entry($collection, $entryId);
        $versions = esp_list_version_files($sandbox, $collection, $entryId);
    } elseif (($invoke['response']['status'] ?? '') === 'ok') {
        $newId = (string) ($invoke['response']['data']['id'] ?? '');
        if ($newId !== '') {
            $stored = esp_read_entry($collection, $newId);
            $versions = esp_list_version_files($sandbox, $collection, $newId);
            $entryId = $newId;
        }
    }

    return [
        'response' => $invoke['response'],
        'entry_id' => $entryId,
        'stored_entry' => $stored,
        'version_files' => $versions,
        'hooks' => $invoke['hooks'],
        'webhooks' => $invoke['webhooks'],
    ];
}

function esp_compare_golden(string $name, array $actual): void
{
    global $espUpdateGoldens;
    $path = ESP_GOLDEN_DIR . '/' . $name . '.json';
    $normalized = esp_normalize_snapshot($actual);
    $encoded = json_encode($normalized, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE) . "\n";

    if ($espUpdateGoldens) {
        if (!is_dir(ESP_GOLDEN_DIR)) {
            mkdir(ESP_GOLDEN_DIR, 0775, true);
        }
        file_put_contents($path, $encoded);
        esp_pass("updated golden {$name}");

        return;
    }

    if (!is_file($path)) {
        esp_fail("missing golden file {$name} (run UPDATE_GOLDENS=1)");
        return;
    }
    $expectedRaw = file_get_contents($path);
    $expected = json_decode((string) $expectedRaw, true);
    if (!is_array($expected)) {
        esp_fail("invalid golden JSON for {$name}");
        return;
    }
    if ($expected === $normalized) {
        esp_pass($name);
        return;
    }
    $diffPath = sys_get_temp_dir() . '/esp-diff-' . $name . '.json';
    file_put_contents($diffPath, $encoded);
    esp_fail("{$name} mismatch (actual written to {$diffPath})");
}

// --- Scenarios ---

$sandbox = esp_prepare_sandbox();
$admin = esp_session_user('admin');
$editor = esp_session_user('editor');

// 1) Create single-language
$createPosts = esp_invoke_save([
    'collection' => 'esp_posts',
    'entry_id' => '',
    'title' => 'Hello post',
    'body' => 'Body text',
    'status' => 'unpublished',
    'slug' => 'hello-post',
], $admin);
$postsCreateId = (string) ($createPosts['response']['data']['id'] ?? '');
esp_compare_golden('create_single_lang', esp_build_snapshot($sandbox, $createPosts, 'esp_posts', $postsCreateId));

// 2) Update single-language
esp_seed_entry($sandbox, 'esp_posts', 'esppostupdate00000000001', [
    'id' => 'esppostupdate00000000001',
    'title' => 'Old title',
    'slug' => 'old-slug',
    'status' => 'unpublished',
    'version' => 1,
    'created_at' => '2020-01-01 00:00:00',
    'updated_at' => '2020-01-01 00:00:00',
    'body' => 'Old body',
]);
$updatePosts = esp_invoke_save([
    'collection' => 'esp_posts',
    'entry_id' => 'esppostupdate00000000001',
    'title' => 'New title',
    'body' => 'New body',
    'status' => 'published',
    'slug' => 'new-slug',
], $admin);
esp_compare_golden('update_single_lang', esp_build_snapshot($sandbox, $updatePosts, 'esp_posts', 'esppostupdate00000000001'));

// 3) Multilang create
$i18nCreate = esp_invoke_save([
    'collection' => 'esp_i18n',
    'entry_id' => '',
    'en' => ['title' => 'English title', 'body' => 'English body'],
    'de' => ['title' => 'Deutscher Titel', 'body' => 'Deutscher Inhalt'],
    'status' => 'unpublished',
    'slug' => 'i18n-post',
], $admin);
$i18nId = (string) ($i18nCreate['response']['data']['id'] ?? '');
esp_compare_golden('create_multilang', esp_build_snapshot($sandbox, $i18nCreate, 'esp_i18n', $i18nId));

// 4) Multilang update one language only
if ($i18nId === '') {
    $i18nId = 'esp_i18n_fixed00000000001';
    esp_seed_entry($sandbox, 'esp_i18n', $i18nId, [
        'id' => $i18nId,
        'title' => 'English title',
        'slug' => 'i18n-post',
        'status' => 'unpublished',
        'version' => 1,
        'created_at' => '2020-01-01 00:00:00',
        'updated_at' => '2020-01-01 00:00:00',
        'en' => ['title' => 'English title', 'body' => 'English body'],
        'de' => ['title' => 'Deutscher Titel', 'body' => 'Deutscher Inhalt'],
    ]);
}
$multilangPartial = esp_invoke_save([
    'collection' => 'esp_i18n',
    'entry_id' => $i18nId,
    'de' => ['title' => 'Aktualisierter Titel', 'body' => 'Nur DE geändert'],
], $admin);
esp_compare_golden('update_multilang_one_lang', esp_build_snapshot($sandbox, $multilangPartial, 'esp_i18n', $i18nId));

// 5) Required field missing
$requiredFail = esp_invoke_save([
    'collection' => 'esp_posts',
    'entry_id' => '',
    'title' => '',
    'body' => 'No title',
    'status' => 'unpublished',
], $admin);
esp_compare_golden('required_field_missing', esp_build_snapshot($sandbox, $requiredFail, 'esp_posts', null));

// 6) Slug collision upgrades create to update
esp_seed_entry($sandbox, 'esp_posts', 'espcollide000000000001', [
    'id' => 'espcollide000000000001',
    'title' => 'Existing',
    'slug' => 'collision-slug',
    'status' => 'unpublished',
    'version' => 2,
    'created_at' => '2020-01-01 00:00:00',
    'updated_at' => '2020-01-01 00:00:00',
    'body' => 'Keep me merged',
]);
$collision = esp_invoke_save([
    'collection' => 'esp_posts',
    'entry_id' => '',
    'title' => 'Collision create',
    'body' => 'Merged body',
    'status' => 'published',
    'slug' => 'collision-slug',
], $admin);
esp_compare_golden('slug_collision_updates_existing', esp_build_snapshot($sandbox, $collision, 'esp_posts', 'espcollide000000000001'));

// 7) Private file: editor cannot swap attachment
$fileIds = esp_bootstrap_private_files($sandbox);
esp_seed_entry($sandbox, 'esp_private', 'espprivate000000000001', [
    'id' => 'espprivate000000000001',
    'title' => 'Private doc',
    'slug' => 'private-doc',
    'status' => 'published',
    'version' => 1,
    'created_at' => '2020-01-01 00:00:00',
    'updated_at' => '2020-01-01 00:00:00',
    'attachment' => $fileIds['public'],
]);
$editorPrivate = esp_invoke_save([
    'collection' => 'esp_private',
    'entry_id' => 'espprivate000000000001',
    'title' => 'Private doc',
    'attachment' => $fileIds['secret'],
    'status' => 'published',
], $editor);
esp_compare_golden('private_file_editor_preserves', esp_build_snapshot($sandbox, $editorPrivate, 'esp_private', 'espprivate000000000001'));

// 8) Owner stamping on create
$ownedCreate = esp_invoke_save([
    'collection' => 'esp_owned',
    'entry_id' => '',
    'title' => 'Owned entry',
    'status' => 'unpublished',
    'slug' => 'owned-entry',
], $admin);
$ownedId = (string) ($ownedCreate['response']['data']['id'] ?? '');
esp_compare_golden('owner_stamping_create', esp_build_snapshot($sandbox, $ownedCreate, 'esp_owned', $ownedId));

// 9) Pending review meta
esp_seed_entry($sandbox, 'esp_posts', 'esppending00000000001', [
    'id' => 'esppending00000000001',
    'title' => 'Review me',
    'slug' => 'review-me',
    'status' => 'unpublished',
    'version' => 1,
    'created_at' => '2020-01-01 00:00:00',
    'updated_at' => '2020-01-01 00:00:00',
    'body' => 'Body',
    'author_id' => $admin['id'],
]);
$pending = esp_invoke_save([
    'collection' => 'esp_posts',
    'entry_id' => 'esppending00000000001',
    'title' => 'Review me',
    'body' => 'Body',
    'status' => 'pending_review',
    'slug' => 'review-me',
], $admin);
esp_compare_golden('pending_review_meta', esp_build_snapshot($sandbox, $pending, 'esp_posts', 'esppending00000000001'));

if ($espFailures > 0) {
    fwrite(STDERR, "\n{$espFailures} parity failure(s)\n");
    exit(1);
}

echo "\nAll entry_save_parity_test scenarios passed.\n";
exit(0);