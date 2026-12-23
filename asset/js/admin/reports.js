/* Script for admin/reports.php */
(function () {
    var modal = document.getElementById('programModal');
    function open() { modal.classList.add('open'); document.body.style.overflow = 'hidden'; }
    function close() { modal.classList.remove('open'); document.body.style.overflow = ''; }
    document.querySelectorAll('[data-open-modal]').forEach(function (b) { b.addEventListener('click', open); });
    modal.addEventListener('click', function (e) { if (e.target === modal || e.target.closest('[data-close-modal]')) close(); });
    document.addEventListener('keydown', function (e) { if (e.key === 'Escape') close(); });
})();
