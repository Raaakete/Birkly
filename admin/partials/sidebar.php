<?php
// Helper function to determine if a nav link is active
function is_nav_active(string $page_name): string {
    global $page; // Access the global $page variable from admin/index.php
    if ($page_name === 'agent-guide' && $page === 'ai-presence') {
        return 'active';
    }
    if ($page_name === 'ai-presence' && $page === 'agent-guide') {
        return 'active';
    }
    if (in_array($page_name, ['discovery', 'agent-guide', 'ai-presence'], true)
        && in_array($page, ['discovery', 'agent-guide', 'ai-presence'], true)) {
        return 'active';
    }
    return ($page === $page_name) ? 'active' : '';
}

function is_plugins_tab_active(string $tab): bool {
    global $page;
    if ($page !== 'plugins') {
        return false;
    }
    $current = isset($_GET['tab']) ? (string) $_GET['tab'] : 'discover';
    if ($current === 'marketplace') {
        $current = 'discover';
    }
    // Sidebar Hub link stays active for every Hub IA tab.
    if ($tab === 'marketplace' || $tab === 'discover') {
        return in_array($current, ['discover', 'installed', 'updates', 'licenses', 'upload'], true);
    }
    return $current === $tab;
}

// Helper function to get active plugin navigation
function get_active_plugin_navigation(): array {
    if (function_exists('birkly_plugin_admin_sidebar_navigation_resolved')) {
        $resolved = birkly_plugin_admin_sidebar_navigation_resolved();
        if ($resolved !== null) {
            return $resolved;
        }
    }

    $navigation = [];
    
    if (!function_exists('birkly_is_plugin_active')) {
        require_once __DIR__ . '/../../core/plugins.php';
    }

    $pluginsSettingsFile = __DIR__ . '/../../settings/plugins.json';
    
    if (file_exists($pluginsSettingsFile)) {
        $pluginsSettings = json_decode(file_get_contents($pluginsSettingsFile), true);
        
        foreach ($pluginsSettings as $pluginId => $pluginConfig) {
            if (!birkly_is_plugin_active($pluginId)) {
                continue;
            }
            $pluginJsonFile = __DIR__ . '/../../plugins/' . $pluginId . '/plugin.json';
            if (file_exists($pluginJsonFile)) {
                $pluginData = json_decode(file_get_contents($pluginJsonFile), true);
                if (isset($pluginData['navigation'])) {
                    $navigation[] = [
                        'id' => $pluginId,
                        'name' => $pluginData['navigation']['name'] ?? $pluginData['name'],
                        'page' => $pluginData['navigation']['page'] ?? $pluginId,
                        'icon' => (string) ($pluginData['navigation']['icon'] ?? '')
                    ];
                }
            }
        }
    }
    
    return $navigation;
}

$activePluginNavigation = get_active_plugin_navigation();

$sidebarSessionUser = $_SESSION['user'] ?? null;
$sidebarCan = static function (string $permission) use ($sidebarSessionUser): bool {
    return is_array($sidebarSessionUser)
        && function_exists('checkPermission')
        && checkPermission($sidebarSessionUser, $permission);
};
$sidebarShowMarketplace = $sidebarCan('manage_plugins');
$sidebarShowPlugins = $sidebarShowMarketplace || $activePluginNavigation !== [];
$sidebarShowSettings = $sidebarCan('read_settings') || $sidebarCan('manage_settings');

// Load settings to get project name and logo
require_once __DIR__ . '/../../api/storage.php';
$storage = new Storage(__DIR__ . '/../../settings');
$adminSettings = $storage->read('admin.json') ?? [];
$brandingSettings = $storage->read('branding.json') ?? [];

$projectName = $adminSettings['project_name'] ?? 'Birkly';
$logoPath = $brandingSettings['logoPath'] ?? '';
$defaultLogo = birkly_url('/admin/assets/birkly-icon.svg');
$logoUrl = !empty($logoPath) ? $logoPath : $defaultLogo;

