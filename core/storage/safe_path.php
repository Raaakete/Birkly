<?php

declare(strict_types=1);

/**
 * Sanitize an untrusted relative path before joining it to a base directory.
 * Rejects null bytes, absolute paths, "." / ".." segments (including after URL decode).
 *
 * @return string|null Normalized relative path, or null when unsafe
 */
function birkly_path_sanitize_relative(string $relativePath): ?string
{
    if ($relativePath === '' || str_contains($relativePath, "\0")) {
        return null;
    }

    $decoded = rawurldecode($relativePath);
    if (str_contains($decoded, "\0")) {
        return null;
    }

    $path = str_replace('\\', '/', trim($decoded));
    if ($path === '') {
        return null;
    }

    if (preg_match('#^(?:/|[A-Za-z]:)#', $path) === 1) {
        return null;
    }

    $path = ltrim($path, '/');
    if (str_contains($path, '..')) {
        return null;
    }

    $parts = array_values(array_filter(explode('/', $path), static fn (string $p): bool => $p !== ''));
    foreach ($parts as $part) {
        if ($part === '.' || $part === '..') {
            return null;
        }
    }

    if ($parts === []) {
        return null;
    }

    return implode('/', $parts);
}

/**
 * Join a sanitized relative path to basePath and return an absolute path inside the base.
 */
function birkly_path_resolve_under_base(string $basePath, string $relativePath): ?string
{
    $sanitized = birkly_path_sanitize_relative($relativePath);
    if ($sanitized === null) {
        return null;
    }

    return birkly_storage_resolve_relative_path($basePath, $sanitized);
}

/**
 * Resolve a storage-relative path under basePath; refuse ".." and paths outside the base.
 *
 * @return string|null Absolute filesystem path, or null when the relative path is unsafe
 */
function birkly_storage_resolve_relative_path(string $basePath, string $relativePath): ?string
{
    $relativePath = birkly_path_sanitize_relative($relativePath);
    if ($relativePath === null) {
        return null;
    }

    $basePath = rtrim(str_replace('\\', '/', $basePath), '/');
    $baseReal = realpath($basePath);
    if ($baseReal === false) {
        if (!is_dir($basePath) && !@mkdir($basePath, 0755, true)) {
            return null;
        }
        $baseReal = realpath($basePath);
        if ($baseReal === false) {
            return null;
        }
    }

    $parts = explode('/', $relativePath);
    $resolved = $baseReal;
    foreach ($parts as $part) {
        $resolved .= '/' . $part;
    }

    $normalizedResolved = str_replace('\\', '/', $resolved);
    $normalizedBase = str_replace('\\', '/', $baseReal);
    if ($normalizedResolved !== $normalizedBase && !str_starts_with($normalizedResolved . '/', $normalizedBase . '/')) {
        return null;
    }

    if (file_exists($resolved) && is_link($resolved)) {
        $linkTarget = realpath($resolved);
        if ($linkTarget === false
            || (!str_starts_with(str_replace('\\', '/', $linkTarget) . '/', $normalizedBase . '/')
                && str_replace('\\', '/', $linkTarget) !== $normalizedBase)) {
            return null;
        }
    }

    return $resolved;
}