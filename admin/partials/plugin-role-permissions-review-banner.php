<?php
/**
 * C3-2 — one-time review notice after plugin role_permissions legacy migration.
 */
require_once __DIR__ . '/../../core/plugin_role_permissions_legacy.php';
require_once __DIR__ . '/../../core/i18n.php';

if (!isset($_SESSION['user']) || !is_array($_SESSION['user'])) {
    return;
}
if (!function_exists('checkPermission')) {
    require_once __DIR__ . '/../../api/auth.php';
}
if (!checkPermission($_SESSION['user'], 'manage_users')) {
    return;
}

$notice = birkly_plugin_role_permissions_review_notice_for_admin();
if ($notice === null) {
    return;
}

$rolesUrl = (string) ($notice['roles_url'] ?? '');
?>
<div class="grace-banner plugin-role-permissions-review-banner" data-birch>
    <div class="callout callout-warning callout--block" role="status">
        <div class="callout-body u-stack-2">
            <p class="callout-title"><?= htmlspecialchars((string) $notice['title']) ?></p>
            <?php if (!empty($notice['custom_kept'])): ?>
                <div>
                    <p class="u-weight-medium u-m-0"><?= htmlspecialchars(__('admin.plugin_role_permissions_review_custom_kept')) ?></p>
                    <ul class="u-text-sm u-m-0">
                        <?php foreach ($notice['custom_kept'] as $row): ?>
                            <?php if (!is_array($row)) {
                                continue;
                            } ?>
                            <li><?= htmlspecialchars((string) ($row['role_name'] ?? $row['role_id'] ?? 'Role')) ?>
                                — <?= htmlspecialchars(implode(', ', array_map('strval', $row['caps'] ?? []))) ?></li>
                        <?php endforeach; ?>
                    </ul>
                </div>
            <?php endif; ?>
            <?php if (!empty($notice['builtin_lost'])): ?>
                <div>
                    <p class="u-weight-medium u-m-0"><?= htmlspecialchars(__('admin.plugin_role_permissions_review_builtin_lost')) ?></p>
                    <ul class="u-text-sm u-m-0">
                        <?php foreach ($notice['builtin_lost'] as $row): ?>
                            <?php if (!is_array($row)) {
                                continue;
                            } ?>
                            <li><?= htmlspecialchars((string) ($row['message'] ?? '')) ?></li>
                        <?php endforeach; ?>
                    </ul>
                </div>
            <?php endif; ?>
            <?php foreach ($notice['extra_items'] ?? [] as $item): ?>
                <?php if (!is_array($item) || ($item['message'] ?? '') === '') {
                    continue;
                } ?>
                <p class="u-text-sm u-m-0"><?= htmlspecialchars((string) $item['message']) ?></p>
            <?php endforeach; ?>
            <p class="u-m-0">
                <a class="button is-small" href="<?= htmlspecialchars($rolesUrl) ?>"><?= htmlspecialchars(__('admin.plugin_role_permissions_review_open_roles')) ?></a>
                <button type="button" class="button is-small is-quiet" id="plugin-role-permissions-review-dismiss"><?= htmlspecialchars(__('admin.close')) ?></button>
            </p>
        </div>
    </div>
</div>
<script>
document.getElementById('plugin-role-permissions-review-dismiss')?.addEventListener('click', function () {
    const csrf = typeof getCsrfToken === 'function' ? getCsrfToken() : '';
    fetch(typeof apiUrl === 'function' ? apiUrl('/api/roles.php?action=dismiss_role_permissions_review') : '/api/roles.php?action=dismiss_role_permissions_review', {
        method: 'POST',
        headers: { 'Content-Type': 'application/json' },
        credentials: 'same-origin',
        body: JSON.stringify({ _csrf: csrf })
    }).then(function (r) { return r.json(); }).then(function (result) {
        if (result.status === 'ok') {
            document.querySelector('.plugin-role-permissions-review-banner')?.remove();
        }
    });
});
</script>