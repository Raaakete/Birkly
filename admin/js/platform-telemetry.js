/**
 * Settings → System → Ops telemetry.
 */
(function () {
    'use strict';

    function t(key, fallback) {
        if (window.Birkly && window.Birkly.i18n) {
            return window.Birkly.i18n.t('admin.' + key, fallback || key);
        }
        return fallback || key;
    }

    function apiUrl(path) {
        return (window.Birkly && typeof window.Birkly.url === 'function') ? window.Birkly.url(path) : path;
    }

    function getCsrf() {
        var meta = document.querySelector('meta[name="csrf-token"]');
        return meta ? meta.getAttribute('content') : '';
    }

    function toast(message, type) {
        if (window.BirklyFeedback && typeof BirklyFeedback.toast === 'function') {
            BirklyFeedback.toast(message, type || 'info');
            return;
        }
        if (typeof window.showMessage === 'function') {
            window.showMessage(message, type || 'info');
        }
    }

  var initialized = false;

    function saveTelemetry(enabled) {
        return fetch(apiUrl('/api/platform.php?action=save_telemetry'), {
            method: 'POST',
            credentials: 'same-origin',
            headers: { 'Content-Type': 'application/json' },
            body: JSON.stringify({
                ops_telemetry_enabled: !!enabled,
                _csrf: getCsrf()
            })
        }).then(function (r) { return r.json(); })
            .then(function (payload) {
                if (payload.status !== 'ok') {
                    throw new Error(payload.message || t('settings_ops_telemetry_save_failed', 'Could not save telemetry setting'));
                }
                var data = payload.data || {};
                var idEl = document.getElementById('ops-telemetry-install-id');
                if (idEl && data.installation_id) {
                    idEl.textContent = data.installation_id;
                }
                toast(
                    enabled
                        ? t('settings_ops_telemetry_on_toast', 'Ops telemetry enabled')
                        : t('settings_ops_telemetry_off_toast', 'Ops telemetry disabled — registration and install id on update checks are off'),
                    'success'
                );
            });
    }

    function init() {
        if (initialized) {
            return;
        }
        var toggle = document.getElementById('ops-telemetry-toggle');
        if (!toggle) {
            return;
        }
        initialized = true;
        toggle.addEventListener('change', function () {
            var enabled = toggle.checked;
            toggle.disabled = true;
            saveTelemetry(enabled)
                .catch(function (err) {
                    toggle.checked = !enabled;
                    toast(err.message || String(err), 'error');
                })
                .finally(function () {
                    toggle.disabled = false;
                });
        });
    }

    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', init);
    } else {
        init();
    }

    document.addEventListener('birkly:settings-tab', function (ev) {
        if (ev && ev.detail && ev.detail.tab === 'system') {
            init();
        }
    });
}());