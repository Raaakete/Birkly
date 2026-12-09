<?php

declare(strict_types=1);

$root = dirname(__DIR__);
$tmp = sys_get_temp_dir() . '/birkly-entry-editor-permalink-' . getmypid();
$project = $tmp . '/project';
mkdir($project, 0755, true);

$GLOBALS['__birkly_project_root'] = $tmp;

file_put_contents($project . '/post.html', '<html><body><script>location.search</script> collection=blog slug=x</body></html>');
mkdir($tmp . '/settings', 0755, true);
file_put_contents($tmp . '/settings/hosting.json', json_encode([
    'public_site_mode' => 'project',
], JSON_THROW_ON_ERROR));

require_once $root . '/core/hosting_urls.php';
if (function_exists('birkly_hosting_reset_cache')) {
    birkly_hosting_reset_cache();
}
require_once $root . '/api/admin_templates.php';

$permalink = birkly_admin_entry_public_permalink_template('blog');
if ($permalink !== '/post.html?collection=blog&slug={slug}') {
    fwrite(STDERR, "admin_entry_editor_permalink_test: unexpected permalink: " . ($permalink ?? 'null') . "\n");
    exit(1);
}

$sidebar = birkly_admin_entry_sidebar_context(['slug' => 'blog', 'name' => 'Blog'], 'test-entry');
if (($sidebar['public_permalink_template'] ?? '') !== $permalink) {
    fwrite(STDERR, "admin_entry_editor_permalink_test: sidebar missing permalink template\n");
    exit(1);
}

echo "admin_entry_editor_permalink_test: OK\n";