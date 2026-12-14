<?php
/**
 * Subdirectory install: project/ URL prefix and HTML path rewriting.
 */

declare(strict_types=1);

require_once dirname(__DIR__) . '/core/birkly_paths.php';
require_once dirname(__DIR__) . '/core/project_site.php';
require_once dirname(__DIR__) . '/core/hosting_urls.php';
require_once dirname(__DIR__) . '/core/project_site_filesystem.php';

$failures = 0;

function assert_true(string $name, bool $ok): void
{
    global $failures;
    echo $name . ': ' . ($ok ? 'PASS' : 'FAIL') . PHP_EOL;
    if (!$ok) {
        $failures++;
    }
}

function with_server_env(array $env, callable $fn): mixed
{
    $backup = [];
    foreach ($env as $key => $value) {
        $backup[$key] = $_SERVER[$key] ?? null;
        if ($value === null) {
            unset($_SERVER[$key]);
        } else {
            $_SERVER[$key] = $value;
        }
    }
    birkly_paths_reset_cache();
    unset($GLOBALS['__birkly_hosting_config']);
    $hostingPath = dirname(__DIR__) . '/settings/hosting.json';
    $hostingBackup = is_file($hostingPath) ? (string) file_get_contents($hostingPath) : null;
    if (is_file($hostingPath)) {
        @unlink($hostingPath);
    }
    $adminPath = dirname(__DIR__) . '/settings/admin.json';
    $adminBackup = is_file($adminPath) ? (string) file_get_contents($adminPath) : null;
    if (is_file($adminPath)) {
        @unlink($adminPath);
    }
    if (function_exists('birkly_hosting_reset_cache')) {
        birkly_hosting_reset_cache();
    }

    try {
        return $fn();
    } finally {
        foreach ($backup as $key => $value) {
            if ($value === null) {
                unset($_SERVER[$key]);
            } else {
                $_SERVER[$key] = $value;
            }
        }
        birkly_paths_reset_cache();
        unset($GLOBALS['__birkly_hosting_config']);
        if ($hostingBackup !== null) {
            file_put_contents($hostingPath, $hostingBackup);
        } elseif (is_file($hostingPath)) {
            @unlink($hostingPath);
        }
        if ($adminBackup !== null) {
            file_put_contents($adminPath, $adminBackup);
        } elseif (is_file($adminPath)) {
            @unlink($adminPath);
        }
        if (function_exists('birkly_hosting_reset_cache')) {
            birkly_hosting_reset_cache();
        }
    }
}

$indexPath = dirname(__DIR__) . '/project/index.html';
$indexBackup = is_file($indexPath) ? file_get_contents($indexPath) : null;
if (!is_file($indexPath)) {
    file_put_contents($indexPath, "<!DOCTYPE html><html><head><title>Test</title></head><body></body></html>\n");
}

$sampleHtml = <<<'HTML'
<!DOCTYPE html>
<html>
<head>
  <link rel="stylesheet" href="/project/css/marsk.css">
</head>
<body>
  <a href="/project/blog.html">Blog</a>
  <script src="/birkly-client.js"></script>
</body>
</html>
HTML;

