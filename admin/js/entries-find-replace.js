(function () {
    'use strict';

    var modal = document.getElementById('entries-find-replace-modal');
    var openBtn = document.getElementById('entries-find-replace-btn');
    if (!modal || !openBtn) {
        return;
    }

    var collectionSlug = (window.entriesPageConfig && window.entriesPageConfig.collection) || '';
    var findInput = document.getElementById('entries-find-replace-find');
    var replaceInput = document.getElementById('entries-find-replace-replace');
    var preview = document.getElementById('entries-find-replace-preview');
    var applyBtn = document.getElementById('entries-find-replace-apply');
    var dryRunBtn = document.getElementById('entries-find-replace-dry-run');
    var lastDryMatches = 0;

    function csrf() {
        return document.querySelector('meta[name="csrf-token"]')?.getAttribute('content') || '';
    }

    function apiUrl(path) {
        return (window.Birkly && typeof window.Birkly.url === 'function') ? window.Birkly.url(path) : path;
    }

    function openModal() {
        modal.hidden = false;
        modal.classList.add('is-open');
        modal.setAttribute('aria-hidden', 'false');
        applyBtn.disabled = true;
        lastDryMatches = 0;
        if (preview) {
            preview.hidden = true;
            preview.textContent = '';
        }
        if (findInput) {
            findInput.focus();
        }
    }

    function closeModal() {
        modal.hidden = true;
        modal.classList.remove('is-open');
        modal.setAttribute('aria-hidden', 'true');
    }

    function selectedEntryIds() {
        if (typeof window.getSelectedEntryIds === 'function') {
            return window.getSelectedEntryIds();
        }
        return [];
    }

    function post(dryRun) {
        var find = findInput ? findInput.value : '';
        var replace = replaceInput ? replaceInput.value : '';
        return fetch(apiUrl('/api/admin_entries.php?action=find_replace'), {
            method: 'POST',
            headers: { 'Content-Type': 'application/json' },
            body: JSON.stringify({
                collection: collectionSlug,
                find: find,
                replace: replace,
                dry_run: dryRun,
                entry_ids: selectedEntryIds(),
                _csrf: dryRun ? '' : csrf()
            })
        }).then(function (response) {
            return response.json();
        });
    }

  openBtn.addEventListener('click', function () {
        openModal();
    });
    document.getElementById('entries-find-replace-close')?.addEventListener('click', closeModal);
    document.getElementById('entries-find-replace-cancel')?.addEventListener('click', closeModal);

    if (dryRunBtn) {
        dryRunBtn.addEventListener('click', function () {
            post(true).then(function (result) {
                if (!preview) {
                    return;
                }
                preview.hidden = false;
                if (result.status === 'ok') {
                    lastDryMatches = Number(result.matches || 0);
                    preview.textContent = result.message || (lastDryMatches + ' matches');
                    applyBtn.disabled = lastDryMatches < 1;
                } else {
                    lastDryMatches = 0;
                    applyBtn.disabled = true;
                    preview.textContent = result.message || 'Preview failed';
                }
            }).catch(function () {
                if (preview) {
                    preview.hidden = false;
                    preview.textContent = 'Preview failed';
                }
                applyBtn.disabled = true;
            });
        });
    }

    if (applyBtn) {
        applyBtn.addEventListener('click', function () {
            if (lastDryMatches < 1) {
                return;
            }
            post(false).then(function (result) {
                if (result.status === 'ok') {
                    if (window.BirklyFeedback && typeof window.BirklyFeedback.toast === 'function') {
                        window.BirklyFeedback.toast(result.message || 'Updated', 'success');
                    }
                    closeModal();
                    if (typeof window.reloadEntriesList === 'function') {
                        window.reloadEntriesList();
                    } else {
                        window.location.reload();
                    }
                } else if (window.BirklyFeedback && typeof window.BirklyFeedback.toast === 'function') {
                    window.BirklyFeedback.toast(result.message || 'Replace failed', 'error');
                }
            });
        });
    }
})();