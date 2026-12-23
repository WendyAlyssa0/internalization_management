/* Script for public/user_forgot_pass.php */
(function () {
    const RESEND_WAIT = window.USER_FORGOT_PASS_DATA.RESEND_WAIT;

    /* ---------- Step 1: prevent double submit ---------- */
    const emailForm = document.getElementById('emailForm');
    if (emailForm) {
        emailForm.addEventListener('submit', function () {
            const b = document.getElementById('sendBtn');
            b.disabled = true;
            b.querySelector('span').textContent = 'Sending…';
        });
    }

    /* ---------- Step 2: OTP boxes ---------- */
    const boxes = Array.from(document.querySelectorAll('.otp-box'));
    const hidden = document.getElementById('otpValue');
    const resetForm = document.getElementById('resetForm');

    if (boxes.length && hidden && resetForm) {
        const otpError = document.getElementById('otpError');

        const sync = () => {
            hidden.value = boxes.map(b => b.value).join('');
            boxes.forEach(b => b.classList.toggle('filled', !!b.value));
            if (hidden.value.length === 6) otpError.classList.remove('show');
        };
        const fillFrom = (start, digits) => {
            digits.split('').forEach((c, k) => { if (boxes[start + k]) boxes[start + k].value = c; });
            sync();
            boxes[Math.min(start + digits.length, 5)].focus();
        };

        boxes.forEach((b, i) => {
            b.addEventListener('input', () => {
                const digits = b.value.replace(/\D/g, '');
                if (digits.length > 1) { b.value = ''; fillFrom(i, digits.slice(0, 6 - i)); return; }  // SMS/autofill or paste
                b.value = digits;
                sync();
                if (digits && i < 5) boxes[i + 1].focus();
            });
            b.addEventListener('keydown', e => {
                if (e.key === 'Backspace' && !b.value && i > 0) { boxes[i - 1].value = ''; boxes[i - 1].focus(); sync(); }
                else if (e.key === 'ArrowLeft' && i > 0) boxes[i - 1].focus();
                else if (e.key === 'ArrowRight' && i < 5) boxes[i + 1].focus();
            });
            b.addEventListener('paste', e => {
                e.preventDefault();
                const d = ((e.clipboardData || window.clipboardData).getData('text') || '').replace(/\D/g, '').slice(0, 6);
                if (d) fillFrom(0, d);
            });
            b.addEventListener('focus', () => b.select());
        });

        /* password visibility + match feedback */
        const pw = document.getElementById('pw'), pw2 = document.getElementById('pw2'), match = document.getElementById('matchText');
        const toggle = document.getElementById('togglePw');
        toggle.addEventListener('click', () => {
            const show = pw.type === 'password';
            pw.type = pw2.type = show ? 'text' : 'password';
            toggle.setAttribute('aria-pressed', String(show));
        });
        const check = () => {
            if (!pw2.value) { match.textContent = ''; match.className = 'match-text'; pw2.setCustomValidity(''); return; }
            const ok = pw.value === pw2.value;
            match.textContent = ok ? '✓ Passwords match' : 'Passwords do not match';
            match.className = 'match-text ' + (ok ? 'ok' : 'bad');
            pw2.setCustomValidity(ok ? '' : 'Passwords do not match.');
        };
        pw.addEventListener('input', check);
        pw2.addEventListener('input', check);

        /* submit: validate code + passwords first */
        resetForm.addEventListener('submit', e => {
            sync();
            if (hidden.value.length !== 6) {
                e.preventDefault();
                otpError.classList.add('show');
                const row = document.querySelector('.otp-row');
                row.classList.remove('shake'); void row.offsetWidth; row.classList.add('shake');
                (boxes.find(b => !b.value) || boxes[0]).focus();
                return;
            }
            if (!resetForm.checkValidity()) { e.preventDefault(); resetForm.reportValidity(); return; }
            const btn = document.getElementById('resetBtn');
            btn.disabled = true;
            btn.querySelector('span').textContent = 'Resetting…';
        });

        /* After a wrong code, clear the boxes and refocus */
        if (document.getElementById('serverError')) boxes[0].focus();

        /* resend countdown */
        const resendBtn = document.getElementById('resendBtn');
        if (resendBtn && RESEND_WAIT > 0) {
            let left = RESEND_WAIT;
            const tick = () => {
                if (left <= 0) { resendBtn.disabled = false; resendBtn.textContent = 'Resend code'; return; }
                resendBtn.textContent = 'Resend code in ' + left + 's';
                left--;
                setTimeout(tick, 1000);
            };
            tick();
        }
    }

    /* Browser Back button: undo any "Sending…" state */
    window.addEventListener('pageshow', e => {
        if (!e.persisted) return;
        ['sendBtn', 'resetBtn'].forEach(id => { const b = document.getElementById(id); if (b) b.disabled = false; });
    });
})();
