/* Script for public/admin_login.php (staff login). Empty boxes are checked in account.js. */
(function () {
    'use strict';
    const id = x => document.getElementById(x);
    const form = id('loginForm'), button = id('submitBtn'), pw = id('password');
    const label = button.querySelector('span');

    /* Show or hide the password (called by the button in the page) */
    const EYE = id('eye-icon').innerHTML;
    window.togglePw = function () {
        const show = pw.type === 'password';
        pw.type = show ? 'text' : 'password';
        document.querySelector('.toggle-pw').setAttribute('aria-pressed', String(show));
        id('eye-icon').innerHTML = EYE + (show ? '<line x1="3" y1="3" x2="21" y2="21"/>' : '');
    };

    const caps = e => { id('capsHint').hidden = !(e.getModifierState && e.getModifierState('CapsLock')); };
    pw.addEventListener('keydown', caps);
    pw.addEventListener('keyup', caps);
    pw.addEventListener('blur', () => { id('capsHint').hidden = true; });

    function ready() { button.disabled = false; label.textContent = 'Log in'; }
    function problem(text) {
        ready();
        id('loginErrorText').textContent = text;
        id('loginError').hidden = false;
        pw.focus();
        pw.select();
    }

    form.addEventListener('submit', e => {
        e.preventDefault();
        id('loginError').hidden = true;
        button.disabled = true;
        label.textContent = 'Logging in\u2026';
        fetch('', { method: 'POST', body: new FormData(form) })
            .then(r => r.json())
            .then(data => {
                if (!data.success) return problem(data.error);
                /* The plane flies one round, the yellow ring closes, then the dashboard opens */
                id('loadingText').textContent = 'Welcome back' + (data.name ? ', ' + data.name : '') + '!';
                document.body.classList.add('is-loading', 'is-in');
                setTimeout(() => { location.href = data.redirect; }, 1100);
            })
            .catch(() => problem('Unable to contact the server. Please try again.'));
    });

    /* Browser Back button */
    window.addEventListener('pageshow', e => {
        if (!e.persisted) return;
        document.body.classList.remove('is-loading', 'is-in');
        ready();
    });
})();
