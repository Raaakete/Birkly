<?php
/**
 * robots.txt augment must not duplicate Allow: /sitemap.xml lines.
 * Run: php tests/robots_sitemap_dedupe_test.php
 */

declare(strict_types=1);

$root = dirname(__DIR__);
require_once $root . '/core/ai_presence_discovery.php';

// Stub publication + settings via minimal body that already allows sitemap.
$body = "User-agent: *\nDisallow:\nAllow: /sitemap.xml\n";
$out = birkly_ai_presence_discovery_robots_augment($body);
$sitemapAllows = preg_match_all('/^Allow:\s*\/sitemap\.xml\s*$/mi', $out) ?: 0;
if ($sitemapAllows > 1) {
    fwrite(STDERR, "FAIL: duplicated Allow: /sitemap.xml (count={$sitemapAllows})\n{$out}\n");
    exit(1);
}

fwrite(STDOUT, "robots Allow /sitemap.xml dedupe: PASS\n");