<?php

declare(strict_types=1);

require_once __DIR__ . '/secret_box.php';
require_once __DIR__ . '/birkly_paths.php';
require_once __DIR__ . '/birkly_data_paths.php';

/**
 * Top-level directories (relative to install root) that may hold JSON with secret_box values.
 *
 * @return list<string>
 */
function birkly_secret_rotation_scan_dir_prefixes(): array
{
    return [
        'settings',
        'users',
        'data/users',
        'plugin-data',
        'data/plugins',
    ];
}

/**
 * @param array<string, mixed>|object $document
 */
function birkly_secret_rotation_set_path(&$document, string $dotPath, string $ciphertext): void
{
    $parts = explode('.', $dotPath);
    $cursor = &$document;
    $last = array_pop($parts);
    foreach ($parts as $part) {
        if (is_array($cursor)) {
            if (!isset($cursor[$part]) || (!is_array($cursor[$part]) && !is_object($cursor[$part]))) {
                $cursor[$part] = [];
            }
            $cursor = &$cursor[$part];
        } elseif (is_object($cursor)) {
            if (!isset($cursor->$part) || (!is_array($cursor->$part) && !is_object($cursor->$part))) {
                $cursor->$part = new stdClass();
            }
            $cursor = &$cursor->$part;
        } else {
            return;
        }
    }
    if (is_array($cursor)) {
        $cursor[$last] = $ciphertext;
    } elseif (is_object($cursor)) {
        $cursor->$last = $ciphertext;
    }
}

/**
 * @param-out list<array{path: string, value: string}>
 */
function birkly_secret_rotation_collect_ciphertext_values(mixed $node, string $prefix, string $keyHex, array &$out): void
{
    if (!is_array($node) && !is_object($node)) {
        return;
    }

    $items = is_array($node) ? $node : get_object_vars($node);
    foreach ($items as $key => $value) {
        $path = $prefix === '' ? (string) $key : $prefix . '.' . $key;
        if (is_array($value) || is_object($value)) {
            birkly_secret_rotation_collect_ciphertext_values($value, $path, $keyHex, $out);
            continue;
        }
        if (!is_string($value)) {
            continue;
        }
        if (birkly_secret_box_is_ciphertext_for_key($value, $keyHex)) {
            $out[] = ['path' => $path, 'value' => $value];
        }
    }
}

/**
 * @return mixed|null Decoded document, or null when the file is not valid JSON object/array.
 */
function birkly_secret_rotation_parse_json(string $raw)
{
    if ($raw === '') {
        return null;
    }

    try {
        $decoded = json_decode($raw, false, 512, JSON_THROW_ON_ERROR);
    } catch (JsonException) {
        return null;
    }

    if (!is_array($decoded) && !is_object($decoded)) {
        return null;
    }

    return $decoded;
}

function birkly_secret_rotation_encode_json(mixed $document): string
{
    return json_encode($document, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n";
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
        'temp',
        'node_modules',
        'vendor',
        '.git',
        'pre_update_backups',
        'pre_starter_backups',
    ];
    $skipPathFragments = [
        '/data/pre_update_backups/',
        '/data/pre_starter_backups/',
    ];

    $files = [];
    foreach (birkly_secret_rotation_scan_dir_prefixes() as $prefix) {
        $base = $root . '/' . $prefix;
        if (!is_dir($base)) {
            continue;
        }

        $iterator = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($base, RecursiveDirectoryIterator::SKIP_DOTS)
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
            foreach ($parts as $segment) {
                if (in_array($segment, $skipDirNames, true)) {
                    continue 2;
                }
            }
            foreach ($skipPathFragments as $fragment) {
                if (str_contains('/' . $relative . '/', $fragment)) {
                    continue 2;
                }
            }
            $files[] = $relative;
        }
    }

    $files = array_values(array_unique($files));
    sort($files);

    return $files;
}

function birkly_secret_rotation_writable_error(string $relative, string $root): ?string
{
    $absolute = $root . '/' . $relative;
    $dir = dirname($absolute);
    if (!is_dir($dir)) {
        return 'The encryption key was not changed. Could not write ' . $relative . ' (folder missing).';
    }
    if (!is_writable($dir)) {
        return 'The encryption key was not changed. ' . $dir . ' is not writable.';
    }
    if (is_file($absolute) && !is_writable($absolute)) {
        return 'The encryption key was not changed. ' . $relative . ' is not writable.';
    }

    return null;
}

