<?php
/**
 * Automation entry_mutations parity vs birkly_entry_save (automation origin, C1-3).
 *
 * Run: php tests/automation_entry_save_contract_test.php
 * Refresh legacy goldens: UPDATE_GOLDENS=1 php tests/automation_entry_save_contract_test.php
 */
declare(strict_types=1);

const AEC_ROOT = __DIR__ . '/..';
const AEC_FIXTURE = __DIR__ . '/fixtures/automation_entry_save_contract';
const AEC_GOLDEN_DIR = AEC_FIXTURE . '/golden';

$aecFailures = 0;
$aecUpdateGoldens = getenv('UPDATE_GOLDENS') === '1';

function aec_fail(string $msg): void
{
    global $aecFailures;
    $aecFailures++;
    fwrite(STDERR, "FAIL: {$msg}\n");
}

function aec_pass(string $msg): void
{
    echo "PASS: {$msg}\n";
}

function aec_rrmdir(string $dir): void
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
            aec_rrmdir($path);
        } else {
            @unlink($path);
        }
    }
    @rmdir($dir);
}

function aec_copy_tree(string $src, string $dest): void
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
            @mkdir(dirname($target), 0775, true);
            copy((string) $item, $target);
        }
    }
}

function aec_install_collections(string $sandbox): void
{
    $src = AEC_FIXTURE . '/collections';
    $dest = $sandbox . '/content/collections';
    aec_copy_tree($src, $dest);
}

function aec_prepare_sandbox(): string
{
    $sandbox = sys_get_temp_dir() . '/birkly-aec-' . getmypid() . '-' . bin2hex(random_bytes(4));
    aec_rrmdir($sandbox);
    aec_copy_tree(AEC_ROOT, $sandbox);
    aec_install_collections($sandbox);
    @mkdir($sandbox . '/settings', 0775, true);
    file_put_contents($sandbox . '/settings/plugins.json', '{}');
    @mkdir($sandbox . '/users', 0775, true);
    $GLOBALS['__birkly_project_root'] = $sandbox;
    $GLOBALS['__birkly_plugin_state_settings_dir'] = $sandbox . '/settings';
    putenv('BIRKLY_DATA=' . $sandbox);

    return $sandbox;
}

function aec_write_entry(string $sandbox, string $collection, string $entryId, array $entry): void
{
    $dir = $sandbox . '/content/collections/' . $collection . '/entries';
    if (!is_dir($dir)) {
        mkdir($dir, 0775, true);
    }
    file_put_contents($dir . '/' . $entryId . '.json', json_encode($entry, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));
}

function aec_read_entry(string $collection, string $entryId): ?array
{
    $row = birkly_entry_read_record($collection, $entryId);

    return is_array($row) ? $row : null;
}

function aec_normalize_entry(array $entry): array
{
    unset(
        $entry['updated_at'],
        $entry['created_at'],
        $entry['version'],
        $entry['collection'],
        $entry['updated_by'],
        $entry['author_id'],
        $entry['author_user_id'],
        $entry['created_by'],
        $entry['multilang_field_modes'],
        $entry['_birkly_multilang_field_modes']
    );

  return aec_deep_ksort($entry);
}

function aec_deep_ksort(mixed $value): mixed
{
    if (!is_array($value)) {
        return $value;
    }
    if (array_is_list($value)) {
        $out = [];
        foreach ($value as $item) {
            $out[] = aec_deep_ksort($item);
        }

        return $out;
    }
    ksort($value);
    foreach ($value as $k => $v) {
        $value[$k] = aec_deep_ksort($v);
    }

    return $value;
}

function aec_compare_golden(string $name, array $payload): void
{
    global $aecUpdateGoldens;
    $path = AEC_GOLDEN_DIR . '/' . $name . '.json';
    $encoded = json_encode(aec_deep_ksort($payload), JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE) . "\n";
    if ($aecUpdateGoldens) {
        if (!is_dir(AEC_GOLDEN_DIR)) {
            mkdir(AEC_GOLDEN_DIR, 0775, true);
        }
        file_put_contents($path, $encoded);
        aec_pass("golden updated: {$name}");

        return;
    }
    if (!is_file($path)) {
        aec_fail("missing golden {$name}");

        return;
    }
    $expected = json_decode((string) file_get_contents($path), true);
    if ($expected !== aec_deep_ksort($payload)) {
        aec_fail("golden mismatch {$name}");
    } else {
        aec_pass("golden {$name}");
    }
}

