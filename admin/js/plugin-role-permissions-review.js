/**
 * Dismiss C3-2 plugin role permissions review banner (CSP-safe).
 */
(function () {
    'use strict';

    function readCsrfToken() {
        var meta = document.querySelector('meta[name="csrf-token"]');
        return meta ? meta.getAttribute('content') || '' : '';
    }

    function dismissApiUrl() {
        if (window.Birkly && typeof window.Birkly.url === 'function') {
            return window.Birkly.url('/api/roles.php?action=dismiss_role_permissions_review');
        }
        return '/api/roles.php?action=dismiss_role_permissions_review';
    }

    function dismissPluginRolePermissionsReview() {
        var banner = document.querySelector('.plugin-role-permissions-review-banner');
        if (!banner) {
            return;
        }
        var csrf = readCsrfToken();
        var url = dismissApiUrl();
        fetch(url, {
            method: 'POST',
            headers: { 'Content-Type': 'application/json' },
            credentials: 'same-origin',
            body: JSON.stringify({ _csrf: csrf })
        }).then(function (response) {
            return response.json();
        }).then(function (result) {
            if (result && result.status === 'ok') {
                banner.remove();
            }
        }).catch(function () {
            /* leave banner visible on failure */
        });
    }

    document.addEventListener('DOMContentLoaded', function () {
        var button = document.getElementById('plugin-role-permissions-review-dismiss');
        if (button) {
            button.addEventListener('click', dismissPluginRolePermissionsReview);
        }
    });
})();