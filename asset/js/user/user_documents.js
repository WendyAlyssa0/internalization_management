/* Script for user/user_documents.php */
function submitUpload(input) {
    const form = input.closest('form');
    if (!input.files.length) return;
    const f = input.files[0];

    if (!/\.pdf$/i.test(f.name) || (f.type && f.type !== 'application/pdf')) {
        alert('Only PDF files are accepted. Please save or scan the document as a PDF.');
        input.value = '';
        return;
    }
    if (f.size > 5 * 1024 * 1024) {
        alert('File is larger than 5 MB. Please choose a smaller file.');
        input.value = '';
        return;
    }

    // Do NOT overwrite btn.innerHTML: the <input type="file"> lives inside the label.
    const btn   = form.querySelector('.e-file');
    const icon  = btn.querySelector('.upload-icon');
    const label = btn.querySelector('.upload-label');
    if (icon)  icon.className = 'fa-solid fa-spinner fa-spin upload-icon';
    if (label) label.textContent = 'Uploading…';
    btn.style.pointerEvents = 'none';

    form.submit();
}

/* Passport: show the fields for the chosen availability */
document.querySelectorAll('input[name="availability"]').forEach(function (radio) {
    radio.addEventListener('change', function () {
        document.querySelectorAll('[data-pp]').forEach(function (box) {
            box.hidden = box.dataset.pp !== radio.value;
        });
    });
});
