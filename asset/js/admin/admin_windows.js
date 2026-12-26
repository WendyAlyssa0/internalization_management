/* ONE WINDOW FOR EVERY RESULT, on all admin pages. Loaded in the <head> of admin/admin_dashboard.php.
   Look: asset/css/admin/admin_windows.css

   AdminWin.say('success', 'Program updated.')     after something worked
   AdminWin.error('Add the end date first.')       when something is wrong
   AdminWin.ask('Delete this program?').then(...)  a question; gives true or false
   AdminWin.open({...})                            a window of your own (admin_applications.js)

   - A window stays until the person closes it. If the page reloads after a save, it opens again.
   - <form data-ask="Question?">                   asks before the form is sent
   - <div data-flash="success|error">Text</div>    a message from PHP, shown as a window when the page opens */
(function () {
    'use strict';
    var KEEP = 'adminWindow', line = Promise.resolve();
    function pageName() { return new URLSearchParams(location.search).get('page') || ''; }

    function el(tag, cls, text) {
        var n = document.createElement(tag);
        if (cls) n.className = cls;
        if (text !== undefined && text !== null) n.textContent = text;
        return n;
    }
    function store(value) {
        try { if (value) sessionStorage.setItem(KEEP, JSON.stringify(value)); else sessionStorage.removeItem(KEEP); } catch (e) { /* private window */ }
    }

    /* "Program deleted." -> title Deleted, trash icon */
    function kindOf(text) {
        var t = String(text).toLowerCase();
        if (/\b(deleted|removed|cleared)\b/.test(t)) return ['Deleted', 'fa-trash'];
        if (/\bapproved\b/.test(t)) return ['Approved', 'fa-check'];
        if (/\b(added|created|published|assigned|registered)\b/.test(t)) return ['Added', 'fa-plus'];
        if (/\bincomplete\b/.test(t)) return ['Sent back', 'fa-rotate-left'];
        if (/\b(saved|updated|changed|changes|marked|uploaded|activated|deactivated|hidden|shown)\b/.test(t)) return ['Saved', 'fa-check'];
        return ['Done', 'fa-check'];
    }

    /* o = { kind: ok | bad | ask | danger, icon, title, text, rows: [[name, value]], body: element,
             buttons: [{ text, value, line, danger, href, icon }], keep: open again after a reload } */
    function draw(o, again) {
        return new Promise(function (done) {
            var shade = el('div', 'aw' + (again ? ' is-again' : '')), box = el('div', 'aw-box is-' + (o.kind || 'ok'));
            var top = el('div', 'aw-top'), icon = el('span', 'aw-ico'), i = el('i', 'fa-solid ' + (o.icon || 'fa-check')), head = el('div'), inner = el('div', 'aw-in');
            var back = document.activeElement;
            box.setAttribute('role', o.kind === 'ok' ? 'dialog' : 'alertdialog');
            box.setAttribute('aria-modal', 'true');
            box.setAttribute('aria-labelledby', 'awTitle');
            i.setAttribute('aria-hidden', 'true');
            icon.appendChild(i);
            var h = el('h2', '', o.title);
            h.id = 'awTitle';
            head.appendChild(h);
            if (o.small) head.appendChild(el('p', '', o.small));
            top.append(icon, head);
            if (o.text) {
                box.setAttribute('aria-describedby', 'awText');
                var p = el('p', 'aw-text', o.text);
                p.id = 'awText';
                inner.appendChild(p);
            }
            if (o.rows && o.rows.length) {
                var list = el('dl', 'aw-rows');
                o.rows.forEach(function (r) { list.append(el('dt', '', r[0]), el('dd', '', r[1])); });
                inner.appendChild(list);
            }
            if (o.body) inner.appendChild(o.body);
            var bar = el('div', 'aw-end'), main = null;
            (o.buttons || [{ text: 'Done', value: true }]).forEach(function (b) {
                var button = el(b.href ? 'a' : 'button', 'aw-btn' + (b.line ? ' is-line' : '') + (b.danger ? ' is-danger' : ''), b.text);
                if (b.href) button.href = b.href; else button.type = 'button';
                if (b.icon) { var x = el('i', 'fa-solid ' + b.icon); x.setAttribute('aria-hidden', 'true'); button.appendChild(x); }
                button.addEventListener('click', function () { close(b.value, b); });
                if (!b.line || !main) main = button;
                bar.appendChild(button);
            });
            inner.appendChild(bar);
            box.append(top, inner);
            shade.appendChild(box);

            var scroll = document.body.style.overflow;
            function close(value, b) {
                if (b && b.check && !b.check()) return;      // a button may say "not yet", for example no reason chosen
                document.removeEventListener('keydown', keys, true);
                shade.remove();
                document.body.style.overflow = scroll;
                if (o.keep) store(null);
                if (back && back.isConnected && back.focus) back.focus({ preventScroll: true });
                done(value);
            }
            function keys(e) {
                if (e.key === 'Escape') { e.preventDefault(); e.stopImmediatePropagation(); close(undefined); return; }
                if (e.key !== 'Tab') return;
                var items = Array.prototype.filter.call(box.querySelectorAll('a[href], button, input, textarea, select'), function (n) { return n.offsetParent && !n.disabled; });
                var first = items[0], last = items[items.length - 1];
                if (!box.contains(document.activeElement)) { e.preventDefault(); first.focus(); }
                else if (e.shiftKey && document.activeElement === first) { e.preventDefault(); last.focus(); }
                else if (!e.shiftKey && document.activeElement === last) { e.preventDefault(); first.focus(); }
            }
            document.addEventListener('keydown', keys, true);
            document.body.appendChild(shade);
            document.body.style.overflow = 'hidden';
            var focusOn = o.focus || (o.kind === 'danger' ? bar.querySelector('.is-line') : null) || main;   // before deleting, the safe button is chosen
            if (focusOn) focusOn.focus({ preventScroll: true });
        });
    }

    /* One at a time: a second window waits for the first */
    function open(o, again) {
        if (o.keep) store({ kind: o.kind, icon: o.icon, title: o.title, small: o.small, text: o.text, rows: o.rows, buttons: o.buttons, page: pageName(), at: Date.now() });
        var next = line.then(function () { return draw(o, again); });
        line = next.catch(function () {});
        return next;
    }
    function say(type, message, title) {
        if (type === 'error' || type === true) return error(message, title);
        var k = kindOf(message);
        return open({ kind: 'ok', icon: k[1], title: title || k[0], text: message || 'It worked.', keep: true });
    }
    function error(message, title) {
        return open({ kind: 'bad', icon: 'fa-xmark', title: title || 'Not saved', text: message || 'Something went wrong. Please try again.', buttons: [{ text: 'Go back' }] });
    }
    function ask(question, o) {
        o = o || {};
        var parts = String(question).split(/\n+|(?<=\?)\s+/), danger = o.danger !== undefined ? o.danger : /\b(delete|remove|discard|clear|deactivate|unlink|hide)/i.test(question);
        var word = (parts[0].match(/^(delete|remove|discard|approve|record|reactivate|deactivate|hide|create)/i) || [])[0];
        return open({
            kind: danger ? 'danger' : 'ask', icon: o.icon || (/\b(delete|remove|clear)/i.test(question) ? 'fa-trash' : 'fa-question'),
            title: o.title || parts[0], text: o.text !== undefined ? o.text : parts.slice(1).join(' '),
            buttons: [{ text: o.no || 'Go back', value: false, line: true }, { text: o.yes || (word ? 'Yes, ' + word.toLowerCase() : 'Yes'), value: true, danger: danger }]
        }).then(function (v) { return v === true; });
    }
    window.AdminWin = { open: open, say: say, error: error, ask: ask };

    document.addEventListener('submit', function (e) {
        var form = e.target, by = e.submitter, question = (by && by.dataset.ask) || form.dataset.ask;
        if (!question || form.dataset.asked) return;
        e.preventDefault();
        ask(question).then(function (yes) {
            if (!yes) return;
            form.dataset.asked = '1';
            if (form.requestSubmit) form.requestSubmit(by || undefined); else form.submit();
            setTimeout(function () { delete form.dataset.asked; }, 0);
        });
    }, true);

    /* ---------- The name of an icon button: a small label on a computer, beside the icon on a phone ---------- */
    var ICONS = '.action-btn, .an-icon, .nt-icon, .tv-icon, .k-act, .p-act', tip = null;
    function nameIcons() {
        document.querySelectorAll(ICONS).forEach(function (b) {
            if (!b.title) return;
            if (!b.getAttribute('aria-label')) b.setAttribute('aria-label', b.title);
            b.dataset.iconName = b.title.replace(/\s*\(.*\)/, '');
            b.removeAttribute('title');
        });
    }
    function hideTip() { if (tip) { tip.remove(); tip = null; } }
    function showTip(e) {
        var b = e.target.closest && e.target.closest('[data-icon-name]');
        if (!b || !b.matches(ICONS)) return;
        hideTip();
        if (b.offsetWidth > 60) return;                        // the name is written on it already
        var at = b.getBoundingClientRect();
        tip = el('div', 'a-tip', b.dataset.iconName);
        document.body.appendChild(tip);
        var half = tip.offsetWidth / 2 + 8;
        tip.style.left = Math.min(Math.max(at.left + at.width / 2, half), document.documentElement.clientWidth - half) + 'px';
        tip.style.top = at.top + 'px';
    }
    document.addEventListener('pointerover', function (e) { if (e.pointerType === 'mouse') { nameIcons(); showTip(e); } });
    document.addEventListener('pointerout', function (e) { if (e.target.closest && e.target.closest('[data-icon-name]')) hideTip(); });
    document.addEventListener('focusin', function (e) { if (e.target.matches(':focus-visible')) showTip(e); });
    ['focusout', 'click', 'scroll'].forEach(function (name) { document.addEventListener(name, hideTip, true); });

    document.addEventListener('DOMContentLoaded', function () {
        nameIcons();
        var kept = null;
        try { kept = JSON.parse(sessionStorage.getItem(KEEP) || 'null'); } catch (e) { kept = null; }
        var flashes = document.querySelectorAll('[data-flash]');
        if (kept && kept.page === pageName() && Date.now() - kept.at < 60000 && !flashes.length) { kept.keep = true; open(kept, true); } else store(null);
        flashes.forEach(function (box) {
            var good = box.dataset.flash === 'success', list = Array.prototype.map.call(box.querySelectorAll('li'), function (li) { return li.textContent.trim(); });
            var copy = box.cloneNode(true);
            copy.querySelectorAll('ul').forEach(function (u) { u.remove(); });
            var text = copy.textContent.replace(/\s+/g, ' ').trim().replace(/^(Done\.|Please check:)\s*/, '');
            if (good) { box.hidden = true; say('success', text); }
            else error(text + (list.length ? '\n' + list.map(function (x) { return '• ' + x; }).join('\n') : ''));
        });
    });
})();
