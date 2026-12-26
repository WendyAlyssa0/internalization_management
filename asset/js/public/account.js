/* Friendly messages under each field, for user_login.php, user_register.php and user_forgot_pass.php.
   accountCheck(box) checks the visible fields in the box, shows every problem at once and
   moves to the first one. It returns true when all is fine. */
(function () {
    'use strict';
    const EMPTY = {
        username: 'Please enter your email.', password: 'Please enter a password.', confirm_password: 'Please type the password again.',
        first_name: 'Please enter your first name.', last_name: 'Please enter your last name.', sex: 'Please choose one.',
        date_of_birth: 'Please enter your date of birth.', id_number: 'Please enter the number on your PSU ID.',
        campus_id: 'Please choose your campus.', program: 'Please choose your program.', department: 'Please enter your department or college.',
        position: 'Please enter your position.', office: 'Please enter your office or unit.', year_level: 'Please choose your year level.',
        faculty_rank: 'Please choose your rank.', email: 'Please enter your email.', agree_terms: 'Please tick this box to continue.'
    };
    function message(f) {
        const v = f.validity;
        if (v.customError) return f.validationMessage;
        if (v.valueMissing) return EMPTY[f.name] || 'Please fill this in.';
        if (v.typeMismatch) return 'This email looks incomplete. Example: name@gmail.com';
        if (v.tooShort) return 'Use at least ' + f.minLength + ' characters.';
        if (v.rangeOverflow) return 'This date is in the future.';
        return f.validationMessage;
    }
    function clear(f) {
        const p = document.getElementById('err_' + f.name);
        if (p) p.remove();
        f.removeAttribute('aria-invalid');
        f.removeAttribute('aria-describedby');
    }
    function show(f) {
        clear(f);
        f.setAttribute('aria-invalid', 'true');
        const box = f.closest('.form-group, .checkbox-group');
        // A "this already has an account" note is already on the screen
        const note = box && box.parentElement.querySelector('.dup-note:not([hidden])');
        if (!box || (f.validity.customError && note)) return;
        const p = document.createElement('p');
        p.className = 'field-error';
        p.id = 'err_' + f.name;
        p.textContent = message(f);
        f.setAttribute('aria-describedby', p.id);
        const wrap = f.closest('.input-wrap') || f;
        if (box.classList.contains('checkbox-group')) box.after(p); else wrap.after(p);
    }
    const fields = box => Array.from(box.querySelectorAll('input, select'))
        .filter(f => f.type !== 'hidden' && !f.classList.contains('otp-box') && (f.type === 'radio' || f.offsetParent !== null || f.name === 'program'));

    window.accountCheck = function (box) {
        const bad = fields(box).filter(f => {
            // The program list is locked until a campus is chosen: the campus message is enough
            if (f.disabled || f.checkValidity()) { clear(f); return false; }
            return true;
        });
        bad.forEach(show);
        if (bad.length) bad[0].focus();
        return bad.length === 0;
    };
    // A message goes away as soon as the field is right
    ['input', 'change'].forEach(type => document.addEventListener(type, e => {
        const f = e.target;
        if (f.getAttribute && f.getAttribute('aria-invalid') && f.checkValidity()) clear(f);
    }));

    // Login and "send code": check before sending
    ['loginForm', 'emailForm'].forEach(id => {
        const form = document.getElementById(id);
        if (!form) return;
        form.noValidate = true;
        form.addEventListener('submit', e => {
            if (!window.accountCheck(form)) { e.preventDefault(); e.stopImmediatePropagation(); }
        }, true);
    });
})();

/* Smooth changes on the same three pages:
   1. the card grows and shrinks softly when a step, a field or a message appears
   2. steps slide in from the right, and from the left when you go back
   3. going to another of the three pages keeps the card and changes what is inside (with account_start.js)
   Off for visitors who turned off animations. */
