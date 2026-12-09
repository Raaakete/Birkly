<?php

declare(strict_types=1);

require_once __DIR__ . '/secret_box.php';
require_once __DIR__ . '/birkly_paths.php';
require_once __DIR__ . '/storage/StorageFactory.php';

/**
 * @param-out list<array{path: string, key: string, value: string}>
 */
function birkly_secret_box_collect_ciphertext_paths(array $node, string $prefix, array &$out): void
{
    foreach ($node as $key => $value) {
        $path = $prefix === '' ? (string) $key : $prefix . '.' . $key;
        if (is_array($value)) {
            birkly_secret_box_collect_ciphertext_paths($value, $path, $out);
            continue;
        }
        if (!is_string($value) || $value === '') {
            continue;
        }
        if ($key === 'secrets_ciphertext' || str_ends_with((string) $key, '_encrypted')) {
            $out[] = ['path' => $path, 'key' => (string) $key, 'value' => $value];
        }
    }
}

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
 * Rotate settings/security.json encryption_key and re-wrap secret_box ciphertexts.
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

    $oldKey = birkly_secret_encryption_key();
    $newKey = $newKeyHex ?? bin2hex(random_bytes(32));
    if (!is_string($newKey) || strlen($newKey) !== 64 || !ctype_xdigit($newKey)) {
        return ['ok' => false, 'error' => 'New encryption key must be a 64-character hex string.'];
    }

    $settingsDir = birkly_project_root() . '/settings';
    $pending = [];
    $documents = [];

    foreach (glob($settingsDir . '/*.json') ?: [] as $file) {
        $basename = basename($file);
        $raw = file_get_contents($file);
        $decoded = is_string($raw) ? json_decode($raw, true) : null;
        if (!is_array($decoded)) {
            continue;
        }
        $documents[$basename] = $decoded;
        $hits = [];
        birkly_secret_box_collect_ciphertext_paths($decoded, '', $hits);
        foreach ($hits as $hit) {
            $plain = birkly_decrypt_secret_with_key($hit['value'], $oldKey);
            if ($plain === false) {
                return [
                    'ok' => false,
                    'error' => 'Could not decrypt a stored secret in settings/' . $basename . '. Key rotation aborted.',
                ];
            }
            $pending[] = ['file' => $basename, 'path' => $hit['path'], 'plain' => $plain];
        }
    }

    foreach ($pending as $item) {
        $cipher = birkly_encrypt_secret_with_key($item['plain'], $newKey);
        birkly_secret_box_set_path($documents[$item['file']], $item['path'], $cipher);
    }

    if (!isset($documents['security.json']) || !is_array($documents['security.json'])) {
        $documents['security.json'] = [];
    }
    $documents['security.json']['encryption_key'] = $newKey;

    $feedbackRegenerated = false;
    if ($regenerateFeedbackRelay) {
        require_once __DIR__ . '/platform.php';
        if (!isset($documents['platform.json']) || !is_array($documents['platform.json'])) {
            $documents['platform.json'] = [];
        }
        $documents['platform.json']['feedback_relay_secret'] = bin2hex(random_bytes(32));
        $feedbackRegenerated = true;
    }

    foreach ($documents as $basename => $payload) {
        $written = file_put_contents(
            $settingsDir . '/' . $basename,
            json_encode($payload, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . "\n"
        );
        if ($written === false) {
            return ['ok' => false, 'error' => 'Could not write settings/' . $basename];
        }
    }

    return [
        'ok' => true,
        'rotated' => count($pending),
        'feedback_relay_regenerated' => $feedbackRegenerated,
    ];
}