/* Script for admin/announcements.php */
(function () {
  const $ = id => document.getElementById(id);
  const modal = $('announcementModal'), form = $('announcementForm');
  const titleIn = $('title'), contentIn = $('announcement'), pubIn = $('publish_date'), expIn = $('expiry_date'), statusIn = $('status'), fileIn = $('attachment');
  let lastFocus = null, toastTimer = null, filter = 'all', query = '', page = 1;
  const PAGE_SIZE = window.ANNOUNCEMENTS_DATA.PAGE_SIZE;

  const pad = n => String(n).padStart(2, '0');
  const localToday = () => { const d = new Date(); return d.getFullYear() + '-' + pad(d.getMonth() + 1) + '-' + pad(d.getDate()); };
  const addDays = (s, n) => { const d = new Date(s + 'T00:00:00'); d.setDate(d.getDate() + n); return d.getFullYear() + '-' + pad(d.getMonth() + 1) + '-' + pad(d.getDate()); };

  function showToast(message, type) {
    const t = $('toast');
    $('toastMessage').textContent = message;
    t.className = 'an-toast' + (type === 'error' ? ' error' : '');
    t.querySelector('i').className = 'fa-solid ' + (type === 'error' ? 'fa-circle-exclamation' : 'fa-circle-check');
    requestAnimationFrame(() => t.classList.add('show'));
    clearTimeout(toastTimer);
    toastTimer = setTimeout(() => t.classList.remove('show'), 3200);
  }

  /* ---------- filter + search ---------- */
  const rows = () => [...document.querySelectorAll('#announcementTable tr')];
  function applyFilter() {
    const all = rows();
    const matches = all.filter(r => (filter === 'all' || r.dataset.state === filter) && (!query || (r.dataset.search || '').includes(query)));
    const total = all.length;

    const totalPages = Math.max(1, Math.ceil(matches.length / PAGE_SIZE));
    if (page > totalPages) page = totalPages;
    const first = (page - 1) * PAGE_SIZE;
    const onPage = matches.slice(first, first + PAGE_SIZE);
    all.forEach(r => { r.hidden = !onPage.includes(r); });

    $('anEmpty').hidden = matches.length > 0;
    if (total) { $('anEmptyTitle').textContent = 'Nothing matches'; $('anEmptyText').textContent = 'Try another filter or search word.'; }

    $('anFoot').hidden = !total || matches.length === 0;
    $('anPageInfo').textContent = `Showing ${onPage.length} of ${matches.length} announcement${matches.length === 1 ? '' : 's'}`;
    const btns = $('anPageButtons');
    btns.innerHTML = '';
    const add = (html, target, o) => {
      let el;
      if (o.disabled) { el = document.createElement('button'); el.type = 'button'; el.disabled = true; }
      else {
        el = document.createElement('a'); el.href = '#';
        el.addEventListener('click', e => { e.preventDefault(); page = target; applyFilter(); });
      }
      el.innerHTML = html;
      if (o.arrow) el.classList.add('page-arrow');
      if (o.active) el.classList.add('active');
      if (o.label) el.setAttribute('aria-label', o.label);
      btns.append(el);
    };
    add('<i class="fa-solid fa-chevron-left"></i>', page - 1, { arrow: true, label: 'Previous page', disabled: page <= 1 });
    for (let i = 1; i <= totalPages; i++) add(String(i), i, { active: i === page, label: 'Page ' + i });
    add('<i class="fa-solid fa-chevron-right"></i>', page + 1, { arrow: true, label: 'Next page', disabled: page >= totalPages });
  }
  document.querySelectorAll('.an-tab').forEach(tab => tab.addEventListener('click', () => {
    document.querySelectorAll('.an-tab').forEach(t => { t.classList.remove('active'); t.setAttribute('aria-selected', 'false'); });
    tab.classList.add('active'); tab.setAttribute('aria-selected', 'true');
    filter = tab.dataset.filter; page = 1; applyFilter();
  }));
  $('searchAnnouncement').addEventListener('input', e => { query = e.target.value.trim().toLowerCase(); page = 1; applyFilter(); });

  /* ---------- modal ---------- */
  function openModal() {
    lastFocus = document.activeElement;
    modal.classList.add('open');
    document.body.style.overflow = 'hidden';
    setTimeout(() => titleIn.focus(), 30);
  }
  function closeModal() {
    modal.classList.remove('open');
    document.body.style.overflow = '';
    if (lastFocus) lastFocus.focus();
  }
  function resetForm() {
    form.reset();
    $('formId').value = '';
    $('formAction').value = 'save';
    [titleIn, contentIn, pubIn, expIn].forEach(i => i.classList.remove('is-bad'));
    $('dropTitle').textContent = 'Choose a file or drop it here';
    $('currentFile').classList.remove('show');
  }
  function updateHints() {
    const n = [...contentIn.value].length;
    $('contentCount').textContent = n.toLocaleString() + ' / 5,000';
    const pub = pubIn.value, exp = expIn.value, today = localToday();
    const hint = $('dateHint'), text = $('dateHintText');
    let msg = '', bad = false;
    if (pub && exp && exp < pub) { msg = 'The expiry date cannot be earlier than the posting date.'; bad = true; }
    else if (pub && exp) {
      const days = Math.round((new Date(exp + 'T00:00:00') - new Date(pub + 'T00:00:00')) / 86400000) + 1;
      msg = `Shown on the website for ${days} day${days === 1 ? '' : 's'}.`;
    }
    hint.classList.toggle('is-error', bad);
    expIn.classList.toggle('is-bad', bad);
    text.textContent = msg;
    const note = $('liveNote');
    if (statusIn.value === 'completed') note.textContent = 'Completed: hidden from the website.';
    else if (pub && pub > today) note.textContent = 'Scheduled: appears on the website on ' + new Date(pub + 'T00:00:00').toLocaleDateString('en-US', { month: 'short', day: 'numeric', year: 'numeric' }) + '.';
    else if (exp && exp < today) note.textContent = 'This date range has already ended, so it will not show on the website.';
    else note.textContent = 'Shown on the website right after saving.';
  }
  [contentIn, pubIn, expIn, statusIn].forEach(el => el.addEventListener('input', updateHints));
  statusIn.addEventListener('change', updateHints);

  window.openAddModal = () => {
    resetForm();
    $('modalTitle').textContent = 'New Announcement';
    $('modalSubtitle').textContent = 'It appears in Announcements & Invitations on the public website.';
    $('modalIcon').className = 'fa-solid fa-bullhorn';
    $('formSubmitLabel').textContent = 'Publish Announcement';
    pubIn.value = localToday();
    expIn.value = addDays(localToday(), 30);
    $('dropHint').textContent = 'PDF, Word, JPG or PNG.';
    updateHints();
    openModal();
  };

  window.openEditModal = (data) => {
    resetForm();
    $('formId').value = data.id;
    titleIn.value = data.title || '';
    contentIn.value = data.announcement || '';
    pubIn.value = data.publish_date || '';
    expIn.value = data.expiry_date || '';
    statusIn.value = data.status || 'ongoing';
    $('modalTitle').textContent = 'Edit Announcement';
    $('modalSubtitle').textContent = 'Changes appear on the public website right after saving.';
    $('modalIcon').className = 'fa-solid fa-pen';
    $('formSubmitLabel').textContent = 'Save Changes';
    $('dropHint').textContent = 'Leave empty to keep the current attachment.';
    if (data.attachment_path) {
      $('currentFileLink').href = '../' + data.attachment_path;
      $('currentFileLink').textContent = data.attachment_path.split('/').pop();
      $('currentFile').classList.add('show');
    }
    updateHints();
    openModal();
  };

  $('modalClose').onclick = closeModal;
  $('modalCancel').onclick = closeModal;
  modal.addEventListener('click', e => { if (e.target === modal) closeModal(); });
  document.addEventListener('keydown', e => { if (e.key === 'Escape' && modal.classList.contains('open')) closeModal(); });

  /* ---------- attachment picker ---------- */
  const drop = $('dropZone');
  fileIn.addEventListener('change', () => {
    const f = fileIn.files[0];
    if (!f) { $('dropTitle').textContent = 'Choose a file or drop it here'; return; }
    if (f.size > 10 * 1024 * 1024) { showToast('That file is larger than 10 MB.', 'error'); fileIn.value = ''; return; }
    $('dropTitle').textContent = f.name + ' (' + (f.size / 1024 / 1024).toFixed(1) + ' MB)';
  });
  ['dragenter', 'dragover'].forEach(ev => drop.addEventListener(ev, e => { e.preventDefault(); drop.classList.add('drag'); }));
  ['dragleave', 'drop'].forEach(ev => drop.addEventListener(ev, e => { e.preventDefault(); drop.classList.remove('drag'); }));
  drop.addEventListener('drop', e => {
    if (!e.dataTransfer.files.length) return;
    fileIn.files = e.dataTransfer.files;
    fileIn.dispatchEvent(new Event('change'));
  });

  /* ---------- submit (same request as before) ---------- */
  form.addEventListener('submit', async e => {
    e.preventDefault();
    let firstBad = null;
    [titleIn, contentIn, pubIn, expIn].forEach(i => {
      const bad = !i.value.trim();
      i.classList.toggle('is-bad', bad);
      if (bad && !firstBad) firstBad = i;
    });
    if (firstBad) { showToast('Please fill in all required fields.', 'error'); firstBad.focus(); return; }
    if (expIn.value < pubIn.value) { showToast('The expiry date cannot be earlier than the posting date.', 'error'); expIn.focus(); return; }

    const btn = $('formSubmit'), label = $('formSubmitLabel'), old = label.textContent;
    btn.disabled = true; label.textContent = 'Saving…';
    try {
      const res = await fetch('announcement_save.php', { method: 'POST', body: new FormData(form) });
      const data = await res.json();
      if (!data.ok) { showToast(data.message || 'Something went wrong.', 'error'); return; }
      showToast($('formId').value !== '' ? 'Announcement updated.' : 'Announcement published.');
      setTimeout(() => location.reload(), 700);
    } catch (err) {
      showToast('Network error. Please try again.', 'error');
    } finally {
      btn.disabled = false; label.textContent = old;
    }
  });

  applyFilter();
})();
