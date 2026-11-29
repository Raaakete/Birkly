<?php
/**
 * Root-absolute rewrite for relative entry HTML under nested public paths.
 * Run: php tests/project_relative_entry_urls_test.php
 */

declare(strict_types=1);

$root = dirname(__DIR__);
require_once $root . '/core/project_site.php';

function assert_contains(string $label, string $needle, string $haystack): void
{
    if (!str_contains($haystack, $needle)) {
        fwrite(STDERR, "FAIL: {$label}\n");
        fwrite(STDERR, "  expected substring: {$needle}\n");
        fwrite(STDERR, "  in: {$haystack}\n");
        exit(1);
    }
    fwrite(STDOUT, "{$label}: PASS\n");
}

$_SERVER['REQUEST_URI'] = '/blog/sample-post';
$html = '<article><p><a href="docs/guide.pdf">Guide</a> <img src="media/hero.jpg" alt=""></p></article>';
$rewritten = birkly_project_rewrite_relative_asset_urls_in_html($html);
assert_contains('href root-absolute', 'href="/docs/guide.pdf"', $rewritten);
assert_contains('src root-absolute', 'src="/media/hero.jpg"', $rewritten);

$external = '<a href="https://example.com/x">x</a>';
$kept = birkly_project_rewrite_relative_asset_urls_in_html($external);
if ($kept !== $external) {
    fwrite(STDERR, "FAIL: external href unchanged\n");
    exit(1);
}
fwrite(STDOUT, "external href unchanged: PASS\n");

fwrite(STDOUT, "OK\n");