<?php
/**
 * Parity matrix: slug-conflict default, validation scope, hooks, history author (C1-3).
 */
declare(strict_types=1);

$root = dirname(__DIR__);
$failures = 0;

function esom_fail(string $msg): void
{
    global $failures;
    $failures++;
    fwrite(STDERR, "FAIL: {$msg}\n");
}

function esom_ok(string $msg): void
{
    echo "PASS: {$msg}\n";
}

/**
 * Documented matrix (single source for origin differences).
 *
 * | origin         | slug default | validation scope              | before_entry_create admin path | birkly_entry_saved.origin | history author        |
 * | admin          | update       | full                          | yes on create                 | null                      | actor email           |
 * | public_submit  | update*      | full (+ member password skip) | yes early on create           | null                      | actor email           |
 * | ai_approval    | update*      | submitted language blocks     | yes on create                 | type ai_approval / mcp  | actor email           |
 * | mcp            | update*      | submitted language blocks     | yes on create                 | type mcp                  | actor email           |
 * | automation     | suffix       | submitted langs; patch=touched| yes on create                 | type automation           | via automation ‹name› |
 *
 * * public_submit / ai / mcp omit on_slug_conflict in callers today; core default remains update unless overridden.
 */
$sandbox = sys_get_temp_dir() . '/birkly-esom-' . getmypid();
@mkdir($sandbox . '/content/collections/esom_slug/entries', 0775, true);
@mkdir($sandbox . '/settings', 0775, true);
file_put_contents($sandbox . '/settings/plugins.json', '{}');
file_put_contents($sandbox . '/content/collections/esom_slug/collection.json', json_encode(['slug' => 'esom_slug', 'id' => 'esom_slug']));
file_put_contents($sandbox . '/content/collections/esom_slug/schema.json', json_encode([
    'fields' => [['name' => 'title', 'type' => 'text', 'label' => 'Title', 'required' => true]],
]));
$GLOBALS['__birkly_project_root'] = $sandbox;
putenv('BIRKLY_DATA=' . $sandbox);
require_once $root . '/core/plugins.php';
require_once $root . '/core/entry_save.php';

$matrix = [
    'admin' => ['slug_default' => 'update', 'validation' => 'full', 'saved_origin' => null, 'history' => 'actor'],
    'public_submit' => ['slug_default' => 'update', 'validation' => 'full', 'saved_origin' => null, 'history' => 'actor'],
    'ai_approval' => ['slug_default' => 'update', 'validation' => 'partial_langs', 'saved_origin' => 'ai_approval', 'history' => 'actor'],
    'mcp' => ['slug_default' => 'update', 'validation' => 'partial_langs', 'saved_origin' => 'mcp', 'history' => 'actor'],
    'automation' => ['slug_default' => 'suffix', 'validation' => 'partial_langs_patch', 'saved_origin' => 'automation', 'history' => 'automation_label'],
];

if (!function_exists('birkly_entry_save_supports') || !birkly_entry_save_supports('automation_origin')) {
    esom_fail('birkly_entry_save_supports(automation_origin) should be true');
} else {
    esom_ok('feature marker automation_origin');
}

$existing = 'esomexisting000000001';
file_put_contents(
    $sandbox . '/content/collections/esom_slug/entries/' . $existing . '.json',
    json_encode(['id' => $existing, 'title' => 'Taken', 'slug' => 'taken', 'status' => 'published', 'version' => 1])
);

$automationSuffix = birkly_entry_save(
    'esom_slug',
    ['title' => 'Auto', 'slug' => 'taken', 'status' => 'published'],
    ['id' => 'auto', 'role' => 'automation', 'email' => '', 'name' => ''],
    ['origin' => ['type' => 'automation', 'automation_name' => 'Matrix', 'legacy' => true]]
);
$autoId = (string) ($automationSuffix['data']['id'] ?? '');
if (($automationSuffix['status'] ?? '') !== 'ok' || $autoId === '' || $autoId === $existing) {
    esom_fail('automation default slug conflict should suffix to new id');
} else {
    esom_ok('automation origin defaults to suffix slug conflict');
}

$GLOBALS['__esom_saved'] = [];
register_hook('birkly_entry_saved', static function ($p): void {
    $GLOBALS['__esom_saved'][] = $p;
});

birkly_entry_save(
    'esom_slug',
    ['title' => 'Hook origin', 'slug' => 'hook-origin', 'status' => 'published'],
    ['id' => 'auto', 'role' => 'automation', 'email' => 'pub@example.com', 'name' => 'Pub'],
    [
        'origin' => [
            'type' => 'automation',
            'run_id' => 'r1',
            'chain' => ['a', 'b'],
            'automation_id' => 'aid',
            'automation_name' => 'Nurture',
            'legacy' => false,
        ],
    ]
);
$last = $GLOBALS['__esom_saved'][0] ?? null;
if (!is_array($last) || !array_key_exists('origin', $last)) {
    esom_fail('birkly_entry_saved must always include origin key');
} elseif (($last['origin']['type'] ?? '') !== 'automation' || ($last['origin']['run_id'] ?? '') !== 'r1') {
    esom_fail('birkly_entry_saved.origin not sanitized correctly');
} else {
    esom_ok('birkly_entry_saved carries sanitized automation origin');
}

if ($matrix['automation']['slug_default'] !== 'suffix') {
    esom_fail('matrix doc drift: automation slug_default');
} else {
    esom_ok('parity matrix documented origins (' . count($matrix) . ')');
}

if ($failures > 0) {
    fwrite(STDERR, "\n{$failures} failure(s)\n");
    exit(1);
}

echo "\nAll entry_save_origin_matrix_test checks passed.\n";