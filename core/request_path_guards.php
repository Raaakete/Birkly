<?php

declare(strict_types=1);

require_once __DIR__ . '/entry_slug.php';
require_once __DIR__ . '/storage/safe_path.php';

/**
 * Coerce request input to a single scalar string (reject arrays/objects).
 */
function birkly_request_scalar_string(mixed $value): ?string
{
    if ($value === null) {
        return null;
    }

    if (is_array($value) || is_object($value)) {
        return null;
    }

    $string = trim((string) $value);

    return $string === '' ? null : $string;
}

/**
 * Strict identifier for filesystem path segments (collection dir, entry id, media folder leaf).
 */
function birkly_strict_request_identifier(string $value): ?string
{
    if ($value === '' || !preg_match('/^[a-zA-Z0-9_-]+$/', $value)) {
        return null;
    }

    return $value;
}

/**
 * Public API collection reference: slug or col-* meta id, never path metacharacters.
 */
function birkly_validate_public_collection_ref(string $ref): bool
{
    if ($ref === ''
        || str_contains($ref, '..')
        || str_contains($ref, '/')
        || str_contains($ref, '\\')
        || str_contains($ref, "\0")) {
        return false;
    }

    if (birkly_validate_content_slug($ref)) {
        return true;
    }

    return preg_match('/^col-[a-zA-Z0-9][a-zA-Z0-9_-]*$/', $ref) === 1;
}

/**
 * Whether an absolute path is the base dir or strictly inside it.
 */
function birkly_path_is_under_base(string $absolutePath, string $baseDir): bool
{
    $baseReal = realpath($baseDir);
    if ($baseReal === false) {
        return false;
    }

    $targetReal = realpath($absolutePath);
    if ($targetReal === false) {
        $normalized = str_replace('\\', '/', $absolutePath);
        $baseNorm = rtrim(str_replace('\\', '/', $baseReal), '/');

        return $normalized === $baseNorm || str_starts_with($normalized, $baseNorm . '/');
    }

    $baseNorm = rtrim(str_replace('\\', '/', $baseReal), '/') . '/';
    $targetNorm = str_replace('\\', '/', $targetReal) . '/';

    return str_starts_with($targetNorm, $baseNorm) || rtrim(str_replace('\\', '/', $targetReal), '/') === rtrim($baseNorm, '/');
}

/**
 * Resolve a media folder relative path under the media root.
 */
function birkly_resolve_media_folder_directory(string $folder): ?string
{
    if ($folder === '') {
        return birkly_media_dir();
    }

    if (!birkly_validate_media_folder($folder)) {
        return null;
    }

    return birkly_path_resolve_under_base(birkly_media_dir(), $folder);
}

/**
 * Allowed explicit template-pack zip paths (cache dir only).
 */
function birkly_marketplace_resolve_explicit_zip_path(string $path): ?string
{
    $path = trim($path);
    if ($path === '' || str_contains($path, "\0")) {
        return null;
    }

    if (!is_file($path)) {
        return null;
    }

    require_once __DIR__ . '/marketplace.php';
    require_once __DIR__ . '/marketplace/template_pack.php';
    $cacheRoot = realpath(birkly_marketplace_template_pack_cache_dir());
    if ($cacheRoot === false) {
        return null;
    }

    $real = realpath($path);
    if ($real === false || !birkly_path_is_under_base($real, $cacheRoot)) {
        return null;
    }

    return $real;
}

/**
 * @return array{ok:true, collection_dir:string, entries_dir:string}|array{ok:false, message:string}
 */
function birkly_resolve_collection_directories(string $collectionSlug): array
{
    if (!birkly_validate_content_slug($collectionSlug)) {
        return ['ok' => false, 'message' => 'Invalid collection slug'];
    }

    require_once __DIR__ . '/birkly_paths.php';
    $collectionsRoot = birkly_project_root() . '/content/collections';
    $collectionDir = $collectionsRoot . '/' . $collectionSlug;
    $resolvedRoot = realpath($collectionsRoot);
    if ($resolvedRoot !== false && !birkly_path_is_under_base($collectionDir, $resolvedRoot)) {
        return ['ok' => false, 'message' => 'Invalid collection slug'];
    }

    return [
        'ok' => true,
        'collection_dir' => $collectionDir,
        'entries_dir' => $collectionDir . '/entries',
    ];
}