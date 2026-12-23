<?php
/**
 * Plugin Admin Shelf — unified admin page metadata (breadcrumbs, nav, permissions).
 */

$birkly_plugin_admin_meta = [];

/**
 * @param array<string, mixed> $config
 *   - title (string): Plugin display name
 *   - root_page or page (string): Primary admin slug
 *   - permission (string|null): Capability for page view
 *   - sidebar (array): show, icon, order, label
 *   - sub_pages (array): slug => title string OR ['title' => string, 'permission' => ?string]
 *   - page_slugs (array): All slugs mapping to this plugin
 */
function register_plugin_admin_meta(string $plugin_id, array $config = []): bool
{
    global $birkly_plugin_admin_meta;

    if ($plugin_id === '' || !preg_match('/^[a-z0-9_-]+$/', $plugin_id)) {
        error_log('Invalid plugin admin meta id: ' . $plugin_id);
        return false;
    }

    $title = trim((string) ($config['title'] ?? ''));
    if ($title === '') {
        error_log("Plugin admin meta for '$plugin_id' requires title");
        return false;
    }

    $rootPage = (string) ($config['root_page'] ?? $config['page'] ?? $plugin_id);
    $pageSlugs = $config['page_slugs'] ?? [$rootPage];
    if (!is_array($pageSlugs)) {
        $pageSlugs = [$rootPage];
    }
    if (!in_array($rootPage, $pageSlugs, true)) {
        $pageSlugs[] = $rootPage;
    }

    $rawSubPages = $config['sub_pages'] ?? [];
    $normalizedSubPages = [];
    if (is_array($rawSubPages)) {
        foreach ($rawSubPages as $slug => $value) {
            $slug = (string) $slug;
            if ($slug === '') {
                continue;
            }
            if (is_array($value)) {
                $label = trim((string) ($value['title'] ?? ''));
                if ($label === '') {
                    continue;
                }
                $normalizedSubPages[$slug] = $value;
            } else {
                $label = trim((string) $value);
                if ($label === '') {
                    continue;
                }
                $normalizedSubPages[$slug] = ['title' => $label];
            }
            if (!in_array($slug, $pageSlugs, true)) {
                $pageSlugs[] = $slug;
            }
        }
    }

    $birkly_plugin_admin_meta[$plugin_id] = [
        'plugin_id' => $plugin_id,
        'title' => $title,
        'root_page' => $rootPage,
        'page' => $rootPage,
        'permission' => $config['permission'] ?? null,
        'sidebar' => is_array($config['sidebar'] ?? null) ? $config['sidebar'] : [],
        'sub_pages' => $normalizedSubPages,
        'page_slugs' => array_values(array_unique($pageSlugs)),
        'registered_at' => date('c'),
    ];

    return true;
}

/** @return array<string, array<string, mixed>> */
function get_all_plugin_admin_meta(): array
{
    global $birkly_plugin_admin_meta;
    return is_array($birkly_plugin_admin_meta) ? $birkly_plugin_admin_meta : [];
}

/** @return array<string, array<string, mixed>> */
function get_active_plugin_admin_meta(): array
{
    $active = [];
    foreach (get_all_plugin_admin_meta() as $plugin_id => $meta) {
        if (!function_exists('birkly_is_plugin_active') || birkly_is_plugin_active($plugin_id)) {
            $active[$plugin_id] = $meta;
        }
    }
    return $active;
}

/** @return array<string, mixed>|null */
function get_plugin_admin_meta(string $plugin_id): ?array
{
    $all = get_all_plugin_admin_meta();
    if (!isset($all[$plugin_id])) {
        return null;
    }
    if (function_exists('birkly_is_plugin_active') && !birkly_is_plugin_active($plugin_id)) {
        return null;
    }
    return $all[$plugin_id];
}

