/**
 * Birkly system updates UI (Settings → General and Settings → Updates page).
 */
(function () {
    'use strict';

    window.Birkly = window.Birkly || {};

    let updateData = null;
    let downloadedPackage = null;

    function url(path) {
        return window.Birkly && typeof window.Birkly.url === 'function'
            ? window.Birkly.url(path)
            : path;
    }

    function csrfToken() {
        return document.querySelector('meta[name="csrf-token"]')?.getAttribute('content') || '';
    }

    function updT(key, fallback, params) {
        if ((typeof Birkly !== 'undefined' && Birkly.i18n && typeof Birkly.i18n.t === 'function')) {
            return Birkly.i18n.t('admin.' + key, fallback, params);
        }
        let text = fallback != null ? fallback : key;
        if (params && typeof params === 'object') {
            Object.keys(params).forEach(function (name) {
                var value = String(params[name]);
                text = String(text).split('{{' + name + '}}').join(value);
                text = text.split('{' + name + '}').join(value);
            });
        }
        return text;
    }

    function el(id) {
        return document.getElementById(id);
    }

    async function updatesApi(action, extra) {
        const response = await fetch(url('/api/updates.php'), {
            method: 'POST',
            headers: { 'Content-Type': 'application/json' },
            credentials: 'same-origin',
            body: JSON.stringify(Object.assign({ action: action, _csrf: csrfToken() }, extra || {})),
        });

        let result;
        try {
            result = await response.json();
        } catch (e) {
            throw new Error(updT('updates_js_invalid_response', 'Invalid response from update server'));
        }

        if (!response.ok && result) {
            const detail = result.detail || result.error || '';
            const msg = result.message || updT('updates_js_request_failed', 'Request failed');
            throw new Error(detail ? msg + ': ' + detail : msg);
        }

        return result;
    }

    function setLoading() {
        const statusIndicator = el('update-status');
        const updateDetails = el('update-details');
        if (!statusIndicator) return;

        statusIndicator.innerHTML = '<span class="badge badge-neutral">' + escapeHtml(updT('updates_js_checking', 'Checking for updates...')) + '</span>';
        if (updateDetails) updateDetails.hidden = true;
    }

    function showError(message) {
        const statusIndicator = el('update-status');
        const updateDetails = el('update-details');
        const updateActions = el('update-actions');
        const updateInfo = el('update-info');

        if (statusIndicator) {
            statusIndicator.innerHTML = '<span class="badge badge-danger">' + escapeHtml(updT('updates_js_check_failed_badge', 'Update check failed')) + '</span>';
        }
        if (updateInfo) {
            updateInfo.innerHTML =
                '<p class="u-fg-danger">' + escapeHtml(message || updT('ai_conn_js_unknown_error', 'Unknown error')) + '</p>';
        }
        if (updateDetails) updateDetails.hidden = false;
        if (updateActions) updateActions.hidden = false;
    }

    function showUpdateCheckWarning(message) {
        const statusIndicator = el('update-status');
        const updateDetails = el('update-details');
        const updateActions = el('update-actions');
        const updateInfo = el('update-info');

        if (statusIndicator) {
            statusIndicator.innerHTML = '<span class="badge badge-neutral">' + escapeHtml(updT('updates_js_remote_unavailable', 'Remote check unavailable')) + '</span>';
        }
        if (updateInfo) {
            updateInfo.innerHTML =
                '<div class="u-stack-2">' +
                '<h3 class="u-text-md u-weight-semibold">' + escapeHtml(updT('updates_js_up_to_date_locally', 'You are up to date locally')) + '</h3>' +
                '<p class="u-text-sm u-fg-secondary">' + escapeHtml(message || updT('updates_js_update_service_unreachable', 'Could not reach the update service.')) + '</p>' +
                '</div>';
        }
        if (updateDetails) updateDetails.hidden = false;
        if (updateActions) updateActions.hidden = false;
        const downloadBtn = el('download-update-btn');
        if (downloadBtn) downloadBtn.hidden = true;
    }

    function escapeHtml(text) {
        const div = document.createElement('div');
        div.textContent = text;
        return div.innerHTML;
    }

    function renderChangelog(notes) {
        const changelog = el('changelog-content');
        if (!changelog) return;
        if (!notes) {
            changelog.innerHTML = '<p class="u-fg-secondary">' + escapeHtml(updT('updates_js_no_release_notes', 'No release notes available.')) + '</p>';
            return;
        }
        changelog.innerHTML = '<div class="u-text-sm u-leading-normal">' + escapeHtml(notes).replace(/\n/g, '<br>') + '</div>';
    }

    function updateVersionLabels(version) {
        const current = version || '—';
        if (el('current-version')) el('current-version').textContent = current;
        if (el('current-version-text')) el('current-version-text').textContent = current;
    }

    async function loadCurrentVersion() {
        try {
            const result = await updatesApi('get_update_status');
            if (result.status === 'ok' && result.current_version) {
                applyUpdateStatus(result);
            } else if (result.status === 'error') {
                updateVersionLabels('—');
            }
        } catch (e) {
            updateVersionLabels('—');
        }
    }

    function undoSkipNoticeText(state) {
        if (!state || typeof state !== 'object') {
            return '';
        }
        if (state.skip_reason) {
            return updT(
                'updates_js_undo_not_available',
                'Undo is not available for this update: {reason}',
                { reason: state.skip_reason }
            );
        }
        return state.docker_undo_notice || state.skip_notice || '';
    }

    function applyUndoControls(undo) {
        const undoBtn = el('undo-last-update-btn');
        const redoBtn = el('redo-last-undo-btn');
        if (!undoBtn && !redoBtn) {
            return;
        }
        const state = undo && typeof undo === 'object' ? undo : {};
        if (undoBtn) {
            undoBtn.hidden = !state.can_undo;
        }
        if (redoBtn) {
            redoBtn.hidden = !state.can_redo;
        }

        let dockerNotice = el('undo-docker-notice');
        const noticeText = undoSkipNoticeText(state);
        if (noticeText) {
            if (!dockerNotice) {
                const host = document.querySelector('.main-actions-bar .main-actions-left')
                    || document.querySelector('[data-updates-page] .settings-stack');
                if (!host) {
                    return;
                }
                dockerNotice = document.createElement('p');
                dockerNotice.id = 'undo-docker-notice';
                dockerNotice.className = 'signal-text u-mt-2';
                host.appendChild(dockerNotice);
            }
            dockerNotice.textContent = noticeText;
            dockerNotice.hidden = false;
        } else if (dockerNotice) {
            dockerNotice.hidden = true;
            dockerNotice.textContent = '';
        }
    }

    async function undoLastUpdate() {
        const undoMeta = updateData && updateData.undo ? updateData.undo : {};
        const applied = undoMeta.update_applied_at || updT('unknown', 'unknown date');
        const confirmed = await BirklyFeedback.confirm(
            updT(
                'updates_js_confirm_undo_last_update',
                'Undo the last CMS update and restore the site as it was on {date}? Content, users, settings, and project files changed after that update will be lost. Media uploads are not restored.',
                { date: applied }
            )
        );
        if (!confirmed) {
            return;
        }

        const undoBtn = el('undo-last-update-btn');
        if (undoBtn) {
            undoBtn.disabled = true;
        }

        try {
            const result = await updatesApi('undo_last_update', {});
            if (result.status === 'ok') {
                BirklyFeedback.toast(
                    result.message || updT('updates_js_undo_last_update_success', 'Undo completed. Reload the page if prompted.'),
                    'success'
                );
                window.location.reload();
            } else {
                BirklyFeedback.toast(result.message || updT('updates_js_install_failed', 'Installation failed'), 'error');
            }
        } catch (error) {
            BirklyFeedback.toast(error.message || updT('updates_js_install_failed', 'Installation failed'), 'error');
        } finally {
            if (undoBtn) {
                undoBtn.disabled = false;
            }
        }
    }

    async function redoLastUndo() {
        if (!(await BirklyFeedback.confirm(updT('updates_js_redo_undo_confirm', 'Restore the site to how it was immediately before you ran Undo?')))) {
            return;
        }

        try {
            const result = await updatesApi('undo_last_update', { redo: true });
            if (result.status === 'ok') {
                BirklyFeedback.toast(result.message || updT('updates_js_undo_last_update_success', 'Undo completed. Reload the page if prompted.'), 'success');
                window.location.reload();
            } else {
                BirklyFeedback.toast(result.message || updT('updates_js_install_failed', 'Installation failed'), 'error');
            }
        } catch (error) {
            BirklyFeedback.toast(error.message || updT('updates_js_install_failed', 'Installation failed'), 'error');
        }
    }

    function applyUpdateStatus(result) {
        if (!result || result.status !== 'ok' || !result.current_version) {
            showError(result && result.message ? result.message : updT('updates_js_check_failed', 'Could not check for updates'));
            return;
        }

        applyUndoControls(result.undo);

        updateData = {
            current_version: result.current_version,
            latest_version: result.latest_version || result.current_version,
            update_available: !!result.update_available,
            release_notes: result.release_notes || '',
            published_at: result.published_at || '',
            prerelease: !!result.prerelease,
            undo: result.undo || null,
        };

        if (result.update_check_error) {
            updateVersionLabels(result.current_version);
            showUpdateCheckWarning(result.update_check_error);
            return;
        }

        displayUpdateStatus(updateData);
    }

    function ensureInstallButton() {
        const actions = el('update-actions');
        if (!actions || el('install-update-btn')) return;

        const btn = document.createElement('button');
        btn.type = 'button';
        btn.className = 'button is-main';
        btn.id = 'install-update-btn';
        btn.hidden = true;
        btn.innerHTML =
            '<svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">' +
            '<path d="M12 2v6m0 0l3-3m-3 3L9 5"></path>' +
            '<path d="M4 14v4a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2v-4"></path>' +
            '</svg> ' + updT('updates_js_install_update', 'Install Update');
        btn.addEventListener('click', installUpdate);
        actions.insertBefore(btn, actions.firstChild);
    }

    function displayUpdateStatus(data) {
        const statusIndicator = el('update-status');
        const updateDetails = el('update-details');
        const updateActions = el('update-actions');
        const updateInfo = el('update-info');

        if (!statusIndicator || !updateInfo) return;

        updateVersionLabels(data.current_version);
        renderChangelog(data.release_notes || '');

        if (data.update_available) {
            statusIndicator.innerHTML = '<span class="badge badge-warning">' + escapeHtml(updT('updates_js_update_available_badge', 'Update available')) + '</span>';
            updateInfo.innerHTML =
                '<div class="u-stack-2">' +
                '<h3 class="u-text-md u-weight-semibold">' + escapeHtml(updT('updates_js_version_available', 'Version {version} is available', { version: data.latest_version })) + '</h3>' +
                '<p>' + escapeHtml(updT('updates_js_running_version_you', 'You are running version {version}.', { version: data.current_version })) + '</p>' +
                (data.published_at ? '<p class="u-text-sm u-fg-secondary">' + escapeHtml(updT('updates_js_published_at', 'Published: {date}', { date: data.published_at })) + '</p>' : '') +
                '</div>';
        } else {
            statusIndicator.innerHTML = '<span class="badge badge-success">' + escapeHtml(updT('updates_js_up_to_date_badge', 'Up to date')) + '</span>';
            updateInfo.innerHTML =
                '<div class="u-stack-2">' +
                '<h3 class="u-text-md u-weight-semibold">' + escapeHtml(updT('updates_js_up_to_date_title', 'You are up to date')) + '</h3>' +
                '<p>' + escapeHtml(updT('updates_js_running_version', 'Running version {version}.', { version: data.current_version })) + '</p>' +
                '</div>';
        }

        if (updateActions) {
            updateActions.hidden = false;
            const downloadBtn = el('download-update-btn');
            if (downloadBtn) {
                downloadBtn.hidden = !data.update_available;
            }
            const installBtn = el('install-update-btn');
            if (installBtn) {
                installBtn.hidden = true;
            }
        }
        if (updateDetails) updateDetails.hidden = false;
        downloadedPackage = null;
    }

    async function checkForUpdates() {
        if (!el('update-status')) return;
        setLoading();

        try {
            const result = await updatesApi('check_updates');
            if (result.status === 'ok' && result.data) {
                applyUpdateStatus({
                    status: 'ok',
                    current_version: result.data.current_version,
                    latest_version: result.data.latest_version,
                    update_available: result.data.update_available,
                    release_notes: result.data.release_notes,
                    published_at: result.data.published_at,
                    prerelease: result.data.prerelease,
                    update_check_error: result.data.update_check_error,
                });
                if (result.data.update_available) {
                    if (typeof window.birklyCmsUpdateAttentionAfterCheck === 'function') {
                        window.birklyCmsUpdateAttentionAfterCheck(result.data);
                    } else if (typeof window.loadUnreadCount === 'function') {
                        window.loadUnreadCount();
                    }
                    if (typeof window.loadNavAttention === 'function') {
                        window.loadNavAttention();
                    }
                } else {
                    clearCmsUpdateNavAttention();
                }
                if (typeof window.markSettingsClean === 'function') {
                    window.markSettingsClean('system');
                }
            } else if (result.status === 'error') {
                showError(result.message || updT('updates_js_check_failed', 'Could not check for updates'));
            } else {
                showError(updT('updates_js_check_failed', 'Could not check for updates'));
            }
        } catch (error) {
            showError(error.message || updT('updates_js_check_failed_msg', 'Failed to check for updates'));
        }
    }

    async function downloadUpdate() {
        if (!updateData || !updateData.update_available) {
            BirklyFeedback.toast(updT('updates_js_no_update_download', 'No update available to download.'), 'error')
            return;
        }

        const downloadBtn = el('download-update-btn');
        if (downloadBtn) {
            downloadBtn.disabled = true;
            downloadBtn.textContent = updT('updates_js_downloading', 'Downloading...');
        }

        try {
            const result = await updatesApi('download_update', { version: updateData.latest_version });
            if (result.status === 'ok' && result.data) {
                downloadedPackage = result.data;
                ensureInstallButton();
                const installBtn = el('install-update-btn');
                if (installBtn) installBtn.hidden = false;
                const updateInfo = el('update-info');
                if (updateInfo) {
                    updateInfo.innerHTML +=
                        '<p class="u-fg-success">' + escapeHtml(updT('updates_js_download_success_hint', 'Update downloaded ({size} KB). Click Install Update to apply.', { size: Math.round((result.data.size || 0) / 1024) })) + '</p>';
                }
            } else {
                BirklyFeedback.toast(result.message || updT('updates_js_download_failed', 'Download failed'), 'error')
            }
        } catch (error) {
            BirklyFeedback.toast(error.message || updT('updates_js_download_failed', 'Download failed'), 'error')
        } finally {
            if (downloadBtn) {
                downloadBtn.disabled = false;
                downloadBtn.innerHTML =
                    '<svg width="16" height="16" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">' +
                    '<path d="M21 15v4a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2v-4"></path>' +
                    '<polyline points="7,10 12,15 17,10"></polyline>' +
                    '<line x1="12" y1="15" x2="12" y2="3"></line>' +
                    '</svg> ' + updT('updates_js_download_update_btn', 'Download Update');
            }
        }
    }

    async function installUpdate() {
        if (!downloadedPackage || !updateData) {
            BirklyFeedback.toast(updT('updates_js_download_first', 'Download an update first.'), 'error')
            return;
        }

        if (!(await BirklyFeedback.confirm(updT('updates_js_confirm_install', 'Install Birkly {version}? A backup will be created first.', { version: updateData.latest_version })))) {
            return;
        }

        const installBtn = el('install-update-btn');
        if (installBtn) {
            installBtn.disabled = true;
            installBtn.textContent = updT('updates_js_installing', 'Installing...');
        }

        try {
            const result = await updatesApi('install_update', {
                version: downloadedPackage.version || updateData.latest_version,
                temp_file: downloadedPackage.temp_file,
            });

            if (result.status === 'ok') {
                const installMsg = result.message
                    || (result.data && result.data.restart_recommended
                        ? updT('updates_js_install_restart_server', 'Update installed. Close the Birkly server window completely, start it again, then reload this page.')
                        : updT('updates_js_install_success_reload', 'Update installed successfully. The page will reload.'));
                BirklyFeedback.toast(installMsg, 'success');
                if (result.data && result.data.undo_skip_reason) {
                    BirklyFeedback.toast(
                        updT(
                            'updates_js_undo_not_available',
                            'Undo is not available for this update: {reason}',
                            { reason: result.data.undo_skip_reason }
                        ),
                        'warning'
                    );
                } else if (result.data && result.data.undo_skip_notice) {
                    BirklyFeedback.toast(result.data.undo_skip_notice, 'warning');
                }
                window.location.reload();
            } else {
                BirklyFeedback.toast(result.message || updT('updates_js_install_failed', 'Installation failed'), 'error')
            }
        } catch (error) {
            BirklyFeedback.toast(error.message || updT('updates_js_install_failed', 'Installation failed'), 'error')
        } finally {
            if (installBtn) {
                installBtn.disabled = false;
                installBtn.textContent = updT('updates_js_install_update', 'Install Update');
            }
        }
    }

    async function clearCmsUpdateNavAttention() {
        try {
            await fetch(url('/api/plugin_activity.php?action=clear_cms_updates'), { credentials: 'same-origin' });
            if (typeof window.loadNavAttention === 'function') {
                window.loadNavAttention();
            }
        } catch (e) {
            /* non-critical */
        }
    }

    function initUpdatesManager() {
        if (!el('update-status')) return;

        ensureInstallButton();
        loadCurrentVersion();
        checkForUpdates();

        el('check-updates-btn')?.addEventListener('click', checkForUpdates);
        el('download-update-btn')?.addEventListener('click', downloadUpdate);
        el('undo-last-update-btn')?.addEventListener('click', undoLastUpdate);
        el('redo-last-undo-btn')?.addEventListener('click', redoLastUndo);
    }

    window.initUpdatesManager = initUpdatesManager;
    window.initUpdates = initUpdatesManager;

    // The standalone Updates page starts itself; Settings > System calls initUpdates() when its tab opens.
    if (document.querySelector('[data-updates-page]')) {
        if (document.readyState === 'loading') {
            document.addEventListener('DOMContentLoaded', initUpdatesManager);
        } else {
            initUpdatesManager();
        }
    }
})();
