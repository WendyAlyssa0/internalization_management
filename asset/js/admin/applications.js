/* Script for admin/applications.php */
(function () {
    var data = window.APPLICATIONS_DATA || {};
    var form = document.getElementById('filterForm');
    var el = function (id) { return document.getElementById(id); };

    /* ---------- Search and filters ---------- */
    var search = el('searchInput'), timer;
    search.addEventListener('input', function () {
        clearTimeout(timer);
        timer = setTimeout(function () { form.submit(); }, 700);
    });
    if (search.value && !data.open) {                  // keep typing after the list reloads
        search.focus({ preventScroll: true });
        search.setSelectionRange(search.value.length, search.value.length);
    }
    el('campusFilter').addEventListener('change', function () {   // each campus has its own degree programs
        form.elements.degree_program.value = '';
        form.submit();
    });

    /* ---------- Windows: open, close, keep the keyboard inside ---------- */
    var details = el('appModal'), confirmBox = el('confirmModal'), lastButton = null;
    function show(win, focusOn) { win.classList.add('open'); document.body.style.overflow = 'hidden'; focusOn.focus(); }
    function hide(win) {
        if (!win.classList.contains('open')) return;
        win.classList.remove('open');
        if (!document.querySelector('.u-win.open')) document.body.style.overflow = '';
        var back = win === confirmBox ? (details.classList.contains('open') ? details.querySelector('.u-x') : lastButton) : lastButton;
        if (back) back.focus();
    }
    [[details, '[data-close]'], [confirmBox, '[data-cancel]']].forEach(function (pair) {
        pair[0].addEventListener('click', function (e) { if (e.target === pair[0] || e.target.closest(pair[1])) hide(pair[0]); });
        pair[0].addEventListener('keydown', function (e) {
            if (e.key !== 'Tab') return;
            var items = Array.prototype.filter.call(pair[0].querySelectorAll('a[href], button'), function (x) { return x.offsetParent && !x.disabled; });
            var first = items[0], last = items[items.length - 1];
            if (e.shiftKey && document.activeElement === first) { e.preventDefault(); last.focus(); }
            else if (!e.shiftKey && document.activeElement === last) { e.preventDefault(); first.focus(); }
        });
    });
    document.addEventListener('keydown', function (e) {
        if (e.key === 'Escape') hide(confirmBox.classList.contains('open') ? confirmBox : details);
    });

    /* ---------- One application ---------- */
    var current = null;
    function text(id, value) { el(id).textContent = (value === null || value === undefined || value === '') ? 'Not given' : value; }
    function date(value) {
        if (!value) return '';
        var d = new Date(String(value).replace(' ', 'T'));
        return isNaN(d) ? String(value) : d.toLocaleDateString('en-US', { year: 'numeric', month: 'short', day: 'numeric' });
    }
    function tag(id, label, cls) {
        var span = document.createElement('span');
        span.className = 'u-tag ' + (cls || '');
        span.textContent = label;
        el(id).replaceChildren(span);
    }
    function openApplication(a) {
        current = a;
        text('m-name', a.applicant_name);
        text('m-email', a.applicant_email);
        text('m-program', a.program);
        text('m-department', a.degree_program);
        text('m-mobility', a.mobility_type);
        text('m-institution', a.institution);
        text('m-country', a.country);
        text('m-created', date(a.created_at));
        text('m-reviewed', date(a.reviewed_at) || 'Not yet');
        text('m-semester', a.semester);
        text('m-school-year', a.school_year);
        text('m-reason', a.reason);
        text('m-passport', a.passport);
        tag('m-status', a.status_label, a.status_class);
        tag('m-docs-status', a.docs_label, a.docs_class);

        var files = el('m-materials');
        files.textContent = a.materials && a.materials.length ? '' : 'None';
        (a.materials || []).forEach(function (m) {
            var row = document.createElement('div');
            var item = document.createElement(m.href ? 'a' : 'span');
            item.textContent = m.name || 'Document';
            if (m.href) { item.href = m.href; item.target = '_blank'; item.rel = 'noopener'; }
            row.append(item, ' (' + (m.status || 'pending') + ')');
            files.appendChild(row);
        });

        el('m-approve').hidden = el('m-reject').hidden = !a.can_decide;
        el('m-close').hidden = !!a.can_decide;
        el('m-docs-link').hidden = !a.docs_open;
        el('m-docs-link').href = '?page=documents&application_id=' + encodeURIComponent(a.id);
        details.querySelector('.u-win-in').scrollTop = 0;
        show(details, details.querySelector('.u-x'));
    }
    var table = el('tableBody');
    if (table) {
        table.addEventListener('click', function (e) {
            var button = e.target.closest('.view-btn');
            if (!button) return;
            lastButton = button;
            try { openApplication(JSON.parse(button.dataset.app)); }
            catch (err) { console.error(err); toast('error', 'Could not open this application.'); }
        });
        /* sent here by the Dashboard */
        var sent = data.open && table.querySelector('.view-btn[data-id="' + data.open + '"]');
        if (sent) sent.click();
    }

    /* ---------- Approve or not approve ---------- */
    var actions = {
        approve: { title: 'Approve this application?', message: ' will get a message, and can start sending documents.', button: 'Yes, approve', cls: 'u-btn is-ok', url: 'application_approve.php' },
        reject:  { title: 'Not approve this application?', message: ' will get a message. Sending documents stays closed.', button: 'Yes, not approve', cls: 'u-btn is-danger', url: 'application_reject.php' }
    };
    var chosen = null, yes = el('confirm-btn');
    function ask(name) {
        chosen = actions[name];
        el('confirm-title').textContent = chosen.title;
        el('confirm-message').textContent = (current.applicant_name || 'The applicant') + chosen.message;
        yes.textContent = chosen.button;
        yes.className = chosen.cls;
        yes.disabled = false;
        show(confirmBox, yes);
    }
    el('m-approve').addEventListener('click', function () { ask('approve'); });
    el('m-reject').addEventListener('click', function () { ask('reject'); });
    yes.addEventListener('click', function () {
        if (!chosen || !current) return;
        yes.disabled = true;
        yes.textContent = 'Saving...';
        var body = new FormData();
        body.append('id', current.id);
        body.append('csrf_token', data.csrfToken);
        fetch(chosen.url, { method: 'POST', body: body })
            .then(function (res) { return res.json(); })
            .then(function (reply) {
                hide(confirmBox); hide(details);
                toast(reply.success ? 'success' : 'error', reply.message || 'Something went wrong. Please try again.');
                if (reply.success) setTimeout(function () {
                    var url = new URL(location.href);
                    url.searchParams.delete('open');       // do not open it again
                    location.replace(url);
                }, 1000);
            })
            .catch(function (err) {
                console.error(err);
                hide(confirmBox);
                toast('error', 'The server did not answer. Please try again.');
            });
    });

    /* ---------- Short message at the bottom ---------- */
    function toast(type, message) {
        var old = document.querySelector('.u-toast');
        if (old) old.remove();
        var box = document.createElement('div');
        box.className = 'u-toast is-' + type;
        box.setAttribute('role', 'status');
        box.textContent = message;
        document.body.appendChild(box);
        setTimeout(function () { box.remove(); }, 4000);
    }
})();
