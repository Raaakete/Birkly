(function () {
  'use strict';

  function apiUrl(action, query) {
    const base = (typeof Birkly !== 'undefined' && typeof Birkly.url === 'function')
      ? Birkly.url('/api/admin_private_files.php')
      : '/api/admin_private_files.php';
    const qs = new URLSearchParams(Object.assign({ action: action }, query || {}));
    return base + (base.includes('?') ? '&' : '?') + qs.toString();
  }

  function t(key, fallback) {
    if (typeof Birkly !== 'undefined' && Birkly.i18n && typeof Birkly.i18n.t === 'function') {
      return Birkly.i18n.t('admin.' + key, fallback);
    }
    return fallback || key;
  }

  function csrf() {
    return document.querySelector('meta[name="csrf-token"]')?.getAttribute('content') || '';
  }

  function canReadPrivate() {
    const perms = (window.Birkly && Birkly.currentUser && Birkly.currentUser.permissions) || [];
    return perms.includes('*') || perms.includes('read_private_files') || perms.includes('manage_private_files');
  }

  function canManagePrivate() {
    const perms = (window.Birkly && Birkly.currentUser && Birkly.currentUser.permissions) || [];
    return perms.includes('*') || perms.includes('manage_private_files');
  }

  function escapeHtml(v) {
    const d = document.createElement('div');
    d.textContent = v == null ? '' : String(v);
    return d.innerHTML;
  }

  function formatSize(bytes) {
    const n = Number(bytes) || 0;
    if (n < 1024) return n + ' B';
    if (n < 1024 * 1024) return (n / 1024).toFixed(1) + ' KB';
    return (n / (1024 * 1024)).toFixed(1) + ' MB';
  }

  const state = { files: [], shareFileId: null, httpExposure: null };

  function applyExposureUi() {
    const note = document.getElementById('private-files-health');
    if (!note) return;
    const exposure = state.httpExposure;
    if (!exposure || !exposure.detail) {
      note.hidden = true;
      return;
    }
    note.textContent = exposure.detail;
    note.hidden = false;
    const st = exposure.status || '';
    note.classList.toggle('is-warning', st !== 'ok');
    note.classList.toggle('is-danger', st === 'exposed');
    const uploadBtn = document.getElementById('private-files-upload-btn');
    if (uploadBtn) {
      uploadBtn.disabled = st === 'exposed' || !canManagePrivate();
    }
  }

  function operationsBlocked() {
    return state.httpExposure && state.httpExposure.status === 'exposed';
  }

  function setTab(tab) {
    const isPrivate = tab === 'private';
    document.getElementById('media-public-library')?.toggleAttribute('hidden', isPrivate);
    document.getElementById('private-files-library')?.toggleAttribute('hidden', !isPrivate);
    document.querySelectorAll('[data-media-library-tab]').forEach(function (btn) {
      const active = btn.getAttribute('data-media-library-tab') === tab;
      btn.classList.toggle('is-active', active);
      btn.setAttribute('aria-selected', active ? 'true' : 'false');
    });
    if (isPrivate) {
      loadFiles();
    }
  }

  async function loadFiles() {
    const q = document.getElementById('private-files-search')?.value || '';
    const res = await fetch(apiUrl('list', { search: q }), { credentials: 'same-origin' });
    const data = await res.json();
    state.files = (data.data && data.data.files) || [];
    if (data.data && data.data.http_exposure) {
      state.httpExposure = data.data.http_exposure;
      applyExposureUi();
    }
    renderList();
  }

  function renderList() {
    const el = document.getElementById('private-files-list');
    if (!el) return;
    const manage = canManagePrivate();
    if (!state.files.length) {
      el.innerHTML = '<p class="empty-state-text">' + escapeHtml(t('private_files_empty', 'No private files yet.')) + '</p>';
      return;
    }
    el.innerHTML = '<table class="table"><thead><tr><th>' + escapeHtml(t('private_files_name', 'Name')) +
      '</th><th>' + escapeHtml(t('private_files_size', 'Size')) + '</th><th></th></tr></thead><tbody>' +
      state.files.map(function (file) {
        let actions = '<button type="button" class="button is-small" data-private-action="download" data-id="' + escapeHtml(file.id) + '">' +
          escapeHtml(t('private_files_download', 'Download')) + '</button>';
        if (manage) {
          actions += ' <button type="button" class="button is-small" data-private-action="share" data-id="' + escapeHtml(file.id) + '">' +
            escapeHtml(t('private_files_share', 'Share')) + '</button> ' +
            '<button type="button" class="button is-small is-danger" data-private-action="delete" data-id="' + escapeHtml(file.id) + '">' +
            escapeHtml(t('delete', 'Delete')) + '</button>';
        }
        return '<tr><td>' + escapeHtml(file.original_name) + '</td><td>' + escapeHtml(formatSize(file.size)) +
          '</td><td class="table-actions">' + actions + '</td></tr>';
      }).join('') + '</tbody></table>';
  }

  async function uploadFile(file) {
    if (operationsBlocked()) {
      window.alert(state.httpExposure.detail || t('private_files_http_exposed', 'Private files are exposed over HTTP.'));
      return;
    }
    const fd = new FormData();
    fd.append('file', file);
    fd.append('_csrf', csrf());
    const res = await fetch(apiUrl('upload'), { method: 'POST', body: fd, credentials: 'same-origin' });
    const data = await res.json();
    if (data.status !== 'ok') {
      window.alert(data.message || t('private_files_upload_failed', 'Upload failed.'));
      return;
    }
    await loadFiles();
  }

  async function deleteFile(id) {
    if (!window.confirm(t('private_files_delete_confirm', 'Delete this private file?'))) return;
    const fd = new FormData();
    fd.append('id', id);
    fd.append('_csrf', csrf());
    const res = await fetch(apiUrl('delete'), { method: 'POST', body: fd, credentials: 'same-origin' });
    const data = await res.json();
    if (data.status !== 'ok') {
      window.alert(data.message || t('private_files_delete_failed', 'Delete failed.'));
      return;
    }
    await loadFiles();
  }

  function downloadUrl(id) {
    return apiUrl('download', { id: id });
  }

  function openShareModal(fileId) {
    if (operationsBlocked()) {
      window.alert(state.httpExposure.detail || t('private_files_http_exposed', 'Private files are exposed over HTTP.'));
      return;
    }
    state.shareFileId = fileId;
    document.getElementById('private-share-file-id').value = fileId;
    document.getElementById('private-share-created').hidden = true;
    document.getElementById('private-share-url').value = '';
    document.getElementById('private-files-share-modal')?.classList.add('active');
    loadShares(fileId);
  }

  async function loadShares(fileId) {
    const res = await fetch(apiUrl('list_shares', { file_id: fileId }), { credentials: 'same-origin' });
    const data = await res.json();
    const shares = (data.data && data.data.shares) || [];
    const box = document.getElementById('private-share-existing');
    if (!box) return;
    if (!shares.length) {
      box.innerHTML = '<p class="u-text-sm u-fg-secondary">' + escapeHtml(t('private_files_no_shares', 'No share links yet.')) + '</p>';
      return;
    }
    box.innerHTML = '<h4>' + escapeHtml(t('private_files_existing_shares', 'Existing links')) + '</h4><ul>' +
      shares.map(function (s) {
        return '<li>' + escapeHtml(s.status) + ' — ' + escapeHtml(String(s.download_count)) +
          ' ' + escapeHtml(t('private_files_downloads', 'downloads')) +
          (s.status === 'active' ? ' <button type="button" class="button is-quiet is-small" data-private-action="revoke" data-share-id="' +
            escapeHtml(s.share_id) + '">' + escapeHtml(t('private_files_revoke', 'Revoke')) + '</button>' : '') +
          '</li>';
      }).join('') + '</ul>';
  }

  async function createShare() {
    if (operationsBlocked()) {
      window.alert(state.httpExposure.detail || t('private_files_http_exposed', 'Private files are exposed over HTTP.'));
      return;
    }
    const fileId = state.shareFileId;
    const fd = new FormData();
    fd.append('file_id', fileId);
    fd.append('expiry_preset', document.getElementById('private-share-expiry')?.value || '7');
    fd.append('expiry_date', document.getElementById('private-share-custom-date')?.value || '');
    fd.append('max_downloads', document.getElementById('private-share-limit')?.value || '0');
    fd.append('note', document.getElementById('private-share-note')?.value || '');
    fd.append('_csrf', csrf());
    const res = await fetch(apiUrl('create_share'), { method: 'POST', body: fd, credentials: 'same-origin' });
    const data = await res.json();
    if (data.status !== 'ok' || !data.data) {
      window.alert(data.message || t('private_files_share_failed', 'Could not create share link.'));
      return;
    }
    const url = data.data.url || data.data.token;
    document.getElementById('private-share-created').hidden = false;
    document.getElementById('private-share-url').value = url || '';
    await loadShares(fileId);
  }

  async function revokeShare(shareId) {
    const fd = new FormData();
    fd.append('share_id', shareId);
    fd.append('_csrf', csrf());
    await fetch(apiUrl('revoke_share'), { method: 'POST', body: fd, credentials: 'same-origin' });
    if (state.shareFileId) {
      await loadShares(state.shareFileId);
    }
  }

  async function runHealthCheck() {
    const res = await fetch(apiUrl('http_exposure_check'), { credentials: 'same-origin' });
    const data = await res.json();
    if (data.data) {
      state.httpExposure = data.data;
      applyExposureUi();
    }
  }

  document.addEventListener('DOMContentLoaded', function () {
    if (!canReadPrivate()) {
      return;
    }
    const privateTab = document.getElementById('media-tab-private');
    if (privateTab) {
      privateTab.hidden = false;
    }
    const uploadBtn = document.getElementById('private-files-upload-btn');
    if (uploadBtn) {
      uploadBtn.hidden = !canManagePrivate();
    }

    document.querySelectorAll('[data-media-library-tab]').forEach(function (btn) {
      btn.addEventListener('click', function () {
        setTab(btn.getAttribute('data-media-library-tab'));
      });
    });

    document.getElementById('private-files-upload-btn')?.addEventListener('click', function () {
      document.getElementById('private-files-file-input')?.click();
    });
    document.getElementById('private-files-file-input')?.addEventListener('change', function (ev) {
      const file = ev.target.files && ev.target.files[0];
      if (file) uploadFile(file);
      ev.target.value = '';
    });
    document.getElementById('private-files-search')?.addEventListener('input', function () {
      loadFiles();
    });
    document.getElementById('private-files-health-btn')?.addEventListener('click', runHealthCheck);
    document.getElementById('private-share-create-btn')?.addEventListener('click', createShare);
    document.getElementById('private-share-expiry')?.addEventListener('change', function (ev) {
      const wrap = document.getElementById('private-share-custom-date-wrap');
      if (wrap) wrap.hidden = ev.target.value !== 'custom';
    });

    document.getElementById('private-files-list')?.addEventListener('click', function (ev) {
      const btn = ev.target.closest('[data-private-action]');
      if (!btn) return;
      const action = btn.getAttribute('data-private-action');
      const id = btn.getAttribute('data-id');
      if (action === 'delete') deleteFile(id);
      if (action === 'download') window.open(downloadUrl(id), '_blank');
      if (action === 'share') openShareModal(id);
      if (action === 'revoke') revokeShare(btn.getAttribute('data-share-id'));
    });

    document.querySelectorAll('[data-private-action="close-share"]').forEach(function (btn) {
      btn.addEventListener('click', function () {
        document.getElementById('private-files-share-modal')?.classList.remove('active');
      });
    });
  });
})();