(function () {
    'use strict';
    const card = document.querySelector('.has-globe .login-card, .has-globe .register-card');
    if (!card || !card.animate || window.matchMedia('(prefers-reduced-motion: reduce)').matches) return;

    const stepNow = () => { const s = card.querySelector('.form-step.active'); return s ? Number(s.id.split('-')[1]) : 0; };
    let height = 0, step = 0, run = null;
    const changed = () => {
        const s = stepNow();
        if (s !== step) { card.style.setProperty('--dir', s < step ? -1 : 1); step = s; }
        const from = run ? card.getBoundingClientRect().height : height;   // halfway through a change: go on from there
        if (run) { run.cancel(); run = null; }
        height = card.offsetHeight;
        if (Math.abs(height - from) < 3) return;
        card.classList.add('is-resizing');
        run = card.animate([{ height: from + 'px' }, { height: height + 'px' }], { duration: 300, easing: 'cubic-bezier(.3,.8,.3,1)' });
        run.onfinish = () => { run = null; card.classList.remove('is-resizing'); };
    };
    const begin = () => {
        height = card.offsetHeight; step = stepNow();
        new MutationObserver(list => {
            if (list.some(m => m.target !== card)) changed();
        }).observe(card, { subtree: true, childList: true, characterData: true, attributes: true, attributeFilter: ['class', 'style', 'hidden'] });
        window.addEventListener('resize', () => { if (!run) height = card.offsetHeight; });
        if (document.fonts && document.fonts.ready) document.fonts.ready.then(() => { if (!run) height = card.offsetHeight; });
    };
    // Wait until the card has finished changing size from the page before
    const ready = () => Promise.all(card.getAnimations().map(a => a.finished.catch(() => {}))).then(begin);
    if (document.readyState === 'complete') ready(); else window.addEventListener('load', ready);

    document.addEventListener('click', e => {
        const a = e.target.closest ? e.target.closest('a[href]') : null;
        if (!a || e.defaultPrevented || e.button || e.ctrlKey || e.metaKey || e.shiftKey || a.target === '_blank') return;
        if (a.origin !== location.origin || !/\/(user_login|login|register|user_forgot_pass|website)\.php$/.test(a.pathname)) return;
        e.preventDefault();
        const sw = a.closest('.switch');                       // the blue part slides to the side you chose
        if (sw && !a.classList.contains('on')) {
            sw.classList.toggle('is-second');
            sw.querySelectorAll('a').forEach(x => x.classList.toggle('on', x === a));
        }
        if (/website\.php$/.test(a.pathname)) {
            document.body.classList.add('is-leaving');
            setTimeout(() => { location.href = a.href; }, 150);
            return;
        }
        // Another account page: the card stays, its contents change; the next page continues from this size
        const order = ['user_forgot_pass.php', 'user_login.php', 'admin_login.php', 'user_register.php'], place = p => order.indexOf(p.split('/').pop());
        const dir = place(a.pathname) >= place(location.pathname) ? 1 : -1, stays = !!sw;
        card.classList.toggle('keep-switch', stays);
        document.body.style.setProperty('--out', -dir);
        document.body.classList.add('is-swapping');
        try {
            sessionStorage.setItem('cardFrom', JSON.stringify({ w: card.offsetWidth, h: card.offsetHeight, dir: dir, sw: stays, at: Date.now() }));
        } catch (err) { /* storage is off: the next page just fades in */ }
        setTimeout(() => { location.href = a.href; }, 200);
    });
    window.addEventListener('pageshow', e => {                 // the browser's Back button
        document.body.classList.remove('is-leaving', 'is-swapping');
        const sw = card.querySelector('.switch');
        if (!e.persisted || !sw) return;
        const own = Array.from(sw.querySelectorAll('a')).find(x => x.pathname === location.pathname);
        sw.querySelectorAll('a').forEach(x => x.classList.toggle('on', x === own));
        sw.classList.toggle('is-second', own === sw.lastElementChild);
    });
})();
