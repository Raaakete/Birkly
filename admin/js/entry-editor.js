/**
 * Entry Editor JavaScript
 * Handles form submission, editor sync, and fieldtype initialization
 */
(function() {
    'use strict';

    // Configuration (can be overridden via data attributes or global config)
    let config = window.entryEditorConfig || {};
    
    // Read from JSON config block when available
    const configEl = document.getElementById('entry-editor-config');
    if (configEl && configEl.textContent) {
        try {
            config = Object.assign({}, config, JSON.parse(configEl.textContent));
        } catch (err) {
            console.error('Failed to parse entry-editor-config:', err);
        }
    } else if (configEl) {
        const slug = configEl.getAttribute('data-collection-slug');
        if (slug) {
            config.collectionSlug = slug;
        }
    }

    let isSubmittingEntry = false;
    let knownEntryId = '';

    function eeT(key, fallback, params) {
        if ((window.Birkly && Birkly.i18n && typeof Birkly.i18n.t === 'function')) {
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

    function isSafeAdminRedirectUrl(url) {
        if (!url || typeof url !== 'string') {
            return false;
        }
        const trimmed = url.trim();
        if (!trimmed) {
            return false;
        }
        if (trimmed.indexOf('javascript:') === 0 || trimmed.indexOf('data:') === 0) {
            return false;
        }
        if (trimmed.charAt(0) === '/' && trimmed.charAt(1) !== '/') {
            return true;
        }
        try {
            const parsed = new URL(trimmed, window.location.origin);
            return parsed.origin === window.location.origin;
        } catch (e) {
            return false;
        }
    }

    function readEntryIdFromUrl() {
        try {
            const params = new URLSearchParams(window.location.search);
            return (params.get('entry') || '').trim();
        } catch (_e) {
            return '';
        }
    }

    function syncKnownEntryId(entryId) {
        const normalized = (entryId || '').trim();
        if (!normalized) {
            return;
        }
        knownEntryId = normalized;
        config.entryId = normalized;
    }

    function initKnownEntryId(form) {
        const fromForm = getCurrentEntryId(form);
        const fromConfig = (config.entryId || '').trim();
        const fromUrl = readEntryIdFromUrl();
        syncKnownEntryId(fromForm || fromConfig || fromUrl);
        if (knownEntryId && form) {
            ensureEntryIdInput(form, knownEntryId);
        }
    }

    function resolveEntryId(form, formData) {
        return getCurrentEntryId(form)
            || knownEntryId
            || (formData && formData.get ? String(formData.get('entry_id') || '').trim() : '')
            || readEntryIdFromUrl();
    }

    function tryAcquireSaveLock() {
        if (isSubmittingEntry) {
            return false;
        }
        isSubmittingEntry = true;
        return true;
    }

    function releaseSaveLock() {
        isSubmittingEntry = false;
        setActionBarBusy(false);
    }

    function getActionBar() {
        return document.querySelector('.main-actions-bar--sticky');
    }

    function getActionStatusEl() {
        return document.getElementById('entry-editor-action-status');
    }

    function getCloseButton() {
        return document.getElementById('entry-close-btn');
    }

    function setActionBarBusy(isBusy, message) {
        const bar = getActionBar();
        const saveBtn = getSaveSubmitButton();
        const publishBtn = getPublishButton();
        const closeBtn = getCloseButton();
        const statusEl = getActionStatusEl();

        if (bar) {
            bar.classList.toggle('main-actions-bar--busy', !!isBusy);
            bar.classList.toggle('main-actions-bar--saving', !!isBusy);
        }
        if (saveBtn) {
            saveBtn.disabled = !!isBusy;
        }
        if (publishBtn) {
            publishBtn.disabled = !!isBusy;
            publishBtn.classList.toggle('loading', !!isBusy);
        }
        if (closeBtn) {
            closeBtn.classList.toggle('is-disabled', !!isBusy);
            closeBtn.setAttribute('aria-disabled', isBusy ? 'true' : 'false');
        }

        if (!statusEl) {
            return;
        }

        const spinner = statusEl.querySelector('.entry-editor-action-status__spinner');
        const textEl = statusEl.querySelector('.entry-editor-action-status__text');
        if (isBusy) {
            statusEl.hidden = false;
            statusEl.className = 'entry-editor-action-status is-busy';
            if (spinner) spinner.hidden = false;
            if (textEl) textEl.textContent = message || saveLabel('processingSave', 'Saving…');
            return;
        }

        if (spinner) spinner.hidden = true;
    }

    function setEntryActionStatus(mode, message) {
        const statusEl = getActionStatusEl();
        if (!statusEl) {
            return;
        }

        const spinner = statusEl.querySelector('.entry-editor-action-status__spinner');
        const textEl = statusEl.querySelector('.entry-editor-action-status__text');
        if (!textEl) {
            return;
        }

        if (spinner) {
            spinner.hidden = true;
        }

        if (!mode || mode === 'idle') {
            statusEl.hidden = true;
            statusEl.className = 'entry-editor-action-status';
            textEl.textContent = '';
            return;
        }

        statusEl.hidden = false;
        statusEl.className = 'entry-editor-action-status is-' + mode;
        textEl.textContent = message || '';
    }

    function showPublishedReadyToClose() {
        setEntryActionStatus(
            'published',
            saveLabel('publishedToast', 'Published — safe to close')
        );
        const bar = getActionBar();
        if (bar) {
            bar.classList.add('main-actions-bar--published');
        }
    }

    function showSavedDraftStatus() {
        setEntryActionStatus(
            'saved',
            saveLabel('savedToast', 'Saved')
        );
        const bar = getActionBar();
        if (bar) {
            bar.classList.add('main-actions-bar--saved');
            setTimeout(function () {
                bar.classList.remove('main-actions-bar--saved');
                setEntryActionStatus('idle');
            }, 3000);
        }
    }

    function saveLabel(key, fallback) {
        return (config.saveLabels && config.saveLabels[key]) || fallback;
    }

    function readEntryTitleFromForm(form) {
        if (!form) {
            return '';
        }
        const titleInput = form.querySelector('[name="title"]');
        if (titleInput && String(titleInput.value || '').trim() !== '') {
            return String(titleInput.value).trim();
        }
        const localized = form.querySelector('[name^="en["][name$="[title]"], [name="en[title]"]');
        if (localized && String(localized.value || '').trim() !== '') {
            return String(localized.value).trim();
        }
        return '';
    }

    function updateSavedEntryBreadcrumb(form, options) {
        const opts = options || {};
        const fromResponse = opts.title ? String(opts.title).trim() : '';
        const title = fromResponse || readEntryTitleFromForm(form);
        const label = title || saveLabel('untitled', 'Untitled');
        document.querySelectorAll('.breadcrumbs .current, #admin-topbar-breadcrumbs .current').forEach((el) => {
            el.textContent = label;
        });
        if (window.Birkly && Birkly.BreadcrumbTruncate && typeof Birkly.BreadcrumbTruncate.refresh === 'function') {
            Birkly.BreadcrumbTruncate.refresh();
        }
    }

    function getPublishButton() {
        return document.getElementById('entry-publish-btn');
    }

    function getSaveSubmitButton() {
        return document.getElementById('entry-save-submit');
    }

    function getCurrentEntryId(form) {
        const input = form && form.querySelector('input[name="entry_id"]');
        const fromInput = input && input.value ? String(input.value).trim() : '';
        return fromInput || knownEntryId || readEntryIdFromUrl();
    }

    function setSidebarStatus(status, options) {
        const opts = options || {};
        const statusSelect = document.getElementById('status');
        if (!statusSelect || !status) {
            return;
        }
        statusSelect.value = status;
        if (!opts.silent) {
            statusSelect.dispatchEvent(new Event('change', { bubbles: true }));
        } else {
            // Keeps the rail badge and main action in step without marking the form dirty.
            statusSelect.dispatchEvent(new CustomEvent('birkly:status-synced'));
        }
    }

    function hideUnsavedBadge() {
        const badge = document.getElementById('editor-unsaved-badge');
        if (badge) {
            badge.classList.remove('is-visible');
        }
    }

    function collectMultilangFieldModesFromForm(form) {
        const modes = {};
        if (!form) {
            return modes;
        }
        form.querySelectorAll('.entry-multilang-shared-toggle').forEach(function (toggle) {
            const name = toggle.getAttribute('name') || '';
            const match = name.match(/^multilang_field_modes\[([^\]]+)\](?:\[([^\]]+)\])?$/);
            if (!match) {
                return;
            }
            const mode = toggle.checked ? 'shared' : 'localize';
            if (match[2]) {
                if (!modes[match[1]] || typeof modes[match[1]] !== 'object') {
                    modes[match[1]] = {};
                }
                modes[match[1]][match[2]] = mode;
            } else {
                modes[match[1]] = mode;
            }
        });
        return modes;
    }

    function appendMultilangFieldModesToFormData(formData, modes) {
        Object.keys(modes).forEach(function (fieldName) {
            const value = modes[fieldName];
            if (value && typeof value === 'object') {
                Object.keys(value).forEach(function (blockName) {
                    formData.append(
                        'multilang_field_modes[' + fieldName + '][' + blockName + ']',
                        value[blockName]
                    );
                });
            } else {
                formData.append('multilang_field_modes[' + fieldName + ']', value);
            }
        });
    }

    function stripFlatMultilangModeKeys(data) {
        Object.keys(data).forEach(function (key) {
            if (key.indexOf('multilang_field_modes[') === 0) {
                delete data[key];
            }
        });
    }

    function showEntrySavedToast(message, type) {
        if (typeof BirklyFeedback !== 'undefined' && BirklyFeedback.toast) {
            BirklyFeedback.toast(message, type || 'success');
        }
    }

    function getEntryStatusFromSidebar() {
        const statusSelect = document.getElementById('status');
        const value = statusSelect ? String(statusSelect.value || '').trim() : '';
        if (value === 'draft') {
            return 'unpublished';
        }
        return value || 'unpublished';
    }

    /**
     * Auto-generate slug from title (when auto checkbox is checked).
     */
    function normalizeSlug(value) {
        return (value || '')
            .toLowerCase()
            .replace(/[^a-z0-9\s-]/g, '')
            .replace(/\s+/g, '-')
            .replace(/-+/g, '-')
            .replace(/^-+|-+$/g, '');
    }

    // Scoped to the entry form: the page also holds other title inputs (feedback dialog).
    // Multilanguage slugs follow the first language's title.
    function findTitleField() {
        const form = document.getElementById('entry-form') || document;
        return form.querySelector('#field-title, #field_title')
            || form.querySelector('input[name="title"]')
            || form.querySelector('.language-tab-content:first-child input[name$="[title]"]')
            || form.querySelector('input[name$="[title]"]');
    }

    function getEntryIdFallback() {
        const entryIdInput = document.querySelector('input[name="entry_id"]');
        return entryIdInput ? entryIdInput.value : '';
    }

    function toIsoDateTimeValue(value) {
        if (!value) {
            return '';
        }

        const date = new Date(value);
        return Number.isNaN(date.getTime()) ? value : date.toISOString();
    }

    function normalizeScheduleFieldValue(fieldName, value) {
        if ((fieldName === 'published_at' || fieldName === 'expires_at') && value) {
            return toIsoDateTimeValue(value);
        }

        return value;
    }

    function normalizeScheduleFieldsInFormData(formData) {
        ['published_at', 'expires_at'].forEach((fieldName) => {
            const value = formData.get(fieldName);
            if (typeof value === 'string' && value) {
                formData.set(fieldName, normalizeScheduleFieldValue(fieldName, value));
            }
        });
    }

    function ensureEntryIdInput(form, entryId) {
        if (!form || !entryId) {
            return null;
        }

        let input = form.querySelector('input[name="entry_id"]');
        if (!input) {
            input = document.createElement('input');
            input.type = 'hidden';
            input.name = 'entry_id';
            form.insertBefore(input, form.firstChild);
        }

        input.value = entryId;
        return input;
    }

    function updateEntryEditorUrl(entryId) {
        if (!entryId || !window.history || typeof window.history.replaceState !== 'function') {
            return;
        }

        const url = new URL(window.location.href);
        url.searchParams.set('entry', entryId);
        window.history.replaceState(window.history.state, '', url.toString());
    }

    function titleHasAsciiSlugChars(value) {
        return (value || '').replace(/[^a-z0-9\s-]/gi, '').trim() !== '';
    }

    function updateSlugUnicodeHint() {
        const hint = document.getElementById('slug-unicode-hint');
        const slugField = document.getElementById('slug');
        const autoSlugCheckbox = document.getElementById('auto_slug_checkbox');
        const titleField = findTitleField();
        if (!hint || !slugField) return;

        const title = titleField ? (titleField.value || '').trim() : '';
        const slug = (slugField.value || '').trim();
        const entryId = getEntryIdFallback();
        const autoOn = autoSlugCheckbox ? autoSlugCheckbox.checked : true;
        const lacksAscii = title !== '' && !titleHasAsciiSlugChars(title);
        const slugIsId = entryId && slug === entryId;
        const slugEmpty = slug === '';

        hint.hidden = !(lacksAscii && autoOn && (slugEmpty || slugIsId));
    }

    function initSlugGeneration() {
        const titleField = findTitleField();
        const slugField = document.getElementById('slug');
        const autoSlugHidden = document.getElementById('auto_slug');
        const autoSlugCheckbox = document.getElementById('auto_slug_checkbox');

        if (!slugField) return;

        function syncAutoSlugHidden() {
            if (autoSlugHidden && autoSlugCheckbox) {
                autoSlugHidden.value = autoSlugCheckbox.checked ? '1' : '0';
            }
        }

        function regenerateSlug() {
            if (autoSlugCheckbox && !autoSlugCheckbox.checked) {
                updateSlugUnicodeHint();
                return;
            }
            const title = titleField ? (titleField.value || '').trim() : '';
            const fallbackId = getEntryIdFallback();
            slugField.value = title ? normalizeSlug(title) : normalizeSlug(fallbackId);
            updateSlugUnicodeHint();
            // Not an input event: that would switch auto-slug off (listener below).
            slugField.dispatchEvent(new CustomEvent('birkly:slug-generated', { bubbles: true }));
        }

        if (autoSlugCheckbox) {
            autoSlugCheckbox.addEventListener('change', function() {
                syncAutoSlugHidden();
                if (this.checked) regenerateSlug();
            });
            syncAutoSlugHidden();
        }

        if (titleField) {
            titleField.addEventListener('input', regenerateSlug);
        }

        slugField.addEventListener('input', function() {
            if (autoSlugCheckbox) {
                autoSlugCheckbox.checked = false;
                syncAutoSlugHidden();
            }
            updateSlugUnicodeHint();
        });

        updateSlugUnicodeHint();
    }

    /**
     * Initialize scheduled publishing UI
     */
    function initScheduledPublishing() {
        const statusSelect = document.getElementById('status');
        const publishScheduleGroup = document.getElementById('publish-schedule-group');
        const expireScheduleGroup = document.getElementById('expire-schedule-group');
        const publishAtInput = document.getElementById('published_at');
        const expiresAtInput = document.getElementById('expires_at');
        
        if (!statusSelect) return;
        
        function toggleScheduleFields() {
            const status = statusSelect.value;
            const reviewerGroup = document.getElementById('reviewer-group');
            
            // Show publish date field when status is "scheduled"
            if (publishScheduleGroup) {
                publishScheduleGroup.hidden = status !== 'scheduled';
            }
            
            // Show unpublish date field when status is "published"
            if (expireScheduleGroup) {
                expireScheduleGroup.hidden = status !== 'published';
            }
            
            // Show reviewer field when status is "pending_review"
            if (reviewerGroup) {
                const reviewerSelect = document.getElementById('reviewer');
                const reviewerHidden = document.getElementById('reviewer_hidden');
                
                if (status === 'pending_review') {
                    reviewerGroup.hidden = false;
                    // When showing, sync the hidden input value to the select if select is empty
                    if (reviewerSelect && reviewerHidden) {
                        // If select is empty but hidden has value, try to set select from hidden
                        if (!reviewerSelect.value && reviewerHidden.value) {
                            // Try to find the option that matches the hidden value (could be ID or email)
                            const hiddenValue = reviewerHidden.value.toLowerCase().trim();
                            let found = false;
                            for (let option of reviewerSelect.options) {
                                const optionValue = option.value.toLowerCase().trim();
                                const optionText = option.text.toLowerCase();
                                // Match by value (ID) or by email in text
                                if (optionValue === hiddenValue || optionText.includes('(' + hiddenValue + ')')) {
                                    reviewerSelect.value = option.value;
                                    found = true;
                                    break;
                                }
                            }
                            if (!found) {
                            }
                        } else if (reviewerSelect.value) {
                            // Select has value, sync to hidden
                            reviewerHidden.value = reviewerSelect.value;
                        }
                    }
                } else {
                    reviewerGroup.hidden = true;
                    // When hiding, sync the reviewer value to the hidden input to preserve it
                    if (reviewerSelect && reviewerHidden) {
                        // Always preserve the select value (user ID) in the hidden input
                        if (reviewerSelect.value) {
                            reviewerHidden.value = reviewerSelect.value;
                        } else if (reviewerHidden.value) {
                        }
                        // If select is empty but hidden has value, keep the hidden value
                    }
                }
            }
        }
        
        // Keep hidden reviewer input in sync with select field - DO THIS BEFORE toggleScheduleFields
        const reviewerSelect = document.getElementById('reviewer');
        const reviewerHidden = document.getElementById('reviewer_hidden');
        if (reviewerSelect && reviewerHidden) {
            // CRITICAL: Initialize hidden input with select value FIRST (before any toggling)
            // This preserves the reviewer value that was set by the PHP template
            if (reviewerSelect.value) {
                reviewerHidden.value = reviewerSelect.value;
            } else if (reviewerHidden.value) {
                // If select is empty but hidden has value, try to set select from hidden
                // This handles the case where the field was hidden when page loaded
                const hiddenValue = reviewerHidden.value.toLowerCase().trim();
                for (let option of reviewerSelect.options) {
                    const optionValue = option.value.toLowerCase().trim();
                    const optionText = option.text.toLowerCase();
                    // Match by value (ID) or by email in text
                    if (optionValue === hiddenValue || optionText.includes('(' + hiddenValue + ')')) {
                        reviewerSelect.value = option.value;
                        break;
                    }
                }
            }
            
            // Update hidden input when reviewer select changes
            reviewerSelect.addEventListener('change', function() {
                reviewerHidden.value = this.value || reviewerHidden.value;
            });
        }
        
        // Initial state - run AFTER initializing reviewer fields
        toggleScheduleFields();
        
        // Update on status change
        statusSelect.addEventListener('change', toggleScheduleFields);
        
        // Format datetime-local value from ISO string if needed
        function formatDateTimeForInput(isoString) {
            if (!isoString) return '';
            try {
                const dt = new Date(isoString);
                if (isNaN(dt.getTime())) return '';
                const year = dt.getFullYear();
                const month = String(dt.getMonth() + 1).padStart(2, '0');
                const day = String(dt.getDate()).padStart(2, '0');
                const hours = String(dt.getHours()).padStart(2, '0');
                const minutes = String(dt.getMinutes()).padStart(2, '0');
                return `${year}-${month}-${day}T${hours}:${minutes}`;
            } catch (e) {
                return '';
            }
        }
        
        // Try to get values from entry data (set via data attributes)
        const entryIdInput = document.querySelector('input[name="entry_id"]');
        if (entryIdInput && publishAtInput) {
            // Entry exists - get value from data attribute
            const publishedAtValue = publishAtInput.getAttribute('data-value') || '';
            if (publishedAtValue) {
                publishAtInput.value = formatDateTimeForInput(publishedAtValue);
            }
        }
        
        if (expiresAtInput) {
            const expiresAtValue = expiresAtInput.getAttribute('data-value') || '';
            if (expiresAtValue) {
                expiresAtInput.value = formatDateTimeForInput(expiresAtValue);
            }
        }
    }

    /**
     * Initialize content approval workflow
     */
    function initApprovalWorkflow() {
        const statusSelect = document.getElementById('status');
        const reviewerGroup = document.getElementById('reviewer-group');
        const reviewNotesGroup = document.getElementById('review-notes-group');
        const reviewActionGroup = document.getElementById('review-action-group');
        const approveBtn = document.getElementById('approve-entry');
        const rejectBtn = document.getElementById('reject-entry');
        const requestChangesBtn = document.getElementById('request-changes');
        
        if (!statusSelect) return;
        
        function toggleReviewFields() {
            const status = statusSelect.value;
            const isReviewStatus = ['pending_review', 'approved', 'rejected'].includes(status);
            
            if (reviewerGroup) {
                reviewerGroup.hidden = !isReviewStatus;
            }
            if (reviewNotesGroup) {
                reviewNotesGroup.style.display = isReviewStatus ? 'block' : 'none';
            }
            if (reviewActionGroup) {
                reviewActionGroup.hidden = status !== 'pending_review';
            }
        }
        
        // Initial state
        toggleReviewFields();
        
        // Update on status change
        statusSelect.addEventListener('change', toggleReviewFields);
        
        // Load reviewers
        loadReviewers();
        
        // Setup review action buttons
        if (approveBtn) {
            approveBtn.addEventListener('click', async function () {
                submitReviewAction('approved');
            });
        }
        
        if (rejectBtn) {
            rejectBtn.addEventListener('click', async function () {
                showReviewModal('rejected', 'Reject Entry', 'Enter rejection reason:');
            });
        }
        
        if (requestChangesBtn) {
            requestChangesBtn.addEventListener('click', async function () {
                showReviewModal('draft', 'Request Changes', 'Enter change request details:');
            });
        }
    }
    
    function loadReviewers() {
        const reviewerSelect = document.getElementById('reviewer');
        const reviewerHidden = document.getElementById('reviewer_hidden');
        if (!reviewerSelect) return;
        
        // CRITICAL: Save the current reviewer value before clearing the select
        const currentReviewer = reviewerSelect.value || (reviewerHidden ? reviewerHidden.value : '');
        
        // Fetch users with admin or editor role
        fetch('/api/users.php?action=list_users')
            .then(response => response.json())
            .then(data => {
                if (data.status === 'ok' && data.data && data.data.users) {
                    reviewerSelect.innerHTML = '<option value="">Select a reviewer...</option>';
                    data.data.users.forEach(user => {
                        if (user.role === 'admin' || user.role === 'editor') {
                            const option = document.createElement('option');
                            // Use user ID as value, not email
                            option.value = user.id || user.email;
                            const displayName = (user.name || user.email) + (user.email && user.name !== user.email ? ' (' + user.email + ')' : '');
                            option.textContent = displayName;
                            reviewerSelect.appendChild(option);
                        }
                    });
                    
                    // Restore the saved reviewer value
                    if (currentReviewer) {
                        const normalizedCurrent = currentReviewer.toLowerCase().trim();
                        // Try to find matching option by ID or email
                        for (let option of reviewerSelect.options) {
                            const optionValue = option.value.toLowerCase().trim();
                            const optionText = option.text.toLowerCase();
                            if (optionValue === normalizedCurrent || optionText.includes('(' + normalizedCurrent + ')')) {
                                reviewerSelect.value = option.value;
                                // Also update hidden input
                                if (reviewerHidden) {
                                    reviewerHidden.value = option.value;
                                }
                                break;
                            }
                        }
                    }
                }
            })
            .catch(error => {
                console.error('Error loading reviewers:', error);
            });
    }
    
    function showReviewModal(action, title, label) {
        const modal = document.createElement('div');
        modal.className = 'modal';
        modal.style.display = 'block';
        
        const modalContent = document.createElement('div');
        modalContent.className = 'modal-content';
        modalContent.style.maxWidth = '500px';
        
        modalContent.innerHTML = `
            <div class="modal-header">
                <h2>${title}</h2>
                <button class="modal-close" onclick="this.closest('.modal').remove()">&times;</button>
            </div>
            <div class="modal-body">
                <div class="form-group">
                    <label for="review-notes-input">${label}</label>
                    <textarea id="review-notes-input" class="input" rows="4" placeholder="${eeT('entry_editor_js_review_notes_placeholder', 'Enter notes...')}"></textarea>
                </div>
                <div class="form-actions">
                    <button class="button" onclick="this.closest('.modal').remove()">${eeT('cancel', 'Cancel')}</button>
                    <button class="button is-main" id="submit-review-btn">${eeT('entry_editor_js_submit_review', 'Submit')}</button>
                </div>
            </div>
        `;
        
        modal.appendChild(modalContent);
        document.body.appendChild(modal);
        
        const submitBtn = modalContent.querySelector('#submit-review-btn');
        const notesInput = modalContent.querySelector('#review-notes-input');
        
        submitBtn.addEventListener('click', async function () {
            const notes = notesInput.value.trim();
            modal.remove();
            submitReviewAction(action, notes);
        });
        
        // Close on backdrop click
        modal.addEventListener('click', async function (e) {
            if (e.target === modal) {
                modal.remove();
            }
        });
        
        // Focus textarea
        notesInput.focus();
    }
    
    function submitReviewAction(action, notes = '') {
        const form = document.getElementById('entry-form');
        if (!form) return;
        
        const entryId = document.querySelector('input[name="entry_id"]')?.value;
        const collectionSlug = form.querySelector('input[name="collection"]')?.value;
        const reviewer = document.getElementById('reviewer')?.value || '';
        
        if (!entryId || !collectionSlug) {
            BirklyFeedback.toast(eeT('entry_editor_js_err_review_missing_context', 'Cannot submit review: missing entry or collection information'), 'error')
            return;
        }
        
        const reviewData = {
            collection: collectionSlug,
            entry_id: entryId,
            action: action,
            reviewer: reviewer,
            notes: notes
        };
        
        fetch('/api/admin_entries.php?action=review', {
            method: 'POST',
            headers: { 'Content-Type': 'application/json' },
            body: JSON.stringify(reviewData)
        })
        .then(response => response.json())
        .then(data => {
            if (data.status === 'ok') {
                BirklyFeedback.toast(eeT('entry_editor_js_review_submitted_reload', 'Review action submitted successfully. Reloading page...'), 'success')
                window.location.reload();
            } else {
                BirklyFeedback.toast(eeT('entry_editor_js_err_review_submit', 'Error submitting review: {message}', { message: data.message || eeT('error_unknown', 'Unknown error') }), 'error');
            }
        })
        .catch(error => {
            console.error('Review error:', error);
            BirklyFeedback.toast(eeT('entry_editor_js_err_review_submit', 'Error submitting review: {message}', { message: error.message }), 'error')
        });
    }

    /**
     * Initialize version history viewer
     */
    function initVersionHistory() {
        const viewVersionsLink = document.getElementById('view-versions');
        if (!viewVersionsLink) return;
        
        viewVersionsLink.addEventListener('click', async function (e) {
            e.preventDefault();
            showVersionHistory();
        });
    }
    
    function showVersionHistory() {
        const form = document.getElementById('entry-form');
        if (!form) return;
        
        const entryId = document.querySelector('input[name="entry_id"]')?.value;
        const collectionSlug = form.querySelector('input[name="collection"]')?.value;
        
        if (!entryId || !collectionSlug) {
            BirklyFeedback.toast(eeT('entry_editor_js_err_history_missing_context', 'Cannot view history: missing entry or collection information'), 'error')
            return;
        }
        
        // Fetch version history
        fetch(`/api/admin_entries.php?action=versions&collection=${encodeURIComponent(collectionSlug)}&entry_id=${encodeURIComponent(entryId)}`)
            .then(response => response.json())
            .then(data => {
                if (data.status === 'ok' && data.versions) {
                    renderVersionModal(data.versions, collectionSlug, entryId);
                } else {
                    BirklyFeedback.toast(eeT('entry_editor_js_err_load_history', 'Error loading version history: {message}', { message: data.message || eeT('error_unknown', 'Unknown error') }), 'error');
                }
            })
            .catch(error => {
                console.error('Version history error:', error);
                BirklyFeedback.toast(eeT('entry_editor_js_err_load_history', 'Error loading version history: {message}', { message: error.message }), 'error')
            });
    }
    
    function renderVersionModal(versions, collectionSlug, entryId) {
        // Create modal
        const modal = document.createElement('div');
        modal.className = 'modal';
        modal.style.display = 'block';
        
        const modalContent = document.createElement('div');
        modalContent.className = 'modal-content';
        modalContent.style.maxWidth = '1200px';
        
        modalContent.innerHTML = `
            <div class="modal-header">
                <h2>Version History</h2>
                <button class="modal-close" onclick="this.closest('.modal').remove()">&times;</button>
            </div>
            <div class="modal-body">
                <div style="display: grid; grid-template-columns: 1fr 1fr; gap: 20px; margin-bottom: 20px;">
                    <div>
                        <label style="display: block; margin-bottom: 8px; font-weight: 600;">Compare Version 1:</label>
                        <select id="version1-select" class="form-control" style="width: 100%;">
                            <option value="">Select version...</option>
                            ${versions.map((version, index) => `
                                <option value="${version.version || 'current'}" ${index === 0 ? 'selected' : ''}>
                                    Version ${version.version || (versions.length - index)} ${index === 0 ? '(Current)' : ''}
                                </option>
                            `).join('')}
                        </select>
                    </div>
                    <div>
                        <label style="display: block; margin-bottom: 8px; font-weight: 600;">Compare Version 2:</label>
                        <select id="version2-select" class="form-control" style="width: 100%;">
                            <option value="">Select version...</option>
                            ${versions.map((version, index) => `
                                <option value="${version.version || 'current'}" ${index === 1 ? 'selected' : ''}>
                                    Version ${version.version || (versions.length - index)} ${index === 0 ? '(Current)' : ''}
                                </option>
                            `).join('')}
                        </select>
                    </div>
                </div>
                <div style="margin-bottom: 20px;">
                    <button id="compare-versions-btn" class="button is-main">Compare Versions</button>
                </div>
                <div id="diff-view" style="display: none;"></div>
                <div class="versions-list" id="versions-list">
                    <h3 style="margin-bottom: 12px;">All Versions</h3>
                    ${versions.map((version, index) => `
                        <div class="version-item" style="padding: 12px; border-bottom: 1px solid #eee;">
                            <div style="display: flex; justify-content: space-between; align-items: start;">
                                <div>
                                    <strong>Version ${version.version || (versions.length - index)}</strong>
                                    <div style="font-size: 0.875em; color: #666; margin-top: 4px;">
                                        ${new Date(version.created_at).toLocaleString()}
                                        ${version.author ? ` by ${version.author}` : ''}
                                    </div>
                                </div>
                                <div>
                                    <button class="button is-small" onclick="window.restoreVersion('${collectionSlug}', '${entryId}', '${version.version}')">
                                        Restore
                                    </button>
                                    ${index === 0 ? '<span style="margin-left: 8px; color: #0a0;">Current</span>' : ''}
                                </div>
                            </div>
                        </div>
                    `).join('')}
                </div>
            </div>
        `;
        
        modal.appendChild(modalContent);
        document.body.appendChild(modal);
        
        // Compare versions handler
        const compareBtn = modalContent.querySelector('#compare-versions-btn');
        const version1Select = modalContent.querySelector('#version1-select');
        const version2Select = modalContent.querySelector('#version2-select');
        const diffView = modalContent.querySelector('#diff-view');
        
        compareBtn.addEventListener('click', async function () {
            const v1 = version1Select.value;
            const v2 = version2Select.value;
            
            if (!v1 || !v2) {
                BirklyFeedback.toast(eeT('entry_editor_js_select_two_versions', 'Please select both versions to compare'), 'warning')
                return;
            }
            
            if (v1 === v2) {
                BirklyFeedback.toast(eeT('entry_editor_js_select_different_versions', 'Please select two different versions'), 'warning')
                return;
            }
            
            // Fetch diff
            fetch(`/api/admin_entries.php?action=diff&collection=${encodeURIComponent(collectionSlug)}&entry_id=${encodeURIComponent(entryId)}&version1=${encodeURIComponent(v1)}&version2=${encodeURIComponent(v2)}`)
                .then(response => response.json())
                .then(data => {
                    if (data.status === 'ok') {
                        renderDiffView(diffView, data.diff, data.version1, data.version2, v1, v2);
                        diffView.style.display = 'block';
                        document.getElementById('versions-list').style.display = 'none';
                    } else {
                        BirklyFeedback.toast(eeT('entry_editor_js_err_load_diff', 'Error loading diff: {message}', { message: data.message || eeT('error_unknown', 'Unknown error') }), 'error');
                    }
                })
                .catch(error => {
                    console.error('Diff error:', error);
                    BirklyFeedback.toast(eeT('entry_editor_js_err_load_diff', 'Error loading diff: {message}', { message: error.message }), 'error')
                });
        });
        
        // Close on backdrop click
        modal.addEventListener('click', async function (e) {
            if (e.target === modal) {
                modal.remove();
            }
        });
    }
    
    function renderDiffView(container, diff, version1, version2, v1Label, v2Label) {
        if (diff.length === 0) {
            container.innerHTML = '<p style="padding: 20px; text-align: center; color: #666;">' + escapeHtml(eeT('entry_editor_js_no_version_diff', 'No differences found between these versions.')) + '</p>';
            return;
        }
        
        container.innerHTML = `
            <div style="margin-bottom: 20px;">
                <button class="button is-small" onclick="document.getElementById('diff-view').style.display='none'; document.getElementById('versions-list').style.display='block';">Back to Versions</button>
            </div>
            <div style="display: grid; grid-template-columns: 1fr 1fr; gap: 0; border: 1px solid #ddd; border-radius: 4px; overflow: hidden; margin-bottom: 20px;">
                <div style="background: #f5f5f5; padding: 12px; border-right: 1px solid #ddd;">
                    <h3 style="margin: 0 0 12px 0; font-size: 14px; font-weight: 600;">Version ${v1Label}</h3>
                </div>
                <div style="background: #f5f5f5; padding: 12px;">
                    <h3 style="margin: 0 0 12px 0; font-size: 14px; font-weight: 600;">Version ${v2Label}</h3>
                </div>
            </div>
            <div style="max-height: 600px; overflow-y: auto;">
                ${diff.map(change => {
                    const oldValue = change.old || '<em style="color: #999;">(empty)</em>';
                    const newValue = change.new || '<em style="color: #999;">(empty)</em>';
                    let bgColor1 = '#fff';
                    let bgColor2 = '#fff';
                    let borderColor1 = '#ddd';
                    let borderColor2 = '#ddd';
                    
                    if (change.type === 'added') {
                        bgColor2 = '#e8f5e9';
                        borderColor2 = '#4caf50';
                    } else if (change.type === 'removed') {
                        bgColor1 = '#ffebee';
                        borderColor1 = '#f44336';
                    } else if (change.type === 'modified') {
                        bgColor1 = '#fff3e0';
                        bgColor2 = '#e3f2fd';
                        borderColor1 = '#ff9800';
                        borderColor2 = '#2196f3';
                    }
                    
                    return `
                        <div style="display: grid; grid-template-columns: 1fr 1fr; gap: 0; border-bottom: 1px solid #ddd;">
                            <div style="padding: 12px; background: ${bgColor1}; border-right: 1px solid ${borderColor1};">
                                <div style="font-size: 11px; color: #666; margin-bottom: 4px; font-weight: 600;">${change.path}</div>
                                <div style="white-space: pre-wrap; word-break: break-word; font-family: monospace; font-size: 12px;">${escapeHtml(oldValue)}</div>
                            </div>
                            <div style="padding: 12px; background: ${bgColor2}; border-left: 2px solid ${borderColor2};">
                                <div style="font-size: 11px; color: #666; margin-bottom: 4px; font-weight: 600;">${change.path}</div>
                                <div style="white-space: pre-wrap; word-break: break-word; font-family: monospace; font-size: 12px;">${escapeHtml(newValue)}</div>
                            </div>
                        </div>
                    `;
                }).join('')}
            </div>
        `;
    }
    
    function escapeHtml(text) {
        const div = document.createElement('div');
        div.textContent = text;
        return div.innerHTML;
    }
    
    window.restoreVersion = async function(collectionSlug, entryId, version) {
        if (!(await BirklyFeedback.confirm(eeT('entry_editor_js_confirm_restore_version', 'Are you sure you want to restore this version? Current version will be saved as a new version.')))) {
            return;
        }
        
        fetch('/api/admin_entries.php?action=restore_version', {
            method: 'POST',
            headers: { 'Content-Type': 'application/json' },
            body: JSON.stringify({
                collection: collectionSlug,
                entry_id: entryId,
                version: version
            })
        })
        .then(response => response.json())
        .then(data => {
            if (data.status === 'ok') {
                BirklyFeedback.toast(eeT('entry_editor_js_version_restored_reload', 'Version restored successfully. Reloading page...'), 'success')
                window.location.reload();
            } else {
                BirklyFeedback.toast(eeT('entry_editor_js_err_restore_version', 'Error restoring version: {message}', { message: data.message || eeT('error_unknown', 'Unknown error') }), 'error');
            }
        })
        .catch(error => {
            console.error('Restore error:', error);
            BirklyFeedback.toast(eeT('entry_editor_js_err_restore_version', 'Error restoring version: {message}', { message: error.message }), 'error')
        });
    }

    /**
     * Sync ContentEditor fieldtypes before form submission
     */
    function syncContentEditorFields() {
        document.querySelectorAll('.content-editor-wrapper').forEach(function(wrapper) {
            if (window.ContentEditorSync && typeof window.ContentEditorSync.syncWrapperToHidden === 'function') {
                window.ContentEditorSync.syncWrapperToHidden(wrapper, true);
            }
        });
    }

    /**
     * Sync editor content to hidden input before form submission
     */
    function syncEditorContent(editorWrapper) {
        if (editorWrapper.querySelector('.content-editor-wrapper')) {
            return;
        }

        const hidden = editorWrapper.querySelector('input[type="hidden"][id$="_value"]');
        if (!hidden) return;

        // Determine current active mode
        const advanced = editorWrapper.querySelector('.ed-advanced');
        const wys = editorWrapper.querySelector('.ed-wysiwyg');
        const md = editorWrapper.querySelector('.ed-markdown');
        const ht = editorWrapper.querySelector('.ed-html');
        const block = editorWrapper.querySelector('.ed-block-surface');
        
        let activeMode = 'advanced'; // default
        if (advanced && (advanced.style.display === 'block' || advanced.style.display === '')) {
            activeMode = 'advanced';
        } else if (wys && wys.style.display === 'block') {
            activeMode = 'wysiwyg';
        } else if (md && md.style.display === 'block') {
            activeMode = 'markdown';
        } else if (ht && ht.style.display === 'block') {
            activeMode = 'html';
        } else if (block && block.style.display === 'block') {
            activeMode = 'block';
        }
        
        try {
            if (activeMode === 'advanced') {
                // Advanced mode: read directly from DOM (most reliable)
                // Advanced mode creates .advanced-content inside .ed-advanced
                const contentEl = advanced ? advanced.querySelector('.advanced-content') : null;
                if (contentEl && contentEl.innerHTML) {
                    hidden.value = contentEl.innerHTML;
                } else if (advanced && advanced.innerHTML) {
                    // Fallback: Advanced mode might store content directly in .ed-advanced
                    // But need to exclude toolbar
                    const toolbar = advanced.querySelector('.advanced-toolbar');
                    if (toolbar) {
                        // Clone advanced pane, remove toolbar, get innerHTML
                        const clone = advanced.cloneNode(true);
                        const cloneToolbar = clone.querySelector('.advanced-toolbar');
                        if (cloneToolbar) cloneToolbar.remove();
                        hidden.value = clone.innerHTML || '';
                    } else {
                        hidden.value = advanced.innerHTML || '';
                    }
                } else {
                    // Last resort: check container dataset
                    const containerValue = editorWrapper.dataset.value;
                    if (containerValue) {
                        hidden.value = containerValue;
                    }
                }
            } else if (activeMode === 'wysiwyg' && wys && wys.isContentEditable) {
                hidden.value = wys.innerHTML || '';
            } else if (activeMode === 'markdown' && md) {
                // Convert markdown to HTML
                const mdVal = md.value || '';
                hidden.value = mdVal
                    .replace(/^###\s+(.*)$/gm, '<h3>$1</h3>')
                    .replace(/^##\s+(.*)$/gm, '<h2>$1</h2>')
                    .replace(/^#\s+(.*)$/gm, '<h1>$1</h1>')
                    .replace(/^\*\s+(.*)$/gm, '<ul><li>$1</li></ul>')
                    .replace(/\*\*(.*?)\*\*/g, '<strong>$1</strong>')
                    .replace(/\*(.*?)\*/g, '<em>$1</em>')
                    .replace(/`([^`]+)`/g, '<code>$1</code>');
            } else if (activeMode === 'html' && ht) {
                hidden.value = ht.value || '';
            } else {
                // Ultimate fallback: try to read from any visible surface
                const surface = advanced || wys || md || ht;
                if (surface) {
                    if (surface.isContentEditable || surface.tagName === 'DIV') {
                        hidden.value = surface.innerHTML || '';
                    } else {
                        hidden.value = surface.value || '';
                    }
                }
            }
        } catch (err) {
            console.error('Editor pre-submit sync error:', err);
            // Last resort fallback
            const surface = editorWrapper.querySelector('.ed-advanced') || 
                          editorWrapper.querySelector('.ed-wysiwyg') || 
                          editorWrapper.querySelector('.ed-html');
            if (surface && hidden) {
                hidden.value = surface.innerHTML || surface.value || '';
            }
        }
    }

    /**
     * Clear inline field validation state.
     */
    function clearFieldErrors() {
        document.querySelectorAll('.field-block--error, .field-block.error').forEach((block) => {
            block.classList.remove('field-block--error', 'error');
            const feedback = block.querySelector('.field-feedback.error');
            if (feedback) {
                feedback.textContent = '';
            }
            block.querySelectorAll('input, textarea, select').forEach((input) => {
                input.removeAttribute('aria-invalid');
                input.removeAttribute('aria-describedby');
            });
        });
        document.querySelectorAll('.language-tab-btn.has-error').forEach((btn) => btn.classList.remove('has-error'));
    }

    /**
     * Multilanguage entries render one block per language. The API names the
     * language in the message ("Title is required (de)"); otherwise use the first
     * language whose control is empty.
     */
    function findErrorBlock(fieldName, message) {
        const name = CSS.escape(fieldName);
        const langBlocks = document.querySelectorAll(`.field-block[data-field-name="${name}"][data-lang]`);
        if (langBlocks.length) {
            const match = /\(([a-z]{2}(?:-[a-z0-9]+)?)\)\s*$/i.exec(String(message));
            if (match) {
                const byLang = document.querySelector(`.field-block[data-field-name="${name}"][data-lang="${CSS.escape(match[1].toLowerCase())}"]`);
                if (byLang) return byLang;
            }
            const empty = Array.from(langBlocks).find((block) => {
                const control = block.querySelector('input:not([type="hidden"]), textarea, select');
                return control && !String(control.value || '').trim();
            });
            return empty || langBlocks[0];
        }
        return document.querySelector(`.field-block[data-field-name="${name}"]`)
            || document.querySelector(`#field_${name}`)?.closest('.field-block')
            || document.querySelector(`[name="${name}"]`)?.closest('.field-block');
    }

    function showLanguageOf(block) {
        const lang = block && block.getAttribute('data-lang');
        if (!lang) return;
        const btn = document.querySelector(`.language-tab-btn[data-lang="${CSS.escape(lang)}"]`);
        if (!btn) return;
        btn.classList.add('has-error');
        if (!btn.classList.contains('active')) {
            btn.click();
        }
    }

    /**
     * Apply API field_errors map to .field-block elements.
     * @param {Record<string, string>} fieldErrors
     * @returns {boolean} true if any field error was applied
     */
    function applyFieldErrors(fieldErrors) {
        if (!fieldErrors || typeof fieldErrors !== 'object') {
            return false;
        }

        let applied = false;
        let firstBlock = null;

        Object.keys(fieldErrors).forEach((fieldName) => {
            const message = fieldErrors[fieldName];
            if (!message) {
                return;
            }

            const block = findErrorBlock(fieldName, message);

            if (!block) {
                return;
            }

            block.classList.add('field-block--error');
            const feedback = block.querySelector('.field-feedback.error');
            if (feedback) {
                if (!feedback.id) {
                    feedback.id = 'field-error-' + fieldName;
                }
                feedback.textContent = message;
            }

            const input = block.querySelector('input, textarea, select');
            if (input) {
                input.setAttribute('aria-invalid', 'true');
                if (feedback && feedback.id) {
                    input.setAttribute('aria-describedby', feedback.id);
                }
            }

            if (!firstBlock) {
                firstBlock = block;
            }
            applied = true;
        });

        if (firstBlock) {
            showLanguageOf(firstBlock);
            firstBlock.scrollIntoView({ behavior: 'smooth', block: 'center' });
        }
        document.querySelectorAll('.field-block--error[data-lang]').forEach((block) => {
            const btn = document.querySelector(`.language-tab-btn[data-lang="${CSS.escape(block.getAttribute('data-lang'))}"]`);
            if (btn) btn.classList.add('has-error');
        });

        return applied;
    }

    /**
     * Handle form submission
     */
    function initFormSubmission() {
        const form = document.getElementById('entry-form');
        if (!form) return;

        form.addEventListener('submit', async function(e) {
            e.preventDefault();
            if (!tryAcquireSaveLock()) {
                return;
            }
            try {
                await executeEntrySave(form, null);
            } finally {
                releaseSaveLock();
            }
        });
    }

    function initEntryActionButtons() {
        const form = document.getElementById('entry-form');
        const publishBtn = getPublishButton();
        const closeBtn = getCloseButton();
        if (!form || !publishBtn || config.isSubEntry) return;

        if (closeBtn) {
            closeBtn.addEventListener('click', function (e) {
                if (isSubmittingEntry) {
                    e.preventDefault();
                }
            });
        }

        publishBtn.addEventListener('click', async function (e) {
            e.preventDefault();
            e.stopPropagation();
            if (!tryAcquireSaveLock()) {
                return;
            }
            try {
                await executeEntrySave(form, 'published');
            } catch (err) {
                showEntrySavedToast(err.message || 'Publish failed', 'error');
            } finally {
                releaseSaveLock();
            }
        });

        initPublishedStatusReset(form);

        if (config.initialStatus === 'published') {
            showPublishedReadyToClose();
        }
    }

    function initPublishedStatusReset(form) {
        if (!form) return;
        const resetPublishedHint = function () {
            const bar = getActionBar();
            if (bar) {
                bar.classList.remove('main-actions-bar--published');
            }
            setEntryActionStatus('idle');
        };
        form.addEventListener('input', resetPublishedHint);
        form.addEventListener('change', resetPublishedHint);
    }

    async function executeEntrySave(form, forceStatus) {
        clearFieldErrors();
        const publishing = forceStatus === 'published';
        setActionBarBusy(
            true,
            publishing
                ? saveLabel('publishing', 'Publish & save') + '…'
                : saveLabel('saving', 'Saving') + '…'
        );

        const statusBeforeSave = getEntryStatusFromSidebar();
        let saveSucceeded = false;
        if (forceStatus) {
            setSidebarStatus(forceStatus, { silent: true });
        }

        const hadEntryIdBeforeSave = !!resolveEntryId(form);
            
            // Sync all editor fields before submission
            syncContentEditorFields();
            document.querySelectorAll('.editor-field').forEach(syncEditorContent);

            // Let fieldtypes update their hidden inputs before save
            // Use a Promise to ensure all async updates complete
            const updateFieldtypes = new Promise((resolve) => {
            try {
                    const event = new CustomEvent('beforeSaveEntry');
                    document.dispatchEvent(event);
                    // Give fieldtypes a moment to update their hidden inputs
                    setTimeout(resolve, 100);
            } catch (err) {
                console.error('beforeSaveEntry event dispatch failed:', err);
                    resolve();
            }
            });

            // Wait for fieldtype updates before collecting form data
            await updateFieldtypes;

            const formData = new FormData(form);
            normalizeScheduleFieldsInFormData(formData);
            
            // Check if this is a sub-entry (creating or editing)
            const isSubEntry = form.querySelector('input[name="sub_collection"]') && form.querySelector('input[name="parent_entry_id"]');
            const actionInput = form.querySelector('input[name="action"]');
            const action = actionInput ? actionInput.value : (form.querySelector('input[name="sub_entry_id"]') ? 'update' : 'create');
            
            let fetchPromise;
            
            if (isSubEntry) {
                // Sub-entry create/update - use sub_entries API
                const parentCollection = formData.get('parent_collection') || formData.get('collection');
                const parentEntryId = formData.get('parent_entry_id');
                const subCollection = formData.get('sub_collection');
                const subEntryId = formData.get('sub_entry_id');
                const parentSubCollection = formData.get('parent_sub_collection');
                const parentSubEntryId = formData.get('parent_sub_entry_id');
                
                // Build data object from form (exclude meta fields)
                const data = {};
                for (const [key, value] of formData.entries()) {
                    // Skip meta fields
                    if (key === 'action' || key === 'collection' || key === 'parent_collection' || 
                        key === 'parent_entry_id' || key === 'sub_collection' || key === 'sub_entry_id' || 
                        key === 'parent_sub_collection' || key === 'parent_sub_entry_id' ||
                        key === '_csrf' || key.startsWith('_')) {
                        continue;
                    }
                    // Try to parse JSON values
                    try {
                        data[key] = JSON.parse(normalizeScheduleFieldValue(key, value));
                    } catch {
                        data[key] = normalizeScheduleFieldValue(key, value);
                    }
                }
                
                // Also collect from hidden inputs (for fieldtypes like Color)
                const hiddenInputs = form.querySelectorAll('input[type="hidden"]');
                hiddenInputs.forEach(input => {
                    if (input.name && !input.name.startsWith('_') && 
                        input.name !== 'action' && input.name !== 'collection' &&
                        input.name !== 'parent_collection' && input.name !== 'parent_entry_id' &&
                        input.name !== 'sub_collection' && input.name !== 'sub_entry_id' &&
                        input.name !== 'parent_sub_collection' && input.name !== 'parent_sub_entry_id') {
                        if (!data.hasOwnProperty(input.name)) {
                            try {
                                data[input.name] = JSON.parse(input.value);
                            } catch {
                                data[input.name] = input.value;
                            }
                        }
                    }
                });
                
                // Include parent sub-collection and sub-entry info for nested sub-entries
                // Check both formData and hidden inputs (in case formData didn't capture them)
                let finalParentSubCollection = parentSubCollection;
                let finalParentSubEntryId = parentSubEntryId;
                
                if (!finalParentSubCollection || !finalParentSubEntryId) {
                    const hiddenParentSubCollection = document.getElementById('hidden-parent-sub-collection');
                    const hiddenParentSubEntryId = document.getElementById('hidden-parent-sub-entry-id');
                    if (hiddenParentSubCollection && hiddenParentSubCollection.value) {
                        finalParentSubCollection = hiddenParentSubCollection.value;
                    }
                    if (hiddenParentSubEntryId && hiddenParentSubEntryId.value) {
                        finalParentSubEntryId = hiddenParentSubEntryId.value;
                    }
                }
                
                if (finalParentSubCollection && finalParentSubEntryId) {
                    data['parent_sub_collection'] = finalParentSubCollection;
                    data['parent_sub_entry_id'] = finalParentSubEntryId;
                }

                const multilangModes = collectMultilangFieldModesFromForm(form);
                stripFlatMultilangModeKeys(data);
                if (Object.keys(multilangModes).length > 0) {
                    data.multilang_field_modes = multilangModes;
                }
                
                const requestBody = {
                    action: action,
                    parent_collection: parentCollection,
                    parent_entry_id: parentEntryId,
                    sub_collection: subCollection,
                    data: data,
                    _csrf: formData.get('_csrf')
                };
                
                // Only include sub_entry_id if updating (not creating)
                if (action === 'update' && subEntryId) {
                    requestBody.sub_entry_id = subEntryId;
                }
                
                fetchPromise = fetch('/api/sub_entries.php', {
                    method: 'POST',
                    headers: {
                        'Content-Type': 'application/json',
                    },
                    body: JSON.stringify(requestBody)
                });
            } else {
                // Regular entry save
                // Build FormData explicitly to ensure all fields are included
                const finalFormData = new FormData();
                
                // Collect all fields in two passes:
                // 1. First pass: collect regular inputs from editor-main (not sidebar)
                // 2. Second pass: collect hidden inputs (which may override regular inputs)
                // This ensures fieldtype-updated hidden inputs (like tags, multiselect) take precedence
                
                const fieldMap = new Map(); // Use Map to track the latest value for each field
                
                // First pass: collect all non-hidden inputs from the main editor area AND sidebar
                const editorMain = form.querySelector('.editor-main');
                const editorSidebar = form.querySelector('.editor-sidebar');
                // Search in both main and sidebar, or whole form if neither exists
                const searchScopes = [];
                if (editorMain) searchScopes.push(editorMain);
                if (editorSidebar) searchScopes.push(editorSidebar);
                const searchScope = searchScopes.length > 0 ? searchScopes : [form];
                const regularInputs = [];
                searchScope.forEach(scope => {
                    regularInputs.push(...scope.querySelectorAll('input:not([type="hidden"]), select, textarea'));
                });
                
                regularInputs.forEach(input => {
                    const name = input.name;
                    if (!name) return;
                    
                    // Skip system fields
                    if (name === 'action' || name === '_csrf' || name.startsWith('_')) {
                        return;
                    }
                    
                    // Handle different input types
                    if (input.type === 'checkbox') {
                        fieldMap.set(name, input.checked ? (input.value || '1') : '');
                    } else if (input.type === 'radio') {
                        if (input.checked) {
                            fieldMap.set(name, input.value || '');
                        }
                    } else if (input.type === 'file') {
                        if (input.files && input.files.length > 0) {
                            // Files need special handling - store the input itself
                            fieldMap.set(name, input);
                        }
                    } else {
                        // For text, email, date, select, textarea, etc.
                        const value = normalizeScheduleFieldValue(name, input.value || '');
                        
                        // Only set if we don't already have a non-empty value for this field
                        // This prevents empty inputs from overwriting filled ones
                        if (!fieldMap.has(name) || fieldMap.get(name) === '') {
                            fieldMap.set(name, value);
                        } else if (value !== '') {
                            // If we already have a value but this one is also non-empty, use the last one
                            fieldMap.set(name, value);
                        } else {
                        }
                    }
                });
                
                // Second pass: collect hidden inputs from the entire form (fieldtypes use hidden inputs)
                // BUT: only if the hidden input has a non-empty value, or if no regular input exists
                const hiddenInputs = form.querySelectorAll('input[type="hidden"]');
                
                hiddenInputs.forEach(input => {
                    const name = input.name;
                    if (!name) return;
                    
                    // Skip system fields
                    if (name === 'action' || name === 'collection' || name === 'entry_id' || 
                        name === '_csrf' || name.startsWith('_')) {
                        return;
                    }
                    
                    const value = input.value || '';
                    
                    // Only use hidden input if:
                    // 1. It has a non-empty value, OR
                    // 2. No regular input with this name exists yet
                    const hasRegularInput = fieldMap.has(name);
                    const isEmpty = value === '';
                    
                    if (!isEmpty || !hasRegularInput) {
                        fieldMap.set(name, value);
                    } else {
                    }
                });
                
                for (const key of Array.from(fieldMap.keys())) {
                    if (key.indexOf('multilang_field_modes[') === 0) {
                        fieldMap.delete(key);
                    }
                }

                const multilangModes = collectMultilangFieldModesFromForm(form);
                
                // Now build FormData from the map
                for (const [name, value] of fieldMap.entries()) {
                    if (value && value.files) {
                        // Handle file inputs
                        for (let i = 0; i < value.files.length; i++) {
                            finalFormData.append(name, value.files[i]);
                        }
                    } else {
                        finalFormData.append(name, value);
                    }
                }
                
                appendMultilangFieldModesToFormData(finalFormData, multilangModes);
                
                // Add collection and entry_id if they exist
                const collection = formData.get('collection');
                const entryId = resolveEntryId(form, formData);
                if (collection) finalFormData.set('collection', collection);
                if (entryId) finalFormData.set('entry_id', entryId);
                
                // Add CSRF token
                const csrf = formData.get('_csrf');
                if (csrf) finalFormData.append('_csrf', csrf);
                
                // Add status and slug from sidebar (these might not be in the main form inputs)
                // Only add if they weren't already collected from form inputs
                const status = formData.get('status');
                const slug = formData.get('slug');
                const autoSlug = formData.get('auto_slug');
                const publishedAt = formData.get('published_at');
                const expiresAt = formData.get('expires_at');
                if (status && !fieldMap.has('status')) finalFormData.append('status', status);
                if (forceStatus) finalFormData.set('status', forceStatus);
                if (slug !== null && !fieldMap.has('slug')) finalFormData.append('slug', slug || '');
                if (autoSlug !== null && !fieldMap.has('auto_slug')) finalFormData.append('auto_slug', autoSlug || '0');
                if (publishedAt && !fieldMap.has('published_at')) finalFormData.append('published_at', publishedAt);
                if (expiresAt && !fieldMap.has('expires_at')) finalFormData.append('expires_at', expiresAt);
                
                // Always include reviewer field if it exists in the form (even if hidden or empty)
                // This ensures the server can preserve the existing reviewer when the field is hidden
                const reviewerField = form.querySelector('select[name="reviewer"]');
                const reviewerHidden = form.querySelector('input[name="reviewer_hidden"]');
                
                // Sync: Update hidden input with select value before submission
                // Always prefer the select value (user ID) over hidden value (which might be email)
                if (reviewerField && reviewerHidden) {
                    if (reviewerField.value) {
                        // Select has a value (user ID) - use it
                        reviewerHidden.value = reviewerField.value;
                    }
                    // If select is empty, keep the hidden value (preserves existing reviewer when field is hidden)
                }
                
                // Use reviewer field value if available and not empty, otherwise use hidden input value
                // Always prefer select value (user ID) over hidden value
                let reviewerValue = '';
                if (reviewerField && reviewerField.value) {
                    reviewerValue = reviewerField.value; // This is always a user ID
                } else if (reviewerHidden && reviewerHidden.value) {
                    reviewerValue = reviewerHidden.value; // This might be ID or email, but server will handle it
                }
                
                // Always include reviewer in form submission (even if empty, so server knows to preserve)
                if (!fieldMap.has('reviewer')) {
                    finalFormData.append('reviewer', reviewerValue);
                } else {
                    // Update if already in map (from regular input collection)
                    finalFormData.set('reviewer', reviewerValue);
                }
                
                // Always include reviewer_hidden for server-side preservation logic
                if (reviewerHidden && !fieldMap.has('reviewer_hidden')) {
                    finalFormData.append('reviewer_hidden', reviewerHidden.value || '');
                }
                
                
                // Debug: Log all form data being sent
                for (const [key, value] of finalFormData.entries()) {
                }
                
                // Call the API explicitly with action=save to avoid server-side routing ambiguity
                fetchPromise = fetch('/api/admin_entries.php?action=save', {
                    method: 'POST',
                    body: finalFormData
                });
            }

            try {
                const response = await fetchPromise;
                const raw = await response.text();
                let data;
                try { data = JSON.parse(raw); } catch(_e) { data = null; }
                
                // Check JSON body first - it's the source of truth
                if (data && data.status === 'ok') {
                    saveSucceeded = true;
                    // Success! Even if HTTP status code is 400 (server bug)
                    const savedEntryId = data.data && data.data.id ? data.data.id : resolveEntryId(form, formData);
                    const isNewRegularEntry = !isSubEntry && !hadEntryIdBeforeSave && !!savedEntryId;

                    if (savedEntryId) {
                        ensureEntryIdInput(form, savedEntryId);
                        syncKnownEntryId(savedEntryId);
                    }

                    if (isSubEntry) {
                        const parentCollection = formData.get('parent_collection') || formData.get('collection');
                        const parentEntryId = formData.get('parent_entry_id');
                        const subCollection = formData.get('sub_collection');
                        const savedSubEntryId = (data.data && data.data.entry && data.data.entry.id)
                            || formData.get('sub_entry_id')
                            || '';
                        const parentSubCollection = formData.get('parent_sub_collection');
                        const parentSubEntryId = formData.get('parent_sub_entry_id');

                        const editorParams = {
                            collection: parentCollection,
                            entry: parentEntryId,
                            sub_collection: subCollection,
                        };
                        if (savedSubEntryId) {
                            editorParams.sub_entry = savedSubEntryId;
                        }
                        if (parentSubCollection && parentSubEntryId) {
                            editorParams.parent_sub_collection = parentSubCollection;
                            editorParams.parent_sub_entry = parentSubEntryId;
                        }

                        let redirectUrl = Birkly.adminUrl('entry-editor', editorParams);
                        redirectUrl += `&_t=${Date.now()}`;
                        if (isSafeAdminRedirectUrl(redirectUrl)) {
                            window.location.href = redirectUrl;
                        }
                    } else {
                        if (isNewRegularEntry) {
                            updateEntryEditorUrl(savedEntryId);
                        }
                        updateSavedEntryBreadcrumb(form, {
                            title: data.data && data.data.title ? data.data.title : '',
                        });

                        document.dispatchEvent(new CustomEvent('entry:saved', {
                            detail: {
                                collection: formData.get('collection') || config.collectionSlug || '',
                                entryId: savedEntryId,
                                isNewEntry: isNewRegularEntry,
                                response: data
                            }
                        }));

                        hideUnsavedBadge();

                        if (forceStatus === 'published') {
                            setSidebarStatus('published', { silent: true });
                            showPublishedReadyToClose();
                        } else {
                            showSavedDraftStatus();
                        }
                    }
                } else if (data && data.status === 'error') {
                    if (!applyFieldErrors(data.field_errors)) {
                        BirklyFeedback.toast(eeT('feedback_error_prefix', 'Error:') + ' ' + (data.message || raw || eeT('error_unknown', 'Unknown error')), 'error');
                    }
                } else if (!response.ok) {
                    // HTTP error but no valid JSON
                    throw new Error((data && data.message) || (raw || ('HTTP ' + response.status + ' ' + response.statusText)));
                } else {
                    // Unexpected response format
                    BirklyFeedback.toast(eeT('feedback_error_prefix', 'Error:') + ' ' + eeT('entry_editor_js_err_unexpected_response', 'Unexpected response format'), 'error')
                }
            } catch (error) {
                console.error('Error saving entry:', error);
                BirklyFeedback.toast(eeT('entry_editor_js_err_save_entry', 'Error saving entry: {message}', { message: error.message }), 'error')
            }

            if (!saveSucceeded) {
                if (forceStatus) {
                    setSidebarStatus(statusBeforeSave, { silent: true });
                }
                setEntryActionStatus('idle');
            }
    }

    /**
     * Prevent Enter key in tags fieldtype from submitting form
     */
    function initTagsEnterKeyPrevention() {
        document.addEventListener('keydown', function(ev) {
            if (ev.key === 'Enter' && ev.target && ev.target.closest && ev.target.closest('.tags-field-container input')) {
                ev.preventDefault();
                // Allow event to bubble to tags fieldtype handler
            }
        }, true);
    }

    /**
     * Initialize fieldtypes
     */
    function initFieldtypes() {
        // Trigger initialization for each fieldtype
        const fieldInputs = document.querySelectorAll('[data-fieldtype]');
        fieldInputs.forEach(function(input) {
            const fieldtype = input.getAttribute('data-fieldtype');
            const fieldName = input.name || input.id;
            
            // Skip generic dispatch for complex fieldtypes; they have explicit init below
            if (['editor', 'media', 'relation', 'dynamicitems', 'tags'].includes(fieldtype)) {
                return;
            }
            
            // Dispatch custom event for fieldtype initialization
            const initEvent = new CustomEvent('fieldtype:init', {
                detail: {
                    fieldtype: fieldtype,
                    fieldName: fieldName,
                    element: input
                }
            });
            document.dispatchEvent(initEvent);
            
            // Also try calling init function if it exists
            const initFnName = 'init' + fieldtype.charAt(0).toUpperCase() + fieldtype.slice(1) + 'Field';
            if (typeof window[initFnName] === 'function') {
                window[initFnName](input);
            }
        });

        // Initialize legacy multi-mode editor fieldtypes (not ContentEditor)
        document.querySelectorAll('.editor-field').forEach(function(wrap) {
            if (wrap.querySelector('.content-editor-wrapper')) {
                return;
            }
            if (!wrap.querySelector('.ed-advanced') && !wrap.querySelector('.ed-wysiwyg') && !wrap.querySelector('.ed-html')) {
                return;
            }

            const evt = new CustomEvent('fieldtype:init', { 
                detail: { fieldtype: 'editor', element: wrap } 
            });
            document.dispatchEvent(evt);
            
            // Post-init value restore for legacy Advanced mode surfaces
            const hidden = wrap.querySelector('input[type="hidden"][id$="_value"]');
            const adv = wrap.querySelector('.ed-advanced');
            const isAdvancedActive = adv && (adv.style.display === 'block' || adv.style.display === '');
            const initialRaw = wrap.getAttribute('data-initial-value') || '';
            
            if (hidden && !hidden.value && initialRaw) {
                const ta0 = document.createElement('textarea');
                ta0.innerHTML = initialRaw;
                hidden.value = ta0.value || '';
            }

            if (hidden && isAdvancedActive && (hidden.value || initialRaw)) {
                const decode = function(s) {
                    const ta = document.createElement('textarea');
                    ta.innerHTML = s || '';
                    return ta.value;
                };
                const val = decode(hidden.value || initialRaw || '');
                
                const contentEl = wrap.querySelector('.ed-advanced .advanced-content');
                if (contentEl) {
                    contentEl.innerHTML = val;
                } else if (adv) {
                    setTimeout(function() {
                        const contentEl2 = wrap.querySelector('.ed-advanced .advanced-content');
                        if (contentEl2) {
                            contentEl2.innerHTML = val;
                        }
                    }, 100);
                }
            }
            
            // Set up continuous sync for Advanced mode to keep hidden input updated
            // This ensures content is always synced, not just on form submit
            const setupContinuousSync = function() {
                const advContentEl = wrap.querySelector('.ed-advanced .advanced-content');
                if (!advContentEl) {
                    // Also try finding it directly in Advanced pane
                    const advPane = wrap.querySelector('.ed-advanced');
                    if (advPane) {
                        // Advanced mode might create content directly in .ed-advanced
                        const contentEl = advPane.querySelector('.advanced-content') || advPane;
                        if (contentEl && hidden) {
                            // Use MutationObserver to watch for content changes
                            const observer = new MutationObserver(function() {
                                const content = contentEl.innerHTML || '';
                                if (hidden.value !== content) {
                                    hidden.value = content;
                                }
                            });
                            
                            observer.observe(contentEl, {
                                childList: true,
                                subtree: true,
                                characterData: true
                            });
                            
                            // Also listen to input events as a backup
                            contentEl.addEventListener('input', function() {
                                hidden.value = contentEl.innerHTML || '';
                            });
                            
                            // Also listen to keyup for immediate feedback
                            contentEl.addEventListener('keyup', function() {
                                hidden.value = contentEl.innerHTML || '';
                            });
                            
                            // Store observer on wrapper for cleanup if needed
                            wrap._editorSyncObserver = observer;
                            return true;
                        }
                    }
                    return false;
                } else if (hidden) {
                    // Use MutationObserver to watch for content changes
                    const observer = new MutationObserver(function() {
                        const content = advContentEl.innerHTML || '';
                        if (hidden.value !== content) {
                            hidden.value = content;
                        }
                    });
                    
                    observer.observe(advContentEl, {
                        childList: true,
                        subtree: true,
                        characterData: true
                    });
                    
                    // Also listen to input events as a backup
                    advContentEl.addEventListener('input', function() {
                        hidden.value = advContentEl.innerHTML || '';
                    });
                    
                    // Also listen to keyup for immediate feedback
                    advContentEl.addEventListener('keyup', function() {
                        hidden.value = advContentEl.innerHTML || '';
                    });
                    
                    // Store observer on wrapper for cleanup if needed
                    wrap._editorSyncObserver = observer;
                    return true;
                }
                return false;
            };
            
            // Wait for Advanced content element to exist, then set up sync
            let syncAttempts = 0;
            const syncInterval = setInterval(function() {
                syncAttempts++;
                if (setupContinuousSync()) {
                    clearInterval(syncInterval);
                } else if (syncAttempts > 50) { // 5 seconds max wait
                    clearInterval(syncInterval);
                }
            }, 100);

            // As a final safety net, periodically mirror Advanced HTML into hidden input
            // This covers cases where Advanced re-renders and detaches observers
            const safetyMirror = setInterval(function(){
                if (!hidden) return;
                const advPane = wrap.querySelector('.ed-advanced');
                if (!advPane) return;
                const contentEl = advPane.querySelector('.advanced-content') || advPane;
                if (!contentEl) return;
                const html = contentEl.innerHTML || '';
                if (hidden.value !== html) hidden.value = html;
            }, 300);
            // Store for potential cleanup (not strictly necessary in MPA)
            wrap._editorSafetyMirror = safetyMirror;
        });

        document.querySelectorAll('.file-field').forEach(function(wrap) {
            if (typeof window.initFileField === 'function') {
                window.initFileField(wrap);
            }
        });

        // Initialize Media fieldtypes
        document.querySelectorAll('.media-field').forEach(function(wrap) {
            const name = wrap.id.replace('field_', '');
            if (typeof window.initMediaField === 'function') {
                window.initMediaField(name);
            }
            const evt = new CustomEvent('fieldtype:init', { 
                detail: { fieldtype: 'media', fieldName: name, element: wrap } 
            });
            document.dispatchEvent(evt);
        });

        // Initialize Relation fieldtypes
        document.querySelectorAll('.relation-field').forEach(function(wrap) {
            const name = (wrap.id || '').replace('relation_field_', '');
            if (typeof window.initRelationField === 'function') {
                window.initRelationField(name);
            }
            const evt = new CustomEvent('fieldtype:init', { 
                detail: { fieldtype: 'relation', fieldName: name, element: wrap } 
            });
            document.dispatchEvent(evt);
        });

        // Initialize Tags fieldtypes
        document.querySelectorAll('.tags-field-container').forEach(function(wrap) {
            const evt = new CustomEvent('fieldtype:init', { 
                detail: { fieldtype: 'tags', element: wrap } 
            });
            document.dispatchEvent(evt);
            if (window.HaruFieldtypes && window.HaruFieldtypes['tags'] && typeof window.HaruFieldtypes['tags'].init === 'function') {
                window.HaruFieldtypes['tags'].init(wrap);
            }
        });

        // Initialize DynamicItems (if provided by fieldtype bundle)
        if (typeof window.initializeAllDynamicItemsFields === 'function') {
            try {
                window.initializeAllDynamicItemsFields();
            } catch (err) {
                console.error('DynamicItems init failed:', err);
            }
        }
    }

    /**
     * Dynamic Items structure is shared across language tabs; only block values differ.
     */
    function initMultilangDynamicItems() {
        const defaultLang = document.querySelector('.language-tab-btn.active')?.dataset.lang || '';
        document.querySelectorAll('.entry-language-tabs').forEach(function(container) {
            const tabs = container.querySelectorAll('.language-tab-content');
            if (tabs.length < 2) {
                return;
            }

            tabs.forEach(function(tab) {
                const isOwnerTab = tab.dataset.lang === defaultLang;
                tab.querySelectorAll('.block-field').forEach(function(field) {
                    if (isOwnerTab) {
                        field.setAttribute('data-dynamicitems-owner', '1');
                        field.removeAttribute('data-dynamicitems-follower');
                        return;
                    }

                    field.setAttribute('data-dynamicitems-follower', '1');
                    field.removeAttribute('data-dynamicitems-owner');
                    field.querySelectorAll('.block-controls').forEach(function(el) {
                        el.style.display = 'none';
                    });
                    field.querySelectorAll('[data-dynamicitems-action="edit-block"], [data-dynamicitems-action="remove-block"]').forEach(function(btn) {
                        btn.style.display = 'none';
                    });
                });
            });
        });

        const dynamicItems = window.HaruFieldtypes && window.HaruFieldtypes.dynamicitems;
        if (!dynamicItems || typeof dynamicItems.syncMultilangBlocks !== 'function') {
            return;
        }

        // Sync block structure after fieldtypes load values from per-language hidden inputs.
        window.setTimeout(function() {
            document.querySelectorAll('.block-field[data-dynamicitems-owner="1"]').forEach(function(field) {
                const fieldName = field.id.replace(/^field_/, '');
                dynamicItems.syncMultilangBlocks(fieldName);
            });
        }, 0);
    }

    /**
     * Initialize language tabs (one entry, nested lang fields).
     */
    function initLanguageTabs() {
        const languageTabBtns = document.querySelectorAll('.language-tab-btn');
        const languageTabContents = document.querySelectorAll('.language-tab-content');
        
        languageTabBtns.forEach(btn => {
            btn.addEventListener('click', async function () {
                const langCode = this.dataset.lang;
                
                // Update buttons
                languageTabBtns.forEach(b => {
                    b.classList.remove('active');
                    b.setAttribute('aria-selected', 'false');
                });
                this.classList.add('active');
                this.setAttribute('aria-selected', 'true');
                
                // Update content
                languageTabContents.forEach(content => {
                    content.classList.toggle('active', content.dataset.lang === langCode);
                });
            });
        });
    }

    /**
     * Main initialization
     */
    function init() {
        const form = document.getElementById('entry-form');
        initKnownEntryId(form);
        initSlugGeneration();
        initFormSubmission();
        initEntryActionButtons();
        initTagsEnterKeyPrevention();
        initMultilangDynamicItems();
        initFieldtypes();
        initScheduledPublishing();
        initVersionHistory();
        initApprovalWorkflow();
        initLanguageTabs();
    }

    // Initialize when DOM is ready
    if (document.readyState === 'loading') {
        document.addEventListener('DOMContentLoaded', init);
    } else {
        // DOM already loaded
        init();
    }

})();

