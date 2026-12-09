<?php
/**
 * page_bundle helpers — revision, lean payloads (P21-M4, M6).
 * P58-M1: cheap content fingerprint (mtime/size + persisted revision) for SSR cache keys.
 */

require_once __DIR__ . '/public_read.php';
require_once __DIR__ . '/birkly_data_paths.php';
require_once __DIR__ . '/page_bundle_fields.php';

function birkly_page_bundle_collect_collections(array $requests): array {
    $collections = [];
    foreach ($requests as $req) {
        if (!is_array($req)) {
            continue;
        }
        $type = $req['type'] ?? '';
        if ($type === 'list_entries' || $type === 'get_entry') {
            $slug = $req['collection'] ?? '';
            if ($slug !== '') {
                $collections[] = $slug;
            }
        } elseif ($type === 'sub_entries') {
            $parent = $req['parent_collection'] ?? '';
            if ($parent !== '') {
                $collections[] = $parent;
            }
            $parentSub = $req['parent_sub_collection'] ?? '';
            if ($parentSub !== '') {
                $collections[] = $parent;
            }
        }
    }
    $collections[] = 'site_elements';
    return array_values(array_unique($collections));
}

/**
 * Parent + sub-collection pairs referenced by page_bundle sub_entries requests.
 *
 * @return list<array{parent:string,sub:string}>
 */
function birkly_page_bundle_collect_sub_collections(array $requests): array
{
    $pairs = [];
    foreach ($requests as $req) {
        if (!is_array($req)) {
            continue;
        }
        if (($req['type'] ?? '') !== 'sub_entries') {
            continue;
        }
        $parent = trim((string) ($req['parent_collection'] ?? ''));
        $sub = trim((string) ($req['sub_collection'] ?? ''));
        if ($parent === '' || $sub === '') {
            continue;
        }
        $pairs[$parent . "\0" . $sub] = ['parent' => $parent, 'sub' => $sub];
    }

    return array_values($pairs);
}

/**
 * @param array<string,mixed> $subConfig
 * @return array<string,mixed>
 */
function birkly_sub_collection_schema_meta(array $subConfig): array
{
    $fields = $subConfig['schema']['fields'] ?? $subConfig['fields'] ?? [];
    if (!is_array($fields)) {
        $fields = [];
    }

    return [
        'schema' => ['fields' => $fields],
        'fields' => $fields,
    ];
}

/**
 * Load a sub-collection config using an explicit storage instance (SSR / page_bundle).
 *
 * @return array<string,mixed>|null
 */
function birkly_sub_collection_config_from_storage($storage, string $parentCollection, string $subCollectionSlug): ?array
{
    if (!function_exists('birkly_public_resolve_collection_dir')) {
        require_once __DIR__ . '/public_read.php';
    }

    $dir = birkly_public_resolve_collection_dir($storage, $parentCollection);
    if ($dir === null) {
        return null;
    }

    $collectionMeta = $storage->read("collections/$dir/collection.json");
    if (!is_array($collectionMeta)) {
        return null;
    }

    $subCollections = $collectionMeta['sub_collections'] ?? [];
    if (!is_array($subCollections)) {
        return null;
    }

    foreach ($subCollections as $subCollection) {
        if (!is_array($subCollection)) {
            continue;
        }
        if (($subCollection['slug'] ?? '') === $subCollectionSlug) {
            return $subCollection;
        }

        $nested = $subCollection['sub_collections'] ?? [];
        if (!is_array($nested)) {
            continue;
        }
        foreach ($nested as $nestedSubCollection) {
            if (!is_array($nestedSubCollection)) {
                continue;
            }
            if (($nestedSubCollection['slug'] ?? '') === $subCollectionSlug) {
                return $nestedSubCollection;
            }
        }
    }

    return null;
}

/**
 * Merge page_bundle payload keys and template metadata (_html_fields, _field_types).
 *
 * @param array<string,mixed> $data
 * @param array<string,mixed> $bundleData
 */
