<?php

declare(strict_types=1);

$root = dirname(__DIR__);
require_once $root . '/core/project_site.php';
require_once $root . '/core/birkly_paths.php';

$errors = [];

paths_assert(
    birkly_normalize_request_path('/./settings/security.json') === '/settings/security.json',
    'dot segment collapses to settings path',
    $errors
);
paths_assert(
    birkly_normalize_request_path('/admin/../settings/security.json') === '/settings/security.json',
    'parent segment resolves before private check',
    $errors
);
paths_assert(
    birkly_is_private_tree_uri('/plugins/../data/plugins/x/file.txt'),
    'dot traversal into data tree is private',
    $errors
);

function paths_assert(bool $cond, string $label, array &$errors): void
{
    if ($cond) {
        return;
    }
    $errors[] = $label;
}

$saved = [
    'SCRIPT_NAME' => $_SERVER['SCRIPT_NAME'] ?? null,
    'REQUEST_URI' => $_SERVER['REQUEST_URI'] ?? null,
];

$_SERVER['SCRIPT_NAME'] = '/data/plugins/commerce/encryption_key.txt';
paths_assert(birkly_paths_detect_from_script() === '', 'ignore /data prefix before /plugins/ in SCRIPT_NAME', $errors);

$_SERVER['SCRIPT_NAME'] = '/content/api/bootstrap.php';
paths_assert(birkly_paths_detect_from_script() === '', 'ignore /content prefix before /api/ in SCRIPT_NAME', $errors);

$_SERVER['SCRIPT_NAME'] = '/subdir/plugins/events/assets/events-storefront.js';
paths_assert(
    birkly_paths_detect_from_script() === '/subdir',
    'normal subfolder install before /plugins/ still detected',
    $errors
);

$_SERVER['REQUEST_URI'] = '/settings/plugins/foo/bar';
paths_assert(birkly_paths_detect_from_request_uri() === '', 'ignore /settings before /api/ segment in REQUEST_URI', $errors);

foreach ($saved as $key => $value) {
    if ($value === null) {
        unset($_SERVER[$key]);
    } else {
        $_SERVER[$key] = $value;
    }
}

if ($errors !== []) {
    fwrite(STDERR, implode("\n", $errors) . "\n");
    exit(1);
}

echo "birkly_paths_builtin_base_test ok\n";