function get_plugin_admin_meta_for_page(string $page_slug): ?array
{
    foreach (get_active_plugin_admin_meta() as $meta) {
        $slugs = $meta['page_slugs'] ?? [];
        $root = (string) ($meta['root_page'] ?? $meta['page'] ?? '');
        if (in_array($page_slug, $slugs, true) || $page_slug === $root) {
            return $meta;
        }
    }
    return null;
}

function birkly_plugin_id_for_admin_page(string $page_slug): ?string
{
    foreach (get_active_plugin_admin_meta() as $plugin_id => $meta) {
        $slugs = $meta['page_slugs'] ?? [];
        $root = (string) ($meta['root_page'] ?? $meta['page'] ?? '');
        if (in_array($page_slug, $slugs, true) || $page_slug === $root) {
            return (string) $plugin_id;
        }
    }
    return null;
}

function birkly_plugin_admin_resolve_label(string $label): string
{
    if (function_exists('birkly_i18n_resolve_string')) {
        return birkly_i18n_resolve_string($label);
    }

    return $label;
}

/** @return list<array{label: string, url: string|null}> */
function birkly_plugin_admin_breadcrumb_trail(array $meta, string $current_page): array
{
    $rootTitle = birkly_plugin_admin_resolve_label((string) ($meta['title'] ?? 'Plugin'));
    $rootPage = (string) ($meta['root_page'] ?? $meta['page'] ?? '');
    $subPages = $meta['sub_pages'] ?? [];

    if (isset($subPages[$current_page]) && $current_page !== $rootPage) {
        $sub = $subPages[$current_page];
        $subTitle = is_array($sub) ? (string) ($sub['title'] ?? $current_page) : (string) $sub;
        $trail = [];
        if ($rootPage !== '') {
            $trail[] = [
                'label' => $rootTitle,
                'url' => function_exists('admin_url') ? admin_url($rootPage) : ('?page=' . $rootPage),
            ];
        }
        $trail[] = [
            'label' => birkly_plugin_admin_resolve_label($subTitle),
            'url' => null,
        ];
        return $trail;
    }

    return [['label' => $rootTitle, 'url' => null]];
}

/** @return array<int, array{label: string, url?: string}> */
function build_plugin_admin_breadcrumbs(string $page_slug): array
{
    foreach (get_all_plugin_admin_meta() as $meta) {
        $rootPage = (string) ($meta['root_page'] ?? $meta['page'] ?? '');
        $slugs = $meta['page_slugs'] ?? [$rootPage];
        if (!in_array($page_slug, $slugs, true) && $page_slug !== $rootPage) {
            continue;
        }
        $trail = birkly_plugin_admin_breadcrumb_trail($meta, $page_slug);
        $out = [];
        foreach ($trail as $crumb) {
            $item = ['label' => (string) ($crumb['label'] ?? '')];
            if (!empty($crumb['url'])) {
                $item['url'] = (string) $crumb['url'];
            }
            $out[] = $item;
        }
        return $out;
    }
    return [];
}

function birkly_render_plugin_page_breadcrumbs(array $meta, string $current_page): string
{
    $trail = birkly_plugin_admin_breadcrumb_trail($meta, $current_page);
    $parts = [];
    foreach ($trail as $i => $crumb) {
        $label = htmlspecialchars((string) ($crumb['label'] ?? ''), ENT_QUOTES, 'UTF-8');
        $url = $crumb['url'] ?? null;
        if ($url && $i < count($trail) - 1) {
            $parts[] = '<a href="' . htmlspecialchars((string) $url, ENT_QUOTES, 'UTF-8') . '">' . $label . '</a>';
        } else {
            $parts[] = '<span class="current">' . $label . '</span>';
        }
    }

    $inner = implode('<span class="separator">›</span>', $parts);

    return '<div class="page-header pt-m pb-m plugin-page-header">'
        . '<div class="page-header-left"><div class="breadcrumbs">' . $inner . '</div></div>'
        . '<div class="page-header-actions"></div></div>';
}

