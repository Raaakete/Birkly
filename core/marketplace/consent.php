<?php
/**
 * Marketplace install permission consent (P35-M17).
 */

declare(strict_types=1);

/**
 * @return array<string, array<string, array<string, mixed>>>
 */
function birkly_marketplace_load_consent(): array
{
    if (isset($GLOBALS['__birkly_marketplace_consent'])) {
        return $GLOBALS['__birkly_marketplace_consent'];
    }

    require_once dirname(__DIR__, 2) . '/api/storage.php';
    $storage = new Storage(birkly_marketplace_settings_dir());
    $data = $storage->read('marketplace_consent.json');
    if (!is_array($data)) {
        $data = [];
    }

    $GLOBALS['__birkly_marketplace_consent'] = $data;
    return $data;
}

/**
 * @param array<string, array<string, array<string, mixed>>> $data
 */
function birkly_marketplace_save_consent(array $data): void
{
    require_once dirname(__DIR__, 2) . '/api/storage.php';
    $storage = new Storage(birkly_marketplace_settings_dir());
    $storage->write('marketplace_consent.json', $data);
    $GLOBALS['__birkly_marketplace_consent'] = $data;
}

function birkly_marketplace_consent_reset(): void
{
    unset($GLOBALS['__birkly_marketplace_consent']);
}

/**
 * Local-only lookup for a marketplace offer installed on this CMS (no registry calls).
 *
 * @return array{plugin_id:string,version:string}|null
 */
function birkly_marketplace_plugins_dir(): string
{
    if (isset($GLOBALS['__birkly_plugins_dir']) && is_string($GLOBALS['__birkly_plugins_dir']) && $GLOBALS['__birkly_plugins_dir'] !== '') {
        return $GLOBALS['__birkly_plugins_dir'];
    }

    return dirname(__DIR__, 2) . '/plugins';
}

function birkly_marketplace_local_installed_offer(string $slug): ?array
{
    $slug = trim($slug);
    if ($slug === '') {
        return null;
    }

    $pluginsDir = birkly_marketplace_plugins_dir();
    if (!is_dir($pluginsDir)) {
        return null;
    }

    require_once dirname(__DIR__, 2) . '/api/storage.php';
    $states = (new Storage(birkly_marketplace_settings_dir()))->read('plugins.json') ?? [];
    if (!is_array($states)) {
        $states = [];
    }

    foreach (scandir($pluginsDir) ?: [] as $entry) {
        if ($entry === '.' || $entry === '..') {
            continue;
        }
        $path = $pluginsDir . '/' . $entry;
        if (!is_dir($path) || !is_file($path . '/plugin.php')) {
            continue;
        }

        $pluginId = $entry;
        $state = is_array($states[$pluginId] ?? null) ? $states[$pluginId] : [];
        $marketplaceSlug = trim((string) ($state['marketplace_slug'] ?? ''));
        if ($marketplaceSlug === '') {
            $official = birkly_official_marketplace_slugs();
            if (isset($official[$pluginId]) && $official[$pluginId] === $slug) {
                $marketplaceSlug = $slug;
            }
        }

        if ($marketplaceSlug !== $slug) {
            continue;
        }

        $version = trim((string) ($state['marketplace_version'] ?? $state['version'] ?? ''));
        if ($version === '' && is_file($path . '/plugin.json')) {
            $meta = json_decode((string) file_get_contents($path . '/plugin.json'), true);
            if (is_array($meta)) {
                $version = trim((string) ($meta['version'] ?? ''));
            }
        }

        return [
            'plugin_id' => $pluginId,
            'version' => $version,
        ];
    }

    return null;
}

function birkly_marketplace_is_offer_version_installed(string $slug, string $version): bool
{
    $slug = trim($slug);
    $version = trim($version);
    if ($slug === '' || $version === '') {
        return false;
    }

    $installed = birkly_marketplace_local_installed_offer($slug);
    if ($installed === null) {
        return false;
    }

    return $installed['version'] === $version;
}

