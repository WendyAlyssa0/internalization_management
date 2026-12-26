/* Script for user/user_profile.php */
(function () {
    /* Show / hide password fields */
    document.querySelectorAll('.pf-page .pf-show').forEach(function (btn) {
        btn.addEventListener('click', function () {
            var input = document.getElementById(btn.dataset.for);
            if (!input) return;
            var show = input.type === 'password';
            var label = show ? 'Hide password' : 'Show password';
            input.type = show ? 'text' : 'password';
            btn.setAttribute('aria-pressed', show ? 'true' : 'false');
            btn.setAttribute('aria-label', label);
            btn.title = label;
            var icon = btn.querySelector('i');
            if (icon) icon.className = 'fa-regular ' + (show ? 'fa-eye-slash' : 'fa-eye');
        });
    });

    /* Confirm before danger-zone actions */
    document.querySelectorAll('.pf-page form[data-confirm]').forEach(function (form) {
        form.addEventListener('submit', function (e) { if (!window.confirm(form.dataset.confirm)) e.preventDefault(); });
    });

    /* Delete button unlocks only when DELETE is typed */
    var dz = document.getElementById('dz_confirm'), dzBtn = document.getElementById('dz_delete_btn');
    if (dz && dzBtn) dz.addEventListener('input', function () { dzBtn.disabled = dz.value.trim() !== 'DELETE'; });

    /* Password strength and match */
    var pw = document.getElementById('pw_new'), pc = document.getElementById('pw_confirm');
    var meter = document.getElementById('pw_strength'), meterText = document.getElementById('pw_strength_text'), match = document.getElementById('pw_match');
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
        if (!pw) return;
        var lvl = strength(pw.value);
        if (meter) meter.dataset.level = lvl;
        if (meterText) meterText.textContent = 'Strength: ' + ['not set', 'weak', 'fair', 'good', 'strong'][lvl] + (pw.value && pw.value.length < 8 ? ' (at least 8 characters)' : '');
        if (match && pc) {
            if (!pc.value) { match.textContent = ''; match.className = 'pf-match'; }
            else if (pc.value === pw.value) { match.textContent = 'Passwords match'; match.className = 'pf-match ok'; }
            else { match.textContent = 'Passwords do not match yet'; match.className = 'pf-match bad'; }
        }
    }
    if (pw) pw.addEventListener('input', update);
    if (pc) pc.addEventListener('input', update);
})();
