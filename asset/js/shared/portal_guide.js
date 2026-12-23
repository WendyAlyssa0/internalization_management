/* Script for config/portal_guide.php */
(function () {
    var uid = window.PORTAL_GUIDE_DATA.uid;
    var store = {
        get: function (k) { try { return localStorage.getItem('pg.' + uid + '.' + k); } catch (e) { return null; } },
        set: function (k, v) { try { localStorage.setItem('pg.' + uid + '.' + k, v); } catch (e) {} }
    };

    /* Page guide: move it under the page title, then remember hide / show */
    var guide = document.getElementById('pgGuide'), show = document.getElementById('pgGuideShow');
    if (guide) {
        var header = document.querySelector('.page-body :is(.ap-header, .pd-header, .apply-hero, .apps-header, .docs-header, .mt-header, .pp-header, .np-header, .ad-header, .hd-hello, .ib-head, .pf-header)');
        if (header && header.parentNode) {
            header.parentNode.insertBefore(show, header.nextSibling);
            header.parentNode.insertBefore(guide, header.nextSibling);
        } else {
            var body = document.querySelector('.page-body');
            if (body) { body.insertBefore(show, body.firstChild); body.insertBefore(guide, body.firstChild); }
        }
        var key = 'guide.' + guide.dataset.guideKey;
        function set(hidden) { guide.hidden = hidden; show.hidden = !hidden; }
        // On a phone the help starts closed, so the page itself comes first
        var saved = store.get(key);
        set(saved === 'hidden' || (saved !== 'shown' && window.innerWidth <= 760));
        document.getElementById('pgGuideClose').addEventListener('click', function () { set(true); store.set(key, 'hidden'); show.focus(); });
        show.addEventListener('click', function () { set(false); store.set(key, 'shown'); });
    }

    /* Welcome window: once per account in this browser; "How it works" reopens it */
    var welcome = document.getElementById('pgWelcome'), lastFocus = null;
    function openWelcome() {
        lastFocus = document.activeElement;
        welcome.classList.add('open'); document.body.style.overflow = 'hidden';
        var first = welcome.querySelector('.pg-primary'); if (first) first.focus();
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
    document.querySelectorAll('[data-open-welcome]').forEach(function (b) { b.addEventListener('click', openWelcome); });
    if (!store.get('welcomed')) openWelcome();
})();