/**
 * Whether the normalized manifest declares capabilities that require user consent.
 *
 * @param array{permissions?:array,hooks?:array,data_access?:array} $manifest
 */
function birkly_marketplace_manifest_requires_consent(array $manifest): bool
{
    $normalized = birkly_marketplace_normalize_permissions_manifest($manifest);
    if ($normalized['permissions'] !== [] || $normalized['hooks'] !== []) {
        return true;
    }

    foreach ($normalized['data_access'] as $level) {
        if ($level !== 'none') {
            return true;
        }
    }

    return false;
}

function birkly_marketplace_has_install_consent(string $slug, string $version): bool
{
    $slug = trim($slug);
    $version = trim($version);
    if ($slug === '' || $version === '') {
        return false;
    }

    if (!birkly_marketplace_is_offer_version_installed($slug, $version)) {
        return false;
    }

    $consent = birkly_marketplace_load_consent();
    $entry = $consent[$slug][$version] ?? null;

    return is_array($entry) && !empty($entry['accepted_at']);
}

/**
 * @param array{permissions?:array,hooks?:array,data_access?:array} $manifest
 */
function birkly_marketplace_record_install_consent(
    string $slug,
    string $version,
    array $manifest,
    ?string $acceptedBy = null
): void {
    $slug = trim($slug);
    $version = trim($version);
    if ($slug === '' || $version === '') {
        return;
    }

    $consent = birkly_marketplace_load_consent();
    if (!isset($consent[$slug]) || !is_array($consent[$slug])) {
        $consent[$slug] = [];
    }

    $consent[$slug][$version] = [
        'accepted_at' => gmdate('c'),
        'accepted_by' => $acceptedBy ?? ($_SESSION['user']['email'] ?? 'unknown'),
        'permissions_manifest' => birkly_marketplace_normalize_permissions_manifest($manifest),
    ];

    birkly_marketplace_save_consent($consent);
}

/**
 * @return array{permissions:array,hooks:array,data_access:array}
 */
function birkly_marketplace_normalize_permissions_manifest(array $manifest): array
{
    $permissions = [];
    if (is_array($manifest['permissions'] ?? null)) {
        foreach ($manifest['permissions'] as $perm) {
            if (is_string($perm) && $perm !== '') {
                $permissions[] = $perm;
            }
        }
    }
    sort($permissions);

    $hooks = [];
    if (is_array($manifest['hooks'] ?? null)) {
        foreach ($manifest['hooks'] as $hook) {
            if (is_string($hook) && $hook !== '') {
                $hooks[] = $hook;
            }
        }
    }
    sort($hooks);

    $domains = ['entries', 'media', 'users', 'settings'];
    $levels = ['none', 'read', 'read_write'];
    $dataAccess = [];
    $raw = is_array($manifest['data_access'] ?? null) ? $manifest['data_access'] : [];
    foreach ($domains as $domain) {
        $level = strtolower(trim((string) ($raw[$domain] ?? 'none')));
        $dataAccess[$domain] = in_array($level, $levels, true) ? $level : 'none';
    }

    return [
        'permissions' => array_values(array_unique($permissions)),
        'hooks' => array_values(array_unique($hooks)),
        'data_access' => $dataAccess,
    ];
}

/**
 * Resolve permission manifest for an offer version from marketplace API or zip preview.
 *
 * @return array{ok:bool,version?:string,permissions_manifest?:array,consent_required?:bool,consent_record?:mixed,error?:string}
 */
