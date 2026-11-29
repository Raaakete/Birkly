<?php
/**
 * Public forms rely on native submit for Enter in single-line fields (no global Enter trap).
 * Run: php tests/birkly_client_enter_key_test.php
 */

declare(strict_types=1);

$root = dirname(__DIR__);
$source = (string) file_get_contents($root . '/birkly-client.source.js');

if (!str_contains($source, 'Do not intercept Enter globally')) {
    fwrite(STDERR, "FAIL: expected Enter key documentation in birkly-client.source.js\n");
    exit(1);
}

if (preg_match('/addEventListener\s*\(\s*[\'"]keydown[\'"]/i', $source) === 1
    && preg_match('/keydown[\s\S]{0,400}Enter[\s\S]{0,200}preventDefault\s*\(/i', $source) === 1) {
    fwrite(STDERR, "FAIL: global Enter+preventDefault keydown handler found\n");
    exit(1);
}

fwrite(STDOUT, "birkly-client Enter behavior OK\n");