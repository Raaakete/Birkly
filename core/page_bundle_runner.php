<?php
/**
 * Execute page_bundle read requests (M4 + P21 bundle v2).
 */

require_once __DIR__ . '/public_read.php';
require_once __DIR__ . '/entry_slug.php';
require_once __DIR__ . '/page_bundle_helpers.php';
require_once __DIR__ . '/page_bundle_template_functions.php';
require_once __DIR__ . '/site_domain.php';
require_once __DIR__ . '/fieldtype_html.php';
require_once __DIR__ . '/fieldtype_presentation.php';

/**
 * @param array<string,mixed> $options  Pass trusted_ssr=true for internal project SSR
 *                                      (published content only; skips domain API whitelist).
 */
function birkly_page_bundle_collection_allowed(string $collectionSlug, array $options = [], $storage = null): bool {
    if ($collectionSlug === '' || $collectionSlug === 'site_elements') {
        return true;
    }
    if (!birkly_validate_content_slug($collectionSlug)) {
        return false;
    }
    // Project SSR is a trusted server-side path: it only reads published entries
    // via public_read helpers and must not depend on browser Origin / domain auth.
    if (!empty($options['trusted_ssr'])) {
        return true;
    }
    if ($storage !== null) {
        $dir = birkly_public_resolve_collection_dir($storage, $collectionSlug);
        if ($dir) {
            $meta = $storage->read("collections/$dir/collection.json");
            if (is_array($meta) && !birkly_collection_allows_public_read($meta)) {
                return false;
            }
        }
    }
    if (function_exists('birkly_request_is_local_dev') && birkly_request_is_local_dev()) {
        return true;
    }
    if (function_exists('birkly_request_is_same_cms_origin') && birkly_request_is_same_cms_origin()) {
        return true;
    }
    $domain = $GLOBALS['current_domain'] ?? '';
    if (!$domain) {
        return false;
    }
    $domainAuth = new DomainAuth();
    $check = $domainAuth->hasPermission($domain, 'read', $collectionSlug);
    return !empty($check['allowed']);
}