function birkly_secret_rotation_atomic_write(string $absolute, string $payload): bool
{
    $dir = dirname($absolute);
    $tmp = $dir . '/.birkly-rotate-' . bin2hex(random_bytes(8)) . '.tmp';
    if (file_put_contents($tmp, $payload, LOCK_EX) === false) {
        @unlink($tmp);
        return false;
    }
    if (!@rename($tmp, $absolute)) {
        @unlink($tmp);
        return false;
    }

    return true;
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
        if (!is_readable($absolute)) {
            continue;
        }
        $raw = file_get_contents($absolute);
        if (!is_string($raw)) {
            continue;
        }
        $decoded = birkly_secret_rotation_parse_json($raw);
        if ($decoded === null) {
            continue;
        }
        $hits = [];
        birkly_secret_rotation_collect_ciphertext_values($decoded, '', $oldKey, $hits);
        if ($hits === []) {
            continue;
        }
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
        $documents[$relative] = $decoded;
    }

    $filesToWrite = array_keys($documents);
    $securityRel = 'settings/security.json';
    if (!in_array($securityRel, $filesToWrite, true)) {
        $securityAbs = $root . '/' . $securityRel;
        if (is_readable($securityAbs)) {
            $raw = file_get_contents($securityAbs);
            if (is_string($raw)) {
                $parsed = birkly_secret_rotation_parse_json($raw);
                if ($parsed !== null) {
                    $documents[$securityRel] = $parsed;
                }
            }
        }
        if (!isset($documents[$securityRel])) {
            $documents[$securityRel] = new stdClass();
        }
        $filesToWrite[] = $securityRel;
    }

    $platformRel = 'settings/platform.json';
    $feedbackRegenerated = false;
    if ($regenerateFeedbackRelay) {
        if (!isset($documents[$platformRel])) {
            $platformAbs = $root . '/' . $platformRel;
            if (is_readable($platformAbs)) {
                $raw = file_get_contents($platformAbs);
                if (is_string($raw)) {
                    $parsed = birkly_secret_rotation_parse_json($raw);
                    if ($parsed !== null) {
                        $documents[$platformRel] = $parsed;
                    }
                }
            }
        }
        if (!isset($documents[$platformRel])) {
            $documents[$platformRel] = new stdClass();
        }
        if (!in_array($platformRel, $filesToWrite, true)) {
            $filesToWrite[] = $platformRel;
        }
    }

    foreach ($pending as $item) {
        $cipher = birkly_encrypt_secret_with_key($item['plain'], $newKey);
        birkly_secret_rotation_set_path($documents[$item['relative']], $item['path'], $cipher);
    }

    $securityDoc = $documents[$securityRel];
    if (is_object($securityDoc)) {
        $securityDoc->encryption_key = $newKey;
    } elseif (is_array($securityDoc)) {
        $securityDoc['encryption_key'] = $newKey;
        $documents[$securityRel] = $securityDoc;
    }

    if ($regenerateFeedbackRelay && isset($documents[$platformRel])) {
        $platformDoc = $documents[$platformRel];
        if (is_object($platformDoc)) {
            $platformDoc->feedback_relay_secret = bin2hex(random_bytes(32));
        } elseif (is_array($platformDoc)) {
            $platformDoc['feedback_relay_secret'] = bin2hex(random_bytes(32));
            $documents[$platformRel] = $platformDoc;
        }
        $feedbackRegenerated = true;
    }

    $filesToWrite = array_values(array_unique($filesToWrite));
    foreach ($filesToWrite as $relative) {
        $error = birkly_secret_rotation_writable_error($relative, $root);
        if ($error !== null) {
            return ['ok' => false, 'error' => $error];
        }
    }

    $writeOrder = array_values(array_filter(
        $filesToWrite,
        static fn(string $rel): bool => $rel !== $securityRel
    ));
    $writeOrder[] = $securityRel;

    foreach ($writeOrder as $relative) {
        if (!isset($documents[$relative])) {
            continue;
        }
        $absolute = $root . '/' . $relative;
        $payload = birkly_secret_rotation_encode_json($documents[$relative]);
        if (!birkly_secret_rotation_atomic_write($absolute, $payload)) {
            return ['ok' => false, 'error' => 'Could not write ' . $relative];
        }
    }

    return [
        'ok' => true,
        'rotated' => count($pending),
        'feedback_relay_regenerated' => $feedbackRegenerated,
    ];
}