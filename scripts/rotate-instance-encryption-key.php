#!/usr/bin/env php
<?php

declare(strict_types=1);

$root = dirname(__DIR__);
require_once $root . '/core/birkly_paths.php';
require_once $root . '/core/secret_key_rotation.php';

$regenerateRelay = true;
foreach ($argv as $arg) {
    if ($arg === '--no-feedback-relay') {
        $regenerateRelay = false;
    }
}

if (PHP_SAPI !== 'cli') {
    fwrite(STDERR, "This script must be run from the command line.\n");
    exit(1);
}

$result = birkly_rotate_instance_encryption_key($regenerateRelay);
if (empty($result['ok'])) {
    fwrite(STDERR, ($result['error'] ?? 'Rotation failed') . "\n");
    exit(1);
}

echo 'Rotated ' . (int) ($result['rotated'] ?? 0) . " ciphertext field(s).\n";
if (!empty($result['feedback_relay_regenerated'])) {
    echo "Regenerated platform feedback relay secret (update Ops relay config if used).\n";
}
exit(0);