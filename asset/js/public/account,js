/* Friendly messages under each field, for user_login.php, register.php and user_forgot_pass.php.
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