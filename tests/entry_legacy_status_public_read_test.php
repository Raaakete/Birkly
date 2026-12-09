<?php

declare(strict_types=1);

$root = dirname(__DIR__);
$tmp = sys_get_temp_dir() . '/birkly-legacy-public-' . bin2hex(random_bytes(4));
$content = $tmp . '/content';
$project = $tmp . '/project';
mkdir($content . '/collections/blog/entries', 0755, true);
mkdir($project, 0755, true);
mkdir($tmp . '/settings', 0755, true);

$GLOBALS['__birkly_project_root'] = $tmp;

file_put_contents($tmp . '/settings/storage.json', json_encode(['driver' => 'flatfile'], JSON_THROW_ON_ERROR));

$stamp = '2026-07-01T08:00:00+00:00';
file_put_contents($content . '/collections/blog/collection.json', json_encode([
    'slug' => 'blog',
    'title' => 'Blog',
    'allow_public_read' => true,
    'multilanguage' => ['enabled' => true, 'languages' => ['en']],
], JSON_THROW_ON_ERROR));

file_put_contents($content . '/collections/blog/entries/legacy-post.json', json_encode([
    'id' => 'legacy-post',
    'slug' => 'legacy-sourdough',
    'updated_at' => $stamp,
    'en' => [
        'title' => 'Legacy post',
        'status' => 'published',
        'content' => '<p>v0.0.8 Marsk</p>',
    ],
], JSON_THROW_ON_ERROR));

$loopTpl = "{for each entry in 'blog'}{title}{endfor}";
file_put_contents($project . '/index.html', $loopTpl);
file_put_contents($project . '/blog.html', $loopTpl);

require_once $root . '/core/birkly_paths.php';
require_once $root . '/core/storage/StorageFactory.php';
require_once $root . '/core/public_read.php';
require_once $root . '/core/project_ssr.php';

StorageFactory::reset();
$storage = StorageFactory::createStorage($content);

$list = birkly_public_list_entries($storage, 'blog', 'en');
if (($list['status'] ?? '') !== 'ok') {
    fwrite(STDERR, "entry_legacy_status_public_read_test: public list failed\n");
    exit(1);
}
$entries = $list['data']['entries'] ?? [];
$found = false;
foreach ($entries as $row) {
    if (($row['slug'] ?? '') === 'legacy-sourdough' || ($row['title'] ?? '') === 'Legacy post') {
        $found = true;
        break;
    }
}
if (!$found) {
    fwrite(STDERR, "entry_legacy_status_public_read_test: legacy post missing from public list\n");
    exit(1);
}

$onDisk = json_decode(file_get_contents($content . '/collections/blog/entries/legacy-post.json'), true);
if (($onDisk['status'] ?? '') !== '') {
    fwrite(STDERR, "entry_legacy_status_public_read_test: public path should not persist status on disk\n");
    exit(1);
}

$data = birkly_project_ssr_build_data($loopTpl, [], 'en', $storage);
$indexHtml = birkly_project_ssr_render($loopTpl, $data);
if (!is_string($indexHtml) || strpos($indexHtml, 'Legacy post') === false) {
    fwrite(STDERR, "entry_legacy_status_public_read_test: index SSR should list legacy post\n");
    exit(1);
}

$dataBlog = birkly_project_ssr_build_data($loopTpl, [], 'en', $storage);
$blogHtml = birkly_project_ssr_render($loopTpl, $dataBlog);
if (!is_string($blogHtml) || strpos($blogHtml, 'Legacy post') === false) {
    fwrite(STDERR, "entry_legacy_status_public_read_test: blog SSR should list legacy post\n");
    exit(1);
}

require_once $root . '/core/entry_legacy_status.php';
$bogus = birkly_entry_normalize_legacy_root_status_array([
    'en' => ['status' => 'featured'],
], ['en']);
if (array_key_exists('status', $bogus)) {
    fwrite(STDERR, "entry_legacy_status_public_read_test: non-canonical locale status must not lift\n");
    exit(1);
}

echo "entry_legacy_status_public_read_test: OK\n";