// Get current user information for sidebar footer
$currentUser = getCurrentUser();
if (!$currentUser) {
    $currentUser = ['email' => 'User', 'role' => 'viewer', 'name' => 'User', 'avatar' => ''];
}
$userEmail = $currentUser['email'] ?? 'User';
$userRole = birkly_admin_user_role_label((string) ($currentUser['role'] ?? 'viewer'));
$userName = $currentUser['name'] ?? $userEmail;
$userAvatar = $currentUser['avatar'] ?? '';

// Get current language for user
$currentLang = getCurrentLanguage();
$availableLangs = I18n::getAvailableLanguages();

// Generate avatar initials if no avatar
$avatarInitials = '';
if (empty($userAvatar)) {
    $nameParts = explode(' ', $userName);
    if (count($nameParts) >= 2) {
        $avatarInitials = strtoupper(substr($nameParts[0], 0, 1) . substr($nameParts[1], 0, 1));
    } else {
        $avatarInitials = strtoupper(substr($userName, 0, 2));
    }
}
?><aside class="sidebar" id="admin-sidebar" data-birch>
        <div class="sidebar-body">
            <div class="sidebar-header">
                <div id="brandingLogoSidebar" class="logo branding-logo">
                    <span class="logo-mark" aria-hidden="true">
                        <img src="<?= htmlspecialchars($logoUrl) ?>" alt="" class="logo-img">
                    </span>
                    <span class="logo-name"><?= htmlspecialchars($projectName) ?></span>
                </div>
            </div>
            <button type="button" class="drawer-search" data-drawer-action="search">
                <?= birkly_icon('magnifying-glass') ?>
                <span><?= htmlspecialchars(__('admin.search')) ?></span>
            </button>
            <nav class="sidebar-nav">
                <!-- First Section: Main Navigation -->
                <ul class="nav-links nav-panel" id="links-main">
                    <li class="nav-item">
                        <a href="<?= htmlspecialchars(admin_url('dashboard')) ?>" class="nav-link <?= is_nav_active('dashboard') ?>" title="<?= htmlspecialchars(__('admin.dashboard')) ?>">
                            <?= birkly_icon('gauge', ['class' => 'nav-icon']) ?><span class="nav-label"><?= __('admin.dashboard') ?></span>
                        </a>
                    </li>
                    <li class="nav-item">
                        <a href="<?= htmlspecialchars(admin_url('content')) ?>" class="nav-link <?= is_nav_active('content') || is_nav_active('entries') || is_nav_active('entry-editor') || is_nav_active('collection-editor') ? 'active' : '' ?>" title="<?= htmlspecialchars(__('admin.content')) ?>">
                            <?= birkly_icon('file-text', ['class' => 'nav-icon']) ?>
                            <span class="nav-label"><?= __('admin.content') ?></span>
                        </a>
                    </li>
                    <li class="nav-item">
                        <a href="<?= htmlspecialchars(admin_url('media')) ?>" class="nav-link <?= is_nav_active('media') ?>" title="<?= htmlspecialchars(__('admin.media')) ?>">
                            <?= birkly_icon('image', ['class' => 'nav-icon']) ?>
                            <span class="nav-label"><?= __('admin.media') ?></span>
                        </a>
                    </li>
                    <li class="nav-item">
                        <a href="<?= htmlspecialchars(admin_url('discovery')) ?>" class="nav-link <?= is_nav_active('discovery') ?>" title="<?= htmlspecialchars(__('admin.discovery')) ?>">
                            <?= birkly_icon('sparkle', ['class' => 'nav-icon']) ?>
                            <span class="nav-label"><?= __('admin.discovery') ?></span>
                        </a>
                    </li>
                </ul>

                <!-- UI Injection Point: admin_navigation_before_plugins -->
                <?php
                if (function_exists('render_ui_injections')) {
                    echo render_ui_injections('admin_navigation_before_plugins', []);
                }
                ?>
                
                <!-- Second Section: Plugins — Hub + installed plugin pages -->
                <?php if ($sidebarShowPlugins): ?>
                <div class="nav-section" id="nav-plugins-section">
                    <ul class="nav-links nav-links--plugin-rail" id="links-plugins-rail">
                        <li class="nav-item nav-plugins-flyout-wrap" id="nav-plugins-flyout-wrap">
                            <button type="button" class="nav-link nav-plugins-flyout-trigger" id="nav-plugins-flyout-trigger" aria-expanded="false" aria-controls="nav-plugins-flyout" title="<?= htmlspecialchars(__('admin.plugins')) ?>" data-sidebar-tooltip="<?= htmlspecialchars(__('admin.plugins')) ?>">
                                <?= birkly_icon('stack', ['class' => 'nav-icon']) ?>
                                <span class="nav-label"><?= __('admin.plugins') ?></span>
                                <span class="nav-attention-dot nav-plugins-flyout-dot" id="nav-plugins-flyout-dot" aria-hidden="true" hidden></span>
                            </button>
                            <div class="nav-plugins-flyout" id="nav-plugins-flyout" hidden>
                                <ul class="nav-links nav-plugins-flyout-list" id="links-plugins-flyout">
                                    <?php if ($sidebarShowMarketplace): ?>
                                    <li class="nav-item nav-plugins-flyout-hub">
                                        <a href="<?= htmlspecialchars(admin_url('plugins', ['tab' => 'discover'])) ?>" class="nav-link <?= is_plugins_tab_active('discover') ? 'active' : '' ?>" title="<?= htmlspecialchars(__('admin.marketplace')) ?>">
                                            <?= birkly_icon('shopping-bag', ['class' => 'nav-icon']) ?>
                                            <span class="nav-label"><?= __('admin.marketplace') ?></span>
                                        </a>
                                    </li>
                                    <?php endif; ?>
                                    <?php foreach ($activePluginNavigation as $plugin): ?>
                                    <?php
                                        $pluginAttention = !empty($plugin['attention']);
                                        $pluginTitle = $plugin['name'] . ($pluginAttention ? ' (new activity)' : '');
                                    ?>
                                    <li class="nav-item<?= $pluginAttention ? ' has-attention' : '' ?>" data-plugin-id="<?= htmlspecialchars((string) ($plugin['id'] ?? ''), ENT_QUOTES, 'UTF-8') ?>">
                                        <a href="<?= htmlspecialchars(admin_url($plugin['page'])) ?>" class="nav-link <?= is_nav_active($plugin['page']) ?>" title="<?= htmlspecialchars($pluginTitle) ?>"<?= $pluginAttention ? ' aria-label="' . htmlspecialchars($pluginTitle, ENT_QUOTES, 'UTF-8') . '"' : '' ?>>
                                            <?= birkly_nav_icon((string) ($plugin['icon'] ?? '')) ?>
                                            <span class="nav-label"><?= htmlspecialchars($plugin['name']) ?></span>
                                            <span class="nav-attention-dot" aria-hidden="true"<?= $pluginAttention ? '' : ' hidden' ?>></span>
                                        </a>
                                    </li>
                                    <?php endforeach; ?>
                                </ul>
                            </div>
                        </li>
                    </ul>
                    <ul class="nav-links nav-panel" id="links-plugins">
                        <?php if ($sidebarShowMarketplace): ?>
                        <li class="nav-item">
                            <a href="<?= htmlspecialchars(admin_url('plugins', ['tab' => 'discover'])) ?>" class="nav-link <?= is_plugins_tab_active('discover') ? 'active' : '' ?>" title="<?= htmlspecialchars(__('admin.marketplace')) ?>">
                                <?= birkly_icon('shopping-bag', ['class' => 'nav-icon']) ?>
                                <span class="nav-label"><?= __('admin.marketplace') ?></span>
                            </a>
                        </li>
                        <?php endif; ?>
                        <?php foreach ($activePluginNavigation as $plugin): ?>
                        <?php
                            $pluginAttention = !empty($plugin['attention']);
                            $pluginTitle = $plugin['name'] . ($pluginAttention ? ' (new activity)' : '');
                        ?>
                        <li class="nav-item<?= $pluginAttention ? ' has-attention' : '' ?>" data-plugin-id="<?= htmlspecialchars((string) ($plugin['id'] ?? ''), ENT_QUOTES, 'UTF-8') ?>">
                            <a href="<?= htmlspecialchars(admin_url($plugin['page'])) ?>" class="nav-link <?= is_nav_active($plugin['page']) ?>" title="<?= htmlspecialchars($pluginTitle) ?>"<?= $pluginAttention ? ' aria-label="' . htmlspecialchars($pluginTitle, ENT_QUOTES, 'UTF-8') . '"' : '' ?>>
                                <?= birkly_nav_icon((string) ($plugin['icon'] ?? '')) ?>
                                <span class="nav-label"><?= htmlspecialchars($plugin['name']) ?></span>
                                <span class="nav-attention-dot" aria-hidden="true"<?= $pluginAttention ? '' : ' hidden' ?>></span>
                            </a>
                        </li>
                        <?php endforeach; ?>
                    </ul>
                </div>
                <?php endif; ?>
                
                <!-- UI Injection Point: admin_navigation_after_plugins -->
                <?php
                if (function_exists('render_ui_injections')) {
                    echo render_ui_injections('admin_navigation_after_plugins', []);
                }
                ?>

                <!-- Third Section: Settings, Help, Logout -->
                <?php
                $settingsCmsUpdateAttention = false;
                if (isset($_SESSION['user']) && function_exists('checkPermission') && checkPermission($_SESSION['user'], 'manage_settings')) {
                    if (!function_exists('birkly_plugin_activity_nav_attention_counts')) {
                        require_once __DIR__ . '/../../core/plugin_activity.php';
                    }
                    if (function_exists('birkly_plugin_activity_nav_attention_counts')) {
                        $cmsNavCounts = birkly_plugin_activity_nav_attention_counts();
                        $settingsCmsUpdateAttention = ($cmsNavCounts['birkly'] ?? 0) > 0;
                    }
                }
                $settingsNavTitle = __('admin.settings') . ($settingsCmsUpdateAttention ? ' (new activity)' : '');
                ?>
                <ul class="nav-links nav-panel" id="links-settings">
                    <?php if ($sidebarShowSettings): ?>
                    <li class="nav-item<?= $settingsCmsUpdateAttention ? ' has-attention' : '' ?>" data-nav-attention-key="birkly">
                        <a href="<?= htmlspecialchars(admin_url('settings')) ?>" class="nav-link <?= is_nav_active('settings') || is_nav_active('redirects') || is_nav_active('roles') || is_nav_active('templates') || is_nav_active('audit-log') || is_nav_active('activity') || is_nav_active('updates') || is_nav_active('webhooks') ? 'active' : '' ?>" title="<?= htmlspecialchars($settingsNavTitle) ?>"<?= $settingsCmsUpdateAttention ? ' aria-label="' . htmlspecialchars($settingsNavTitle, ENT_QUOTES, 'UTF-8') . '"' : '' ?>>
                            <?= birkly_icon('gear', ['class' => 'nav-icon']) ?>
                            <span class="nav-label"><?= __('admin.settings') ?></span>
                            <span class="nav-attention-dot" aria-hidden="true"<?= $settingsCmsUpdateAttention ? '' : ' hidden' ?>></span>
                        </a>
                    </li>
                    <?php endif; ?>
                    <?php
                    require_once __DIR__ . '/../../core/platform.php';
                    $canManageFeedback = birkly_feedback_triage_enabled()
                        && isset($_SESSION['user']) && function_exists('checkPermission')
                        && checkPermission($_SESSION['user'], 'manage_settings');
                    if ($canManageFeedback):
                    ?>
                    <li class="nav-item">
                        <a href="<?= htmlspecialchars(admin_url('feedback')) ?>" class="nav-link <?= is_nav_active('feedback') ?>" title="Alpha Feedback">
                            <?= birkly_icon('chat-circle', ['class' => 'nav-icon']) ?>
                            <span class="nav-label"><?= __('admin.alpha_feedback') ?></span>
                        </a>
                    </li>
                    <?php endif; ?>
                    <li class="nav-item">
                        <a href="<?= htmlspecialchars(admin_url('help')) ?>" class="nav-link <?= is_nav_active('help') ?>" title="<?= htmlspecialchars(__('admin.help')) ?>">
                            <?= birkly_icon('question', ['class' => 'nav-icon']) ?>
                            <span class="nav-label"><?= __('admin.help') ?></span>
                        </a>
                    </li>
                </ul>
                </nav>
            <div class="drawer-tools">
                <div class="segmented well drawer-theme" role="group" aria-label="<?= htmlspecialchars(__('admin.theme_label')) ?>">
                    <button type="button" class="theme-option" data-theme-option="light"><?= birkly_icon('sun') ?><span><?= htmlspecialchars(__('admin.theme_light')) ?></span></button>
                    <button type="button" class="theme-option" data-theme-option="dark"><?= birkly_icon('moon') ?><span><?= htmlspecialchars(__('admin.theme_dark')) ?></span></button>
                    <button type="button" class="theme-option" data-theme-option="system"><?= birkly_icon('monitor') ?><span><?= htmlspecialchars(__('admin.theme_auto')) ?></span></button>
                </div>
                <div class="nav-panel drawer-account">
                    <a class="drawer-account-link" href="<?= htmlspecialchars(admin_url('account')) ?>">
                        <?php if (!empty($userAvatar)): ?>
                        <img src="<?= htmlspecialchars((str_starts_with($userAvatar, 'http') || str_starts_with($userAvatar, '//')) ? $userAvatar : birkly_url($userAvatar)) ?>" alt="" class="drawer-avatar">
                        <?php else: ?>
                        <span class="drawer-avatar user-avatar-initials" aria-hidden="true"><?= htmlspecialchars($avatarInitials) ?></span>
                        <?php endif; ?>
                        <span class="drawer-account-text">
                            <span class="drawer-account-name"><?= htmlspecialchars($userName) ?></span>
                            <span class="drawer-account-email"><?= htmlspecialchars($userEmail) ?></span>
                        </span>
                    </a>
                    <button type="button" class="drawer-logout" data-drawer-action="logout"><?= birkly_icon('sign-out') ?><span><?= htmlspecialchars(__('admin.logout')) ?></span></button>
                </div>
            </div>
            <button type="button" class="sidebar-collapse-toggle" id="sidebar-collapse-toggle" aria-label="Collapse sidebar" aria-pressed="false" title="Collapse sidebar">
                <?= birkly_icon('chev-left2') ?>
                <span class="sidebar-collapse-label">Collapse</span>
            </button>
        </div>
        <?php
        require_once __DIR__ . '/../../core/platform.php';
        $sidebarVersion = trim((string) @file_get_contents(__DIR__ . '/../../VERSION'));
        $sidebarProgram = birkly_alpha_program_enabled() ? birkly_program_status_label() : '';
        $sidebarFooterLabel = trim(($sidebarVersion !== '' ? 'v' . $sidebarVersion : '') . ($sidebarProgram !== '' ? ' · ' . $sidebarProgram : ''), ' ·');
        if ($sidebarFooterLabel !== ''):
        ?>
        <div class="sidebar-footer">
            <p class="sidebar-program-label">
                <span class="sidebar-program-label-full"><?= htmlspecialchars($sidebarFooterLabel) ?></span>
                <span class="sidebar-program-label-short" aria-hidden="true"><?= htmlspecialchars($sidebarProgram !== '' ? 'alpha' : 'v' . strtok($sidebarVersion, '.')) ?></span>
            </p>
        </div>
        <?php endif; ?>
    </aside>
<div class="sidebar-backdrop" id="sidebar-backdrop" aria-hidden="true"></div>
