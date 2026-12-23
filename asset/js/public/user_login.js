/* Script for public/user_login.php */
function togglePw() {
    const pw = document.getElementById('password');
    const icon = document.getElementById('eye-icon');
    if (pw.type === 'password') {
        pw.type = 'text';
        document.querySelector('.toggle-pw').setAttribute('aria-pressed','true');
        icon.innerHTML = '<path d="M17.94 17.94A10.07 10.07 0 0 1 12 20c-7 0-11-8-11-8a18.45 18.45 0 0 1 5.06-5.94M9.9 4.24A9.12 9.12 0 0 1 12 4c7 0 11 8 11 8a18.5 18.5 0 0 1-2.16 3.19m-6.72-1.07a3 3 0 1 1-4.24-4.24"></path><line x1="1" y1="1" x2="23" y2="23"></line>';
    } else {
        pw.type = 'password';
        document.querySelector('.toggle-pw').setAttribute('aria-pressed','false');
        icon.innerHTML = '<path d="M1 12s4-8 11-8 11 8 11 8-4 8-11 8-11-8-11-8z"/><circle cx="12" cy="12" r="3"/>';
    }
}

// Handle login loading state
document.getElementById('loginForm').addEventListener('submit', function(e) {
    // Show full screen overlay
    document.getElementById('loadingOverlay').classList.add('active');

    // Add loading state to button (hides text and icon)
    const btn = document.getElementById('submitBtn');
    btn.classList.add('loading');

    // Eased progress: moves fast, then slows near the end so it never looks "stuck at 100%"
    let progress = 0;
    const progressBar = document.getElementById('progressBarFill');

    window.__loginProgress = setInterval(() => {
        progress += (92 - progress) * 0.04;
        progressBar.style.width = progress.toFixed(1) + '%';
    }, 100);
});

// Caps Lock warning on the password field
(function () {
    const pw = document.getElementById('password');
    const hint = document.getElementById('capsHint');
    const check = e => { hint.hidden = !(e.getModifierState && e.getModifierState('CapsLock')); };
    pw.addEventListener('keydown', check);
    pw.addEventListener('keyup', check);
    pw.addEventListener('blur', () => { hint.hidden = true; });
})();

// Browser Back button: reset the loading overlay if the page is restored from cache
window.addEventListener('pageshow', function (e) {
    if (!e.persisted) return;
    clearInterval(window.__loginProgress);
    document.getElementById('loadingOverlay').classList.remove('active');
    document.getElementById('submitBtn').classList.remove('loading');
    document.getElementById('progressBarFill').style.width = '0%';
});

// After a failed attempt, put the cursor in the password field
if (window.USER_LOGIN_DATA.loginFailed) {
    document.getElementById('password').focus();
}
