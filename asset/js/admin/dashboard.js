/* Script for admin/dashboard.php */
(function () {
    var wrap = document.getElementById('admBellWrap'), btn = document.getElementById('admBell');
    if (!wrap || !btn) return;
    var set = function (open) { wrap.classList.toggle('open', open); btn.setAttribute('aria-expanded', open ? 'true' : 'false'); };
    btn.addEventListener('click', function (e) { e.stopPropagation(); set(!wrap.classList.contains('open')); });
    document.addEventListener('click', function (e) { if (!wrap.contains(e.target)) set(false); });
    document.addEventListener('keydown', function (e) { if (e.key === 'Escape') set(false); });
})();