function birkly_page_bundle_merge_into_data(array &$data, array $bundleData): void
{
    foreach ($bundleData as $into => $value) {
        if ($into === '_html_fields' || $into === '_field_types') {
            continue;
        }
        $data[$into] = $value;
    }

    foreach (['_html_fields', '_field_types'] as $metaKey) {
        if (!isset($bundleData[$metaKey]) || !is_array($bundleData[$metaKey])) {
            continue;
        }
        $existing = isset($data[$metaKey]) && is_array($data[$metaKey]) ? $data[$metaKey] : [];
        if ($metaKey === '_field_types') {
            $data[$metaKey] = array_merge($existing, $bundleData[$metaKey]);
        } else {
            $data[$metaKey] = array_values(array_unique(array_merge($existing, $bundleData[$metaKey])));
        }
    }
}

/**
 * Persisted monotonic revision bumped on content writes / SSR invalidation.
 */
function birkly_public_content_revision_path(): string
{
    return birkly_data_disk_path() . '/cache/public_content_revision.txt';
}

function birkly_public_content_revision_read(): string
{
    $path = birkly_public_content_revision_path();
    if (!is_file($path)) {
        return '0';
    }
    $raw = trim((string) @file_get_contents($path));
    return $raw !== '' ? $raw : '0';
}

/**
 * Bump the persisted public content revision (invalidates SSR/page_bundle cache keys).
 */
function birkly_public_content_revision_bump(): void
{
    $path = birkly_public_content_revision_path();
    $dir = dirname($path);
    if (!is_dir($dir)) {
        @mkdir($dir, 0755, true);
    }
    $next = (string) ((int) birkly_public_content_revision_read() + 1);
    @file_put_contents($path, $next);
}

/**
 * Invalidate public entry cache + bump content revision for one collection slug.
 * Call after create/update/delete collection metadata so page_bundle revision keys stay fresh.
 */
function birkly_public_invalidate_collection_cache(string $collectionSlug): void
{
    $collectionSlug = trim($collectionSlug);
    if ($collectionSlug === '') {
        return;
    }

    require_once __DIR__ . '/cache.php';
    (new Cache())->invalidateCollection($collectionSlug);
    birkly_public_content_revision_bump();
}

/**
 * Rebuild public caches (entry cache + SSR/page_bundle revision). Used by admin/MCP rebuild actions.
 */
function birkly_rebuild_system_cache(): void
{
    require_once __DIR__ . '/cache.php';
    (new Cache())->invalidateAll();
    birkly_public_content_revision_bump();

    require_once __DIR__ . '/project_ssr.php';
    if (function_exists('birkly_project_ssr_invalidate_all')) {
        birkly_project_ssr_invalidate_all();
    }
}

/**
 * @return string|null Absolute filesystem base for flat-file storage drivers.
 */
function birkly_storage_filesystem_base($storage): ?string
{
    if (is_object($storage) && property_exists($storage, 'basePath')) {
        return rtrim((string) $storage->basePath, '/');
    }
    return null;
}

/**
 * Cheap collection fingerprint from file mtimes/sizes (no entry JSON reads).
 */
function birkly_collection_dir_fingerprint($storage, string $collectionDir): string
{
    $base = birkly_storage_filesystem_base($storage);
    if ($base === null) {
        return birkly_collection_dir_fingerprint_legacy($storage, $collectionDir);
    }

    $metaFull = $base . '/collections/' . $collectionDir . '/collection.json';
    $parts = [];
    if (is_file($metaFull)) {
        $parts[] = 'm:' . filemtime($metaFull) . ':' . filesize($metaFull);
    } else {
        $parts[] = 'm:missing';
    }

    $entriesDir = $base . '/collections/' . $collectionDir . '/entries';
    $entryParts = [];
    if (is_dir($entriesDir)) {
        foreach (scandir($entriesDir) ?: [] as $file) {
            if ($file === '.' || $file === '..') {
                continue;
            }
            $full = $entriesDir . '/' . $file;
            if (is_file($full)) {
                $entryParts[] = $file . ':' . filemtime($full) . ':' . filesize($full);
            }
        }
    }
    sort($entryParts, SORT_STRING);
    $parts[] = 'e:' . count($entryParts) . ':' . implode(',', $entryParts);

    return implode('|', $parts);
}

