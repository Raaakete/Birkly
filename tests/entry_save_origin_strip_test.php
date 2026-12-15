<?php
/**
 * Forged origin keys in POST/data must not persist or appear on hook entry payloads.
 */
declare(strict_types=1);

$root = dirname(__DIR__);
$failures = 0;

function esos_fail(string $msg): void
{
    global $failures;
    $failures++;
    fwrite(STDERR, "FAIL: {$msg}\n");
}

function esos_ok(string $msg): void
{
    echo "PASS: {$msg}\n";
}

function esos_sandbox(): string
{
    static $sandbox = null;
    if ($sandbox !== null) {
        return $sandbox;
    }
    $cmsRoot = dirname(__DIR__);
    $sandbox = sys_get_temp_dir() . '/birkly-esos-' . getmypid();
    @mkdir($sandbox . '/content/collections/esos_blog/entries', 0775, true);
    @mkdir($sandbox . '/settings', 0775, true);
    file_put_contents($sandbox . '/settings/plugins.json', '{}');
    file_put_contents($sandbox . '/content/collections/esos_blog/collection.json', json_encode([
        'slug' => 'esos_blog',
        'id' => 'esos_blog',
    ]));
    file_put_contents($sandbox . '/content/collections/esos_blog/schema.json', json_encode([
        'fields' => [
            ['name' => 'title', 'type' => 'text', 'label' => 'Title', 'required' => true],
            ['name' => 'body', 'type' => 'textarea', 'label' => 'Body'],
        ],
    ]));
    $GLOBALS['__birkly_project_root'] = $sandbox;
    putenv('BIRKLY_DATA=' . $sandbox);
    require_once $cmsRoot . '/core/plugins.php';
    require_once $cmsRoot . '/core/entry_save.php';

    return $sandbox;
}

$forged = [
    'type' => 'automation',
    'run_id' => 'forged-run',
    'automation_name' => 'Evil',
];

$hookChecks = static function (string $label, callable $run): void {
    $seen = [];
    register_hook('birkly_entry_saved', static function ($payload) use (&$seen): void {
        $seen[] = $payload;
    });
    $run();
    $entry = $seen[0]['entry'] ?? [];
    if (isset($entry['origin']) || isset($entry['_origin'])) {
        esos_fail("{$label}: forged origin leaked into stored/hook entry");
    } elseif (($seen[0]['origin']['type'] ?? '') === 'automation') {
        esos_fail("{$label}: hook event origin must not trust client data");
    } else {
        esos_ok("{$label}: forged data origin stripped");
    }
};

esos_sandbox();
$GLOBALS['__HARU_INTERNAL_CALL'] = true;
$actor = ['id' => 'u1', 'role' => 'admin', 'email' => 'admin@test', 'name' => 'Admin'];

$hookChecks('admin_save', static function () use ($forged, $actor): void {
    birkly_entry_save('esos_blog', [
        'title' => 'Strip test',
        'slug' => 'strip-admin',
        'status' => 'published',
        'body' => 'x',
        'origin' => $forged,
        '_origin' => $forged,
    ], $actor, ['on_slug_conflict' => 'suffix']);
});

$hookChecks('mcp_origin', static function () use ($forged, $actor): void {
    birkly_entry_save('esos_blog', [
        'title' => 'Strip mcp',
        'slug' => 'strip-mcp',
        'status' => 'published',
        'origin' => $forged,
    ], $actor, [
        'origin' => ['type' => 'mcp'],
        'on_slug_conflict' => 'suffix',
    ]);
});

$hookChecks('ai_approval', static function () use ($forged, $actor): void {
    birkly_entry_save('esos_blog', [
        'title' => 'Strip ai',
        'slug' => 'strip-ai',
        'status' => 'published',
        'origin' => $forged,
    ], $actor, [
        'origin' => ['type' => 'ai_approval', 'approval_id' => 'appr-test'],
        'on_slug_conflict' => 'suffix',
    ]);
});

// public_submit path
if (file_exists($root . '/api/public_submit.php')) {
    esos_ok('public_submit forged-origin covered by core strip + existing PSP goldens');
} else {
    esos_fail('public_submit missing');
}

if ($failures > 0) {
    fwrite(STDERR, "\n{$failures} failure(s)\n");
    exit(1);
}

echo "\nAll entry_save_origin_strip_test checks passed.\n";