function aec_automation_origin(): array
{
    return [
        'type' => 'automation',
        'run_id' => 'run-contract-1',
        'chain' => ['parent-wf', 'child-wf'],
        'automation_id' => 'auto-contract',
        'automation_name' => 'Contract workflow',
        'legacy' => true,
    ];
}

function aec_legacy_actor(): array
{
    return ['id' => 'system', 'role' => 'automation', 'email' => '', 'name' => ''];
}

function aec_seed_flat(string $sandbox): string
{
    $id = 'aecflatseed0000000001';
    aec_write_entry($sandbox, 'aec_flat', $id, [
        'id' => $id,
        'title' => 'Flat seed',
        'slug' => 'flat-seed',
        'status' => 'published',
        'body' => 'Original body',
        'tag' => 'alpha',
    ]);

    return $id;
}

function aec_seed_i18n_incomplete(string $sandbox): string
{
    $id = 'aecmlseed00000000001';
    aec_write_entry($sandbox, 'aec_i18n', $id, [
        'id' => $id,
        'title' => 'ML seed',
        'slug' => 'ml-seed',
        'status' => 'published',
        'language' => 'en',
        'en' => ['title' => 'English title', 'body' => 'English body'],
        'de' => ['title' => 'German title only'],
    ]);

    return $id;
}

function aec_version_history_count(string $sandbox, string $collection, string $entryId): int
{
    $dir = $sandbox . '/content/collections/' . $collection . '/entries/' . $entryId . '/versions';
    if (!is_dir($dir)) {
        return 0;
    }

    return count(glob($dir . '/v*.json') ?: []);
}

function aec_seed_types(string $sandbox): string
{
    $id = 'aectypeseed0000000001';
    aec_write_entry($sandbox, 'aec_types', $id, [
        'id' => $id,
        'title' => 'Types seed',
        'slug' => 'types-seed',
        'status' => 'published',
        'author_id' => 'original-author',
        'accent_color' => '#AABBCC',
        'quantity' => 5,
        'password' => '$2y$10$existinghashvalueplaceholder000000',
        'event_date' => '2020-06-01',
        'workflow_flag' => 'keep-me',
    ]);

    return $id;
}

function aec_seed_entry(string $sandbox, string $collection, ?string $entryId): void
{
    if ($entryId === null) {
        return;
    }
    if ($collection === 'aec_flat') {
        aec_seed_flat($sandbox);
    } elseif ($collection === 'aec_types') {
        aec_seed_types($sandbox);
    } else {
        aec_seed_i18n_incomplete($sandbox);
    }
}

