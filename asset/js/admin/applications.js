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
    var beside = window.matchMedia('(min-width:1180px)');      // a computer: the details stand beside the list
    var isPanel = function (win) { return win === details && beside.matches; };
    function show(win, focusOn) {
        if (isPanel(win)) return;
        win.classList.add('open');
        document.body.style.overflow = 'hidden';
        focusOn.focus();
    }
    function hide(win) {
        if (!win.classList.contains('open')) return;
        win.classList.remove('open');
        if (!document.querySelector('.u-win.open')) document.body.style.overflow = '';
        var back = win === confirmBox && details.classList.contains('open') ? details.querySelector('.u-x') : lastButton;
        if (back) back.focus();
    }
    [[details, '[data-close]'], [confirmBox, '[data-cancel]']].forEach(function (pair) {
        pair[0].addEventListener('click', function (e) { if (e.target === pair[0] || e.target.closest(pair[1])) hide(pair[0]); });
        pair[0].addEventListener('keydown', function (e) {
            if (e.key !== 'Tab' || isPanel(pair[0])) return;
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
        el('m-body').hidden = false;
        text('m-name', a.applicant_name);
        text('m-ava', a.initials);
        text('m-email', a.applicant_email);
        text('m-program', a.program);
        text('m-country', [a.country, a.institution].filter(Boolean).join(', '));
        text('m-type', a.applicant_type ? a.applicant_type.charAt(0).toUpperCase() + a.applicant_type.slice(1) : '');
        text('m-campus', a.campus);
        text('m-department', a.degree_program);
        text('m-semester', [a.semester, a.school_year].filter(Boolean).join(', '));
        text('m-created', date(a.created_at));
        text('m-reviewed', a.reviewed_at ? date(a.reviewed_at) + (a.reviewed_by ? ' by ' + a.reviewed_by : '') : 'Not yet');
        text('m-reason', a.reason);
        tag('m-status', a.status_label, a.status_class);

        /* where the application is now: 1 review, 2 documents, 3 travel, 4 done */
        var at = { 'Approved': a.docs_label === 'Complete' ? 3 : 2, 'Traveling': 3, 'Completed': 5 }[a.status_label] || 1;
        var stopped = a.status_label === 'Not approved' || a.status_label === 'Cancelled';
        Array.prototype.forEach.call(el('m-steps').children, function (step, i) {
            step.className = i < at ? 'is-done' : (i === at ? (stopped ? 'is-fail' : 'is-now') : '');
            if (i === at) step.setAttribute('aria-current', 'step'); else step.removeAttribute('aria-current');
        });

        var files = el('m-materials');
        files.replaceChildren();
        function line(icon, label, note, href, state) {
            var p = document.createElement('p'), i = document.createElement('i'), s = document.createElement('span');
            i.className = 'fa-solid ' + icon;
            i.setAttribute('aria-hidden', 'true');
            s.textContent = label;
            if (state) p.className = state;
            if (state && note) {
                var how = document.createElement('small');
                how.textContent = note;
                s.appendChild(how);
            }
            p.append(i, s);
            if (href) {
                var link = document.createElement('a');
                link.href = href; link.target = '_blank'; link.rel = 'noopener';
                link.className = 'k-open';
                link.textContent = state === 'is-seen' ? 'Open again' : 'Open';
                link.setAttribute('aria-label', link.textContent + ' ' + label);
                p.appendChild(link);
            } else if (note && !state) {
                var small = document.createElement('small');
                small.textContent = note;
                p.appendChild(small);
            }
            files.appendChild(p);
        }
        a.check.files.forEach(function (f) {
            line({ seen: 'fa-circle-check', open: 'fa-file-pdf', missing: 'fa-circle-exclamation', lost: 'fa-circle-exclamation' }[f.state] || 'fa-file', f.name, f.note, f.href, 'is-' + f.state);
        });
        if (!a.check.files.length) line('fa-file', 'Documents', 'None asked before approval');
        line('fa-passport', 'Passport details', a.passport);
        line('fa-folder-open', 'Requirements', a.docs_label);

        el('m-approve').hidden = el('m-reject').hidden = !a.can_decide;
        el('m-close').hidden = !!a.can_decide;
        /* Approve stays locked until every document is opened. The server checks it too. */
        var locked = !!a.can_decide && a.check.left > 0;
        el('m-approve').disabled = locked;
        el('m-lock').hidden = !locked;
        el('m-lock').textContent = locked ? a.check.why : '';
        el('m-docs-link').hidden = !a.docs_open;
        el('m-docs-link').href = '?page=documents&application_id=' + encodeURIComponent(a.id);
        details.querySelector('.u-win-in').scrollTop = 0;
        Array.prototype.forEach.call(document.querySelectorAll('.view-btn'), function (row) { row.classList.toggle('is-on', Number(row.dataset.id) === Number(a.id)); });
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
        else if (beside.matches && table.querySelector('.view-btn')) table.querySelector('.view-btn').click();   // the first one is open already
    }
    /* turning a tablet or changing the window size */
    beside.addEventListener('change', function () {
        details.classList.remove('open');
        if (!confirmBox.classList.contains('open')) document.body.style.overflow = '';
        if (beside.matches && !current && table) { var first = table.querySelector('.view-btn'); if (first) first.click(); }
        role();
    });
    function role() {   // a window on a phone, a part of the page on a computer
        if (beside.matches) { details.setAttribute('role', 'region'); details.removeAttribute('aria-modal'); }
        else { details.setAttribute('role', 'dialog'); details.setAttribute('aria-modal', 'true'); }
    }
    role();

    /* ---------- After a document is opened: ask the server again and unlock Approve ---------- */
    var asking = false;
    function recheck() {
        if (!current || !current.can_decide || !current.check.left || asking) return;
        var a = current;
        asking = true;
        fetch('application_files.php?id=' + encodeURIComponent(a.id), { headers: { 'Accept': 'application/json' } })
            .then(function (res) { return res.json(); })
            .then(function (reply) {
                if (!reply.success) return;
                var changed = JSON.stringify(reply.files) !== JSON.stringify(a.check.files);
                a.check = { files: reply.files, left: reply.left, why: reply.why };
                var row = document.querySelector('.view-btn[data-id="' + a.id + '"]');
                if (row) row.dataset.app = JSON.stringify(a);
                if (changed && current === a) refill(a);
            })
            .catch(function (err) { console.error(err); })
            .finally(function () { asking = false; });
    }
    function refill(a) {   // draw the details again, and stay at the same place
        var box = details.querySelector('.u-win-in'), top = box.scrollTop;
        openApplication(a);
        box.scrollTop = top;
    }
    el('m-materials').addEventListener('click', function (e) {
        if (e.target.closest('.k-open')) [800, 2500].forEach(function (ms) { setTimeout(recheck, ms); });
    });
    window.addEventListener('focus', recheck);
    document.addEventListener('visibilitychange', function () { if (!document.hidden) recheck(); });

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
                hide(confirmBox);
                if (reply.success) hide(details); else recheck();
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