/**
 * Legacy fingerprint for non–flat-file storage (reads meta + entry timestamps).
 */
function birkly_collection_dir_fingerprint_legacy($storage, string $collectionDir): string
{
    $metaPath = "collections/$collectionDir/collection.json";
    $meta = $storage->read($metaPath);
    $parts = ['meta:' . ($meta['updated_at'] ?? $meta['created_at'] ?? '0')];
    $entries = $storage->list("collections/$collectionDir/entries");
    $maxUpdated = '0';
    $count = 0;
    foreach ($entries as $entryFile) {
        $data = $storage->read("collections/$collectionDir/entries/$entryFile");
        if (!$data) {
            continue;
        }
        $count++;
        $updated = $data['updated_at'] ?? $data['published_at'] ?? $data['created_at'] ?? '';
        if ($updated > $maxUpdated) {
            $maxUpdated = $updated;
        }
    }
    $parts[] = 'n:' . $count . ':u:' . $maxUpdated;
    return implode('|', $parts);
}

/**
 * Stable revision for cache keys — stat-based, no full entry body reads on HIT path.
 *
 * @param list<string> $extraPaths Optional absolute paths (e.g. project HTML template).
 */
function birkly_page_bundle_compute_revision($storage, array $requests, string $language = 'en', array $extraPaths = []): string {
    $buildRevision = '';
    if (!function_exists('birkly_deploy_revision')) {
        require_once __DIR__ . '/birkly_data_paths.php';
    }
    $deployRev = birkly_deploy_revision();
    if (is_string($deployRev) && $deployRev !== '') {
        $buildRevision = $deployRev;
    }
    $parts = ['lang:' . $language, 'crev:' . birkly_public_content_revision_read(), 'build:' . $buildRevision];
    foreach (birkly_page_bundle_collect_collections($requests) as $collectionSlug) {
        $dir = birkly_public_resolve_collection_dir($storage, $collectionSlug);
        if (!$dir) {
            $parts[] = $collectionSlug . ':missing';
            continue;
        }
        $parts[] = $collectionSlug . ':' . birkly_collection_dir_fingerprint($storage, $dir);
    }
    foreach ($extraPaths as $path) {
        $path = trim((string) $path);
        if ($path === '') {
            continue;
        }
        $real = realpath($path);
        if ($real !== false && is_file($real)) {
            $parts[] = 'file:' . $real . ':' . filemtime($real) . ':' . filesize($real);
        }
    }
    return substr(hash('sha256', implode('|', $parts)), 0, 16);
}

function birkly_page_bundle_prune_entry($entry, bool $lean = true) {
    if (!$lean || !is_array($entry)) {
        return $entry;
    }
    $keep = birkly_page_bundle_keep_keys();
    $withheld = array_fill_keys(birkly_page_bundle_withheld_keys(), true);
    $pruned = [];
    foreach ($keep as $key) {
        if (array_key_exists($key, $entry)) {
            $pruned[$key] = $entry[$key];
        }
    }
    foreach ($entry as $key => $value) {
        if (is_string($key) && strlen($key) === 2 && is_array($value)) {
            $pruned[$key] = $value;
        }
    }
    foreach ($entry as $key => $value) {
        if (!is_string($key) || isset($withheld[$key]) || array_key_exists($key, $pruned)) {
            continue;
        }
        if ($key[0] === '_' || strpos($key, '__') === 0) {
            continue;
        }
        if (is_scalar($value) || is_array($value)) {
            $pruned[$key] = $value;
        }
    }
    return $pruned;
}

function birkly_page_bundle_prune_list(array $entries, bool $lean = true): array {
    if (!$lean) {
        return $entries;
    }
    return array_map(function ($entry) use ($lean) {
        return birkly_page_bundle_prune_entry($entry, $lean);
    }, $entries);
}
