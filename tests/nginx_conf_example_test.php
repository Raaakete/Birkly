<?php
/**
 * nginx.conf.example — PHP under /api/ must reach FPM; deny rules stay present.
 */
declare(strict_types=1);

$root = dirname(__DIR__);
$errors = [];

function nce_fail(string $msg): void
{
    global $errors;
    $errors[] = $msg;
}

$config = (string) file_get_contents($root . '/nginx.conf.example');

if (!str_contains($config, 'location ~ \\.php$')) {
    nce_fail('example config must include a PHP fastcgi location');
}

if (preg_match(
    '/location\s+~\s+\^\/\(api\|admin\)\//',
    $config
) === 1) {
    nce_fail('example must not use try_files catch-all for /api/ and /admin/ ahead of PHP');
}

$phpPos = strpos($config, 'location ~ \\.php$');
$denyPos = strpos($config, 'private-files');
if ($phpPos === false || $denyPos === false) {
    nce_fail('example must define both PHP handling and private-files deny rules');
}

if (!str_contains($config, 'location ~* ^/(core|settings|users|content|data|private-files')) {
    nce_fail('example must deny private trees including private-files and data');
}

if ($errors !== []) {
    fwrite(STDERR, implode("\n", $errors) . "\n");
    exit(1);
}

echo "nginx_conf_example_test ok\n";