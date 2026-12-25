/* Script for user/settings.php */
(function () {
    /* Show / hide password */
    document.querySelectorAll('.st-page .toggle-password').forEach(function (btn) {
        btn.addEventListener('click', function () {
            var input = document.getElementById(btn.dataset.for);
            if (!input) return;
            var show = input.type === 'password';
            input.type = show ? 'text' : 'password';
            btn.setAttribute('aria-pressed', show ? 'true' : 'false');
            btn.setAttribute('aria-label', show ? 'Hide password' : 'Show password');
            btn.title = show ? 'Hide password' : 'Show password';
            var icon = btn.querySelector('i');
            if (icon) icon.className = 'fa-regular ' + (show ? 'fa-eye-slash' : 'fa-eye');
        });
    });

    /* Strength and match */
    var pw = document.getElementById('new-password'), pc = document.getElementById('confirm-password');
    var meter = document.getElementById('stStrength'), text = document.getElementById('stStrengthText'), match = document.getElementById('stMatch');
    function strength(v) {
        if (!v) return 0;
        var s = 0;
        if (v.length >= 8) s++;
        if (v.length >= 12) s++;
        if (/[a-z]/.test(v) && /[A-Z]/.test(v)) s++;
        if (/\d/.test(v) && /[^A-Za-z0-9]/.test(v)) s++;
        return Math.max(1, Math.min(4, s));
    }
    function update() {
        var lvl = strength(pw.value);
        meter.dataset.level = lvl;
        text.textContent = 'Strength: ' + ['not set', 'weak', 'fair', 'good', 'strong'][lvl] + (pw.value && pw.value.length < 8 ? ' (at least 8 characters)' : '');
        if (!pc.value) { match.textContent = ''; match.className = 'st-hint'; }
        else if (pc.value === pw.value) { match.textContent = 'Passwords match'; match.className = 'st-hint ok'; }
        else { match.textContent = 'Passwords do not match yet'; match.className = 'st-hint bad'; }
    }
    if (pw && pc && meter && text && match) { pw.addEventListener('input', update); pc.addEventListener('input', update); }
})();