function aec_run_contract(
    string $label,
    string $collection,
    callable $legacyMutator,
    callable $coreMutator,
    ?string $entryId = null,
    ?callable $assertCoreDiff = null
): void {
    $sandboxA = aec_prepare_sandbox();
    require_once AEC_ROOT . '/core/plugins.php';
    require_once AEC_ROOT . '/core/entry_storage.php';
    require_once AEC_ROOT . '/tests/helpers/automation_legacy_entry_writes.php';
    aec_seed_entry($sandboxA, $collection, $entryId);
    $legacyMutator($sandboxA);
    $legacyStored = $entryId !== null
        ? aec_read_entry($collection, $entryId)
        : aec_read_entry($collection, (string) ($GLOBALS['__aec_last_entry_id'] ?? ''));
    if ($legacyStored === null) {
        aec_fail("{$label}: legacy write missing stored entry");

        return;
    }
    aec_compare_golden($label . '_legacy_stored', aec_normalize_entry($legacyStored));

    $sandboxB = aec_prepare_sandbox();
    $GLOBALS['birkly_hooks'] = [];
    $GLOBALS['__aec_hook_saved'] = [];
    register_hook('birkly_entry_saved', static function ($payload): void {
        $GLOBALS['__aec_hook_saved'][] = $payload;
    });
    aec_seed_entry($sandboxB, $collection, $entryId);
    $coreMutator($sandboxB);
    $coreId = $entryId ?? (string) ($GLOBALS['__aec_last_entry_id'] ?? '');
    $coreStored = aec_read_entry($collection, $coreId);
    if ($coreStored === null) {
        aec_fail("{$label}: core write missing stored entry");

        return;
    }
    if ($assertCoreDiff !== null) {
        try {
            $assertCoreDiff($legacyStored, $coreStored);
            aec_pass("{$label}: intended core vs legacy differences");
        } catch (Throwable $e) {
            aec_fail("{$label}: " . $e->getMessage());
        }
    } elseif (aec_normalize_entry($legacyStored) !== aec_normalize_entry($coreStored)) {
        aec_fail("{$label}: legacy/core stored entry mismatch (normalized)");
    } else {
        aec_pass("{$label}: stored payload parity");
    }
    if ($entryId !== null && aec_version_history_count($sandboxB, $collection, $coreId) < 1) {
        aec_fail("{$label}: core update should write version history");
    }
    if (($GLOBALS['__aec_hook_saved'] ?? []) === []) {
        aec_fail("{$label}: core path should fire birkly_entry_saved");
    } else {
        $payload = $GLOBALS['__aec_hook_saved'][0];
        $origin = $payload['origin'] ?? null;
        if (!is_array($origin) || ($origin['type'] ?? '') !== 'automation') {
            aec_fail("{$label}: birkly_entry_saved.origin missing automation type");
        } else {
            aec_pass("{$label}: hook origin present");
        }
    }
}

require_once AEC_ROOT . '/core/plugins.php';
require_once AEC_ROOT . '/core/entry_save.php';
require_once AEC_ROOT . '/tests/helpers/automation_legacy_entry_writes.php';

// set_status flat
aec_run_contract(
    'set_status_flat',
    'aec_flat',
    static function (): void {
        $id = 'aecflatseed0000000001';
        aec_legacy_set_status('aec_flat', $id, 'unpublished');
    },
    static function (): void {
        $id = 'aecflatseed0000000001';
        birkly_entry_save(
            'aec_flat',
            ['status' => 'unpublished'],
            aec_legacy_actor(),
            [
                'entry_id' => $id,
                'patch' => true,
                'origin' => aec_automation_origin(),
            ]
        );
    },
    'aecflatseed0000000001'
);

// set_status multilang
aec_run_contract(
    'set_status_i18n',
    'aec_i18n',
    static function (): void {
        $id = 'aecmlseed00000000001';
        aec_legacy_set_status('aec_i18n', $id, 'unpublished');
    },
    static function (): void {
        $id = 'aecmlseed00000000001';
        birkly_entry_save(
            'aec_i18n',
            ['status' => 'unpublished'],
            aec_legacy_actor(),
            [
                'entry_id' => $id,
                'patch' => true,
                'origin' => aec_automation_origin(),
            ]
        );
    },
    'aecmlseed00000000001'
);

// set_field flat
aec_run_contract(
    'set_field_flat',
    'aec_flat',
    static function (): void {
        aec_legacy_set_field('aec_flat', 'aecflatseed0000000001', 'body', 'Patched body');
    },
    static function (): void {
        birkly_entry_save(
            'aec_flat',
            ['body' => 'Patched body'],
            aec_legacy_actor(),
            [
                'entry_id' => 'aecflatseed0000000001',
                'patch' => true,
                'origin' => aec_automation_origin(),
            ]
        );
    },
    'aecflatseed0000000001'
);

