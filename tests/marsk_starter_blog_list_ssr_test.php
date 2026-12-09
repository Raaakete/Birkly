<?php

declare(strict_types=1);

/**
 * Marsk starter: a published blog entry with top-level status appears in SSR loops.
 */

$srcRoot = dirname(__DIR__);
$root = sys_get_temp_dir() . '/birkly-marsk-ssr-' . getmypid();

function marsk_ssr_copy_tree(string $from, string $to): void
{
    if (!is_dir($to) && !@mkdir($to, 0755, true) && !is_dir($to)) {
        throw new RuntimeException('Cannot create temp root');
    }
    $iterator = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($from, FilesystemIterator::SKIP_DOTS),
        RecursiveIteratorIterator::SELF_FIRST
    );
    foreach ($iterator as $item) {
        $target = $to . DIRECTORY_SEPARATOR . $iterator->getSubPathName();
        if ($item->isDir()) {
            if (!is_dir($target)) {
                mkdir($target, 0755, true);
            }
        } else {
            $parent = dirname($target);
            if (!is_dir($parent)) {
                mkdir($parent, 0755, true);
            }
            copy($item->getPathname(), $target);
        }
    }
}

try {
    marsk_ssr_copy_tree($srcRoot, $root);
} catch (Throwable $e) {
    fwrite(STDERR, 'marsk_starter_blog_list_ssr_test: copy failed: ' . $e->getMessage() . "\n");
    exit(1);
}

$GLOBALS['__birkly_project_root'] = $root;

require_once $root . '/core/birkly_paths.php';
require_once $root . '/core/demo_starter_templates.php';
require_once $root . '/core/entry_storage.php';
require_once $root . '/core/project_ssr.php';

$installed = birkly_demo_install_starter_template('marsk', $root);
if (($installed['success'] ?? false) !== true) {
    fwrite(STDERR, 'marsk_starter_blog_list_ssr_test: install failed: ' . ($installed['message'] ?? 'unknown') . "\n");
    exit(1);
}

$entryId = 'new-sourdough-' . bin2hex(random_bytes(4));
$entry = [
    'id' => $entryId,
    'slug' => 'our-new-sourdough-loaf',
    'title' => 'Our New Sourdough Loaf',
    'status' => 'published',
    'category' => 'Craft',
    'excerpt' => 'Fresh from the oven.',
    'art_class' => 'art--01',
    'date' => '2026-12-09',
    'created_at' => '2026-12-09T12:00:00+00:00',
    'en' => [
        'title' => 'Our New Sourdough Loaf',
        'content' => '<p>A test post from the first-hour regression suite.</p>',
    ],
];

if (!birkly_entry_write_record('blog', $entryId, $entry)) {
    fwrite(STDERR, "marsk_starter_blog_list_ssr_test: could not write blog entry\n");
    exit(1);
}

$indexPath = $root . '/' . birkly_public_site_dir() . '/index.html';
if (!is_readable($indexPath)) {
    fwrite(STDERR, "marsk_starter_blog_list_ssr_test: missing project index.html\n");
    exit(1);
}

$html = (string) file_get_contents($indexPath);
$data = birkly_project_ssr_build_data($html, [], 'en');
$rendered = birkly_project_ssr_render($html, $data);
if (!is_string($rendered) || $rendered === '') {
    fwrite(STDERR, "marsk_starter_blog_list_ssr_test: SSR render failed\n");
    exit(1);
}

$errors = [];
if (strpos($rendered, 'Our New Sourdough Loaf') === false) {
    $errors[] = 'home page render should list the new published post title';
}
if (strpos($rendered, 'quiet hour') === false && strpos($rendered, 'Bread, patience') === false) {
    $errors[] = 'demo blog posts should still render from the Marsk starter pack';
}

if ($errors !== []) {
    fwrite(STDERR, implode("\n", $errors) . "\n");
    exit(1);
}

// Cleanup best-effort
$GLOBALS['__birkly_project_root'] = $srcRoot;

echo "marsk_starter_blog_list_ssr_test: OK\n";