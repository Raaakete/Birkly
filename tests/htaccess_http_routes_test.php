<?php
/**
 * Every core HTTP route must have a matching Apache rewrite to its handler.
 * Run: php tests/htaccess_http_routes_test.php
 */
declare(strict_types=1);

$root = dirname(__DIR__);
$errors = [];

require_once $root . '/core/http_routes.php';

$htaccess = (string) file_get_contents($root . '/.htaccess');
if (!str_contains($htaccess, 'RewriteRule ^ index.php [L,QSA]')) {
    $errors[] = 'missing front-controller fallback RewriteRule ^ index.php [L,QSA]';
}
if (!str_contains($htaccess, 'backups')) {
    $errors[] = 'missing HTTP deny for backups/';
}
foreach (birkly_http_route_map() as $route => $handler) {
    $handlerPath = ltrim($handler, '/');
    if (!str_contains($htaccess, $handlerPath)) {
        $errors[] = 'missing .htaccess rewrite for ' . $route . ' → ' . $handler;
    }
}

if ($errors !== []) {
    fwrite(STDERR, implode("\n", $errors) . "\n");
    exit(1);
}

echo "htaccess_http_routes_test ok\n";