// set_field multilang — legacy keeps top-level body; core writes en.body
aec_run_contract(
    'set_field_i18n',
    'aec_i18n',
    static function (): void {
        aec_legacy_set_field('aec_i18n', 'aecmlseed00000000001', 'body', 'Top-level body patch');
    },
    static function (): void {
        birkly_entry_save(
            'aec_i18n',
            ['body' => 'Top-level body patch'],
            aec_legacy_actor(),
            [
                'entry_id' => 'aecmlseed00000000001',
                'patch' => true,
                'origin' => aec_automation_origin(),
            ]
        );
    },
    'aecmlseed00000000001',
    static function (array $legacy, array $core): void {
        if (($legacy['body'] ?? '') !== 'Top-level body patch') {
            throw new RuntimeException('legacy golden expects top-level body');
        }
        if (array_key_exists('body', $core)) {
            throw new RuntimeException('core must store localized body under en, not top-level');
        }
        if (($core['en']['body'] ?? '') !== 'Top-level body patch') {
            throw new RuntimeException('core en.body patch missing');
        }
        if (($core['de']['title'] ?? '') !== 'German title only') {
            throw new RuntimeException('incomplete de block must survive');
        }
        if (array_key_exists('body', $core['de'] ?? [])) {
            throw new RuntimeException('de body must remain untouched');
        }
    }
);

// Title patch on multilang — en.title and top-level title stay in sync (unlike stale legacy top-only quirk)
aec_run_contract(
    'set_field_title_i18n',
    'aec_i18n',
    static function (): void {
        aec_legacy_set_field('aec_i18n', 'aecmlseed00000000001', 'title', 'NEW');
    },
    static function (): void {
        birkly_entry_save(
            'aec_i18n',
            ['title' => 'NEW'],
            aec_legacy_actor(),
            [
                'entry_id' => 'aecmlseed00000000001',
                'patch' => true,
                'origin' => aec_automation_origin(),
            ]
        );
    },
    'aecmlseed00000000001',
    static function (array $legacy, array $core): void {
        if (($legacy['title'] ?? '') !== 'NEW') {
            throw new RuntimeException('legacy stores patched top-level title only');
        }
        if (($core['en']['title'] ?? '') !== 'NEW') {
            throw new RuntimeException('core en.title must be NEW');
        }
        if (($core['title'] ?? '') !== 'NEW') {
            throw new RuntimeException('core top-level title must resolve from primary language');
        }
        if (($core['de']['title'] ?? '') !== 'German title only') {
            throw new RuntimeException('de title must remain untouched');
        }
    }
);

// Field-type processing + protected keys (core differs from legacy Automation writes)
aec_run_contract(
    'set_field_types',
    'aec_types',
    static function (): void {
        $id = 'aectypeseed0000000001';
        $entry = aec_legacy_entry_read('aec_types', $id);
        if ($entry === null) {
            throw new RuntimeException('missing seed');
        }
        $entry['password'] = 'plain-secret';
        $entry['accent_color'] = '#aabbcc';
        $entry['quantity'] = '7';
        $entry['author_id'] = 'attacker';
        $entry['workflow_flag'] = 'patched';
        $entry['updated_at'] = date('c');
        aec_legacy_entry_write('aec_types', $id, $entry);
    },
    static function (): void {
        birkly_entry_save(
            'aec_types',
            [
                'password' => 'plain-secret',
                'accent_color' => '#aabbcc',
                'quantity' => '7',
                'author_id' => 'attacker',
                'workflow_flag' => 'patched',
            ],
            aec_legacy_actor(),
            [
                'entry_id' => 'aectypeseed0000000001',
                'patch' => true,
                'origin' => aec_automation_origin(),
            ]
        );
    },
    'aectypeseed0000000001',
    static function (array $legacy, array $core): void {
        if (($legacy['password'] ?? '') !== 'plain-secret') {
            throw new RuntimeException('legacy stores plaintext password');
        }
        $hashed = (string) ($core['password'] ?? '');
        if ($hashed === 'plain-secret' || (!str_starts_with($hashed, '$2y$') && !str_starts_with($hashed, '$argon2'))) {
            throw new RuntimeException('core password must be hashed');
        }
        if (($legacy['accent_color'] ?? '') !== '#aabbcc') {
            throw new RuntimeException('legacy color lowercase');
        }
        if (($core['accent_color'] ?? '') !== '#AABBCC') {
            throw new RuntimeException('core color must normalize uppercase');
        }
        if (($legacy['quantity'] ?? null) !== '7' && $legacy['quantity'] !== 7) {
            throw new RuntimeException('legacy quantity raw string');
        }
        if (($core['quantity'] ?? null) !== 7) {
            throw new RuntimeException('core quantity must be int 7');
        }
        if (($legacy['author_id'] ?? '') === 'attacker') {
            // expected legacy quirk
        }
        if (($core['author_id'] ?? '') !== 'original-author') {
            throw new RuntimeException('core must not allow author_id patch');
        }
        if (($legacy['slug'] ?? '') === ($core['slug'] ?? '')) {
            // slug unchanged on core; legacy could patch slug in a separate set_field call
        }
        if (($legacy['workflow_flag'] ?? '') !== 'patched' || ($core['workflow_flag'] ?? '') !== 'patched') {
            throw new RuntimeException('non-schema workflow_flag must persist raw on both paths');
        }
    }
);

