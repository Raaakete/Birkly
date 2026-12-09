<?php

declare(strict_types=1);

require_once __DIR__ . '/secret_box.php';
require_once __DIR__ . '/birkly_paths.php';

/**
 * @param array<string, mixed> $document
 */
function birkly_secret_box_set_path(array &$document, string $dotPath, string $ciphertext): void
{
    $parts = explode('.', $dotPath);
    $cursor = &$document;
    $last = array_pop($parts);
    foreach ($parts as $part) {
        if (!isset($cursor[$part]) || !is_array($cursor[$part])) {
            $cursor[$part] = [];
        }
        $cursor = &$cursor[$part];
    }
    $cursor[$last] = $ciphertext;
}

/**
 * @return list<string> paths relative to install root
 */
function birkly_secret_rotation_json_file_paths(string $root): array
{
    $root = rtrim(str_replace('\\', '/', $root), '/');
    $skipDirNames = [
        'backups',
        'cache',
        'logs',
        'media',
        'node_modules',
        'vendor',
        '.git',
    ];
    $skipPathFragments = [
        '/data/pre_update_backups/',
        '/data/pre_starter_backups/',
    ];

    $files = [];
    $iterator = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($root, RecursiveDirectoryIterator::SKIP_DOTS)
    );

    foreach ($iterator as $fileInfo) {
        if (!$fileInfo->isFile() || strtolower($fileInfo->getExtension()) !== 'json') {
            continue;
        }
        $absolute = str_replace('\\', '/', $fileInfo->getPathname());
        if (!str_starts_with($absolute, $root . '/')) {
            continue;
        }
        $relative = substr($absolute, strlen($root) + 1);
        $parts = explode('/', $relative);
        if ($parts !== [] && in_array($parts[0], $skipDirNames, true)) {
            continue;
        }
        $skip = false;
        foreach ($skipPathFragments as $fragment) {
            if (str_contains('/' . $relative . '/', $fragment)) {
                $skip = true;
                break;
            }
        }
        if (!$skip) {
            $files[] = $relative;
        }
    }

    sort($files);

    return $files;
}

/**
 * Rotate settings/security.json encryption_key and re-wrap every secret_box ciphertext in JSON stores.
 *
 * @return array{ok: bool, error?: string, rotated?: int, feedback_relay_regenerated?: bool}
 */
function birkly_rotate_instance_encryption_key(bool $regenerateFeedbackRelay = true, ?string $newKeyHex = null): array
{
    if (birkly_secret_key_from_env() !== null) {
        return [
            'ok' => false,
            'error' => 'Instance secrets are controlled by BIRKLY_SECRETS_KEY. Update that environment value and redeploy.',
        ];
    }

    $root = birkly_project_root();
    $oldKey = birkly_secret_encryption_key();
    $newKey = $newKeyHex ?? bin2hex(random_bytes(32));
    if (!is_string($newKey) || strlen($newKey) !== 64 || !ctype_xdigit($newKey)) {
        return ['ok' => false, 'error' => 'New encryption key must be a 64-character hex string.'];
    }

    $jsonFiles = birkly_secret_rotation_json_file_paths($root);
    $documents = [];
    $pending = [];

    foreach ($jsonFiles as $relative) {
        $absolute = $root . '/' . $relative;
        $raw = file_get_contents($absolute);
        $decoded = is_string($raw) ? json_decode($raw, true) : null;
        if (!is_array($decoded)) {
            continue;
        }
        $documents[$relative] = $decoded;
        $hits = [];
        birkly_secret_box_collect_ciphertext_values($decoded, '', $oldKey, $hits);
        foreach ($hits as $hit) {
            $plain = birkly_decrypt_secret_with_key($hit['value'], $oldKey);
            if ($plain === false) {
                return [
                    'ok' => false,
                    'error' => 'Could not decrypt a stored secret at ' . $relative . ' (' . $hit['path'] . '). Key rotation aborted.',
                ];
            }
            $pending[] = ['relative' => $relative, 'path' => $hit['path'], 'plain' => $plain];
        }
    }

    foreach ($pending as $item) {
        $cipher = birkly_encrypt_secret_with_key($item['plain'], $newKey);
        birkly_secret_box_set_path($documents[$item['relative']], $item['path'], $cipher);
    }

    if (!isset($documents['settings/security.json']) || !is_array($documents['settings/security.json'])) {
        $documents['settings/security.json'] = [];
    }
    $documents['settings/security.json']['encryption_key'] = $newKey;

    $feedbackRegenerated = false;
    if ($regenerateFeedbackRelay) {
        require_once __DIR__ . '/platform.php';
        if (!isset($documents['settings/platform.json']) || !is_array($documents['settings/platform.json'])) {
            $documents['settings/platform.json'] = [];
        }
        $documents['settings/platform.json']['feedback_relay_secret'] = bin2hex(random_bytes(32));
        $feedbackRegenerated = true;
    }

    foreach ($documents as $relative => $payload) {
        $written = file_put_contents(
            $root . '/' . $relative,
            json_encode($payload, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n"
        );
        if ($written === false) {
            return ['ok' => false, 'error' => 'Could not write ' . $relative];
        }
    }

    return [
        'ok' => true,
        'rotated' => count($pending),
        'feedback_relay_regenerated' => $feedbackRegenerated,
    ];
}