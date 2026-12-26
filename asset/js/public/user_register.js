/* Script for public/user_register.php */
const stepNodes = document.querySelectorAll('#stepper .st');
const lineNodes = document.querySelectorAll('#stepper .line');

/* The line under the title: what to do in this step */
const STEP_TEXT = {
    1: 'Write your name as it appears on your PSU ID.',
    2: 'Your role helps us show the programs open to you.',
    3: 'You will use your PSU email to log in.',
    4: 'Last step! Create your password.'
};

function updateStepper(step) {
    const line = document.getElementById('stepText');
    if (line && !document.querySelector('.alert-success')) line.textContent = STEP_TEXT[step] || '';
    stepNodes.forEach(node => {
        const s = Number(node.dataset.s);
        node.classList.toggle('active', s === step);
        node.classList.toggle('done', s < step);
        node.setAttribute('role', s < step ? 'button' : 'presentation');
        node.setAttribute('tabindex', s < step ? '0' : '-1');
        node.setAttribute('aria-current', s === step ? 'step' : 'false');
    });
    lineNodes.forEach((line, i) => line.classList.toggle('fill', i + 1 < step));
}

function validateStep(n) {
    // Shows a message under every field that needs attention (account.js)
    const box = document.getElementById('step-' + n);
    if (window.accountCheck) return window.accountCheck(box);
    // account.js did not load: use the browser's own messages, so Next still works
    const bad = Array.from(box.querySelectorAll('input, select')).find(f => !f.disabled && f.offsetParent !== null && !f.checkValidity());
    if (bad) bad.reportValidity();
    return !bad;
}

function nextStep(step, validateFrom = null) {
    if (validateFrom !== null && !validateStep(validateFrom)) return;
    document.querySelectorAll('.form-step').forEach(el => el.classList.remove('active'));
    document.getElementById('step-' + step).classList.add('active');
    updateStepper(step);
    document.querySelector('#step-' + step + ' .step-title').focus({ preventScroll: true });
    const card = document.querySelector('.register-card');
    if (card && card.getBoundingClientRect().top < 0) card.scrollIntoView({ behavior: 'smooth', block: 'start' });
}

// Completed steps in the stepper are clickable
stepNodes.forEach(node => {
    const go = () => { if (node.classList.contains('done')) nextStep(Number(node.dataset.s)); };
    node.addEventListener('click', go);
    node.addEventListener('keydown', e => { if (e.key === 'Enter' || e.key === ' ') { e.preventDefault(); go(); } });
});

// Enter moves to the next step instead of submitting early
document.getElementById('registerForm').addEventListener('keydown', e => {
    const t = e.target;
    if (e.key !== 'Enter' || t.tagName !== 'INPUT' || t.type === 'checkbox' || t.type === 'radio') return;
    const n = Number(t.closest('.form-step').id.split('-')[1]);
    if (n < 4) { e.preventDefault(); nextStep(n + 1, n); }
});

// Prevent double submits
document.getElementById('registerForm').addEventListener('submit', () => {
    const b = document.getElementById('submitBtn');
    b.disabled = true; b.textContent = 'Creating account…';
});
window.addEventListener('pageshow', e => {
    if (!e.persisted) return;
    const b = document.getElementById('submitBtn');
    b.disabled = false; b.textContent = 'Create my account';
});

function validateFinal() {
    for (let n = 1; n <= 4; n++) {
        if (!validateStep(n)) { nextStep(n); validateStep(n); return false; }
    }
    return true;
}

function togglePw() {
    const pw = document.getElementById('pw');
    const pw2 = document.getElementById('pw2');
    const type = pw.type === 'password' ? 'text' : 'password';
    pw.type = type; pw2.type = type;
    document.querySelectorAll('.toggle-pw').forEach(b => b.setAttribute('aria-pressed', String(type === 'text')));
}

document.getElementById('pw').addEventListener('input', function () {
    const v = this.value;
    let score = 0;
    if (v.length >= 8) score++;
    if (/[A-Z]/.test(v) && /[a-z]/.test(v)) score++;
    if (/\d/.test(v)) score++;
    if (/[^A-Za-z0-9]/.test(v)) score++;
    const colors = ['#ef4444', '#f59e0b', '#84cc16', '#10b981'];
    const labels = ['Weak', 'Fair', 'Good', 'Strong'];
    document.querySelectorAll('#strength i').forEach((bar, i) => {
        bar.style.background = (v && i < score) ? colors[score - 1] : '';
    });
    document.getElementById('strengthText').textContent = v ? labels[Math.max(score - 1, 0)] : '';
});

const TYPE_HINTS = {
    'Student': 'You are enrolled at PSU.',
    'Faculty': 'You are an instructor or professor.',
    'Non-teaching': 'You work in an office or in support services.'
};
const ID_PLACEHOLDER = { 'Student': 'e.g. 21-UR-0001', 'Faculty': 'e.g. PSU-2015-0123', 'Non-teaching': 'e.g. PSU-2015-0123' };

