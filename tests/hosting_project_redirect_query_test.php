<?php

declare(strict_types=1);

$root = dirname(__DIR__);
require_once $root . '/core/hosting_urls.php';

$target = '/post.html';
$withQuery = birkly_hosting_redirect_with_request_query($target);
$_SERVER['QUERY_STRING'] = 'collection=blog&slug=test-post';
$withQuery = birkly_hosting_redirect_with_request_query($target);

if (!str_contains($withQuery, 'collection=blog') || !str_contains($withQuery, 'slug=test-post')) {
    fwrite(STDERR, "hosting_project_redirect_query_test: query string not preserved: {$withQuery}\n");
    exit(1);
}

unset($_SERVER['QUERY_STRING']);

echo "hosting_project_redirect_query_test: OK\n";