function birkly_marketplace_install_permissions(string $slug, string $version = ''): array
{
    $slug = trim($slug);
    if ($slug === '') {
        return ['ok' => false, 'error' => 'Offer slug required'];
    }

    $fallbackOffer = birkly_marketplace_find_fallback_offer($slug);
    if ($fallbackOffer !== null) {
        $fallbackReleases = is_array($fallbackOffer['releases'] ?? null) ? $fallbackOffer['releases'] : [];
        $targetVersion = trim($version);
        if ($targetVersion === '') {
            $targetVersion = birkly_marketplace_latest_release_version($fallbackReleases) ?? '';
        }
        if ($targetVersion !== '') {
            $manifest = birkly_marketplace_permissions_manifest_for_release($fallbackReleases, $targetVersion);
            if ($manifest !== null) {
                $permissionsManifest = birkly_marketplace_normalize_permissions_manifest($manifest);

                return [
                    'ok' => true,
                    'version' => $targetVersion,
                    'permissions_manifest' => $permissionsManifest,
                    'consent_required' => birkly_marketplace_manifest_requires_consent($permissionsManifest)
                        && !birkly_marketplace_has_install_consent($slug, $targetVersion),
                    'consent_record' => birkly_marketplace_load_consent()[$slug][$targetVersion] ?? null,
                ];
            }
        }
    }

    $detail = birkly_marketplace_offer_detail($slug);
    if (!$detail['ok']) {
        return ['ok' => false, 'error' => $detail['error'] ?? 'Offer not found'];
    }

    $releases = is_array($detail['releases'] ?? null) ? $detail['releases'] : [];
    $targetVersion = trim($version);
    if ($targetVersion === '') {
        $targetVersion = birkly_marketplace_latest_release_version($releases) ?? '';
        if ($targetVersion === '') {
            return ['ok' => false, 'error' => 'No releases available for this offer'];
        }
    }

    $manifest = birkly_marketplace_permissions_manifest_for_release($releases, $targetVersion);

    if ($manifest === null && empty($detail['fallback'])) {
        $releaseInfo = birkly_marketplace_release_download($slug, $targetVersion);
        if ($releaseInfo['ok'] && !empty($releaseInfo['download_url'])) {
            $download = birkly_marketplace_download_artifact(
                (string) $releaseInfo['download_url'],
                $releaseInfo['checksum_sha256'] ?? null
            );
            if ($download['ok'] && !empty($download['path'])) {
                $preview = birkly_marketplace_preview_zip_capabilities($download['path']);
                @unlink($download['path']);
                if ($preview['ok'] && is_array($preview['plugin_json'] ?? null)) {
                    $manifest = birkly_marketplace_permissions_manifest_from_plugin_json($preview['plugin_json']);
                }
            }
        }
    }

    if ($manifest === null) {
        $manifest = [
            'permissions' => [],
            'hooks' => [],
            'data_access' => [
                'entries' => 'none',
                'media' => 'none',
                'users' => 'none',
                'settings' => 'none',
            ],
        ];
    }

    $permissionsManifest = birkly_marketplace_normalize_permissions_manifest($manifest);
    $pluginJson = birkly_marketplace_fetch_plugin_json_for_permissions($slug, $targetVersion, $releases);
    $permissionsManifest = birkly_marketplace_attach_capability_summaries($permissionsManifest, $pluginJson);

    return [
        'ok' => true,
        'version' => $targetVersion,
        'permissions_manifest' => $permissionsManifest,
        'consent_required' => birkly_marketplace_manifest_requires_consent($permissionsManifest)
            && !birkly_marketplace_has_install_consent($slug, $targetVersion),
        'consent_record' => birkly_marketplace_load_consent()[$slug][$targetVersion] ?? null,
    ];
}

/**
 * @return array{permissions:array,hooks:array,data_access:array}
 */
function birkly_marketplace_permissions_manifest_from_plugin_json(array $pluginJson): array
{
    return birkly_marketplace_normalize_permissions_manifest([
        'permissions' => $pluginJson['permissions'] ?? [],
        'hooks' => $pluginJson['hooks'] ?? [],
        'data_access' => $pluginJson['data_access'] ?? [],
    ]);
}

/**
 * Load plugin.json from a release artifact for install summaries (best effort).
 */
