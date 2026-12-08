<?php

declare(strict_types=1);

$root = dirname(__DIR__);
$entrypoint = (string) file_get_contents($root . '/docker/entrypoint.sh');
$errors = [];

if (preg_match('/chmod\s+-R\s+777\s+\$chmod_dirs/', $entrypoint) === 1) {
    $errors[] = 'entrypoint still chmods data trees world-writable';
}
if (preg_match('/chmod\s+777\s+\/app\/content\/collections/', $entrypoint) === 1) {
    $errors[] = 'entrypoint still chmods collections world-writable';
}
if (!str_contains($entrypoint, 'secure_data_tree')) {
    $errors[] = 'entrypoint missing secure_data_tree helper';
}
if (!str_contains($entrypoint, 'chown -R www-data:www-data')) {
    $errors[] = 'entrypoint should chown data trees to www-data';
}

if ($errors !== []) {
    fwrite(STDERR, implode("\n", $errors) . "\n");
    exit(1);
}

echo "docker_entrypoint_permissions_test: OK\n";