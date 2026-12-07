<?php
/**
 * Hub license status notices (P106) — dashboard banner area.
 */
require_once __DIR__ . '/../../core/marketplace.php';
require_once __DIR__ . '/../../core/i18n.php';

if (!isset($_SESSION['user']) || !is_array($_SESSION['user'])) {
    return;
}

if (!checkPermission($_SESSION['user'], 'manage_plugins')) {
    return;
}

$notices = birkly_marketplace_license_status_admin_notices();
if ($notices === []) {
    return;
}

foreach ($notices as $notice) {
    $level = (string) ($notice['level'] ?? 'warning');
    $class = $level === 'urgent' ? 'callout callout-warning callout--block' : 'callout callout-warning callout--block';
    if ($level === 'error') {
        $class = 'callout callout-danger callout--block';
    }
    echo '<div class="grace-banner hub-license-status-banner" data-birch>';
    echo '<div class="' . htmlspecialchars($class, ENT_QUOTES, 'UTF-8') . '" role="status">';
    echo '<div class="callout-body"><p class="u-m-0">' . htmlspecialchars((string) ($notice['message'] ?? ''), ENT_QUOTES, 'UTF-8') . '</p></div>';
    echo '</div></div>';
}