function birkly_marketplace_fetch_plugin_json_for_permissions(
    string $slug,
    string $version,
    array $releases
): ?array {
    $slug = trim($slug);
    $version = trim($version);
    if ($slug === '' || $version === '') {
        return null;
    }

    require_once __DIR__ . '/../marketplace.php';

    $releaseInfo = birkly_marketplace_release_download($slug, $version);
    if (empty($releaseInfo['ok']) || empty($releaseInfo['download_url'])) {
        return null;
    }

    $download = birkly_marketplace_download_artifact(
        (string) $releaseInfo['download_url'],
        $releaseInfo['checksum_sha256'] ?? null
    );
    if (empty($download['ok']) || empty($download['path'])) {
        return null;
    }

    $preview = birkly_marketplace_preview_zip_capabilities((string) $download['path']);
    @unlink((string) $download['path']);
    if (empty($preview['ok']) || !is_array($preview['plugin_json'] ?? null)) {
        return null;
    }

    return $preview['plugin_json'];
}

/**
 * @param array{permissions?:array,hooks?:array,data_access?:array,capability_summaries?:array} $manifest
 * @return array{permissions:array,hooks:array,data_access:array,capability_summaries?:array}
 */
function birkly_marketplace_attach_capability_summaries(array $manifest, ?array $pluginJson): array
{
    if (!is_array($pluginJson)) {
        return $manifest;
    }

    $capabilities = is_array($pluginJson['capabilities'] ?? null) ? $pluginJson['capabilities'] : [];
    $optionalServices = [];
    $services = $pluginJson['dependencies']['services'] ?? [];
    if (is_array($services)) {
        foreach ($services as $service) {
            if (!is_array($service)) {
                continue;
            }
            if (($service['required'] ?? true) === false) {
                $id = (string) ($service['id'] ?? '');
                if ($id !== '') {
                    $optionalServices[$id] = (string) ($service['provided_by'] ?? '');
                }
            }
        }
    }

    $lines = [];
    foreach ($manifest['permissions'] ?? [] as $permission) {
        if (!is_string($permission) || $permission === '') {
            continue;
        }
        $description = '';
        if (isset($capabilities[$permission]) && is_array($capabilities[$permission])) {
            $description = trim((string) ($capabilities[$permission]['description'] ?? ''));
        }
        if ($description === '') {
            continue;
        }
        if (isset($optionalServices['commerce_shelf'])
            && ($permission === 'access_commerce_shelf' || $permission === 'access_payment_shelf')) {
            $description .= ' (only if Commerce is installed)';
        }
        $lines[] = $description;
    }

    if ($lines !== []) {
        $manifest['capability_summaries'] = array_values(array_unique($lines));
    }

    return $manifest;
}

/**
 * @param array{permissions?:array,hooks?:array,data_access?:array}|null $permissionsManifest
 * @return array{ok:bool,error?:string,code?:string}
 */
function birkly_marketplace_require_install_consent(
    string $slug,
    string $version,
    bool $consentAccepted = false,
    ?array $permissionsManifest = null
): array {
    if ($consentAccepted) {
        return ['ok' => true];
    }

    if (birkly_marketplace_has_install_consent($slug, $version)) {
        return ['ok' => true];
    }

    if ($permissionsManifest === null) {
        $permInfo = birkly_marketplace_install_permissions($slug, $version);
        if (empty($permInfo['ok'])) {
            return [
                'ok' => false,
                'error' => $permInfo['error'] ?? 'Failed to load permissions',
                'code' => 'permissions_failed',
            ];
        }
        $permissionsManifest = is_array($permInfo['permissions_manifest'] ?? null)
            ? $permInfo['permissions_manifest']
            : [];
        $version = (string) ($permInfo['version'] ?? $version);
    }

    if (!birkly_marketplace_manifest_requires_consent($permissionsManifest)) {
        return ['ok' => true];
    }

    return [
        'ok' => false,
        'error' => 'Permission consent is required before installing or updating this plugin',
        'code' => 'consent_required',
    ];
}
