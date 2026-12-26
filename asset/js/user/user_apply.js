/* Script for user/user_apply.php */
(function () {
    var r = document.getElementById('reason'), c = document.getElementById('reasonCount');
    // Character counter turns amber below 30 and green once the length is valid
    function count() {
        var n = r.value.length;
        c.textContent = n + ' / 500';
        c.classList.toggle('is-short', n > 0 && n < 30);
        c.classList.toggle('is-ok', n >= 30 && n <= 500);
    }
    if (r && c) { r.addEventListener('input', count); count(); }

    // Which typed details are required depends on what the applicant participates as.
    function req(id, label, on) {
        var el = document.getElementById(id);
        el.required = on;
        el.labels[0].textContent = label + (on ? ' *' : ' (optional)');
    }
    function syncType() {
        var t = (document.querySelector('input[name=participant_type]:checked') || {}).value || '';
        req('id_number', t === 'Student' ? 'Student ID Number' : 'Employee ID Number', true);
        req('department', 'Department', t !== 'Non-teaching');
        req('office', 'Office / Unit', t === 'Non-teaching');
        req('position', 'Position / Role', t !== 'Student');
    }
    document.querySelectorAll('input[name=participant_type]').forEach(function (r) { r.addEventListener('change', syncType); });
    syncType();
})();