// Date field patch (live-style ISO timestamp)
aec_run_contract(
    'set_field_date_iso',
    'aec_types',
    static function (): void {
        aec_legacy_set_field('aec_types', 'aectypeseed0000000001', 'event_date', '2026-12-15T19:00:00+00:00');
    },
    static function (): void {
        birkly_entry_save(
            'aec_types',
            ['event_date' => '2026-12-15T19:00:00+00:00'],
            aec_legacy_actor(),
            [
                'entry_id' => 'aectypeseed0000000001',
                'patch' => true,
                'origin' => aec_automation_origin(),
            ]
        );
    },
    'aectypeseed0000000001',
    static function (array $legacy, array $core): void {
        $expected = '2026-12-15T19:00:00+00:00';
        if (($legacy['event_date'] ?? '') !== $expected) {
            throw new RuntimeException('legacy stores raw ISO date string');
        }
        if (($core['event_date'] ?? '') !== $expected) {
            throw new RuntimeException('core stores admin-normalized date: ' . (string) ($core['event_date'] ?? ''));
        }
    }
);

// apply_field_updates flat
aec_run_contract(
    'apply_updates_flat',
    'aec_flat',
    static function (): void {
        aec_legacy_apply_field_updates('aec_flat', 'aecflatseed0000000001', [
            ['field' => 'body', 'value' => 'Multi patch body'],
            ['field' => 'tag', 'value' => 'beta'],
        ]);
    },
    static function (): void {
        birkly_entry_save(
            'aec_flat',
            ['body' => 'Multi patch body', 'tag' => 'beta'],
            aec_legacy_actor(),
            [
                'entry_id' => 'aecflatseed0000000001',
                'patch' => true,
                'origin' => aec_automation_origin(),
            ]
        );
    },
    'aecflatseed0000000001'
);

// apply_field_updates i18n — legacy top-level title/body; core localizes into en
aec_run_contract(
    'apply_updates_i18n',
    'aec_i18n',
    static function (): void {
        aec_legacy_apply_field_updates('aec_i18n', 'aecmlseed00000000001', [
            ['field' => 'title', 'value' => 'Patched top title'],
            ['field' => 'body', 'value' => 'Patched top body'],
        ]);
    },
    static function (): void {
        birkly_entry_save(
            'aec_i18n',
            ['title' => 'Patched top title', 'body' => 'Patched top body'],
            aec_legacy_actor(),
            [
                'entry_id' => 'aecmlseed00000000001',
                'patch' => true,
                'origin' => aec_automation_origin(),
            ]
        );
    },
    'aecmlseed00000000001',
    static function (array $legacy, array $core): void {
        if (($legacy['title'] ?? '') !== 'Patched top title') {
            throw new RuntimeException('legacy stores patched top-level title');
        }
        if (($legacy['body'] ?? '') !== 'Patched top body') {
            throw new RuntimeException('legacy stores patched top-level body');
        }
        if (($core['en']['title'] ?? '') !== 'Patched top title') {
            throw new RuntimeException('core en.title must hold patched title');
        }
        if (($core['en']['body'] ?? '') !== 'Patched top body') {
            throw new RuntimeException('core en.body must hold patched body');
        }
        if (($core['title'] ?? '') !== 'Patched top title') {
            throw new RuntimeException('core top-level title must follow en.title after patch');
        }
        if (array_key_exists('body', $core)) {
            throw new RuntimeException('core must not keep top-level localized body');
        }
        if (($core['de']['title'] ?? '') !== 'German title only') {
            throw new RuntimeException('de block must survive');
        }
    }
);