function birkly_plugin_admin_sidebar_navigation(): array
{
    $attention = [];
    if (function_exists('birkly_plugin_activity_nav_attention_counts')) {
        $attention = birkly_plugin_activity_nav_attention_counts();
    } else {
        $activityFile = dirname(__DIR__) . '/plugin_activity.php';
        if (is_file($activityFile)) {
            require_once $activityFile;
            if (function_exists('birkly_plugin_activity_nav_attention_counts')) {
                $attention = birkly_plugin_activity_nav_attention_counts();
            }
        }
    }

    $nav = [];
    $sessionUser = $_SESSION['user'] ?? null;
    foreach (get_active_plugin_admin_meta() as $plugin_id => $meta) {
        if (is_array($sessionUser) && function_exists('birkly_user_plugin_allowed')
            && !birkly_user_plugin_allowed($sessionUser, (string) $plugin_id)) {
            continue;
        }
        if (is_array($sessionUser) && function_exists('checkPermission')) {
            $rootPage = (string) ($meta['root_page'] ?? $meta['page'] ?? $plugin_id);
            $pagePerm = function_exists('birkly_plugin_admin_page_permission')
                ? birkly_plugin_admin_page_permission($rootPage)
                : null;
            if ($pagePerm === null || $pagePerm === '') {
                $pagePerm = is_string($meta['permission'] ?? null) ? (string) $meta['permission'] : null;
            }
            if (is_string($pagePerm) && $pagePerm !== '' && !checkPermission($sessionUser, $pagePerm)) {
                continue;
            }
        }
        $sidebar = $meta['sidebar'] ?? [];
        if ($sidebar !== [] && array_key_exists('show', $sidebar) && $sidebar['show'] === false) {
            continue;
        }
        if ($sidebar === [] && function_exists('get_all_plugins')) {
            continue;
        }
        $hasAttention = ($attention[$plugin_id] ?? 0) > 0;
        $navLabel = (string) ($sidebar['label'] ?? $meta['title'] ?? $plugin_id);
        if (function_exists('birkly_i18n_resolve_string')) {
            $navLabel = birkly_i18n_resolve_string($navLabel);
        }
        $nav[] = [
            'id' => $plugin_id,
            'name' => $navLabel,
            'page' => (string) ($meta['root_page'] ?? $meta['page'] ?? $plugin_id),
            'icon' => (string) ($sidebar['icon'] ?? ''),
            'order' => (int) ($sidebar['order'] ?? 100),
            'attention' => $hasAttention,
            'attention_count' => (int) ($attention[$plugin_id] ?? 0),
        ];
    }

    usort($nav, fn ($a, $b) => ($a['order'] <=> $b['order']) ?: strcmp($a['name'], $b['name']));

    return $nav;
}

/**
 * Shelf-backed plugin sidebar links when the admin shelf has active plugin meta.
 * Returns null only when the caller should use legacy plugins.json navigation (no shelf meta).
 *
 * @return list<array<string, mixed>>|null
 */
function birkly_plugin_admin_sidebar_navigation_resolved(): ?array
{
    if (!function_exists('birkly_plugin_admin_sidebar_navigation')) {
        return null;
    }

    $activeMeta = get_active_plugin_admin_meta();
    if ($activeMeta !== []) {
        return birkly_plugin_admin_sidebar_navigation();
    }

    $shelfNav = birkly_plugin_admin_sidebar_navigation();
    if ($shelfNav !== []) {
        return $shelfNav;
    }

    return null;
}

function birkly_plugin_admin_page_permission(string $page_slug): ?string
{
    $meta = get_plugin_admin_meta_for_page($page_slug);
    if ($meta === null) {
        return null;
    }

    $subPages = $meta['sub_pages'] ?? [];
    if (isset($subPages[$page_slug]) && is_array($subPages[$page_slug])) {
        $perm = $subPages[$page_slug]['permission'] ?? null;
        if (is_string($perm) && $perm !== '') {
            return $perm;
        }
    }

    $perm = $meta['permission'] ?? null;
    return is_string($perm) && $perm !== '' ? $perm : null;
}
