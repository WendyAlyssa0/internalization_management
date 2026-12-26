/* Script for config/portal_guide.php */
(function () {
    var uid = window.PORTAL_GUIDE_DATA.uid;
    var store = {
        get: function (k) { try { return localStorage.getItem('pg.' + uid + '.' + k); } catch (e) { return null; } },
        set: function (k, v) { try { localStorage.setItem('pg.' + uid + '.' + k, v); } catch (e) {} }
    };

    /* Welcome window: once per account in this browser; "Help" reopens it with steps for the page */
    var welcome = document.getElementById('pgWelcome'), pageSteps = document.getElementById('pgPage'), lastFocus = null;
    document.body.appendChild(welcome);   // on top of the top bar and the phone menu
    function openWelcome(fromHelp) {
        if (pageSteps) pageSteps.hidden = !fromHelp;
        welcome.classList.toggle('is-help', !!(fromHelp && pageSteps));   // Help: only the tips of this page
        var ok = welcome.querySelector('button.pg-primary'); if (ok) ok.textContent = fromHelp ? 'OK' : 'OK, start';
        lastFocus = document.activeElement;
        welcome.classList.add('open'); document.body.style.overflow = 'hidden';
        var first = welcome.querySelector('.pg-primary'); if (first) first.focus({ preventScroll: true });   // stay at the top of the window
    }
    function closeWelcome() {
        welcome.classList.remove('open'); document.body.style.overflow = '';
        store.set('welcomed', '1');
        if (lastFocus && lastFocus.focus) lastFocus.focus();
    }
    welcome.addEventListener('click', function (e) {
        if (e.target === welcome) { closeWelcome(); return; }
        if (e.target.closest('[data-welcome-close]')) store.set('welcomed', '1'), (e.target.closest('a') ? null : closeWelcome());
    });
    document.addEventListener('keydown', function (e) { if (e.key === 'Escape' && welcome.classList.contains('open')) closeWelcome(); });
    document.querySelectorAll('[data-open-welcome]').forEach(function (b) { b.addEventListener('click', function () { openWelcome(true); }); });
    if (!store.get('welcomed')) openWelcome(false);
})();
