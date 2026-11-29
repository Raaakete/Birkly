<?php
/**
 * Relative asset URL rewriter — folder mismatch (pretty URLs) only.
 * Run: php tests/project_relative_entry_urls_test.php
 */

declare(strict_types=1);

$root = dirname(__DIR__);
require_once $root . '/core/project_site.php';

function assert_eq(string $label, string $expected, string $actual): void
{
    if ($expected !== $actual) {
        fwrite(STDERR, "FAIL: {$label}\n");
        fwrite(STDERR, "  expected: {$expected}\n");
        fwrite(STDERR, "  actual:   {$actual}\n");
        exit(1);
    }
    fwrite(STDOUT, "{$label}: PASS\n");
}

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

$rootPage = '<html><body><a href="about.html">About</a><img src="img/logo.png" alt=""></body></html>';
$_SERVER['REQUEST_URI'] = '/index.html';
assert_eq(
    'root page byte-identical',
    $rootPage,
    birkly_project_rewrite_relative_asset_urls_in_html($rootPage, '/index.html')
);

$docsPage = '<html><body><img src="img/x.png" alt=""><a href="guide.pdf">G</a></body></html>';
$_SERVER['REQUEST_URI'] = '/docs/guide.html';
assert_eq(
    'subfolder page byte-identical',
    $docsPage,
    birkly_project_rewrite_relative_asset_urls_in_html($docsPage, '/docs/guide.html')
);

$_SERVER['REQUEST_URI'] = '/docs/nested/page.html';
$parentLink = '<a href="../x">up</a>';
$rewrittenParent = birkly_project_rewrite_relative_asset_urls_in_html($parentLink, '/docs/nested/page.html');
assert_eq('subfolder keeps relative when dirs match', $parentLink, $rewrittenParent);

$_SERVER['REQUEST_URI'] = '/blog/sample-post';
$detailHtml = '<a href="post.html">Post</a><img src="img/hero.jpg" alt="">';
$detail = birkly_project_rewrite_relative_asset_urls_in_html($detailHtml, '/blog-post.html');
assert_contains('pretty detail href', 'href="/post.html"', $detail);
assert_contains('pretty detail src', 'src="/img/hero.jpg"', $detail);

$codeSample = '<pre><code>&lt;a href="post.html?x=1"&gt;</code></pre><a href="live.html">Live</a>';
$_SERVER['REQUEST_URI'] = '/blog/sample-post';
$codeOut = birkly_project_rewrite_relative_asset_urls_in_html($codeSample, '/blog-post.html');
assert_contains('code sample untouched', 'href="post.html?x=1"', $codeOut);
assert_contains('live link rewritten', 'href="/live.html"', $codeOut);

$dataHref = '<div data-href="post.html">x</div><a href="real.html">y</a>';
$_SERVER['REQUEST_URI'] = '/blog/sample-post';
$dataOut = birkly_project_rewrite_relative_asset_urls_in_html($dataHref, '/blog-post.html');
assert_contains('data-href untouched', 'data-href="post.html"', $dataOut);
assert_contains('real href rewritten', 'href="/real.html"', $dataOut);

$schemes = '<a href="ftp://files.example/x">f</a><a href="sms:123">s</a><a href="https://example.com">e</a>';
$_SERVER['REQUEST_URI'] = '/blog/sample-post';
$schemeOut = birkly_project_rewrite_relative_asset_urls_in_html($schemes, '/blog-post.html');
assert_eq('non-http schemes untouched', $schemes, $schemeOut);

$wellKnown = '<a href=".well-known/agent.json">w</a>';
$_SERVER['REQUEST_URI'] = '/blog/sample-post';
$wkOut = birkly_project_rewrite_relative_asset_urls_in_html($wellKnown, '/blog-post.html');
assert_contains('dot-prefixed relative path preserved', 'href="/.well-known/agent.json"', $wkOut);

fwrite(STDOUT, "OK\n");