// campus_id => [program names], from the degree_programs table.
const PROGRAMS_BY_CAMPUS = window.REGISTER_DATA.PROGRAMS_BY_CAMPUS;
const EMAIL_DOMAIN = window.REGISTER_DATA.EMAIL_DOMAIN;
let selectedProgram = window.REGISTER_DATA.selectedProgram;
let currentType = 'Student';

// The program list stays locked until a campus is chosen, then shows only that campus's programs.
function filterPrograms() {
    const campusId = document.getElementById('campus_id').value;
    const select = document.getElementById('program');
    if (select.value) selectedProgram = select.value;

    select.innerHTML = '';
    const programs = campusId ? (PROGRAMS_BY_CAMPUS[campusId] || []) : [];
    const placeholder = new Option(
        !campusId ? 'Choose a campus first'
            : (programs.length ? 'Choose your program' : 'No programs listed for this campus'), '');
    select.add(placeholder);
    programs.forEach(name => select.add(new Option(name, name, false, name === selectedProgram)));
    select.disabled = !campusId || programs.length === 0;
    select.required = currentType !== 'Non-teaching';
}

function showField(id, visible, requiredInputId = null) {
    document.getElementById(id).style.display = visible ? '' : 'none';
    if (requiredInputId) document.getElementById(requiredInputId).required = visible;
}

function setLabel(id, text, required) {
    const label = document.getElementById(id);
    if (label) label.innerHTML = text + (required ? ' <span class="req" aria-hidden="true">*</span>' : ' <span class="opt">(optional)</span>');
}

function toggleAccountType(type) {
    currentType = type;
    const isStudent = type === 'Student';
    const isFaculty = type === 'Faculty';
    const isNonTeaching = type === 'Non-teaching';

    showField('program-field', !isNonTeaching, 'program');
    showField('year-field', isStudent, 'student_year');
    showField('rank-field', isFaculty, 'faculty_rank');

    // Typed profile fields: which are required depends on the classification.
    document.getElementById('department').required = !isNonTeaching;
    document.getElementById('office').required = isNonTeaching;
    document.getElementById('position').required = !isStudent;
    setLabel('departmentLabel', isStudent ? 'Department or college' : 'Department', !isNonTeaching);
    setLabel('officeLabel', 'Office or unit', isNonTeaching);
    setLabel('positionLabel', 'Position', !isStudent);
    setLabel('idLabel', isStudent ? 'Student number' : 'Employee number', true);
    document.getElementById('id_number').placeholder = ID_PLACEHOLDER[type] || '';
    document.getElementById('position').placeholder = isStudent ? 'e.g. Student, Class President'
        : (isFaculty ? 'e.g. Instructor I, Program Chair' : 'e.g. Administrative Officer II');

    setLabel('programLabel', isFaculty ? 'Program you teach in' : 'Program', true);
    document.getElementById('typeHint').textContent = TYPE_HINTS[type] || '';
    filterPrograms();
    foldOptional();
}

// Optional profile fields stay behind one link, so the step is short
const moreFields = document.getElementById('moreFields');
function foldOptional() {
    const box = document.querySelector('.profile-box');
    let any = false, filled = false;
    box.querySelectorAll('.form-group').forEach(g => {
        const f = g.querySelector('input, select');
        const extra = !f.required && g.style.display !== 'none';
        g.classList.toggle('is-extra', extra);
        if (!extra) return;
        any = true;
        if (f.value) filled = true;
    });
    if (filled) box.classList.add('show-more');
    moreFields.hidden = !any || box.classList.contains('show-more');
    moreFields.textContent = '+ Add more details (optional)';
}
moreFields.addEventListener('click', () => {
    document.querySelector('.profile-box').classList.add('show-more');
    moreFields.hidden = true;
    document.querySelector('.profile-box .is-extra input').focus();
});

// Student / employee number: capital letters, no spaces, clear message when the format is wrong
(function () {
    const idInput = document.getElementById('id_number');
    const check = () => {
        idInput.value = idInput.value.toUpperCase().replace(/\s+/g, '');
        const word = currentType === 'Student' ? 'student number' : 'employee number';
        idInput.setCustomValidity(idInput.value && !/^[A-Z0-9][A-Z0-9-]{3,29}$/.test(idInput.value)
            ? 'Your ' + word + ' should be 4 to 30 letters, numbers and dashes only.' : '');
    };
    idInput.addEventListener('input', check);
    idInput.addEventListener('blur', check);
})();

