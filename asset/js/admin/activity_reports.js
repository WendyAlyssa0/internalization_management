/* Script for admin/activity_reports.php */
(function () {
    var token = window.ACTIVITY_REPORTS_DATA.token;
    var openKey = window.ACTIVITY_REPORTS_DATA.openKey;
    var savedMsg = window.ACTIVITY_REPORTS_DATA.savedMsg;
    var modal = document.getElementById('ppModal'), confirmBox = document.getElementById('ppConfirm');
    var current = '';

    /* Search: debounced submit of the filter form */
    var searchInput = document.getElementById('searchInput'), timer;
    if (searchInput) searchInput.addEventListener('input', function () {
        clearTimeout(timer);
        timer = setTimeout(function () { document.getElementById('filterForm').submit(); }, 400);
    });

    function lock(on) { document.body.style.overflow = on ? 'hidden' : ''; }
    function openDetail(key) {
        var tpl = document.getElementById('pp-detail-' + key);
        if (!tpl) return;
        current = key;
        document.getElementById('ppm-name').textContent = tpl.dataset.name;
        document.getElementById('ppm-sub').textContent = tpl.dataset.sub;
        var body = document.getElementById('ppm-body');
        body.replaceChildren(tpl.content.cloneNode(true));
        modal.classList.add('open'); lock(true);
    }
    function close(id) {
        document.getElementById(id).classList.remove('open');
        if (!modal.classList.contains('open') && !confirmBox.classList.contains('open')) lock(false);
        else lock(true);
    }
    document.addEventListener('click', function (e) {
        var o = e.target.closest('[data-open]');
        if (o) { openDetail(o.dataset.open); return; }
        var c = e.target.closest('[data-close]');
        if (c) { close(c.dataset.close); return; }
        if (e.target === modal) close('ppModal');
        if (e.target === confirmBox) close('ppConfirm');
    });
    document.addEventListener('keydown', function (e) {
        if (e.key !== 'Escape') return;
        if (confirmBox.classList.contains('open')) close('ppConfirm'); else close('ppModal');
    });

    /* Approve / reject a final file (same endpoints as the Documents page) */
    var pending = null;
    var cfg = {
        approve: { title: 'Approve File', message: 'Approve this file? The participant is notified. When every final report is approved, the program is completed.', icon: '<i class="fa fa-check-circle" style="color:#15803d;font-size:2.2rem;"></i>', btn: 'Yes, Approve', cls: 'btn-submit is-success' },
        reject:  { title: 'Reject File', message: 'Reject this file? The participant is notified and can upload it again.', icon: '<i class="fa fa-times-circle" style="color:#b91c1c;font-size:2.2rem;"></i>', btn: 'Yes, Reject', cls: 'btn-submit is-danger' }
    };
    document.getElementById('ppm-body').addEventListener('click', function (e) {
        var b = e.target.closest('.pp-file button[data-act]');
        if (!b) return;
        var box = b.closest('.pp-file'), c = cfg[b.dataset.act];
        pending = { act: b.dataset.act, id: box.dataset.id, row: box.dataset.row };
        document.getElementById('ppc-title').textContent = c.title;
        document.getElementById('ppc-message').textContent = c.message;
        document.getElementById('ppc-icon').innerHTML = c.icon;
        var r = document.getElementById('ppc-remark');
        r.hidden = pending.act !== 'reject'; r.value = pending.act === 'reject' ? 'Incomplete – please comply.' : '';
        var btn = document.getElementById('ppc-btn');
        btn.textContent = c.btn; btn.className = c.cls; btn.disabled = false;
        confirmBox.classList.add('open'); lock(true);
    });
    document.getElementById('ppc-btn').addEventListener('click', function () {
        if (!pending) return;
        var btn = this; btn.disabled = true; btn.textContent = 'Processing...';
        var fd = new FormData();
        fd.append('csrf_token', token); fd.append('id', pending.id); fd.append('source', 'postprogram');
        if (pending.act === 'reject') fd.append('remark', document.getElementById('ppc-remark').value.trim());
        var row = pending.row;
        fetch(pending.act === 'approve' ? 'document_approve.php' : 'document_reject.php', { method: 'POST', body: fd, credentials: 'same-origin' })
            .then(function (res) { return res.text().then(function (t) { try { return JSON.parse(t); } catch (err) { throw new Error('Invalid server response'); } }); })
            .then(function (d) {
                close('ppConfirm');
                showToast(d.success ? 'success' : 'error', d.message || 'Unknown response');
                if (d.success) setTimeout(function () {
                    var u = new URL(location.href); u.searchParams.set('open', row); u.hash = '';
                    location.replace(u.toString());
                }, 900);
            })
            .catch(function (err) { console.error(err); close('ppConfirm'); showToast('error', 'Server error. Please try again.'); });
    });

    /* Toast */
    function showToast(type, message) {
        var old = document.querySelector('.toast'); if (old) old.remove();
        var t = document.createElement('div');
        t.className = 'toast toast--' + type;
        t.innerHTML = '<i class="fa fa-' + (type === 'success' ? 'check-circle' : 'exclamation-circle') + '"></i><span></span>';
        t.querySelector('span').textContent = message;
        document.body.appendChild(t);
        requestAnimationFrame(function () { t.classList.add('toast--show'); });
        setTimeout(function () { t.classList.remove('toast--show'); setTimeout(function () { t.remove(); }, 300); }, 3000);
    }

    if (openKey) openDetail(openKey);
    if (savedMsg) showToast('success', savedMsg);
})();
