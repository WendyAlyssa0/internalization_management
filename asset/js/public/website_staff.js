/* Script for public/website.php */
(function () {
  const STAFF = window.WEBSITE_STAFF_DATA.STAFF;
  const overlay = document.getElementById('personOverlay');
  document.body.appendChild(overlay); // the About section clips its children, so the window lives at page level
  const $ = id => document.getElementById(id);
  let opener = null;
  const initials = n => n.trim().split(/\s+/).filter(w => /[A-Za-z]/.test(w[0])).slice(0, 2).map(w => w[0]).join('').toUpperCase() || '?';

  function open(i, btn) {
    const p = STAFF[i];
    if (!p) return;
    opener = btn;
    const photo = $('personPhoto');
    photo.textContent = initials(p.name);
    if (p.photo) {
      const img = new Image();
      img.alt = p.name;
      img.src = '../' + p.photo;
      img.onerror = () => img.remove();
      photo.appendChild(img);
    }
    $('personName').textContent = p.name;
    $('personPos').textContent = p.position;
    $('personPos').hidden = !p.position;
    const mail = $('personEmail');
    mail.hidden = !p.email;
    if (p.email) { mail.href = 'mailto:' + p.email; mail.textContent = p.email; }
    $('personDetails').textContent = p.details || 'More information about ' + p.name + ' will be posted soon.';
    $('personDetails').classList.toggle('is-pending', !p.details);
    overlay.hidden = false;
    requestAnimationFrame(() => overlay.classList.add('open'));
    document.body.style.overflow = 'hidden';
    $('personClose').focus();
  }
  function close() {
    if (overlay.hidden) return;
    overlay.classList.remove('open');
    overlay.hidden = true;
    document.body.style.overflow = '';
    if (opener) opener.focus();
  }
  document.querySelectorAll('.office-person[data-person]').forEach(btn =>
    btn.addEventListener('click', () => open(+btn.dataset.person, btn)));
  $('personClose').addEventListener('click', close);
  overlay.addEventListener('click', e => { if (e.target === overlay) close(); });
  document.addEventListener('keydown', e => {
    if (overlay.hidden) return;
    if (e.key === 'Escape') close();
    if (e.key === 'Tab') { // keep focus inside the window
      const f = [...overlay.querySelectorAll('button, a[href]:not([hidden])')];
      const first = f[0], last = f[f.length - 1];
      if (e.shiftKey && document.activeElement === first) { e.preventDefault(); last.focus(); }
      else if (!e.shiftKey && document.activeElement === last) { e.preventDefault(); first.focus(); }
    }
  });
})();
