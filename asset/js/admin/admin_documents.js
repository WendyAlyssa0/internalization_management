/* Script for admin/admin_documents.php */
(function () {
const DOCS_CSRF = window.DOCUMENTS_DATA.DOCS_CSRF;
const DOCS_CAN_REVIEW = window.DOCUMENTS_DATA.DOCS_CAN_REVIEW;

let pendingAction = null;
let pendingId     = null;
let pendingSource = 'document';
let pendingHref   = null;
let isSubmitting  = false;

const ACTION_CONFIG = {
    view: {
        title:     'View Document',
        heading:   'Open this document?',
        message:   'The document will open in a new tab.',
        icon:      'fa-solid fa-eye',
        iconColor: '#1d3f93',
        wrapClass: 'confirm-icon-wrap--view',
        btnClass:  'btn-action--view',
        btnIcon:   'fa-solid fa-arrow-up-right-from-square',
        btnLabel:  'Open',
        endpoint:  null
    },
    approve: {
        title:     'Approve Document',
        heading:   'Approve this document?',
        message:   'This will mark the document as approved and notify the uploader.',
        icon:      'fa-solid fa-circle-check',
        iconColor: '#15803d',
        wrapClass: 'confirm-icon-wrap--approve',
        btnClass:  'btn-action--approve',
        btnIcon:   'fa-solid fa-check',
        btnLabel:  'Approve',
        endpoint:  './admin_document_approve.php'
    },
    reject: {
        title:     'Mark as Incomplete',
        heading:   'Return this document to the applicant?',
        message:   'The applicant sees it as "Incomplete – please comply" together with your feedback below.',
        icon:      'fa-solid fa-circle-xmark',
        iconColor: '#b91c1c',
        wrapClass: 'confirm-icon-wrap--reject',
        btnClass:  'btn-action--reject',
        btnIcon:   'fa-solid fa-xmark',
        btnLabel:  'Mark incomplete',
        endpoint:  './admin_document_reject.php'
    },
    delete: {
        title:     'Delete Document',
        heading:   'Delete this document?',
        message:   'This action is permanent and cannot be undone. The file will be removed.',
        icon:      'fa-solid fa-trash',
        iconColor: '#b91c1c',
        wrapClass: 'confirm-icon-wrap--delete',
        btnClass:  'btn-action--delete',
        btnIcon:   'fa-solid fa-trash',
        btnLabel:  'Delete',
        endpoint:  './admin_document_delete.php'
    }
};

function confirmAction(action, id, source = 'document', href = null) {
    const c = ACTION_CONFIG[action];
    if (!c) return;
    if ((action === 'approve' || action === 'reject') && !isViewed(source + ':' + id)) {
        AdminWin.error('Open and check the document first, then approve it or mark it incomplete.');
        return;
    }

    pendingAction = action;
    pendingId     = id;
    pendingSource = source;
    pendingHref   = href;
    isSubmitting  = false;

    /* Approve and Delete: the same question window as the other pages. Mark incomplete has its own, with the note. */
    if (action === 'approve' || action === 'delete') {
        AdminWin.ask(c.heading, { text: action === 'approve' ? 'The applicant gets a notice.' : 'The file is removed. You cannot get it back.', icon: action === 'approve' ? 'fa-check' : 'fa-trash', yes: c.btnLabel })
            .then(yes => { if (yes) executeAction(); });
        return;
    }

    document.getElementById('confirm-title').textContent   = c.title;
    document.getElementById('confirm-heading').textContent = c.heading;
    document.getElementById('confirm-message').textContent = c.message;

    const iconEl = document.getElementById('confirm-icon');
    iconEl.className   = c.icon;
    iconEl.style.color = c.iconColor;

    document.getElementById('confirm-icon-wrap').className =
        'confirm-icon-wrap ' + c.wrapClass;

    const btn = document.getElementById('confirm-btn');
    btn.className = 'btn-action ' + c.btnClass;
    btn.disabled  = false;

    document.getElementById('confirm-btn-icon').className = c.btnIcon;
    document.getElementById('confirm-btn-label').textContent = c.btnLabel;

    const remarkWrap = document.getElementById('remark-wrap');
    remarkWrap.style.display = action === 'reject' ? '' : 'none';
    document.getElementById('remark-input').value = action === 'reject' ? 'Incomplete – please comply.' : '';

    document.getElementById('confirmModal').classList.add('open');
    (action === 'reject' ? document.getElementById('remark-input') : btn).focus();
}

function closeConfirm() {
    document.getElementById('confirmModal').classList.remove('open');
    pendingAction = null;
    pendingId     = null;
    pendingSource = 'document';
    pendingHref   = null;
    isSubmitting  = false;
}

function closeConfirmOutside(e) {
    if (e.target.id === 'confirmModal') closeConfirm();
}

document.addEventListener('keydown', function (e) {
    if (e.key !== 'Escape') return;
    if (document.getElementById('confirmModal').classList.contains('open')) closeConfirm();
    else closeReview();
});

function executeAction() {
    if (isSubmitting || !pendingAction || pendingId === null) return;

    const cfg = ACTION_CONFIG[pendingAction];

    /* View: no AJAX call, just open the file in a new tab */
    if (pendingAction === 'view') {
        if (pendingHref) window.open(pendingHref, '_blank', 'noopener');
        closeConfirm();
        return;
    }

    if (!cfg.endpoint) return;

    isSubmitting = true;
    const btn = document.getElementById('confirm-btn');
    const labelEl = document.getElementById('confirm-btn-label');
    const originalLabel = labelEl.textContent;
    btn.disabled = true;
    labelEl.textContent = 'Working…';

    const formData = new FormData();
    formData.append('id', pendingId);
    formData.append('csrf_token', DOCS_CSRF);
    formData.append('source', pendingSource);
    if (pendingAction === 'reject') formData.append('remark', document.getElementById('remark-input').value.trim());

    fetch(cfg.endpoint, {
        method: 'POST',
        body: formData,
        headers: { 'X-Requested-With': 'XMLHttpRequest' }
    })
    .then(async r => {
        const text = await r.text();
        let data;
        try { data = JSON.parse(text); }
        catch { throw new Error('Invalid server response'); }
        if (!r.ok) throw new Error(data.message || 'Request failed (' + r.status + ')');
        return data;
    })
    .then(data => {
        if (data.success) {
            AdminWin.say('success', { approve: 'The document is approved.', reject: 'The document is marked incomplete. The applicant can see your note.', delete: 'The document is deleted.' }[pendingAction] || data.message);
            location.reload();
        } else {
            AdminWin.error(data.message || 'Action failed');
            btn.disabled = false;
            labelEl.textContent = originalLabel;
            isSubmitting = false;
        }
    })
    .catch(err => {
        AdminWin.error(err.message || 'Server error.');
        btn.disabled = false;
        labelEl.textContent = originalLabel;
        isSubmitting = false;
    });
}

/* Debounced search → reload with ?search= */
let searchTimer;
const searchInput = document.getElementById('searchInput');
if (searchInput) {
    searchInput.addEventListener('input', function () {
        clearTimeout(searchTimer);
        searchTimer = setTimeout(() => {
            const url = new URL(window.location.href);
            url.searchParams.set('search', searchInput.value.trim());
            url.searchParams.delete('p');
            window.location.href = url.toString();
        }, 400);
    });
}

/* ---------- Viewed-first review ----------
   Approve / Mark incomplete unlock only after the reviewer has opened the file.
   Remembered for this browser tab, so a page reload keeps it. */
const VIEWED_KEY = 'docsViewedFiles';
let viewed = {};
try { viewed = JSON.parse(sessionStorage.getItem(VIEWED_KEY) || '{}') || {}; } catch (e) { viewed = {}; }
function isViewed(key) { return !!viewed[key]; }
function unlockRow(key) {
    document.querySelectorAll('[data-review-key]').forEach(b => {
        if (b.getAttribute('data-review-key') !== key) return;
        b.disabled = false;
        b.title = b.dataset.titleReady || b.title;
    });
}
function markViewed(key) {
    viewed[key] = 1;
    try { sessionStorage.setItem(VIEWED_KEY, JSON.stringify(viewed)); } catch (e) {}
    unlockRow(key);
    syncReviewButtons();
}
Object.keys(viewed).forEach(unlockRow);

const reviewModal = document.getElementById('docReviewModal');
let current = null;

function syncReviewButtons() {
    const show = !!current && DOCS_CAN_REVIEW && current.status === 'pending';
    const ready = show && isViewed(current.key);
    ['review-approve', 'review-reject'].forEach(id => {
        const b = document.getElementById(id);
        b.hidden = !show;
        b.disabled = !ready;
        b.title = ready ? '' : 'Open the document first';
    });
}

function openReview(btn) {
    const d = btn.dataset;
    current = { id: Number(d.id), source: d.source, href: d.href, status: d.status, key: d.source + ':' + d.id };
    document.getElementById('review-title').textContent = d.title || 'Review document';
    document.getElementById('review-sub').textContent = 'Uploaded by ' + (d.uploader || 'Unknown') + ' · Status: ' + (d.status || 'pending');
    document.getElementById('review-open').href = d.href;

    const box = document.getElementById('review-preview');
    const note = document.getElementById('review-note');
    box.replaceChildren();
    const type = (d.type || '').toLowerCase();
    if (['jpg', 'jpeg', 'png', 'gif', 'webp'].includes(type)) {
        const img = document.createElement('img');
        img.src = d.href; img.alt = d.title || 'Document';
        box.append(img);
        note.textContent = 'Check the image, then approve it or mark it incomplete.';
        markViewed(current.key);
    } else if (type === 'pdf') {
        const frame = document.createElement('iframe');
        frame.src = d.href; frame.title = d.title || 'Document';
        box.append(frame);
        note.textContent = 'If the PDF does not show here, use "Open in new tab".';
        markViewed(current.key);
    } else {
        const empty = document.createElement('div');
        empty.className = 'review-empty';
        empty.innerHTML = '<i class="fa fa-file-lines"></i>This file type cannot be previewed here.<br>Click <b>Open in new tab</b> to check it.';
        box.append(empty);
        note.textContent = 'Approve and Mark incomplete unlock after you open the file.';
    }
    if (d.missing === '1') {
        note.textContent = 'Warning: this file was not found in the uploads folder. If nothing shows, ask the applicant to upload it again.';
    }
    syncReviewButtons();
    reviewModal.classList.add('open');
}

function closeReview() {
    reviewModal.classList.remove('open');
    document.getElementById('review-preview').replaceChildren(); // stop loading the file
    current = null;
}

document.getElementById('review-open').addEventListener('click', () => { if (current) markViewed(current.key); });
reviewModal.querySelectorAll('[data-review-close]').forEach(b => b.addEventListener('click', closeReview));
reviewModal.addEventListener('click', e => { if (e.target === reviewModal) closeReview(); });
document.getElementById('review-approve').addEventListener('click', () => {
    if (!current) return; const c = current; closeReview(); confirmAction('approve', c.id, c.source);
});
document.getElementById('review-reject').addEventListener('click', () => {
    if (!current) return; const c = current; closeReview(); confirmAction('reject', c.id, c.source);
});
const docsBody = document.getElementById('docsTableBody');
if (docsBody) docsBody.addEventListener('click', e => {
    const b = e.target.closest('[data-doc-view]');
    if (b && !b.disabled) openReview(b);
});

/* the page's buttons call these names; unique so no other dashboard script can replace them */
window.docsConfirmAction       = confirmAction;
window.docsCloseConfirm        = closeConfirm;
window.docsCloseConfirmOutside = closeConfirmOutside;
window.docsExecuteAction       = executeAction;
})();