// The PSU email is required and is the login. The personal email is optional.
function checkEmails() {
    const inst = document.getElementById('institutional_email');
    const pers = document.getElementById('personal_email');
    const v = inst.value.trim().toLowerCase(), p = pers.value.trim().toLowerCase();
    inst.setCustomValidity(!v ? 'Enter your PSU email. It ends in ' + EMAIL_DOMAIN + '.'
        : (!v.endsWith(EMAIL_DOMAIN) ? 'Your PSU email must end in ' + EMAIL_DOMAIN + '. Put any other address under Personal email.' : ''));
    pers.setCustomValidity(p && v === p ? 'Your personal email must be different from your PSU email.' : '');
    document.getElementById('loginHint').textContent = v && v.endsWith(EMAIL_DOMAIN) ? 'You will log in with ' + v + '.' : '';
}
document.getElementById('institutional_email').addEventListener('input', checkEmails);
document.getElementById('personal_email').addEventListener('input', checkEmails);

// Live "passwords match" feedback
function checkMatch() {
    const a = document.getElementById('pw'), b = document.getElementById('pw2'), t = document.getElementById('matchText');
    if (!b.value) { t.textContent = ''; t.className = 'match-text'; b.setCustomValidity(''); return; }
    const ok = a.value === b.value;
    t.textContent = ok ? '✓ Passwords match' : 'Passwords do not match';
    t.className = 'match-text ' + (ok ? 'ok' : 'bad');
    b.setCustomValidity(ok ? '' : 'Passwords do not match.');
}
document.getElementById('pw').addEventListener('input', checkMatch);
document.getElementById('pw2').addEventListener('input', checkMatch);

// Link labels to fields; mark fields "touched" after the user leaves them (inline error styling)
document.querySelectorAll('.form-group').forEach(g => {
    const l = g.querySelector('label.form-label');
    const f = g.querySelector('input:not([type=radio]):not([type=checkbox]), select');
    if (l && f) { if (!f.id) f.id = 'f_' + f.name; l.htmlFor = f.id; }
});
document.querySelectorAll('.form-input').forEach(el => {
    el.addEventListener('blur', () => el.classList.add('touched'));
    el.addEventListener('change', () => el.classList.add('touched'));
});

/* Duplicate accounts: check while typing, so the applicant learns at the step itself.
   The server checks again when the form is sent. */
async function dupCheck(data) {
    const fd = new FormData();
    fd.append('action', 'check_duplicate');
    Object.entries(data).forEach(([k, v]) => fd.append(k, v));
    try {
        const r = await fetch('user_register.php', { method: 'POST', body: fd, credentials: 'same-origin' });
        const j = await r.json();
        return j.ok ? !!j.taken : false;   // on any problem, let the server decide on submit
    } catch (e) { return false; }
}
const dupMsg = 'Already registered. Log in instead, or contact the Internationalization Office.';
function markDup(input, noteId, taken, text) {
    const note = document.getElementById(noteId);
    if (text) note.innerHTML = text;
    note.hidden = !taken;
    input.setCustomValidity(taken ? dupMsg : '');
}
// Step 1: same name + date of birth
async function checkPerson() {
    const f = document.querySelector('[name=first_name]').value.trim();
    const l = document.querySelector('[name=last_name]').value.trim();
    const dob = document.getElementById('date_of_birth');
    if (!f || !l || !dob.value) { markDup(dob, 'personDup', false); return; }
    markDup(dob, 'personDup', await dupCheck({ field: 'person', first: f, last: l, dob: dob.value }));
}
['first_name', 'last_name'].forEach(n => document.querySelector('[name=' + n + ']').addEventListener('change', checkPerson));
document.getElementById('date_of_birth').addEventListener('change', checkPerson);
// Step 2: student / employee number
document.getElementById('id_number').addEventListener('change', async function () {
    if (!/^[A-Z0-9][A-Z0-9-]{3,29}$/.test(this.value)) { document.getElementById('idDup').hidden = true; return; }
    markDup(this, 'idDup', await dupCheck({ field: 'id', value: this.value }));
});
// Step 3: is the email used already?
['institutional_email', 'personal_email'].forEach(id => {
    document.getElementById(id).addEventListener('change', async function () {
        const v = this.value.trim();
        if (v && this.validity.typeMismatch) return;
        const taken = v ? await dupCheck({ field: 'email', value: v }) : false;
        const note = document.getElementById('emailDup');
        if (taken) {
            note.dataset.owner = id;
            markDup(this, 'emailDup', true, '<b></b> already has an account. <a href="user_login.php">Log in</a> instead, or use a different address.');
            note.querySelector('b').textContent = v;
        } else if (note.dataset.owner === id) {
            markDup(this, 'emailDup', false);
        }
        if (!taken) checkEmails();
    });
});

document.addEventListener('DOMContentLoaded', () => {
    updateStepper(window.REGISTER_DATA.step);
    toggleAccountType(window.REGISTER_DATA.accountType);
    checkEmails();
});
