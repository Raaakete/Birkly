<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/core/request_path_guards.php';

$failures = 0;
$assert = static function (string $label, bool $ok) use (&$failures): void {
    fwrite(STDOUT, $label . ': ' . ($ok ? "PASS\n" : "FAIL\n"));
    if (!$ok) {
        $failures++;
    }
};

$assert('strict id rejects traversal', birkly_strict_request_identifier('../etc') === null);
$assert('strict id rejects encoded slash', birkly_strict_request_identifier('foo%2Fbar') === null);
$assert('strict id rejects null byte', birkly_strict_request_identifier("ab\x00cd") === null);
$assert('strict id accepts real id', birkly_strict_request_identifier('entry_12-ab') === 'entry_12-ab');
$traversal = birkly_resolve_collection_directories('../settings');
$assert('resolve collection rejects traversal', ($traversal['ok'] ?? true) === false);

$testRoot = sys_get_temp_dir() . '/content-path-guard-' . uniqid();
mkdir($testRoot . '/content/collections/demo-collection', 0755, true);
file_put_contents($testRoot . '/content/collections/demo-collection/collection.json', json_encode(['slug' => 'demo-collection'], JSON_THROW_ON_ERROR));

$prevRoot = $GLOBALS['__birkly_project_root'] ?? null;
$GLOBALS['__birkly_project_root'] = $testRoot;
$good = birkly_resolve_collection_directories('demo-collection');
$assert('resolve collection accepts real slug', ($good['ok'] ?? false) === true);
$GLOBALS['__birkly_project_root'] = $prevRoot;

fwrite(STDOUT, "\ncontent_path_guards_test: " . ($failures === 0 ? "PASS\n" : "FAIL ($failures)\n"));
exit($failures === 0 ? 0 : 1);