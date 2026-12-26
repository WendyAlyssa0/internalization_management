/* Script for admin/admin_application_review.php: the documents inside the page, and Approve / Not approve.
   The windows come from admin_windows.js. PDF pages are drawn by PDF.js (asset/js/pdfjs). */
(function () {
    'use strict';
    var data = window.REVIEW_DATA, el = function (id) { return document.getElementById(id); };
    var paper = el('apPaper'), view = el('apView'), list = el('apList'), decide = el('apDecide');
    var check = data.check, chosen = -1, job = 0, zoom = 1, doc = null, picture = null, library = null;

    /* ---------- 1. Show a document ---------- */
    function say(text, link) {
        var p = document.createElement('p');
        p.className = 'ap-say';
        p.textContent = text;
        paper.replaceChildren(p);
        if (link) {
            var a = document.createElement('a');
            a.className = 'ap-get';
            a.href = link;
            a.download = '';
            a.textContent = 'Download the file';
            a.addEventListener('click', function () { [1200, 3500].forEach(function (ms) { setTimeout(recheck, ms); }); });
            p.appendChild(a);
        }
    }
    function tools(on, file) {
        ['apLess', 'apMore', 'apFull'].forEach(function (id) { el(id).disabled = !on; });
        el('apSave').hidden = !file;
        if (file) { el('apSave').href = file; el('apSave').download = ''; }
    }
    function pdf() {
        if (!library) library = import(new URL(data.pdf + 'pdf.min.js', location.href).href).then(function (lib) {
            lib.GlobalWorkerOptions.workerSrc = new URL(data.pdf + 'pdf.worker.min.js', location.href).href;
            return lib;
        }).catch(function (err) { library = null; throw err; });
        return library;
    }
    function choose(i) {
        var file = check.files[i];
        if (!file || !file.href) return;
        var mine = ++job;
        chosen = i;
        zoom = 1;
        if (doc) { doc.destroy(); doc = null; }
        picture = null;
        mark();
        el('apName').textContent = file.name;
        view.setAttribute('aria-label', file.name);
        var passport = file.name === 'Passport copy';
        document.querySelectorAll('[data-for]').forEach(function (box) { box.hidden = (box.dataset.for === 'passport') !== passport; });
        tools(false, file.href);
        var image = /^(png|jpe?g|gif|webp)$/.test(file.type);
        if (!image && file.type !== 'pdf') { say('This kind of file cannot be shown here.', file.href); return; }
        say('Opening the document...');

        fetch(file.href, { credentials: 'same-origin' }).then(function (res) {
            var type = res.headers.get('Content-Type') || '';
            if (!res.ok || !(image ? /^image/ : /pdf/).test(type)) throw new Error('file ' + res.status + ' ' + type);
            return image ? res.blob() : res.arrayBuffer();
        }).then(function (body) {
            if (mine !== job) return;
            if (image) {
                picture = new Image();
                picture.alt = file.name;
                picture.className = 'ap-img';
                picture.src = URL.createObjectURL(body);
                return picture.decode().then(function () { if (mine === job) draw(); });
            }
            return pdf().then(function (lib) { return lib.getDocument({ data: body, isEvalSupported: false }).promise; }).then(function (opened) {
                if (mine !== job) { opened.destroy(); return; }
                doc = opened;
                return draw();
            });
        }).then(function () {
            if (mine !== job) return;
            tools(true, file.href);
            recheck();                     // the server wrote down that you opened it
        }).catch(function (err) {
            if (mine !== job) return;
            console.error(err);
            say('This document cannot be shown here.', file.href);
        });
    }

    /* Draws the picture or the pages at this size. A page is drawn when it comes into view. */
    var watcher = null;
    function draw() {
        var room = paper.clientWidth - 32, width = Math.round(Math.min(room, 900) * zoom), mine = job;
        if (watcher) watcher.disconnect();
        if (picture) { picture.style.width = width + 'px'; paper.replaceChildren(picture); return Promise.resolve(); }
        if (!doc) return Promise.resolve();
        return doc.getPage(1).then(function (first) {
            if (mine !== job) return;
            var size = first.getViewport({ scale: 1 }), pages = document.createDocumentFragment();
            watcher = new IntersectionObserver(function (seen) {
                seen.forEach(function (s) { if (s.isIntersecting) { watcher.unobserve(s.target); page(s.target, width, mine); } });
            }, { root: paper, rootMargin: '400px' });
            for (var n = 1; n <= doc.numPages; n++) {
                var box = document.createElement('div');
                box.className = 'ap-sheet';
                box.dataset.page = n;
                box.setAttribute('role', 'img');
                box.setAttribute('aria-label', 'Page ' + n + ' of ' + doc.numPages);
                box.style.width = width + 'px';
                box.style.height = Math.round(width * size.height / size.width) + 'px';
                pages.appendChild(box);
            }
            paper.replaceChildren(pages);
            Array.prototype.forEach.call(paper.children, function (x) { watcher.observe(x); });
        });
    }
    function page(box, width, mine) {
        doc.getPage(Number(box.dataset.page)).then(function (p) {
            if (mine !== job || !box.isConnected) return;
            var sharp = Math.min(window.devicePixelRatio || 1, 2), port = p.getViewport({ scale: width / p.getViewport({ scale: 1 }).width * sharp }), canvas = document.createElement('canvas');
            canvas.width = Math.floor(port.width);
            canvas.height = Math.floor(port.height);
            box.style.height = Math.round(port.height / sharp) + 'px';
            box.replaceChildren(canvas);
            return p.render({ canvasContext: canvas.getContext('2d'), viewport: port }).promise;
        }).catch(function (err) { if (mine === job) console.error(err); });
    }
    function size(step) {
        var middle = (paper.scrollTop + paper.clientHeight / 2) / Math.max(1, paper.scrollHeight);
        zoom = Math.min(3, Math.max(.5, Math.round((zoom + step) * 100) / 100));
        draw().then(function () { paper.scrollTop = middle * paper.scrollHeight - paper.clientHeight / 2; });
        el('apLess').disabled = zoom <= .5;
        el('apMore').disabled = zoom >= 3;
    }
    el('apLess').addEventListener('click', function () { size(-.25); });
    el('apMore').addEventListener('click', function () { size(.25); });

    /* Full screen. iPhones cannot do it for a part of a page, so there the box covers the page. */
    function big(on) {
        view.classList.toggle('is-big', on);
        document.body.classList.toggle('ap-noscroll', on);
        el('apFull').setAttribute('aria-label', on ? 'Close full screen' : 'Full screen');
        el('apFull').firstElementChild.className = 'fa-solid ' + (on ? 'fa-compress' : 'fa-expand');
        requestAnimationFrame(draw);
    }
    el('apFull').addEventListener('click', function () { big(!view.classList.contains('is-big')); });
    document.addEventListener('keydown', function (e) { if (e.key === 'Escape' && view.classList.contains('is-big')) big(false); });
    var wide = window.innerWidth, wait;
    window.addEventListener('resize', function () {
        if (window.innerWidth === wide) return;            // a phone changes its height while scrolling
        wide = window.innerWidth;
        clearTimeout(wait);
        wait = setTimeout(draw, 200);
    });

    /* ---------- 2. What is opened, and the lock on Approve ---------- */
    function mark() {
        Array.prototype.forEach.call(list.querySelectorAll('.ap-doc'), function (b) {
            var i = Number(b.dataset.i), f = check.files[i];
            if (!f) return;
            b.className = 'ap-doc is-' + f.state + (i === chosen ? ' is-on' : '');
            b.querySelector('small').textContent = f.note;
            if (i === chosen) b.setAttribute('aria-current', 'true'); else b.removeAttribute('aria-current');
        });
        var need = check.files.filter(function (f) { return f.state !== 'none' && f.state !== 'gone'; });
        var seen = need.filter(function (f) { return f.state === 'seen'; }).length;
        el('apSeen').textContent = seen + ' of ' + need.length;
        if (!decide) return;
        var ready = check.left === 0, yes = el('apYes');
        el('apCount').textContent = seen + ' of ' + need.length + ' opened';
        el('apLine').style.width = (need.length ? seen / need.length * 100 : 100) + '%';
        el('apNote').textContent = ready ? 'You can decide now.' : check.why;
        decide.classList.toggle('is-ready', ready);
        yes.disabled = !ready;
        yes.querySelector('i').className = 'fa-solid ' + (ready ? 'fa-check' : 'fa-lock');
    }
    function recheck() {
        return fetch('admin_application_files.php?id=' + data.id, { headers: { 'Accept': 'application/json' } })
            .then(function (res) { return res.json(); })
            .then(function (reply) {
                if (!reply.success) return;
                if (reply.files.length !== check.files.length) { location.reload(); return; }   // a file was sent just now
                check = { files: reply.files, left: reply.left, why: reply.why };
                mark();
            })
            .catch(function (err) { console.error(err); });
    }
    list.addEventListener('click', function (e) {
        var b = e.target.closest('.ap-doc');
        if (!b || b.disabled) return;
        choose(Number(b.dataset.i));
        if (window.matchMedia('(max-width:860px)').matches) view.scrollIntoView({ block: 'start', behavior: window.matchMedia('(prefers-reduced-motion:reduce)').matches ? 'auto' : 'smooth' });
    });
    var first = check.files.findIndex(function (f) { return !!f.href; });
    if (first >= 0) choose(first);

    /* ---------- 3. Approve or not approve ---------- */
    if (!decide) return;
    function send(url, more) {
        var body = new FormData();
        body.append('id', data.id);
        body.append('csrf_token', data.csrf);
        Object.keys(more || {}).forEach(function (k) { body.append(k, more[k]); });
        decide.querySelectorAll('button').forEach(function (b) { b.disabled = true; });
        return fetch(url, { method: 'POST', body: body }).then(function (res) { return res.json(); }).catch(function (err) {
            console.error(err);
            return { success: false, message: 'The server did not answer. Please try again.' };
        }).then(function (reply) {
            if (reply.success) return true;
            el('apNo').disabled = false;
            AdminWin.error(reply.message).then(recheck);
            return false;
        });
    }
    function done(o) {
        var when = new Date().toLocaleString('en-US', { month: 'short', day: 'numeric', hour: 'numeric', minute: '2-digit' });
        o.rows = [['Program', data.program || 'Not set'], [o.by, data.me ? data.me + ', ' + when : when]].concat(o.rows);
        o.buttons = [{ text: 'Done', value: 'done', line: !!data.next }];
        if (data.next) o.buttons.push({ text: 'Next applicant', value: 'next', icon: 'fa-arrow-right' });
        AdminWin.open(o).then(function (v) { location.href = v === 'next' ? data.next : (v === 'done' ? '?page=applications' : location.href); });
    }
    el('apYes').addEventListener('click', function () {
        AdminWin.ask('Approve this application?', { text: data.name + ' will get a notice. You cannot change it after.', yes: 'Approve', icon: 'fa-check' }).then(function (yes) {
            if (!yes) return;
            send('admin_application_approve.php').then(function (ok) {
                if (ok) done({ kind: 'ok', icon: 'fa-check', title: 'Application approved', small: data.name + ' got a notice.', by: 'Approved by', rows: [['Next step', 'The applicant sends the other documents']] });
            });
        });
    });
    el('apNo').addEventListener('click', function () {
        var form = document.createElement('div'), set = document.createElement('fieldset'), title = document.createElement('legend');
        set.className = 'aw-why';
        title.textContent = 'Why? Choose one.';
        set.appendChild(title);
        data.reasons.forEach(function (r) {
            var label = document.createElement('label'), radio = document.createElement('input');
            radio.type = 'radio';
            radio.name = 'awReason';
            radio.value = r;
            label.append(radio, r);
            set.appendChild(label);
        });
        var note = document.createElement('textarea'), bad = document.createElement('p');
        note.className = 'aw-note';
        note.maxLength = 500;
        note.placeholder = 'Add a note for the applicant (optional)';
        note.setAttribute('aria-label', 'Note for the applicant');
        bad.className = 'aw-bad';
        bad.setAttribute('role', 'alert');
        form.append(set, note, bad);
        var reason = function () { var r = set.querySelector(':checked'); return r ? r.value : ''; };
        set.addEventListener('change', function () {
            bad.textContent = '';
            note.placeholder = reason() === 'Other reason' ? 'Write the reason here' : 'Add a note for the applicant (optional)';
        });
        AdminWin.open({
            kind: 'danger', icon: 'fa-xmark', title: 'Not approve this application?', small: data.name + ' will see the reason.', body: form, focus: set.querySelector('input'),
            buttons: [{ text: 'Go back', value: false, line: true }, { text: 'Not approve', value: true, danger: true, check: function () {
                bad.textContent = !reason() ? 'Choose a reason first.' : (reason() === 'Other reason' && !note.value.trim() ? 'Write the reason in the note.' : '');
                if (bad.textContent) (reason() ? note : set.querySelector('input')).focus();
                return !bad.textContent;
            } }]
        }).then(function (yes) {
            if (yes !== true) return;
            var why = reason(), text = note.value.trim();
            send('admin_application_reject.php', { reason: why, note: text }).then(function (ok) {
                if (ok) done({ kind: 'ok', icon: 'fa-check', title: 'Application not approved', small: data.name + ' got a notice.', by: 'Decided by', rows: [['Reason', why === 'Other reason' ? text : why + (text ? '. ' + text : '')]] });
            });
        });
    });
})();