// create flat
aec_run_contract(
    'create_flat',
    'aec_flat',
    static function (): void {
        $result = aec_legacy_create('aec_flat', [
            'id' => 'aecflatcreate00000001',
            'title' => 'Created flat',
            'body' => 'New body',
            'slug' => 'created-flat',
        ], 'published');
        $GLOBALS['__aec_last_entry_id'] = $result['entry_id'];
    },
    static function (): void {
        $id = 'aecflatcreate00000001';
        $GLOBALS['__aec_last_entry_id'] = $id;
        birkly_entry_save(
            'aec_flat',
            [
                'title' => 'Created flat',
                'body' => 'New body',
                'slug' => 'created-flat',
                'status' => 'published',
            ],
            aec_legacy_actor(),
            [
                'new_entry_id' => $id,
                'origin' => aec_automation_origin(),
            ]
        );
    },
    null
);

// create i18n partial (en only)
aec_run_contract(
    'create_i18n',
    'aec_i18n',
    static function (): void {
        $result = aec_legacy_create('aec_i18n', [
            'id' => 'aecmlcreate000000001',
            'title' => 'Created ML',
            'slug' => 'created-ml',
            'en' => ['title' => 'EN create', 'body' => 'EN body create'],
        ], 'draft');
        $GLOBALS['__aec_last_entry_id'] = $result['entry_id'];
    },
    static function (): void {
        $id = 'aecmlcreate000000001';
        $GLOBALS['__aec_last_entry_id'] = $id;
        birkly_entry_save(
            'aec_i18n',
            [
                'title' => 'Created ML',
                'slug' => 'created-ml',
                'status' => 'draft',
                'en' => ['title' => 'EN create', 'body' => 'EN body create'],
            ],
            aec_legacy_actor(),
            [
                'new_entry_id' => $id,
                'origin' => aec_automation_origin(),
            ]
        );
    },
    null
);

// slug blocked on core automation patch
aec_run_contract(
    'patch_slug_blocked',
    'aec_flat',
    static function (): void {
        aec_legacy_set_field('aec_flat', 'aecflatseed0000000001', 'slug', 'evil-slug');
    },
    static function (): void {
        birkly_entry_save(
            'aec_flat',
            ['slug' => 'evil-slug'],
            aec_legacy_actor(),
            [
                'entry_id' => 'aecflatseed0000000001',
                'patch' => true,
                'origin' => aec_automation_origin(),
            ]
        );
    },
    'aecflatseed0000000001',
    static function (array $legacy, array $core): void {
        if (($legacy['slug'] ?? '') !== 'evil-slug') {
            throw new RuntimeException('legacy allows slug set_field');
        }
        if (($core['slug'] ?? '') !== 'flat-seed') {
            throw new RuntimeException('core must keep original slug');
        }
    }
);

$sandboxVal = aec_prepare_sandbox();
$GLOBALS['__birkly_project_root'] = $sandboxVal;
putenv('BIRKLY_DATA=' . $sandboxVal);
require_once AEC_ROOT . '/core/entry_storage.php';
aec_seed_i18n_incomplete($sandboxVal);
$emptyBody = birkly_entry_save(
    'aec_i18n',
    ['body' => ''],
    aec_legacy_actor(),
    [
        'entry_id' => 'aecmlseed00000000001',
        'patch' => true,
        'origin' => aec_automation_origin(),
    ]
);
if (($emptyBody['status'] ?? '') !== 'error') {
    aec_fail('patch empty body should fail validation');
} elseif (!str_contains((string) ($emptyBody['message'] ?? ''), 'Missing required fields:')) {
    aec_fail('automation validation message must name fields: ' . (string) ($emptyBody['message'] ?? ''));
} elseif (!isset($emptyBody['field_errors']) || !is_array($emptyBody['field_errors'])) {
    aec_fail('field_errors must remain on validation failure');
} else {
    aec_pass('automation patch validation message names fields');
}

if ($aecFailures > 0) {
    fwrite(STDERR, "\n{$aecFailures} failure(s)\n");
    exit(1);
}

echo "\nAll automation_entry_save_contract_test checks passed.\n";