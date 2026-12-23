/* Script for admin/applications.php */
(function () {
    /* Search: debounced submit of the filter form */
    var searchInput = document.getElementById('searchInput');
    var searchTimer;
    if (searchInput) {
        searchInput.addEventListener('input', function () {
            clearTimeout(searchTimer);
            searchTimer = setTimeout(function () {
                document.getElementById('filterForm').submit();
            }, 400);
        });
    }

    /* S23: changing the campus resets the degree program and reloads its list */
    var campusFilter = document.getElementById('campusFilter');
    if (campusFilter) {
        campusFilter.addEventListener('change', function () {
            var degree = document.querySelector('select[name="degree_program"]');
            if (degree) degree.value = '';
            document.getElementById('filterForm').submit();
        });
    }

    /* View modal */
    window.appsOpenModal = function (data) {
        try {
            if (!data) return;
            data = (typeof data === 'string') ? JSON.parse(data) : data;
            var fmt = function (v) { return (v !== null && v !== undefined && v !== '') ? v : '—'; };
            var fmtDate = function (v) {
                if (!v) return '—';
                var d = new Date(String(v).replace(' ', 'T'));
                return isNaN(d) ? String(v) : d.toLocaleDateString('en-US', { year: 'numeric', month: 'short', day: 'numeric' });
            };
            var statusHtml = function (status) {
                if (!status) return '—';
                var cls = String(status).toLowerCase().replace(/[^a-z0-9]+/g, '_');
                var safe = String(status).replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;').replace(/"/g, '&quot;');
                return '<span class="status-badge status-' + cls + '">' + safe + '</span>';
            };
            document.getElementById('m-name').textContent         = fmt(data.applicant_name);
            document.getElementById('m-email').textContent        = fmt(data.applicant_email);
            document.getElementById('m-program').textContent      = fmt(data.program);
            document.getElementById('m-department').textContent   = fmt(data.degree_program);
            document.getElementById('m-mobility').textContent     = fmt(data.mobility_type);
            document.getElementById('m-institution').textContent  = fmt(data.institution);
            document.getElementById('m-country').textContent      = fmt(data.country);
            document.getElementById('m-status').innerHTML         = statusHtml(data.status);
            document.getElementById('m-docs-status').innerHTML    = statusHtml(data.documents_status);
            document.getElementById('m-created').textContent      = fmtDate(data.created_at);
            document.getElementById('m-reviewed').textContent     = fmtDate(data.reviewed_at);
            document.getElementById('m-semester').textContent     = fmt(data.semester);
            document.getElementById('m-school-year').textContent  = fmt(data.school_year);
            document.getElementById('m-reason').textContent       = fmt(data.reason);
            document.getElementById('m-passport').textContent = fmt(data.passport);
            var matBox = document.getElementById('m-materials');
            matBox.textContent = '';
            if (!data.materials || !data.materials.length) {
                matBox.textContent = '—';
            } else {
                data.materials.forEach(function (m) {
                    var row = document.createElement('div');
                    var label = (m.name || 'Document') + ' (' + (m.status || 'pending') + ')';
                    if (m.href) {
                        var a = document.createElement('a');
                        a.href = m.href; a.target = '_blank'; a.rel = 'noopener';
                        a.textContent = label;
                        row.appendChild(a);
                    } else {
                        row.textContent = label;
                    }
                    matBox.appendChild(row);
                });
            }
            document.getElementById('appModal').classList.add('open');
            document.body.style.overflow = 'hidden';
        } catch (err) { console.error('Modal error:', err); appsShowToast('error', 'Could not open this application.'); }
    };


    document.getElementById('tableBody').addEventListener('click', function (e) {
        var btn = e.target.closest('.view-btn[data-app]');
        if (!btn) return;
        var data;
        try { data = JSON.parse(btn.getAttribute('data-app') || '{}'); }
        catch (err) { console.error('Bad application data', err); appsShowToast('error', 'Could not open this application.'); return; }
        window.appsOpenModal(data);
    });

    window.appsCloseModal = function () {
        document.getElementById('appModal').classList.remove('open');
        document.body.style.overflow = '';
    };
    window.appsCloseModalOutside = function (e) {
        if (e.target.id === 'appModal') appsCloseModal();
    };

    /* Confirm modal */
    var pendingAction = null;
    var pendingId = null;

    var actionConfig = {
        approve: { title: 'Approve Application', message: 'Approve this application? The applicant is notified right away and their document checklist opens.', icon: '<i class="fa fa-check-circle" style="color:#15803d;font-size:2.2rem;"></i>', btnLabel: 'Yes, Approve', btnClass: 'btn-submit is-success' },
        reject:  { title: 'Reject Application',  message: 'Reject this application? The applicant is notified and document submission stays closed.',  icon: '<i class="fa fa-times-circle" style="color:#b91c1c;font-size:2.2rem;"></i>', btnLabel: 'Yes, Reject',  btnClass: 'btn-submit is-danger' },
    };

    window.appsConfirmAction = function (action, id) {
        var cfg = actionConfig[action]; if (!cfg) return;
        pendingAction = action; pendingId = id;
        document.getElementById('confirm-title').textContent = cfg.title;
        document.getElementById('confirm-message').textContent = cfg.message;
        document.getElementById('confirm-icon').innerHTML = cfg.icon;
        var btn = document.getElementById('confirm-btn');
        btn.textContent = cfg.btnLabel;
        btn.className = cfg.btnClass;
        btn.disabled = false;
        document.getElementById('confirmModal').classList.add('open');
        document.body.style.overflow = 'hidden';
    };

    window.appsCloseConfirm = function () {
        document.getElementById('confirmModal').classList.remove('open');
        document.body.style.overflow = '';
        pendingAction = null; pendingId = null;
    };
    window.appsCloseConfirmOutside = function (e) {
        if (e.target.id === 'confirmModal') appsCloseConfirm();
    };

    window.appsExecuteAction = function () {
        if (!pendingAction || !pendingId) return;
        var btn = document.getElementById('confirm-btn');
        btn.disabled = true; btn.textContent = 'Processing...';
        var routeMap = { approve: 'application_approve.php', reject: 'application_reject.php' };
        var fd = new FormData();
        fd.append('id', pendingId);
        fd.append('csrf_token', window.APPLICATIONS_DATA.csrfToken);
        fetch(routeMap[pendingAction], { method: 'POST', body: fd })
            .then(function (res) { return res.text().then(function (t) { try { return JSON.parse(t); } catch (e) { throw new Error('Invalid server response'); } }); })
            .then(function (data) {
                appsCloseConfirm();
                appsShowToast(data.success ? 'success' : 'error', data.message || 'Unknown response');
                if (data.success) setTimeout(function () { window.location.reload(); }, 1000);
            })
            .catch(function (err) { console.error(err); appsCloseConfirm(); appsShowToast('error', 'Server error. Please try again.'); });
    };

    /* Toast */
    window.appsShowToast = function (type, message) {
        var existing = document.querySelector('.toast');
        if (existing) existing.remove();
        var toast = document.createElement('div');
        toast.className = 'toast toast--' + type;
        toast.innerHTML = '<i class="fa fa-' + (type === 'success' ? 'check-circle' : 'exclamation-circle') + '"></i><span></span>';
        toast.querySelector('span').textContent = message;
        document.body.appendChild(toast);
        requestAnimationFrame(function () { toast.classList.add('toast--show'); });
        setTimeout(function () {
            toast.classList.remove('toast--show');
            setTimeout(function () { toast.remove(); }, 300);
        }, 3000);
    };

    /* ESC closes both */
    document.addEventListener('keydown', function (e) {
        if (e.key !== 'Escape') return;
        appsCloseModal(); appsCloseConfirm();
    });
})();
