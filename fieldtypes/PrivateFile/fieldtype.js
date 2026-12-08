(function () {
  'use strict';

  function csrf() {
    return document.querySelector('meta[name="csrf-token"]')?.getAttribute('content') || '';
  }

  function apiBase() {
    return (typeof Birkly !== 'undefined' && typeof Birkly.url === 'function')
      ? Birkly.url('/api/admin_private_files.php')
      : '/api/admin_private_files.php';
  }

  function setValue(field, id, label) {
    const hidden = document.getElementById('field_' + field + '_value');
    const wrap = document.getElementById('field_' + field);
    if (hidden) hidden.value = id || '';
    const meta = wrap && wrap.querySelector('.private-file-meta');
    if (meta) meta.textContent = label || (id ? id : 'Private file');
    const clearBtn = wrap && wrap.querySelector('.private-file-clear');
    if (clearBtn) clearBtn.hidden = !id;
    if (wrap) wrap.dataset.state = id ? 'filled' : 'empty';
  }

  async function pickFile(field) {
    const res = await fetch(apiBase() + '?action=list', { credentials: 'same-origin' });
    const data = await res.json();
    const files = (data.data && data.data.files) || [];
    if (!files.length) {
      window.alert('No private files yet. Upload one first from Media → Private files.');
      return;
    }
    const names = files.map(function (f, i) {
      return (i + 1) + '. ' + (f.original_name || f.id);
    }).join('\n');
    const pick = window.prompt('Enter the number of the private file:\n\n' + names);
    if (!pick) return;
    const idx = parseInt(pick, 10) - 1;
    if (!files[idx]) return;
    setValue(field, files[idx].id, files[idx].original_name || files[idx].id);
  }

  async function uploadFile(field, file) {
    const fd = new FormData();
    fd.append('file', file);
    fd.append('_csrf', csrf());
    const res = await fetch(apiBase() + '?action=upload', { method: 'POST', body: fd, credentials: 'same-origin' });
    const data = await res.json();
    if (data.status !== 'ok' || !data.data) {
      window.alert(data.message || 'Upload failed.');
      return;
    }
    const row = data.data.file || data.data;
    setValue(field, row.id, row.original_name || row.id);
  }

  document.addEventListener('click', function (ev) {
    const pick = ev.target.closest('.private-file-pick');
    if (pick) {
      pickFile(pick.getAttribute('data-field'));
      return;
    }
    const up = ev.target.closest('.private-file-upload');
    if (up) {
      const field = up.getAttribute('data-field');
      const input = document.getElementById('private_file_input_' + field);
      if (input) input.click();
      return;
    }
    const clr = ev.target.closest('.private-file-clear');
    if (clr) {
      setValue(clr.getAttribute('data-field'), '', 'Private file');
    }
  });

  document.addEventListener('change', function (ev) {
  if (ev.target && ev.target.id && ev.target.id.indexOf('private_file_input_') === 0) {
      const field = ev.target.id.replace('private_file_input_', '');
      const file = ev.target.files && ev.target.files[0];
      if (file) uploadFile(field, file);
      ev.target.value = '';
    }
  });
})();