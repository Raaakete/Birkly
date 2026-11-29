<?php
/**
 * Each AI crawler group in robots.txt augment gets its own Allow lines (incl. sitemap).
 * Run: php tests/robots_sitemap_dedupe_test.php
 */

declare(strict_types=1);

$root = dirname(__DIR__);
require_once $root . '/core/ai_presence.php';
require_once $root . '/core/ai_presence_discovery.php';

birkly_ai_presence_reset_for_tests();
$draft = birkly_ai_presence_default_draft();
$draft['identity']['official_name'] = 'Robots Test';
$draft['publication_settings']['enabled'] = true;
$draft['publication_settings']['discovery_ai_crawlers'] = true;
birkly_ai_presence_save_draft($draft);
birkly_ai_presence_publish();

/**
 * @return array<string, string>
 */
function robots_test_sections(string $body): array
{
    $sections = [];
    $current = '';
    $buf = '';
    foreach (preg_split("/\r\n|\n|\r/", $body) as $line) {
        if (preg_match('/^\s*User-agent:\s*(.+)$/i', $line, $m)) {
            if ($current !== '') {
                $sections[$current] = $buf;
            }
            $current = trim($m[1]);
            $buf = '';
            continue;
        }
        if ($current !== '') {
            $buf .= $line . "\n";
        }
    }
    if ($current !== '') {
        $sections[$current] = $buf;
    }

    return $sections;
}

$body = "User-agent: *\nDisallow:\n";
$out = birkly_ai_presence_discovery_robots_augment($body);
$agents = birkly_ai_presence_discovery_ai_crawler_agents();
$sections = robots_test_sections($out);

foreach ($agents as $agent) {
    if (!isset($sections[$agent])) {
        fwrite(STDERR, "FAIL: missing User-agent block for {$agent}\n{$out}\n");
        exit(1);
    }
    if (!preg_match('/^Allow:\s*\/sitemap\.xml\s*$/mi', $sections[$agent])) {
        fwrite(STDERR, "FAIL: {$agent} block missing Allow: /sitemap.xml\n{$sections[$agent]}\n");
        exit(1);
    }
}

$totalAllows = preg_match_all('/^Allow:\s*\/sitemap\.xml\s*$/mi', $out) ?: 0;
if ($totalAllows < count($agents)) {
    fwrite(STDERR, "FAIL: expected at least " . count($agents) . " Allow: /sitemap.xml lines, got {$totalAllows}\n{$out}\n");
    exit(1);
}

fwrite(STDOUT, "robots AI crawler Allow /sitemap.xml per group: PASS\n");