with_server_env([
    'SCRIPT_NAME' => '/sites/demo/Birkly/admin/index.php',
    'REQUEST_URI' => '/sites/demo/Birkly/project/index.html',
    'HTTP_HOST' => 'example.test',
    'HTTPS' => 'off',
], static function () use ($sampleHtml): void {
    assert_true('base path detected', birkly_base_path() === '/sites/demo/Birkly');
    assert_true('site url prefix includes install base', birkly_public_site_url_prefix() === '/sites/demo/Birkly/project');
    assert_true('birkly_url project path', birkly_url('/project/css/x.css') === '/sites/demo/Birkly/project/css/x.css');

    $rewritten = birkly_project_rewrite_install_paths($sampleHtml);
    assert_true('rewrites css href', str_contains($rewritten, 'href="/sites/demo/Birkly/project/css/marsk.css"'));
    assert_true('rewrites page link', str_contains($rewritten, 'href="/sites/demo/Birkly/project/blog.html"'));
    assert_true(
        'rewrites client script',
        str_contains($rewritten, 'src="/sites/demo/Birkly/birkly-client.js')
            || preg_match('#src="/sites/demo/Birkly/birkly-client\\.js\\?v=#', $rewritten) === 1
    );

    $prepared = birkly_project_prepare_html_for_serve($sampleHtml);
    assert_true('prepare injects cms base meta', str_contains($prepared, 'name="birkly-cms-base"'));
    assert_true('prepare rewrites paths', str_contains($prepared, '/sites/demo/Birkly/project/css/marsk.css'));

    $info = birkly_project_site_info();
    assert_true('get_project_info prefix', ($info['site_url_prefix'] ?? '') === '/sites/demo/Birkly/project');
    assert_true('get_project_info cms_base_path', ($info['cms_base_path'] ?? '') === '/sites/demo/Birkly');
    assert_true(
        'get_project_info cms_web_base_url includes path',
        str_contains((string) ($info['cms_web_base_url'] ?? ''), '/sites/demo/Birkly')
    );

    $snippet = birkly_hosting_client_snippet();
    assert_true('client snippet uses web base', str_contains($snippet, 'data-cms-url="http://example.test/sites/demo/Birkly"'));
    assert_true('client snippet src prefixed', str_contains($snippet, '/sites/demo/Birkly/birkly-client.js'));
    $autoVisit = birkly_public_site_visit_url();
    assert_true(
        'auto visit url uses site root on subdirectory install',
        str_contains($autoVisit, '/sites/demo/Birkly/project')
    );
    $indexVisit = birkly_public_site_visit_url(['visit_url_format' => 'index']);
    assert_true(
        'explicit index format uses index.html',
        str_contains($indexVisit, '/sites/demo/Birkly/project/index.html')
    );
    assert_true(
        'resolve auto picks directory for subdir',
        birkly_resolve_visit_url_format(['visit_url_format' => 'auto']) === 'directory'
    );
});

with_server_env([
    'SCRIPT_NAME' => '/index.php',
    'REQUEST_URI' => '/project/index.html',
    'HTTP_HOST' => 'example.test',
    'HTTPS' => 'off',
], static function () use ($sampleHtml): void {
    assert_true('root install: no rewrite', birkly_project_rewrite_install_paths($sampleHtml) === $sampleHtml);
    assert_true('root install: prefix stays /project', birkly_public_site_url_prefix() === '/project');
    require_once dirname(__DIR__) . '/core/project_ssr.php';
    $indexExists = is_file(birkly_public_site_path() . '/index.html');
    $autoResolved = birkly_resolve_visit_url_format(['visit_url_format' => 'auto']);
    $hosting = birkly_hosting_load();
    $inferredProject = ($hosting['public_site_mode'] ?? 'none') === 'project'
        && birkly_hosting_public_base_url() !== '';
    $expectedAuto = birkly_base_path() !== '' || birkly_project_ssr_enabled() || $inferredProject
        ? 'directory'
        : ($indexExists ? 'index' : 'directory');
    assert_true(
        'auto on root install follows index presence',
        $autoResolved === $expectedAuto
    );
    $dirVisit = birkly_public_site_visit_url(['visit_url_format' => 'directory']);
    assert_true(
        'directory format ignores index.html suffix',
        str_contains($dirVisit, '/project') && !str_contains($dirVisit, 'index.html')
    );
});

if ($indexBackup !== null) {
    file_put_contents($indexPath, $indexBackup);
} elseif (is_file($indexPath)) {
    @unlink($indexPath);
}

echo PHP_EOL . 'birkly_subdir_project_paths_test: ' . ($failures === 0 ? 'PASS' : "FAIL ($failures)") . PHP_EOL;
exit($failures === 0 ? 0 : 1);
