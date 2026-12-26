/* Script for user/user_travel_information.php */
(function () {
    'use strict';
    const id = x => document.getElementById(x);

    /* Show / hide the full passport number */
    const reveal = id('mtReveal'), num = id('mtPassNo');
    if (reveal && num) {
        reveal.addEventListener('click', () => {
            const show = reveal.getAttribute('aria-pressed') !== 'true';
            num.textContent = show ? num.dataset.full : num.dataset.masked;
            reveal.textContent = show ? 'Hide' : 'Show';
            reveal.setAttribute('aria-pressed', String(show));
        });
    }

    /* "Send a request" and "I have arrived" open their form under the cards.
       Without this script the forms are simply always open. */
    document.querySelectorAll('[data-opens]').forEach(button => {
        const panel = id(button.dataset.opens);
        if (!panel) return;
        const show = open => { panel.hidden = !open; button.setAttribute('aria-expanded', String(open)); };
        button.setAttribute('aria-controls', panel.id);
        show(location.hash === '#' + panel.id);
        button.addEventListener('click', () => {
            show(panel.hidden);
            if (!panel.hidden) {
                panel.querySelector('select, textarea').focus({ preventScroll: true });
                panel.scrollIntoView({ block: 'nearest', behavior: matchMedia('(prefers-reduced-motion: reduce)').matches ? 'auto' : 'smooth' });
            }
        });
    });

    document.querySelectorAll('.mt-page form[data-confirm]').forEach(form => {
        form.addEventListener('submit', e => { if (!window.confirm(form.dataset.confirm)) e.preventDefault(); });
    });

    const note = id('mtNote'), count = id('mtNoteCount');
    if (note && count) note.addEventListener('input', () => { count.textContent = note.value.length + ' / 300'; });

    /* The ticket fills in while you type */
    const form = id('travelForm');
    if (!form || !id('pass')) return;
    const f = form.elements;
    const when = (date, time) => {
        const d = date ? new Date(date + 'T' + (time || '00:00')) : null;
        if (!d || isNaN(d)) return '\u2014';
        const day = d.toLocaleDateString('en-US', { month: 'short', day: 'numeric' });
        return time ? day + ', ' + d.toLocaleTimeString('en-US', { hour: 'numeric', minute: '2-digit' }) : day;
    };
    const names = { departure_date: 'your departure date', arrival_date: 'your arrival date', travel_document: 'your travel document' };
    function fill() {
        id('psFlight').textContent = f.flight_number.value.trim();
        id('psLeaves').textContent = when(f.departure_date.value, f.departure_time.value);
        id('psLands').textContent = when(f.arrival_date.value, f.arrival_time.value);
        id('psFrom').textContent = f.departure_airport.value.trim() || '\u2014';
        id('psTo').textContent = f.arrival_airport.value.trim() || '\u2014';
        f.arrival_date.min = f.departure_date.value;           // you cannot land before you leave
        const missing = [];
        document.querySelectorAll('#psCheck [data-need]').forEach(li => {
            const box = f[li.dataset.need], ok = box.type === 'file' ? box.files.length > 0 || !!box.dataset.has : box.value !== '';
            li.classList.toggle('is-in', ok);
            li.firstElementChild.className = 'fa-' + (ok ? 'solid fa-circle-check' : 'regular fa-circle');
            if (!ok) missing.push(names[li.dataset.need]);
        });
        const send = id('tfSubmit');
        if (!send) return;
        send.classList.toggle('is-wait', missing.length > 0);
        id('psSay').textContent = missing.length ? 'Add ' + missing[0] + ' first.' : 'Ready. The office will check it.';
    }
    form.addEventListener('input', fill);
    form.addEventListener('filechange', fill);
    form.addEventListener('submit', () => {
        const send = id('tfSubmit');
        if (send) setTimeout(() => { send.disabled = true; send.textContent = 'Sending\u2026'; }, 0);   // one click only
    });
    window.addEventListener('pageshow', () => {
        const send = id('tfSubmit');
        if (send && send.disabled) { send.disabled = false; send.textContent = 'Submit for review'; }
        fill();
    });                  // the browser may put old answers back
    fill();
})();
