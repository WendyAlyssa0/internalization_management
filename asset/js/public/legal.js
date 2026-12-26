/* Terms of Service and Privacy Policy (public/legal.php): parts slide open and closed, and the two
   texts change without reloading. If this file is missing, the page still works, only without the movement. */
(function () {
    'use strict';
    const root = document.documentElement, docs = document.getElementById('docs');
    const tabs = Array.from(document.querySelectorAll('.tabs a')), line = document.querySelector('.tabs .line');
    if (!docs || !line || !Element.prototype.animate) return;
    const still = window.matchMedia('(prefers-reduced-motion: reduce)');
    const EASE = 'cubic-bezier(.3,.8,.3,1)', time = ms => (still.matches ? 0 : ms);
    root.classList.add('is-smooth');

    /* ---------- Parts slide open and closed ---------- */
    document.querySelectorAll('details').forEach(d => {
        const text = d.querySelector('.text');
        let run = null;
        d.querySelector('summary').addEventListener('click', e => {
            e.preventDefault();
            const opening = !d.open || d.classList.contains('is-closing');
            const from = d.open ? text.offsetHeight : 0;      // start from where it is, also when clicked twice quickly
            if (run) run.cancel();
            d.classList.toggle('is-closing', !opening);
            if (opening) d.open = true;
            const full = text.scrollHeight;
            run = text.animate(
                [{ height: from + 'px', opacity: from / full }, { height: (opening ? full : 0) + 'px', opacity: opening ? 1 : 0 }],
                { duration: time(280), easing: EASE, fill: 'forwards' });
            run.onfinish = () => {
                if (!opening) { d.open = false; d.classList.remove('is-closing'); }
                run.cancel(); run = null;
            };
        });
    });

    /* ---------- The yellow line slides to the chosen tab ---------- */
    const place = () => {
        const on = tabs.find(a => a.classList.contains('on'));
        line.style.width = on.offsetWidth + 'px';
        line.style.transform = 'translateX(' + on.offsetLeft + 'px)';
    };
    window.addEventListener('resize', place);
    if (document.fonts && document.fonts.ready) document.fonts.ready.then(place);
    place();

    /* ---------- Terms and Privacy change without a reload ---------- */
    const heading = document.getElementById('docTitle'), intro = document.getElementById('docIntro');
    let current = tabs.find(a => a.classList.contains('on')).dataset.doc, turn = 0;
    async function show(name) {
        const next = document.getElementById('doc-' + name), old = document.getElementById('doc-' + current);
        if (!next || name === current) return;
        const mine = ++turn, side = tabs.findIndex(a => a.dataset.doc === name) > tabs.findIndex(a => a.dataset.doc === current) ? 1 : -1;
        current = name;
        tabs.forEach(a => {
            const on = a.dataset.doc === name;
            a.classList.toggle('on', on);
            if (on) a.setAttribute('aria-current', 'page'); else a.removeAttribute('aria-current');
        });
        place();
        root.classList.add('is-changing');
        const h0 = docs.offsetHeight;
        await old.animate([{ opacity: 1, transform: 'none' }, { opacity: 0, transform: 'translateX(' + -18 * side + 'px)' }], { duration: time(160), easing: 'ease-in' }).finished.catch(() => {});
        if (mine !== turn) return;                            // another tab was clicked meanwhile
        document.querySelectorAll('.doc').forEach(d => { d.hidden = d !== next; });
        heading.textContent = next.dataset.title;
        intro.textContent = next.dataset.intro;
        document.title = next.dataset.title + ' · PSU Internationalization';
        root.classList.remove('is-changing');
        docs.animate([{ height: h0 + 'px' }, { height: docs.offsetHeight + 'px' }], { duration: time(280), easing: EASE });
        next.animate([{ opacity: 0, transform: 'translateX(' + 18 * side + 'px)' }, { opacity: 1, transform: 'none' }], { duration: time(280), easing: EASE });
    }
    tabs.forEach(a => a.addEventListener('click', e => {
        if (e.ctrlKey || e.metaKey || e.shiftKey) return;     // still opens in a new tab
        e.preventDefault();
        if (a.dataset.doc !== current) history.pushState(null, '', a.getAttribute('href'));
        show(a.dataset.doc);
    }));
    window.addEventListener('popstate', () => show(new URLSearchParams(location.search).get('page') || 'terms'));
})();