function birkly_run_page_bundle_requests($storage, array $requests, string $language = 'en', array $options = []): array {
    $out = [];
    $errors = [];
    $lean = !array_key_exists('lean', $options) || !empty($options['lean']);

    foreach ($requests as $index => $req) {
        if (!is_array($req)) {
            continue;
        }
        $type = $req['type'] ?? '';
        $into = $req['into'] ?? '';
        if (!$type) {
            $errors[] = "Request $index: missing type";
            continue;
        }
        if ($type !== 'template_functions_meta' && !$into) {
            $errors[] = "Request $index: missing into";
            continue;
        }

        try {
            if ($type === 'list_entries') {
                $collection = $req['collection'] ?? $into;
                if (!birkly_page_bundle_collection_allowed($collection, $options, $storage)) {
                    $errors[] = "permission denied: $collection";
                    $out[$into] = [];
                    continue;
                }
                $result = birkly_public_list_entries($storage, $collection, $language);
                if (($result['status'] ?? '') !== 'ok') {
                    $errors[] = "list_entries:$collection failed";
                    $out[$into] = [];
                    continue;
                }
                $entries = $result['data']['entries'] ?? [];
                $filterField = $req['filter_field'] ?? '';
                $filterValue = $req['filter_value'] ?? '';
                if ($filterField !== '' && $filterValue !== '') {
                    $entries = array_values(array_filter($entries, function ($e) use ($filterField, $filterValue) {
                        return (string)($e[$filterField] ?? '') === (string)$filterValue;
                    }));
                }
                $out[$into] = birkly_page_bundle_prune_list($entries, $lean);
            } elseif ($type === 'get_entry') {
                $collection = $req['collection'] ?? '';
                if (!birkly_page_bundle_collection_allowed($collection, $options, $storage)) {
                    $errors[] = "permission denied: $collection";
                    $out[$into] = null;
                    continue;
                }
                $slug = $req['slug'] ?? '';
                $entryId = $req['entry_id'] ?? '';
                $result = birkly_public_get_entry($storage, $collection, $slug, $entryId, $language);
                if (($result['status'] ?? '') === 'ok') {
                    $entry = $result['data']['entry'] ?? null;
                    $out[$into] = birkly_page_bundle_prune_entry($entry, $lean);
                } else {
                    $out[$into] = null;
                    $errors[] = "get_entry:$collection:$slug failed";
                }
            } elseif ($type === 'sub_entries') {
                $parentCollection = $req['parent_collection'] ?? '';
                $parentEntryId = $req['parent_entry_id'] ?? '';
                $subCollection = $req['sub_collection'] ?? '';
                $parentSubCollection = $req['parent_sub_collection'] ?? null;
                $parentSubEntryId = $req['parent_sub_entry_id'] ?? null;
                if (!$parentCollection || !$parentEntryId || !$subCollection) {
                    $errors[] = "sub_entries:$into missing params";
                    $out[$into] = [];
                    continue;
                }
                if (!birkly_page_bundle_collection_allowed($parentCollection, $options, $storage)) {
                    $errors[] = "permission denied: $parentCollection";
                    $out[$into] = [];
                    continue;
                }
                $result = birkly_public_list_sub_entries(
                    $parentCollection,
                    $parentEntryId,
                    $subCollection,
                    is_string($parentSubCollection) ? $parentSubCollection : null,
                    is_string($parentSubEntryId) ? $parentSubEntryId : null,
                    $storage,
                    $language
                );
                $entries = $result['data']['entries'] ?? [];
                $out[$into] = birkly_page_bundle_prune_list($entries, $lean);
            } elseif ($type === 'list_collection_groups') {
                require_once __DIR__ . '/collection_groups.php';
                $out[$into] = birkly_load_collection_groups();
            } elseif ($type === 'template_functions_meta') {
                $key = $into !== '' ? $into : '__tf_meta__';
                $out[$key] = birkly_page_bundle_template_functions_meta_list();
            } elseif ($type === 'template_function') {
                $name = $req['name'] ?? '';
                $args = $req['args'] ?? [];
                if (!is_array($args)) {
                    $args = [];
                }
                $out[$into] = birkly_page_bundle_call_template_function($name, $args);
            } else {
                $errors[] = "Unknown type: $type";
            }
        } catch (Throwable $e) {
            error_log('page_bundle error: ' . $e->getMessage());
            $errors[] = "Request $index failed";
            if ($into !== '' && !isset($out[$into])) {
                $out[$into] = ($type === 'get_entry') ? null : [];
            }
        }
    }

    $revision = '';
    try {
        if (!empty($options['revision']) && is_string($options['revision'])) {
            $revision = $options['revision'];
        } else {
            $revision = birkly_page_bundle_compute_revision($storage, $requests, $language);
        }

        $htmlFieldNames = birkly_page_bundle_html_field_names(
            $storage,
            birkly_page_bundle_collect_collections($requests)
        );
        $subHtmlFieldNames = birkly_page_bundle_sub_collection_html_field_names($storage, $requests);
        if ($subHtmlFieldNames !== []) {
            $htmlFieldNames = array_values(array_unique(array_merge($htmlFieldNames, $subHtmlFieldNames)));
        }
    } catch (Throwable $e) {
        error_log('page_bundle finalize error: ' . $e->getMessage());
        if ($revision === '') {
            $revision = substr(hash('sha256', 'page_bundle:' . time()), 0, 16);
        }
        $htmlFieldNames = [];
    }
    if ($htmlFieldNames !== []) {
        $out['_html_fields'] = $htmlFieldNames;
    }

    $fieldTypeMap = birkly_page_bundle_field_type_map(
        $storage,
        birkly_page_bundle_collect_collections($requests)
    );
    $subFieldTypeMap = birkly_page_bundle_sub_collection_field_type_map($storage, $requests);
    if ($subFieldTypeMap !== []) {
        $fieldTypeMap = array_merge($fieldTypeMap, $subFieldTypeMap);
    }
    if ($fieldTypeMap !== []) {
        $out['_field_types'] = $fieldTypeMap;
    }

    $status = birkly_page_bundle_resolve_status($out, $errors);

    return [
        'status' => $status,
        'data' => $out,
        'errors' => $errors,
        'revision' => $revision,
    ];
}

/**
 * @param array<string,mixed> $out
 * @param list<string> $errors
 */
function birkly_page_bundle_resolve_status(array $out, array $errors): string
{
    if ($errors === []) {
        return 'ok';
    }
    $dataKeys = array_filter(
        array_keys($out),
        static fn (string $key): bool => $key !== '_html_fields'
    );
    if ($dataKeys === []) {
        return 'error';
    }

    return 'partial';
}
