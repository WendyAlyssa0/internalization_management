/* Script for admin/admin_website_content.php */
(function () {
    var input = document.getElementById('wc_photos');
    if (!input) return;
    var note = document.getElementById('wc_photos_note');
    var box = document.getElementById('wc_previews');
    var MIN = +input.dataset.min || 1200, GOOD = +input.dataset.good || 1600;

    /* Small pictures of the chosen photos; a yellow note when one is too small */
    function preview(files) {
        if (!box) return;
        box.textContent = '';
        box.hidden = !files.length;
        Array.prototype.forEach.call(files, function (f) {
            var fig = document.createElement('figure'), img = document.createElement('img'), cap = document.createElement('figcaption');
            img.alt = '';
            cap.textContent = f.name;
            img.onload = function () {
                var small = img.naturalWidth < MIN;
                fig.classList.toggle('is-small', small);
                cap.textContent = small
                    ? 'Small photo (' + img.naturalWidth + ' × ' + img.naturalHeight + '). It will look blurry. Use one at least ' + GOOD + ' pixels wide.'
                    : 'Good size (' + img.naturalWidth + ' × ' + img.naturalHeight + ')';
                URL.revokeObjectURL(img.src);
            };
            img.src = URL.createObjectURL(f);
            fig.appendChild(img); fig.appendChild(cap); box.appendChild(fig);
        });
    }

    input.addEventListener('change', function () {
        var bad = [], total = 0;
        for (var i = 0; i < input.files.length; i++) {
            var f = input.files[i];
            total += f.size;
            if (!/^image\/(jpeg|png|webp)$/.test(f.type)) bad.push(f.name + ' is not a JPG, PNG or WEBP photo');
            else if (f.size > 5 * 1024 * 1024) bad.push(f.name + ' is larger than 5 MB');
        }
        if (bad.length) {
            AdminWin.error(bad.join('\n'));
            input.value = '';
            note.textContent = '';
            preview([]);
            return;
        }
        preview(input.files);
        note.textContent = input.files.length + ' photo' + (input.files.length === 1 ? '' : 's') + ' selected (' + (total / 1048576).toFixed(1) + ' MB).';
    });
})();
