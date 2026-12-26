/* Login, Create account and Forgot password: the card stays on the screen when you go from one to another.
   This file loads in the <head>, so the new page starts with the card in the size of the old page.
   The other half (leaving a page) is in account.js. Without this file the pages still work. */
(function () {
    'use strict';
    let from = null;
    try {
        from = JSON.parse(sessionStorage.getItem('cardFrom'));
        sessionStorage.removeItem('cardFrom');
    } catch (e) { /* storage is off */ }
    if (!from || Date.now() - from.at > 5000 || window.matchMedia('(prefers-reduced-motion: reduce)').matches) return;
    const root = document.documentElement;
    root.style.setProperty('--from-w', from.w + 'px');
    root.style.setProperty('--from-h', from.h + 'px');
    root.classList.add('card-stays', 'from-card');            // see account_globe.css

    document.addEventListener('DOMContentLoaded', () => {
        const card = document.querySelector('.login-card, .register-card');
        const inside = card ? Array.from(card.children) : [];
        const keep = card && card.querySelector('.switch');   // the switch was already there
        root.classList.remove('from-card');
        if (!card || !card.animate) return;
        const w = card.offsetWidth, h = card.offsetHeight, ease = 'cubic-bezier(.3,.8,.3,1)';
        card.classList.add('is-resizing');
        card.animate([{ maxWidth: from.w + 'px', height: from.h + 'px' }, { maxWidth: w + 'px', height: h + 'px' }], { duration: 360, easing: ease })
            .onfinish = () => card.classList.remove('is-resizing');
        inside.forEach(x => {
            if (x === keep && from.sw) return;
            x.animate([{ opacity: 0, transform: 'translateX(' + 16 * from.dir + 'px)' }, { opacity: 1, transform: 'none' }], { duration: 300, delay: 40, easing: ease, fill: 'backwards' });
        });
    });
})();
