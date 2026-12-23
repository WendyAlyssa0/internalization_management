/* Script for admin/website_content.php */
(function () {
    var input = document.getElementById('wc_photos');
    if (!input) return;
    var note = document.getElementById('wc_photos_note');
    input.addEventListener('change', function () {
        var bad = [], total = 0;
        for (var i = 0; i < input.files.length; i++) {
            var f = input.files[i];
            total += f.size;
            if (!/^image\/(jpeg|png|webp)$/.test(f.type)) bad.push(f.name + ' is not a JPG, PNG or WEBP photo');
            else if (f.size > 5 * 1024 * 1024) bad.push(f.name + ' is larger than 5 MB');
        }
        if (bad.length) {
            alert(bad.join('\n'));
            input.value = '';
            note.textContent = '';
            return;
        }
        note.textContent = input.files.length + ' photo' + (input.files.length === 1 ? '' : 's') + ' selected (' + (total / 1048576).toFixed(1) + ' MB).';
    });
})();
