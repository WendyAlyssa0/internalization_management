/* Script for admin/admin_student_management.php */
(function () {
    /* Search: debounced submit of the filter form (same as Applications) */
    var searchInput = document.getElementById('searchInput'), timer;
    if (searchInput) searchInput.addEventListener('input', function () {
        clearTimeout(timer);
        timer = setTimeout(function () { document.getElementById('filterForm').submit(); }, 400);
    });

    var modal = document.getElementById('studentModal');
    var fmt = function (v) { return (v !== null && v !== undefined && v !== '') ? String(v) : '—'; };
    var fmtDate = function (v) {
        if (!v) return '—';
        var d = new Date(String(v).replace(' ', 'T'));
        return isNaN(d) ? String(v) : d.toLocaleDateString('en-US', { year: 'numeric', month: 'short', day: 'numeric' });
    };
    var badge = function (el, value, cls) {
        el.textContent = '';
        if (!value) { el.textContent = '—'; return; }
        var s = document.createElement('span');
        s.className = 'status-badge ' + (cls || 'status-' + String(value).toLowerCase().replace(/[^a-z0-9]+/g, '_'));
        s.textContent = String(value).charAt(0).toUpperCase() + String(value).slice(1);
        el.appendChild(s);
    };
    var set = function (id, v) { document.getElementById(id).textContent = fmt(v); };

    function open(data) {
        set('m-header-name', data.student_name); set('m-header-email', data.student_email);
        set('m-name', data.student_name); set('m-email', data.student_email);
        set('m-program', data.program); set('m-department', data.department);
        set('m-mobility-program', data.mobility_program ? String(data.mobility_program).replace(/\b\w/g, function (c) { return c.toUpperCase(); }) : '');
        badge(document.getElementById('m-mobility'), data.mobility_type, 'status-submitted');
        set('m-institution', data.institution); set('m-country', data.country);
        badge(document.getElementById('m-docs'), data.documents_status);
        document.getElementById('m-created').textContent = fmtDate(data.created_at);
        document.getElementById('m-reviewed').textContent = fmtDate(data.reviewed_at);
        badge(document.getElementById('m-status'), data.status);
        modal.classList.add('open');
        document.body.style.overflow = 'hidden';
    }
    function close() { modal.classList.remove('open'); document.body.style.overflow = ''; }

    document.getElementById('tableBody').addEventListener('click', function (e) {
        var btn = e.target.closest('.view-btn[data-student]');
        if (!btn) return;
        try { open(JSON.parse(btn.getAttribute('data-student') || '{}')); } catch (err) { console.error(err); }
    });
    modal.addEventListener('click', function (e) { if (e.target === modal || e.target.closest('[data-close]')) close(); });
    document.addEventListener('keydown', function (e) { if (e.key === 'Escape') close(); });
})();
