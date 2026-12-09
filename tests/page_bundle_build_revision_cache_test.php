<?php

declare(strict_types=1);

$root = dirname(__DIR__);
$tmp = sys_get_temp_dir() . '/birkly-build-rev-cache-' . getmypid();
mkdir($tmp . '/content/collections/blog/entries', 0755, true);
mkdir($tmp . '/settings', 0755, true);

$GLOBALS['__birkly_project_root'] = $tmp;

file_put_contents($tmp . '/BUILD_REVISION', "rev-one\n");
file_put_contents($tmp . '/settings/storage.json', json_encode(['driver' => 'flatfile'], JSON_THROW_ON_ERROR));
file_put_contents($tmp . '/content/collections/blog/collection.json', json_encode([
    'slug' => 'blog',
    'title' => 'Blog',
    'allow_public_read' => true,
], JSON_THROW_ON_ERROR));

require_once $root . '/core/storage/StorageFactory.php';
require_once $root . '/core/page_bundle_helpers.php';

StorageFactory::reset();
$storage = StorageFactory::createStorage($tmp . '/content');

$rev1 = birkly_page_bundle_compute_revision($storage, [], 'en');
file_put_contents($tmp . '/BUILD_REVISION', "rev-two\n");
$rev2 = birkly_page_bundle_compute_revision($storage, [], 'en');

if ($rev1 === $rev2) {
    fwrite(STDERR, "page_bundle_build_revision_cache_test: revision should change when BUILD_REVISION changes\n");
    exit(1);
}

echo "page_bundle_build_revision_cache_test: OK\n";