/* Script for user/post_program.php */
/* File checks before upload (type, size, how many at a time) */
document.querySelectorAll('.pp-page .pp-upload input[type=file]').forEach(function (input) {
    input.addEventListener('change', function () {
        var max = parseInt(input.dataset.max || '1', 10);
        var images = input.accept.indexOf('image/') !== -1;
        if (input.files.length > max) {
            alert('Please choose up to ' + max + ' files at a time.');
            input.value = ''; return;
        }
        for (var i = 0; i < input.files.length; i++) {
            var f = input.files[i];
            var okType = images ? /\.(pdf|jpe?g|png)$/i.test(f.name) : /\.pdf$/i.test(f.name);
            if (!okType) { alert(f.name + ': ' + (images ? 'only JPG, PNG or PDF files are accepted.' : 'only PDF files are accepted.')); input.value = ''; return; }
            if (f.size > 5 * 1024 * 1024) { alert(f.name + ' is larger than 5 MB.'); input.value = ''; return; }
        }
    });
});

/* Confirmations. The narrative report's prompt used to be written with \x27 inside an
   onclick attribute, which is invalid JavaScript there, so it never showed. */
document.querySelectorAll('.pp-page form[data-confirm]').forEach(function (form) {
    form.addEventListener('submit', function (e) {
        if (!window.confirm(form.dataset.confirm)) e.preventDefault();
    });
});

/* One click only: disable the Submit button while the upload is sending */
document.querySelectorAll('.pp-page form.pp-upload').forEach(function (form) {
    form.addEventListener('submit', function (e) {
        if (e.defaultPrevented) return;
        var btn = form.querySelector('.pp-btn');
        if (btn) setTimeout(function () { btn.disabled = true; btn.innerHTML = '<i class="fa-solid fa-spinner fa-spin" aria-hidden="true"></i> Sending…'; }, 0);
    });
});

/* Narrative report: live character count (300 minimum, 20,000 maximum) */
document.querySelectorAll('.pp-page textarea[data-count]').forEach(function (ta) {
    var out = document.getElementById(ta.dataset.count);
    if (!out) return;
    var min = parseInt(ta.dataset.min || '300', 10), max = parseInt(ta.dataset.max || '20000', 10);
    var update = function () {
        var n = ta.value.trim().length;
        out.textContent = n.toLocaleString() + ' / ' + max.toLocaleString();
        out.classList.toggle('is-short', n > 0 && n < min);
        out.classList.toggle('is-ok', n >= min);
    };
    ta.addEventListener('input', update);
    update();
});
