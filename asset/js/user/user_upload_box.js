/* The dashed upload boxes (.u-up): drop a file or click, then the box shows the file name.
   Wrong type or too big: the box says why and empties itself.
   Used by user/user_travel_information.php and user/user_post_program.php. */
(function () {
    'use strict';
    const MAX = 5 * 1024 * 1024;
    document.querySelectorAll('.u-up input[type=file]').forEach(input => {
        const box = input.closest('.u-up'), name = box.querySelector('[data-name]'), hint = name ? name.textContent : '';
        const allowed = input.accept.split(',').map(x => x.trim().toLowerCase()).filter(x => x[0] === '.');
        const most = parseInt(input.dataset.max || '1', 10);

        function problem(files) {
            if (files.length > most) return 'Choose up to ' + most + (most === 1 ? ' file.' : ' files at a time.');
            for (const f of files) {
                if (!allowed.some(x => f.name.toLowerCase().endsWith(x))) return f.name + ' is not accepted. Use ' + allowed.filter(x => x !== '.jpeg').map(x => x.slice(1).toUpperCase()).join(', ') + '.';
                if (f.size > MAX) return f.name + ' is larger than 5 MB.';
            }
            return '';
        }
        input.addEventListener('change', () => {
            const files = Array.from(input.files), wrong = problem(files);
            if (wrong) input.value = '';
            box.classList.toggle('has-file', !wrong && files.length > 0);
            box.classList.toggle('is-wrong', wrong !== '');
            if (name) name.textContent = wrong || (files.length ? files.map(f => f.name).join(', ') : hint);
            box.dispatchEvent(new CustomEvent('filechange', { bubbles: true }));
        });
        ['dragenter', 'dragover'].forEach(t => box.addEventListener(t, () => box.classList.add('is-over')));
        ['dragleave', 'drop'].forEach(t => box.addEventListener(t, () => box.classList.remove('is-over')));
    });
})();
