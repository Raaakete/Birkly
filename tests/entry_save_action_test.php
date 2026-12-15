<?php
/**
 * Regression: admin entry editor posts ?action=save without entry_id for new
 * entries. That must resolve to create so entry_created automations fire.
 */

require_once __DIR__ . '/../core/entry_slug.php';

$failures = 0;
function assert_true(bool $cond, string $msg): void
{
    global $failures;
    if ($cond) {
        echo "PASS $msg\n";
        return;
    }
    $failures++;
    echo "FAIL $msg\n";
}

echo "Entry save action resolution tests\n\n";

assert_true(
    function_exists('birkly_resolve_entry_save_action'),
    'birkly_resolve_entry_save_action is defined'
);

assert_true(
    birkly_resolve_entry_save_action('') === 'create',
    'empty entry_id is create'
);

assert_true(
    birkly_resolve_entry_save_action(null) === 'create',
    'null entry_id is create'
);

assert_true(
    birkly_resolve_entry_save_action('   ') === 'create',
    'whitespace entry_id is create'
);

assert_true(
    birkly_resolve_entry_save_action('abc123') === 'update',
    'present entry_id is update'
);

$coreSave = file_get_contents(__DIR__ . '/../core/entry_save.php');
assert_true(
    str_contains($coreSave, 'birkly_resolve_entry_save_action'),
    'birkly_entry_save uses resolve helper'
);
assert_true(
    str_contains($coreSave, "do_action('birkly_entry_saved'") &&
    str_contains($coreSave, '$isNewEntry'),
    'birkly_entry_saved action includes is_new from isNewEntry'
);
$adminEntries = file_get_contents(__DIR__ . '/../api/admin_entries.php');
assert_true(
    str_contains($adminEntries, 'birkly_entry_save('),
    'saveEntry delegates to birkly_entry_save'
);

$publicSubmit = file_get_contents(__DIR__ . '/../api/public_submit.php');
assert_true(
    str_contains($publicSubmit, 'birkly_entry_save(') &&
    str_contains($publicSubmit, "'origin_channel' => 'visitor'"),
    'public_submit saves via core entry_save with visitor origin_channel for automations'
);
assert_true(
    str_contains($coreSave, "'origin_channel'") && str_contains($coreSave, '$savedPayload'),
    'core entry_save attaches origin_channel on birkly_entry_saved when provided'
);

if ($failures > 0) {
    fwrite(STDERR, "\n$failures failure(s)\n");
    exit(1);
}

echo "\nAll entry save action tests passed.\n";
exit(0);
