/* Script for user/user_inbound_home.php */
/* Paging for the lists on this page (same bar as User Management). Pages appear only when a list is longer than its page size. */
(function () {
    document.querySelectorAll('.ib-page ul[data-page-size]').forEach(function (list) {
        var size  = parseInt(list.dataset.pageSize, 10) || 5;
        var noun  = list.dataset.noun || 'item';
        var items = Array.prototype.slice.call(list.children);
        var bar   = list.nextElementSibling && list.nextElementSibling.classList.contains('ib-pager') ? list.nextElementSibling : null;
        if (!bar || items.length <= size) return;

        var total = Math.ceil(items.length / size);
        var page  = 1;
        bar.hidden = false;
        bar.innerHTML = '<span class="ib-pager-info"></span><div class="ib-pager-pages" role="navigation" aria-label="' + noun + ' pages"></div>';
        var info  = bar.querySelector('.ib-pager-info');
        var pages = bar.querySelector('.ib-pager-pages');

        function button(html, target, opts) {
            var b = document.createElement('button');
            b.type = 'button';
            b.innerHTML = html;
            if (opts.arrow) b.classList.add('arrow');
            if (opts.active) { b.classList.add('active'); b.setAttribute('aria-current', 'page'); }
            if (opts.label) b.setAttribute('aria-label', opts.label);
            if (opts.disabled) b.disabled = true;
            else b.addEventListener('click', function () { page = target; render(); });
            pages.appendChild(b);
        }

        function render() {
            var first = (page - 1) * size;
            items.forEach(function (li, i) { li.style.display = (i >= first && i < first + size) ? '' : 'none'; });
            var shown = Math.min(size, items.length - first);
            info.textContent = 'Showing ' + shown + ' of ' + items.length + ' ' + noun + (items.length === 1 ? '' : 's');
            pages.innerHTML = '';
            button('<i class="fa fa-angle-left"></i>', page - 1, { arrow: true, label: 'Previous page', disabled: page <= 1 });
            for (var i = 1; i <= total; i++) button(String(i), i, { active: i === page, label: 'Page ' + i });
            button('<i class="fa fa-angle-right"></i>', page + 1, { arrow: true, label: 'Next page', disabled: page >= total });
        }
        render();
    });
})();
