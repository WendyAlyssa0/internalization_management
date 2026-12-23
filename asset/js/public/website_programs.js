/* Script for public/website.php */
  const J = window.WEBSITE_PROGRAMS_DATA.J;
  const rawPartners = J.partners;

  // Line icons (no emoji)
  const ICONS = {"cap": "<svg class=\"ic\" viewBox=\"0 0 24 24\" fill=\"none\" stroke=\"currentColor\" stroke-width=\"2\" stroke-linecap=\"round\" stroke-linejoin=\"round\" aria-hidden=\"true\"><path d=\"M22 10 12 5 2 10l10 5 10-5z\"/><path d=\"M6 12v5c3 2 9 2 12 0v-5\"/></svg>", "teacher": "<svg class=\"ic\" viewBox=\"0 0 24 24\" fill=\"none\" stroke=\"currentColor\" stroke-width=\"2\" stroke-linecap=\"round\" stroke-linejoin=\"round\" aria-hidden=\"true\"><path d=\"M3 4h18\"/><path d=\"M4 4v10h16V4\"/><path d=\"M12 14v4\"/><path d=\"m8 21 4-3 4 3\"/></svg>", "staff": "<svg class=\"ic\" viewBox=\"0 0 24 24\" fill=\"none\" stroke=\"currentColor\" stroke-width=\"2\" stroke-linecap=\"round\" stroke-linejoin=\"round\" aria-hidden=\"true\"><rect x=\"3\" y=\"4\" width=\"18\" height=\"16\" rx=\"2\"/><circle cx=\"9\" cy=\"11\" r=\"2.5\"/><path d=\"M5.5 17a4 4 0 0 1 7 0\"/><path d=\"M15 10h3M15 14h3\"/></svg>", "briefcase": "<svg class=\"ic\" viewBox=\"0 0 24 24\" fill=\"none\" stroke=\"currentColor\" stroke-width=\"2\" stroke-linecap=\"round\" stroke-linejoin=\"round\" aria-hidden=\"true\"><rect x=\"2\" y=\"7\" width=\"20\" height=\"14\" rx=\"2\"/><path d=\"M16 7V5a2 2 0 0 0-2-2h-4a2 2 0 0 0-2 2v2\"/></svg>", "exchange": "<svg class=\"ic\" viewBox=\"0 0 24 24\" fill=\"none\" stroke=\"currentColor\" stroke-width=\"2\" stroke-linecap=\"round\" stroke-linejoin=\"round\" aria-hidden=\"true\"><path d=\"m17 1 4 4-4 4\"/><path d=\"M3 11V9a4 4 0 0 1 4-4h14\"/><path d=\"m7 23-4-4 4-4\"/><path d=\"M21 13v2a4 4 0 0 1-4 4H3\"/></svg>", "flask": "<svg class=\"ic\" viewBox=\"0 0 24 24\" fill=\"none\" stroke=\"currentColor\" stroke-width=\"2\" stroke-linecap=\"round\" stroke-linejoin=\"round\" aria-hidden=\"true\"><path d=\"M9 3h6\"/><path d=\"M10 3v6L4 19a2 2 0 0 0 2 3h12a2 2 0 0 0 2-3l-6-10V3\"/><path d=\"M7 15h10\"/></svg>", "book": "<svg class=\"ic\" viewBox=\"0 0 24 24\" fill=\"none\" stroke=\"currentColor\" stroke-width=\"2\" stroke-linecap=\"round\" stroke-linejoin=\"round\" aria-hidden=\"true\"><path d=\"M4 19.5A2.5 2.5 0 0 1 6.5 17H20\"/><path d=\"M6.5 2H20v20H6.5A2.5 2.5 0 0 1 4 19.5v-15A2.5 2.5 0 0 1 6.5 2z\"/></svg>", "alert": "<svg class=\"ic\" viewBox=\"0 0 24 24\" fill=\"none\" stroke=\"currentColor\" stroke-width=\"2\" stroke-linecap=\"round\" stroke-linejoin=\"round\" aria-hidden=\"true\"><path d=\"M12 3 2 21h20L12 3z\"/><path d=\"M12 10v5M12 18h.01\"/></svg>", "inbox": "<svg class=\"ic\" viewBox=\"0 0 24 24\" fill=\"none\" stroke=\"currentColor\" stroke-width=\"2\" stroke-linecap=\"round\" stroke-linejoin=\"round\" aria-hidden=\"true\"><path d=\"M22 12h-6l-2 3h-4l-2-3H2\"/><path d=\"M5.5 5h13L22 12v6a2 2 0 0 1-2 2H4a2 2 0 0 1-2-2v-6z\"/></svg>", "clip": "<svg class=\"ic\" viewBox=\"0 0 24 24\" fill=\"none\" stroke=\"currentColor\" stroke-width=\"2\" stroke-linecap=\"round\" stroke-linejoin=\"round\" aria-hidden=\"true\"><path d=\"m21 11-9 9a5 5 0 0 1-7-7l9-9a3.5 3.5 0 0 1 5 5l-9 9a2 2 0 0 1-3-3l8-8\"/></svg>", "pin": "<svg class=\"ic\" viewBox=\"0 0 24 24\" fill=\"none\" stroke=\"currentColor\" stroke-width=\"2\" stroke-linecap=\"round\" stroke-linejoin=\"round\" aria-hidden=\"true\"><path d=\"M12 22s7-7 7-12a7 7 0 0 0-14 0c0 5 7 12 7 12z\"/><circle cx=\"12\" cy=\"10\" r=\"2.5\"/></svg>", "globe": "<svg class=\"ic\" viewBox=\"0 0 24 24\" fill=\"none\" stroke=\"currentColor\" stroke-width=\"2\" stroke-linecap=\"round\" stroke-linejoin=\"round\" aria-hidden=\"true\"><circle cx=\"12\" cy=\"12\" r=\"10\"/><path d=\"M2 12h20\"/><path d=\"M12 2a15 15 0 0 1 0 20 15 15 0 0 1 0-20\"/></svg>", "file": "<svg class=\"ic\" viewBox=\"0 0 24 24\" fill=\"none\" stroke=\"currentColor\" stroke-width=\"2\" stroke-linecap=\"round\" stroke-linejoin=\"round\" aria-hidden=\"true\"><path d=\"M14 2H6a2 2 0 0 0-2 2v16a2 2 0 0 0 2 2h12a2 2 0 0 0 2-2V8z\"/><path d=\"M14 2v6h6M8 13h8M8 17h8\"/></svg>", "calendar": "<svg class=\"ic\" viewBox=\"0 0 24 24\" fill=\"none\" stroke=\"currentColor\" stroke-width=\"2\" stroke-linecap=\"round\" stroke-linejoin=\"round\" aria-hidden=\"true\"><rect x=\"3\" y=\"4\" width=\"18\" height=\"18\" rx=\"2\"/><path d=\"M16 2v4M8 2v4M3 10h18\"/></svg>", "search": "<svg class=\"ic\" viewBox=\"0 0 24 24\" fill=\"none\" stroke=\"currentColor\" stroke-width=\"2\" stroke-linecap=\"round\" stroke-linejoin=\"round\" aria-hidden=\"true\"><circle cx=\"11\" cy=\"11\" r=\"7\"/><path d=\"m21 21-4.3-4.3\"/></svg>", "building": "<svg class=\"ic\" viewBox=\"0 0 24 24\" fill=\"none\" stroke=\"currentColor\" stroke-width=\"2\" stroke-linecap=\"round\" stroke-linejoin=\"round\" aria-hidden=\"true\"><path d=\"M3 21h18M5 21V10M19 21V10M9 21v-7M15 21v-7\"/><path d=\"M2 10 12 4l10 6z\"/></svg>", "users": "<svg class=\"ic\" viewBox=\"0 0 24 24\" fill=\"none\" stroke=\"currentColor\" stroke-width=\"2\" stroke-linecap=\"round\" stroke-linejoin=\"round\" aria-hidden=\"true\"><circle cx=\"9\" cy=\"8\" r=\"4\"/><path d=\"M2 21v-1a6 6 0 0 1 12 0v1\"/><path d=\"M16 4a4 4 0 0 1 0 8\"/><path d=\"M22 21v-1a6 6 0 0 0-4-5.6\"/></svg>", "clock": "<svg class=\"ic\" viewBox=\"0 0 24 24\" fill=\"none\" stroke=\"currentColor\" stroke-width=\"2\" stroke-linecap=\"round\" stroke-linejoin=\"round\" aria-hidden=\"true\"><circle cx=\"12\" cy=\"13\" r=\"8\"/><path d=\"M12 9v4l2.5 2\"/><path d=\"M9 2h6\"/></svg>", "clipboard": "<svg class=\"ic\" viewBox=\"0 0 24 24\" fill=\"none\" stroke=\"currentColor\" stroke-width=\"2\" stroke-linecap=\"round\" stroke-linejoin=\"round\" aria-hidden=\"true\"><rect x=\"8\" y=\"2\" width=\"8\" height=\"4\" rx=\"1\"/><path d=\"M16 4h2a2 2 0 0 1 2 2v14a2 2 0 0 1-2 2H6a2 2 0 0 1-2-2V6a2 2 0 0 1 2-2h2\"/><path d=\"M9 12h6M9 16h6\"/></svg>"};
  const ic = (name) => ICONS[name] || '';

  // Program types are admin-defined categories; pick an icon/colour by keyword
  const TYPE_STYLE = [
    [/exchange|mobility/i, ic('exchange'), 'exchange'],
    [/intern|immersion|practicum|ojt/i, ic('briefcase'), 'internship'],
    [/research|conference|publication/i, ic('flask'), 'research'],
    [/train|seminar|workshop|course|development/i, ic('book'), 'training'],
  ];
  function typeStyle(types) {
    for (const t of types) for (const [re, emoji, cls] of TYPE_STYLE) if (re.test(t)) return { emoji, cls };
    return { emoji: ic('cap'), cls: '' };
  }

  function esc(s) {
    return String(s == null ? '' : s).replace(/[&<>"']/g, c => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
  }
  // 'YYYY-MM-DD' as a local date (new Date('YYYY-MM-DD') would be UTC)
  function parseDate(s) {
    const m = /^(\d{4})-(\d{2})-(\d{2})/.exec(s || '');
    return m ? new Date(+m[1], +m[2] - 1, +m[3]) : null;
  }
  function formatDate(dateStr) {
    const d = parseDate(dateStr);
    return d ? d.toLocaleDateString('en-US', { month: 'short', day: 'numeric', year: 'numeric' }) : '';
  }
  function dateRange(a, b) {
    const x = formatDate(a), y = formatDate(b);
    return x && y ? `${x} – ${y}` : (x ? 'From ' + x : (y ? 'Until ' + y : ''));
  }
  // Bucket for the Duration filter (the label shown is the exact duration)
  function durationBucket(start, end) {
    const s = parseDate(start), e = parseDate(end);
    if (!s || !e || e < s) return '';
    const days = (e - s) / 86400000 + 1;
    if (days < 28) return 'Under 1 month';
    const months = days / 30.4;
    if (months >= 10) return '1 academic year';
    if (months > 6) return '1 semester';
    if (months > 3) return '4 – 6 months';
    return '1 – 3 months';
  }
  function isUrgent(endDate) {
    const d = parseDate(endDate);
    if (!d) return false;
    const days = (d - new Date()) / 86400000;
    return days >= -1 && days <= 14;
  }
  // "Closes in 7 days", shown on the card during the last 30 days
  function daysLeft(dateStr) {
    const d = parseDate(dateStr);
    if (!d) return '';
    const today = new Date(); today.setHours(0, 0, 0, 0);
    const n = Math.round((d - today) / 86400000);
    if (n < 0 || n > 30) return '';
    return n === 0 ? 'Closes today' : n === 1 ? 'Closes tomorrow' : `Closes in ${n} days`;
  }
  // Left side of a program card: the last day to apply, or an icon when there is no date
  function deadlineBox(p) {
    const d = parseDate(p.deadlineRaw);
    if (!d) return `<div class="card-logo">${p.emoji}</div>`;
    const month = d.toLocaleDateString('en-US', { month: 'short' });
    return `<div class="card-logo card-date"><span>Apply by</span><strong>${d.getDate()}</strong><span>${month} ${d.getFullYear()}</span></div>`;
  }
  function initials(name) {
    return name.split(' ').filter(Boolean).slice(0, 2).map(w => w[0]).join('').toUpperCase();
  }
  function capitalize(s) { return s ? s.charAt(0).toUpperCase() + s.slice(1) : ''; }

  const GROUP_LABEL = { student: 'Students', faculty: 'Faculty', 'non-teaching': 'Non-teaching personnel' };
  function availabilityLabel(p) {
    const today = new Date(); today.setHours(0, 0, 0, 0);
    const st = parseDate(p.apply_start), en = parseDate(p.apply_end);
    if (st && st > today) return 'Opens ' + formatDate(p.apply_start);
    if (en) return 'Open until ' + formatDate(p.apply_end);
    return 'Open for applications';
  }

  function normalizeProgram(p, audience) {
    const types = (p.types || []).filter(Boolean);
    const style = typeStyle(types);
    // Deadline = application deadline when set, otherwise program end date
    const deadlineRaw = p.apply_end || p.end_date || '';
    const groups = (p.groups && p.groups.length) ? p.groups : [audience];
    return {
      id: p.id,
      title: p.title,
      types: types,
      typeLabel: types.join(', '),
      typeClass: style.cls,
      nature: p.nature || '',
      desc: p.description || '',
      institution: p.institution || 'Partner Institution',
      country: p.country || '',
      startDate: p.start_date,
      endDate: p.end_date,
      deadlineRaw: deadlineRaw,
      deadline: formatDate(deadlineRaw),
      applyPeriod: dateRange(p.apply_start, p.apply_end),
      duration: p.duration || '',
      durationBucket: durationBucket(p.start_date, p.end_date),
      groups: groups,
      eligible: groups.map(g => GROUP_LABEL[g] || capitalize(g)).join(', '),
      multiGroup: groups.length > 1,
      requirements: (p.requirements && p.requirements[audience]) || [],
      availability: availabilityLabel(p),
      emoji: style.emoji,
      urgent: isUrgent(deadlineRaw),
      audience: audience
    };
  }

  const studentPrograms = J.student.map(p => normalizeProgram(p, 'student'));
  const facultyPrograms = J.faculty.map(p => normalizeProgram(p, 'faculty'));
  const nonTeachingPrograms = J['non-teaching'].map(p => normalizeProgram(p, 'non-teaching'));
  const COUNTRY_FILTER = { student: 'countryFilterStudent', faculty: 'countryFilterFaculty', 'non-teaching': 'countryFilterNonTeaching' };
  const AUD_LABEL = { student: 'Student', faculty: 'Faculty', 'non-teaching': 'Non-teaching' };

  // Institutions: every partner from the database, with their programs attached
  const institutions = {};
  rawPartners.forEach(pt => {
    institutions[pt.name] = { ...pt, country: pt.country || '—', programs: [], types: new Set() };
  });
  [...studentPrograms, ...facultyPrograms, ...nonTeachingPrograms].forEach(p => {
    if (!institutions[p.institution]) {
      institutions[p.institution] = { name: p.institution, country: p.country, logo: '', website: '', programs: [], types: new Set() };
    }
    const inst = institutions[p.institution];
    if (inst.country === '—') inst.country = p.country;
    const dup = inst.programs.find(x => x.id === p.id);
    if (dup) { dup.audiences.add(p.audience); return; }
    p.audiences = new Set([p.audience]);
    inst.programs.push(p);
    p.types.forEach(t => inst.types.add(t));
  });
  const institutionList = Object.values(institutions);

  const PER_PAGE = 4;
  const state = {
    student: { all: studentPrograms, filtered: [...studentPrograms], page: 1, listContainer: 'studentProgramListContainer', paginationBar: 'studentPaginationBar', resultCount: 'resultCountStudent', sortSelect: 'sortSelectStudent' },
    faculty: { all: facultyPrograms, filtered: [...facultyPrograms], page: 1, listContainer: 'facultyProgramListContainer', paginationBar: 'facultyPaginationBar', resultCount: 'resultCountFaculty', sortSelect: 'sortSelectFaculty' },
    'non-teaching': { all: nonTeachingPrograms, filtered: [...nonTeachingPrograms], page: 1, listContainer: 'nonTeachingProgramListContainer', paginationBar: 'nonTeachingPaginationBar', resultCount: 'resultCountNonTeaching', sortSelect: 'sortSelectNonTeaching' }
  };

  /* ---------- Partner institutions (logo-only, link out) ---------- */
  function renderInstitutions() {
    const grid = document.getElementById('institutionsGridContainer');
    if (!grid) return;
    grid.innerHTML = '';
    if (!institutionList.length) {
      grid.innerHTML = '<div class="programs-empty" style="grid-column:1/-1"><p>Partner institutions will appear here.</p></div>';
      return;
    }
    // Moving logo strip when there are enough partners (and the visitor allows motion)
    const marquee = institutionList.length > 12 && !window.matchMedia('(prefers-reduced-motion: reduce)').matches;
    let target = grid;
    if (marquee) {
      grid.classList.add('is-marquee');
      target = document.createElement('div');
      target.className = 'inst-track';
      target.style.setProperty('--inst-dur', Math.max(24, institutionList.length * 6) + 's');
      grid.appendChild(target);
    }
    const list = marquee ? institutionList.concat(institutionList) : institutionList;
    list.forEach((inst, idx) => {
      const isCopy = marquee && idx >= institutionList.length; // second copy only fills the loop
      // Logo only: the name shows on hover. With a website the logo links to it, otherwise it opens the partner profile.
      const card = document.createElement('div');
      card.className = 'institution-card is-logo-only';
      const logoLink = document.createElement(inst.website ? 'a' : 'button');
      logoLink.className = 'institution-logo-link';
      logoLink.title = inst.name + (inst.country && inst.country !== '—' ? ' · ' + inst.country : '');
      logoLink.setAttribute('aria-label', inst.name + (inst.website ? ' (opens the partner website)' : ' (view profile)'));
      if (inst.website) { logoLink.href = inst.website; logoLink.target = '_blank'; logoLink.rel = 'noopener noreferrer'; }
      else { logoLink.type = 'button'; logoLink.onclick = () => openProfile(inst.name); }
      const logo = document.createElement('div');
      logo.className = 'institution-logo-lg';
      if (inst.logo) {
        const img = document.createElement('img');
        img.src = '../' + inst.logo.replace(/^\/+/, '');
        img.alt = inst.name;
        img.onerror = () => { logo.textContent = initials(inst.name); };
        logo.appendChild(img);
      } else logo.textContent = initials(inst.name);
      logoLink.appendChild(logo);
      const caption = document.createElement('span');
      caption.className = 'institution-caption';
      caption.textContent = inst.name;
      logoLink.appendChild(caption);
      card.append(logoLink);
      if (isCopy) { card.setAttribute('aria-hidden', 'true'); logoLink.tabIndex = -1; }
      target.appendChild(card);
    });
  }

  function openProfile(name) {
    const inst = institutions[name];
    if (!inst) return;
    const logoEl = document.getElementById('profileLogo');
    logoEl.textContent = '';
    if (inst.logo) {
      const img = document.createElement('img');
      img.src = '../' + inst.logo.replace(/^\/+/, '');
      img.alt = inst.name;
      img.onerror = () => { logoEl.textContent = initials(inst.name); };
      logoEl.appendChild(img);
    } else logoEl.textContent = initials(inst.name);

    document.getElementById('profileName').textContent = inst.name;
    document.getElementById('profileLocation').innerHTML = ic('pin') + ' ' + esc(inst.country);
    document.getElementById('profileStatPrograms').textContent = inst.programs.length;
    document.getElementById('profileStatTypes').textContent = inst.types.size;
    document.getElementById('profileStatCountry').textContent = inst.country;

    const sc = inst.programs.filter(p => p.audiences.has('student')).length;
    const fc = inst.programs.filter(p => p.audiences.has('faculty')).length;
    const nc = inst.programs.filter(p => p.audiences.has('non-teaching')).length;
    document.getElementById('profileAbout').textContent =
      `${inst.name} is a partner institution of Pangasinan State University` + (inst.country !== '—' ? ` located in ${inst.country}` : '') + `. ` +
      `Through this partnership, PSU offers ${sc} student program${sc !== 1 ? 's' : ''}, ${fc} faculty program${fc !== 1 ? 's' : ''} and ${nc} non-teaching program${nc !== 1 ? 's' : ''} with this institution.`;
    document.getElementById('profileProgramCount').textContent = `${inst.programs.length} program${inst.programs.length !== 1 ? 's' : ''} available`;

    if (inst.description) document.getElementById('profileAbout').textContent = inst.description;
    const det = document.getElementById('profileDetails');
    const rows = [
      ['Tagline', inst.tagline],
      ['Country', inst.country !== '—' ? inst.country : ''],
      ['Full address', inst.address],
      ['Contact person', inst.contact],
      ['Areas of collaboration', (inst.areas || []).join(', ')],
      ['What the institution offers', inst.offerings],
    ].filter(x => x[1]);
    let html = rows.length ? '<div class="modal-meta">' + rows.map(([k, v]) => `<div class="meta-item"><div class="label">${esc(k)}</div><div class="value is-text">${esc(v)}</div></div>`).join('') + '</div>' : '';
    const links = [];
    if (inst.website) links.push(`<a href="${esc(inst.website)}" target="_blank" rel="noopener noreferrer" class="profile-link is-primary">${ic('globe')} Visit website ↗</a>`);
    if (inst.brochure) links.push(`<a href="../${esc(inst.brochure)}" target="_blank" rel="noopener noreferrer" class="profile-link">${ic('file')} Download brochure</a>`);
    if (links.length) html += `<div class="profile-links">${links.join('')}</div>`;
    if (inst.photos && inst.photos.length) html += '<div class="profile-photos">' + inst.photos.map(p => `<a href="../${esc(p)}" target="_blank" rel="noopener noreferrer"><img src="../${esc(p)}" alt="${esc(inst.name)} photo" loading="lazy" onerror="this.parentNode.remove()"></a>`).join('') + '</div>';
    det.innerHTML = html;

    const list = document.getElementById('profileProgramsList');
    list.innerHTML = '';
    inst.programs.forEach(p => {
      const item = document.createElement('div');
      item.className = 'profile-program-item';
      item.tabIndex = 0;
      item.setAttribute('role', 'button');
      item.onclick = () => { closeProfileDirect(); openModal(p); };
      item.onkeydown = e => { if (e.key === 'Enter' || e.key === ' ') { e.preventDefault(); item.onclick(); } };
      const aud = [...p.audiences].map(a => AUD_LABEL[a]).join(' + ');
      item.innerHTML = `
        <div class="profile-program-emoji">${p.emoji}</div>
        <div>
          <div class="profile-program-title">${esc(p.title)}</div>
          <div class="profile-program-meta">${[aud, esc(p.typeLabel), p.duration ? ic('clock') + ' ' + esc(p.duration) : '', p.deadline ? 'Deadline: ' + esc(p.deadline) : ''].filter(Boolean).join(' · ')}</div>
        </div>`;
      list.appendChild(item);
    });
    document.getElementById('profileOverlay').classList.add('open');
    document.body.style.overflow = 'hidden';
  }
  function closeProfile(e) { if (e.target === document.getElementById('profileOverlay')) closeProfileDirect(); }
  function closeProfileDirect() {
    document.getElementById('profileOverlay').classList.remove('open');
    if (!document.getElementById('modalOverlay').classList.contains('open')) document.body.style.overflow = '';
  }

  /* ---------- Program listings ---------- */
  function renderPrograms(audience, page) {
    const s = state[audience];
    s.page = page || 1;
    const total = s.filtered.length;
    const totalPages = Math.max(1, Math.ceil(total / PER_PAGE));
    const start = (s.page - 1) * PER_PAGE;
    const container = document.getElementById(s.listContainer);
    if (!container) return;
    container.innerHTML = '';

    if (total === 0) {
      const noneAtAll = s.all.length === 0;
      container.innerHTML = noneAtAll
        ? `<div class="programs-empty"><span class="empty-emoji" aria-hidden="true">${ic('calendar')}</span><h3>No open programs right now</h3><p>There are no programs open to ${esc(GROUP_LABEL[audience].toLowerCase())} at the moment. New calls are posted under Announcements.</p></div>`
        : `<div class="programs-empty"><span class="empty-emoji" aria-hidden="true">${ic('search')}</span><h3>No programs match your filters</h3><p>Try a different search or clear the filters.</p><button type="button" class="empty-clear">Clear filters</button></div>`;
      const clr = container.querySelector('.empty-clear');
      if (clr) clr.onclick = () => clearFilters(audience);
      renderPagination(audience, 0, 1);
      document.getElementById(s.resultCount).textContent = noneAtAll ? 'No open programs' : 'No programs found';
      return;
    }

    s.filtered.slice(start, start + PER_PAGE).forEach(p => {
      const desc = p.desc.length > 130 ? p.desc.substring(0, 130) + '...' : p.desc;
      const logo = (institutions[p.institution] || {}).logo;
      const dates = dateRange(p.startDate, p.endDate);
      const card = document.createElement('div');
      card.className = 'program-card';
      card.dataset.id = p.id;
      card.tabIndex = 0;
      card.setAttribute('role', 'button');
      card.setAttribute('aria-label', `${p.title}, ${p.institution}. Open details`);
      card.onclick = () => openModal(p);
      card.onkeydown = e => { if (e.target === card && (e.key === 'Enter' || e.key === ' ')) { e.preventDefault(); openModal(p); } };
      card.innerHTML = `
        ${deadlineBox(p)}
        <div class="card-body">
          <div class="card-top">
            ${logo ? `<img class="card-partner" src="../${esc(logo.replace(/^\/+/, ''))}" alt="" onerror="this.remove()">` : ''}
            <div class="card-names">
              <div class="card-title">${esc(p.title)}</div>
              <a class="card-institution" data-inst="${esc(p.institution)}">${ic('building')} ${esc(p.institution)}${p.country ? ' · ' + esc(p.country) : ''}</a>
            </div>
            ${daysLeft(p.deadlineRaw) ? `<span class="card-days">${daysLeft(p.deadlineRaw)}</span>` : ''}
          </div>
          ${desc ? `<div class="card-desc">${esc(desc)}</div>` : ''}
          <div class="card-tags">
            ${p.types.map((t, i) => `<span class="tag${i === 0 && p.typeClass ? ' type-' + p.typeClass : ''}">${esc(t)}</span>`).join('')}
            ${p.duration ? `<span class="tag">${ic('clock')} ${esc(p.duration)}</span>` : ''}
            <span class="tag"${p.multiGroup ? ' style="font-weight:700"' : ''}>${ic('users')} ${p.multiGroup ? 'Open to: ' : ''}${esc(p.eligible)}</span>
            ${p.availability.startsWith('Opens') ? `<span class="tag">${ic('calendar')} ${esc(p.availability)}</span>` : ''}
          </div>
          <div class="card-foot">
            <div class="card-foot-info">
              ${dates ? `<span>${ic('calendar')} Program dates: ${esc(dates)}</span>` : ''}
            </div>
            <span class="card-cta">View details</span>
          </div>
        </div>`;
      const instLink = card.querySelector('.card-institution');
      instLink.tabIndex = 0;
      instLink.setAttribute('role', 'link');
      instLink.onclick = ev => { ev.stopPropagation(); openProfile(p.institution); };
      instLink.onkeydown = ev => { if (ev.key === 'Enter') { ev.preventDefault(); ev.stopPropagation(); openProfile(p.institution); } };
      container.appendChild(card);
    });

    document.getElementById(s.resultCount).textContent = `Showing ${start + 1}–${Math.min(start + PER_PAGE, total)} of ${total} programs`;
    renderPagination(audience, totalPages, s.page);
  }

  function renderPagination(audience, totalPages, active) {
    const pg = document.getElementById(state[audience].paginationBar);
    if (!pg) return;
    pg.innerHTML = '';
    if (totalPages <= 1) return;
    const btn = (label, page, disabled, isActive) => {
      const b = document.createElement('button');
      b.className = 'page-btn' + (isActive ? ' active' : '');
      b.textContent = label;
      b.disabled = disabled;
      if (!disabled && !isActive) b.onclick = () => renderPrograms(audience, page);
      return b;
    };
    pg.appendChild(btn('‹', active - 1, active === 1, false));
    let pages = [];
    if (totalPages <= 7) pages = Array.from({ length: totalPages }, (_, i) => i + 1);
    else {
      pages = [1];
      if (active > 3) pages.push('…');
      for (let i = Math.max(2, active - 1); i <= Math.min(totalPages - 1, active + 1); i++) pages.push(i);
      if (active < totalPages - 2) pages.push('…');
      pages.push(totalPages);
    }
    pages.forEach(p => {
      if (p === '…') {
        const sp = document.createElement('span');
        sp.textContent = '…';
        sp.style.cssText = 'padding:0 8px;color:var(--text-light);line-height:40px;';
        pg.appendChild(sp);
      } else pg.appendChild(btn(p, p, false, p === active));
    });
    pg.appendChild(btn('›', active + 1, active === totalPages, false));
  }

  /* ---------- Program modal: who it's for, dates, nature ---------- */
  let activeProgramForModal = null;
  function openModal(p) {
    activeProgramForModal = p;
    const isFaculty = p.audience === 'faculty';
    const logoEl = document.getElementById('modalLogo');
    logoEl.innerHTML = p.emoji;
    logoEl.className = 'modal-logo' + (isFaculty ? ' faculty' : '');
    document.getElementById('modalTitle').textContent = p.title;
    document.getElementById('modalInstitution').innerHTML = `${ic('building')} ${esc(p.institution)}${p.country ? ' · ' + esc(p.country) : ''} ↗`;
    document.getElementById('modalTags').innerHTML =
      p.types.map((t, i) => `<span class="tag${i === 0 && p.typeClass ? ' type-' + p.typeClass : ''}">${esc(t)}</span>`).join('') +
      (p.duration ? `<span class="tag">${ic('clock')} ${esc(p.duration)}</span>` : '') +
      `<span class="tag">${ic('users')} ${esc(p.eligible)}</span>`;
    document.getElementById('modalDesc').textContent = p.desc || 'No description has been posted for this program yet.';
    // Only the details the administrator supplied
    const others = p.groups.filter(g => g !== p.audience).map(g => GROUP_LABEL[g]);
    const meta = [
      ['Eligible participants', p.eligible + (others.length ? ` (also listed under ${others.join(' and ')} programs)` : '')],
      ['Type of activity', p.typeLabel],
      ['Nature of program', p.nature],
      ['Partner institution', p.institution],
      ['Country', p.country],
      ['Program dates', dateRange(p.startDate, p.endDate)],
      ['Duration', p.duration],
      ['Application period', p.applyPeriod],
      ['Application availability', p.availability],
    ].filter(x => x[1]);
    document.getElementById('modalMeta').innerHTML = meta.map(([k, v]) =>
      `<div class="meta-item"><div class="label">${esc(k)}</div><div class="value">${esc(v)}</div></div>`).join('');
    document.getElementById('modalReqs').innerHTML = p.requirements.length
      ? p.requirements.map(r => `<li>${esc(r.name)}${r.required ? '' : ' <small style="color:var(--text-light)">(optional)</small>'}</li>`).join('')
      : '<li>The International Affairs office has not posted requirements for this program yet. They will appear in your portal.</li>';
    const applyLink = document.getElementById('applyLink'); // absent while registration is closed
    if (applyLink) applyLink.href = 'register.php?program_id=' + encodeURIComponent(p.id) + '&account_type=' + p.audience;
    document.getElementById('modalOverlay').classList.add('open');
    document.body.style.overflow = 'hidden';
  }
  function openInstitutionFromModal(e) {
    e.preventDefault();
    if (!activeProgramForModal) return;
    const n = activeProgramForModal.institution;
    closeModalDirect();
    openProfile(n);
  }
  function closeModal(e) { if (e.target === document.getElementById('modalOverlay')) closeModalDirect(); }
  function closeModalDirect() {
    document.getElementById('modalOverlay').classList.remove('open');
    if (!document.getElementById('profileOverlay').classList.contains('open')) document.body.style.overflow = '';
  }

  /* ---------- Search, filters, sort ---------- */
  function applySearchToAudience(audience) {
    const s = state[audience];
    const q = document.getElementById('searchInput').value.toLowerCase().trim();
    const globalType = document.getElementById('typeFilter').value;
    const checked = f => [...document.querySelectorAll(`input[type=checkbox][data-filter="${f}"][data-audience="${audience}"]:checked`)].map(c => c.value);
    const checkedTypes = checked('type');
    const checkedDurations = checked('duration');
    const countryEl = document.getElementById(COUNTRY_FILTER[audience]);
    const countryVal = countryEl ? countryEl.value : '';

    s.filtered = s.all.filter(p =>
      (!q || [p.title, p.country, p.institution, p.typeLabel, p.nature].some(v => (v || '').toLowerCase().includes(q))) &&
      (!globalType || p.types.includes(globalType)) &&
      (!checkedTypes.length || checkedTypes.some(t => p.types.includes(t))) &&
      (!checkedDurations.length || checkedDurations.includes(p.durationBucket)) &&
      (!countryVal || p.country === countryVal)
    );
    renderPrograms(audience, 1);
  }
  function applySearch() { applySearchToAudience('student'); applySearchToAudience('faculty'); applySearchToAudience('non-teaching'); }
  function filterCards(audience) { applySearchToAudience(audience); }
  function clearFilters(audience) {
    document.querySelectorAll(`input[type=checkbox][data-audience="${audience}"]`).forEach(cb => cb.checked = false);
    const countryEl = document.getElementById(COUNTRY_FILTER[audience]);
    if (countryEl) countryEl.value = '';
    document.getElementById('searchInput').value = '';
    document.getElementById('typeFilter').value = '';
    applySearch();
  }
  function bindSort(audience) {
    const s = state[audience];
    const el = document.getElementById(s.sortSelect);
    if (!el) return;
    el.addEventListener('change', function () {
      const far = new Date(8640000000000000);
      const sorted = [...s.filtered];
      if (this.value === 'az') sorted.sort((a, b) => a.title.localeCompare(b.title));
      else sorted.sort((a, b) => (a.deadlineRaw ? new Date(a.deadlineRaw) : far) - (b.deadlineRaw ? new Date(b.deadlineRaw) : far));
      s.filtered = sorted;
      renderPrograms(audience, 1);
    });
  }

  /* ---------- Nav: shrink on scroll, mobile toggle, scroll-spy highlight ---------- */
  (function () {
    const wrap = document.getElementById('navWrapper');
    window.addEventListener('scroll', () => wrap.classList.toggle('scrolled', window.scrollY > 40), { passive: true });

    const links = document.getElementById('navLinks');
    document.getElementById('navToggle').addEventListener('click', () => links.classList.toggle('open'));
    links.addEventListener('click', e => { if (e.target.closest('a')) links.classList.remove('open'); });

    const ids = ['overview', 'about', 'history', 'photos', 'announcements', 'programs', 'studentPrograms', 'facultyPrograms', 'nonTeachingPrograms', 'institutionsGrid'];
    const sections = ids.map(id => document.getElementById(id)).filter(Boolean);
    const groupOf = id => (id === 'studentPrograms' || id === 'facultyPrograms' || id === 'nonTeachingPrograms') ? 'programs'
                        : (id === 'history' || id === 'photos') ? 'about'
                        : id;
    function setActive(id) {
      document.querySelectorAll('[data-spy]').forEach(a => a.classList.remove('active'));
      document.querySelectorAll(`[data-spy="${id}"], [data-spy="${groupOf(id)}"]`).forEach(a => a.classList.add('active'));
    }
    if ('IntersectionObserver' in window) {
      const io = new IntersectionObserver(entries => {
        entries.forEach(e => { if (e.isIntersecting) setActive(e.target.id); });
      }, { rootMargin: '-40% 0px -55% 0px' });
      sections.forEach(s => io.observe(s));
    }
    setActive('overview');
  })();

  document.getElementById('searchInput').addEventListener('keydown', e => { if (e.key === 'Enter') applySearch(); });
  document.getElementById('typeFilter').addEventListener('change', applySearch);
  document.addEventListener('keydown', e => { if (e.key === 'Escape') { closeModalDirect(); closeProfileDirect(); } });

  document.querySelectorAll('.announce-more').forEach(btn => {
    btn.addEventListener('click', () => {
      const text = document.getElementById(btn.getAttribute('aria-controls'));
      const open = text.classList.toggle('is-open');
      btn.setAttribute('aria-expanded', String(open));
      btn.textContent = open ? 'Show less' : 'Read more';
    });
  });

  renderInstitutions();
  renderPrograms('student', 1);
  renderPrograms('faculty', 1);
  renderPrograms('non-teaching', 1);
  bindSort('student');
  bindSort('faculty');
  bindSort('non-teaching');

  /* ---------- Program tabs: Students / Faculty / Non-teaching ---------- */
  (function () {
    const tabBar = document.querySelector('.audience-tabs');
    if (!tabBar) return;
    const tabs = [...tabBar.querySelectorAll('.audience-tab')];
    const panelIds = tabs.map(t => t.getAttribute('aria-controls'));
    tabBar.hidden = false;

    function show(id, focus) {
      if (!panelIds.includes(id)) return;
      tabs.forEach(t => {
        const on = t.getAttribute('aria-controls') === id;
        t.setAttribute('aria-selected', on ? 'true' : 'false');
        t.tabIndex = on ? 0 : -1;
        if (on && focus) t.focus();
      });
      panelIds.forEach(pid => { const el = document.getElementById(pid); if (el) el.hidden = pid !== id; });
    }
    tabs.forEach((t, i) => {
      t.addEventListener('click', () => show(t.getAttribute('aria-controls')));
      t.addEventListener('keydown', e => {
        const step = e.key === 'ArrowRight' ? 1 : e.key === 'ArrowLeft' ? -1 : 0;
        if (!step) return;
        e.preventDefault();
        show(tabs[(i + step + tabs.length) % tabs.length].getAttribute('aria-controls'), true);
      });
    });

    // Links to #studentPrograms, #facultyPrograms or #nonTeachingPrograms (nav, footer, chips) open that tab first
    document.addEventListener('click', e => {
      const a = e.target.closest('a[href^="#"]');
      if (a && panelIds.includes(a.getAttribute('href').slice(1))) show(a.getAttribute('href').slice(1));
    }, true);
    window.addEventListener('hashchange', () => show(location.hash.slice(1)));

    // Tab counts follow the search box; if the open tab has no matches, move to one that does
    const baseRender = renderPrograms;
    renderPrograms = function (audience, page) {
      baseRender(audience, page);
      const badge = tabBar.querySelector(`[data-count-for="${audience}"]`);
      if (badge) badge.textContent = state[audience].filtered.length;
    };
    const baseSearch = applySearch;
    applySearch = function () {
      baseSearch();
      const open = tabs.find(t => t.getAttribute('aria-selected') === 'true');
      const openAud = open && open.dataset.audience;
      if (openAud && !state[openAud].filtered.length) {
        const other = tabs.find(t => state[t.dataset.audience].filtered.length);
        if (other) show(other.getAttribute('aria-controls'));
      }
    };

    show(panelIds.includes(location.hash.slice(1)) ? location.hash.slice(1) : panelIds[0]);
  })();