/* Script for admin/admin_general_settings.php */
(function () {
    var form    = document.getElementById('settingsForm');
    var note    = document.getElementById('saveNote');
    var discard = document.getElementById('discardBtn');
    var saveBtn = document.getElementById('saveBtn');
    if (!form) return;

    /* Character counters on the long text fields */
    var counters = [];
    document.querySelectorAll('.char-count').forEach(function (counter) {
        var field = document.getElementById(counter.dataset.for);
        if (!field) return;
        var max = Number(field.getAttribute('maxlength'));
        var update = function () {
            counter.textContent = field.value.length + ' / ' + max;
            counter.classList.toggle('is-near', field.value.length > max * 0.9);
        };
        field.addEventListener('input', update);
        update();
        counters.push(update);
    });

    /* Remember the starting value of every field, so we know what changed */
    var fields = Array.from(form.elements).filter(function (el) {
        return el.name && el.type !== 'hidden' && el.type !== 'submit' && el.type !== 'button';
    });
    var valueOf = function (el) { return el.type === 'checkbox' ? String(el.checked) : el.value; };
    var start = new Map(fields.map(function (el) { return [el, valueOf(el)]; }));
    var dirty = false;

    function refresh() {
        var changedCards = new Set();
        fields.forEach(function (el) {
            var changed = valueOf(el) !== start.get(el);
            var group = el.closest('.form-group, .toggle-switch');
            if (group) group.classList.toggle('is-changed', changed);
            if (changed) {
                var card = el.closest('.settings-card');
                if (card) changedCards.add(card);
            }
        });
        document.querySelectorAll('.settings-card').forEach(function (card) {
            card.classList.toggle('is-dirty', changedCards.has(card));
        });
        document.querySelectorAll('#settingsNav a').forEach(function (a) {
            var card = document.querySelector(a.getAttribute('href'));
            a.classList.toggle('is-dirty', !!card && changedCards.has(card));
        });
        dirty = changedCards.size > 0;
        discard.disabled = !dirty;
        note.classList.toggle('is-dirty', dirty);
        if (dirty) note.classList.remove('is-saved');
        note.innerHTML = dirty
            ? '<i class="fa-solid fa-pen"></i> Unsaved changes in ' + changedCards.size + ' section' + (changedCards.size === 1 ? '' : 's') + '.'
            : '<i class="fa-solid fa-circle-check"></i> Everything is saved.';
    }
    form.addEventListener('input', refresh);
    form.addEventListener('change', refresh);
    if (note.classList.contains('is-saved')) {
        setTimeout(function () {
            if (dirty) return;
            note.classList.remove('is-saved');
            note.innerHTML = '<i class="fa-solid fa-circle-check"></i> Everything is saved.';
        }, 4000);
    }

    /* Discard: put every field back to how the page loaded */
    discard.addEventListener('click', async function () {
        if (!await AdminWin.ask('Discard all unsaved changes?')) return;
        fields.forEach(function (el) {
            var v = start.get(el);
            if (el.type === 'checkbox') el.checked = v === 'true'; else el.value = v;
        });
        counters.forEach(function (fn) { fn(); });
        updatePreview();
        refresh();
    });

    /* Maintenance: live preview of the applicant screen */
    var maintText = document.getElementById('maintenance_message');
    var maintPrev = document.getElementById('maintPreviewText');
    function updatePreview() {
        if (!maintText || !maintPrev) return;
        var v = maintText.value.trim();
        maintPrev.textContent = v || 'No message entered yet. Write one above so applicants know when to come back.';
        maintPrev.classList.toggle('is-empty', !v);
    }
    if (maintText) maintText.addEventListener('input', updatePreview);
    updatePreview();

    /* SMTP port presets */
    document.querySelectorAll('.port-presets [data-port]').forEach(function (b) {
        b.addEventListener('click', function () {
            var port = document.getElementById('smtp_port');
            port.value = b.dataset.port;
            port.dispatchEvent(new Event('input', { bubbles: true }));
            port.focus();
        });
    });

    /* Ctrl/Cmd + S saves */
    document.addEventListener('keydown', function (e) {
        if ((e.ctrlKey || e.metaKey) && e.key.toLowerCase() === 's') {
            e.preventDefault();
            if (form.requestSubmit) form.requestSubmit(saveBtn); else saveBtn.click();
        }
    });

    /* A field the browser rejects: scroll to it and open its section */
    form.addEventListener('invalid', function (e) {
        var card = e.target.closest('.settings-card');
        if (card) card.classList.add('has-error');
    }, true);
    form.addEventListener('input', function (e) {
        var card = e.target.closest('.settings-card');
        if (card && !card.querySelector(':invalid')) card.classList.remove('has-error');
    });

    /* Saving: spinner, and no "leave page?" warning */
    form.addEventListener('submit', function () {
        dirty = false;
        saveBtn.disabled = true;
        saveBtn.innerHTML = '<i class="fa-solid fa-spinner fa-spin"></i> Saving…';
    });
    window.addEventListener('beforeunload', function (e) {
        if (!dirty) return;
        e.preventDefault();
        e.returnValue = '';
    });

    /* Show / hide the SMTP password */
    var pw = document.getElementById('smtp_password');
    var pwBtn = document.getElementById('togglePassword');
    if (pw && pwBtn) pwBtn.addEventListener('click', function () {
        var show = pw.type === 'password';
        pw.type = show ? 'text' : 'password';
        pwBtn.setAttribute('aria-pressed', String(show));
        pwBtn.setAttribute('aria-label', show ? 'Hide password' : 'Show password');
        pwBtn.querySelector('i').className = 'fa-solid ' + (show ? 'fa-eye-slash' : 'fa-eye');
    });

    /* Side menu: highlight the section currently on screen */
    var links = Array.from(document.querySelectorAll('#settingsNav a'));
    if ('IntersectionObserver' in window && links.length) {
        var visible = new Map();
        var io = new IntersectionObserver(function (entries) {
            entries.forEach(function (en) { visible.set(en.target.id, en.isIntersecting ? en.intersectionRatio : 0); });
            var best = null, bestRatio = 0;
            visible.forEach(function (r, id) { if (r > bestRatio) { bestRatio = r; best = id; } });
            if (best) links.forEach(function (a) { a.classList.toggle('is-active', a.getAttribute('href') === '#' + best); });
        }, { rootMargin: '-90px 0px -40% 0px', threshold: [0, 0.25, 0.5, 0.75, 1] });
        document.querySelectorAll('.settings-card[id]').forEach(function (c) { io.observe(c); });
    }
})();
