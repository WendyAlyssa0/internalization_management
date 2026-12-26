/* Interactive parts of public/website.php:
   search suggestions, saved programs and comparing them, buttons in the program window,
   chosen filters above the list, photo viewer, moving lion, reading line, cards that move while scrolling
   and follow the cursor.
   Loads last. If this file is missing, the page still works without these extras. */
(function () {
  'use strict';
  const $ = (s, r = document) => r.querySelector(s);
  const $$ = (s, r = document) => Array.from(r.querySelectorAll(s));
  const calm = window.matchMedia('(prefers-reduced-motion: reduce)').matches;
  const ready = typeof state !== 'undefined' && typeof openModal === 'function';

  /* Every open program once, with the first group it is open to */
  const programs = new Map();
  if (ready) Object.values(state).forEach(s => s.all.forEach(p => {
    if (!programs.has(String(p.id))) programs.set(String(p.id), p);
  }));

  function el(tag, cls, text) {
    const n = document.createElement(tag);
    if (cls) n.className = cls;
    if (text !== undefined) n.textContent = text;
    if (tag === 'button') n.type = 'button';
    return n;
  }

  let noteTimer;
  function note(text) {
    const box = $('.ux-toast');
    if (!box) return;
    box.textContent = text;
    box.classList.add('show');
    clearTimeout(noteTimer);
    noteTimer = setTimeout(() => box.classList.remove('show'), 3000);
  }

  /* ---------- 1. Search suggestions ---------- */
  const input = $('#searchInput'), searchBox = $('.search-container');
  if (ready && input && searchBox) {
    const list = el('div', 'suggest');
    list.id = 'searchSuggest';
    list.setAttribute('role', 'listbox');
    list.setAttribute('aria-label', 'Suggestions');
    list.hidden = true;
    searchBox.appendChild(list);
    input.setAttribute('role', 'combobox');
    input.setAttribute('aria-autocomplete', 'list');
    input.setAttribute('aria-controls', list.id);
    input.setAttribute('aria-expanded', 'false');
    input.autocomplete = 'off';
    let active = -1;

    const close = () => {
      list.hidden = true; active = -1;
      input.setAttribute('aria-expanded', 'false');
      input.removeAttribute('aria-activedescendant');
    };
    const mark = i => {
      const opts = $$('.suggest-item', list);
      active = (i + opts.length) % opts.length;
      opts.forEach((o, k) => o.setAttribute('aria-selected', String(k === active)));
      input.setAttribute('aria-activedescendant', opts[active].id);
      opts[active].scrollIntoView({ block: 'nearest' });
    };
    /* The typed letters in bold, built as text so names can never run as code */
    const label = (name, q) => {
      const span = el('span', 'suggest-name'), at = name.toLowerCase().indexOf(q);
      if (at < 0) { span.textContent = name; return span; }
      span.append(name.slice(0, at), el('b', '', name.slice(at, at + q.length)), name.slice(at + q.length));
      return span;
    };
    const find = () => {
      const q = input.value.trim().toLowerCase();
      list.textContent = ''; active = -1;
      if (!q) return close();
      const has = t => String(t || '').toLowerCase().includes(q);
      const all = [...programs.values()], found = [];
      [...new Set(all.map(p => p.country).filter(Boolean))].filter(has).slice(0, 3).forEach(c => {
        const n = all.filter(p => p.country === c).length;
        found.push({ icon: 'pin', name: c, note: n + (n === 1 ? ' program' : ' programs'), go() {
          input.value = c; applySearch();
          $('#programs').scrollIntoView({ behavior: calm ? 'auto' : 'smooth' });
        } });
      });
      all.filter(p => has(p.title) || has(p.typeLabel)).slice(0, 4).forEach(p =>
        found.push({ icon: 'cap', name: p.title, note: p.country || p.institution, go: () => openModal(p) }));
      institutionList.filter(i => has(i.name)).slice(0, 3).forEach(i =>
        found.push({ icon: 'building', name: i.name, note: 'Partner', go: () => openProfile(i.name) }));
      if (!found.length) return close();
      found.forEach((f, i) => {
        const o = el('div', 'suggest-item');
        o.id = 'suggest-' + i;
        o.setAttribute('role', 'option');
        o.setAttribute('aria-selected', 'false');
        const icon = el('span', 'suggest-icon');
        icon.innerHTML = ic(f.icon);
        o.append(icon, label(f.name, q), el('span', 'suggest-note', f.note));
        o.addEventListener('mousedown', e => e.preventDefault()); // keep the cursor in the box
        o.addEventListener('click', () => { close(); f.go(); });
        list.appendChild(o);
      });
      list.hidden = false;
      input.setAttribute('aria-expanded', 'true');
    };
    input.addEventListener('input', find);
    input.addEventListener('focus', find);
    input.addEventListener('blur', close);
    searchBox.addEventListener('keydown', e => {
      if (e.target !== input || list.hidden) return;
      if (e.key === 'ArrowDown') { e.preventDefault(); mark(active + 1); }
      else if (e.key === 'ArrowUp') { e.preventDefault(); mark(active < 0 ? -1 : active - 1); }
      else if (e.key === 'Escape') close();
      else if (e.key === 'Enter') {
        if (active >= 0) { e.preventDefault(); e.stopPropagation(); $$('.suggest-item', list)[active].click(); }
        else close();
      }
    }, true);
  }

  /* ---------- Program window: reminder, link, previous and next ---------- */
  const modalBody = $('#modalBox .modal-body');
  if (ready && modalBody) {
    const tools = el('div', 'modal-tools');
    const remind = el('button', 'tool-btn'), link = el('button', 'tool-btn');
    remind.innerHTML = ic('calendar') + '<span>Remind me</span>';
    link.innerHTML = ic('clip') + '<span>Copy link</span>';
    const step = el('div', 'modal-step'), back = el('button', '', '‹'), where = el('span'), next = el('button', '', '›');
    back.setAttribute('aria-label', 'Previous program');
    next.setAttribute('aria-label', 'Next program');
    where.setAttribute('aria-live', 'polite');
    step.append(back, where, next);
    tools.append(remind, link, step);
    modalBody.prepend(tools);

    let now = null;
    const list = () => state[now.audience].filtered;
    const place = () => list().findIndex(p => p.id === now.id);
    const move = d => { const l = list(); openModal(l[(place() + d + l.length) % l.length]); };
    back.onclick = () => move(-1);
    next.onclick = () => move(1);
    document.addEventListener('keydown', e => {
      if (step.hidden || !$('#modalOverlay').classList.contains('open') || $('dialog[open]')) return;
      if (e.key === 'ArrowLeft') move(-1);
      if (e.key === 'ArrowRight') move(1);
    });

    const base = openModal;
    window.openModal = function (p) {
      now = p;
      base(p);
      $('#modalBox').scrollTop = 0;
      const i = place(), end = parseDate(p.deadlineRaw), today = new Date();
      today.setHours(0, 0, 0, 0);
      step.hidden = i < 0 || list().length < 2;
      where.textContent = `${i + 1} of ${list().length}`;
      remind.hidden = !end || end < today;
    };

    /* A calendar file for the last day to apply, with an alert 3 days before */
    remind.onclick = () => {
      const day = parseDate(now.deadlineRaw), after = new Date(day.getFullYear(), day.getMonth(), day.getDate() + 1);
      const ymd = d => `${d.getFullYear()}${String(d.getMonth() + 1).padStart(2, '0')}${String(d.getDate()).padStart(2, '0')}`;
      const text = t => String(t).replace(/([\\;,])/g, '\\$1').replace(/\r?\n/g, '\\n');
      const file = ['BEGIN:VCALENDAR', 'VERSION:2.0', 'PRODID:-//PSU Internationalization//Programs//EN', 'BEGIN:VEVENT',
        `UID:program-${now.id}-${ymd(day)}@psu-internationalization`, 'DTSTAMP:' + new Date().toISOString().replace(/[-:]|\.\d+/g, ''),
        'DTSTART;VALUE=DATE:' + ymd(day), 'DTEND;VALUE=DATE:' + ymd(after), 'SUMMARY:' + text('Last day to apply: ' + now.title),
        'DESCRIPTION:' + text(now.institution + (now.country ? ', ' + now.country : '') + '\n' + address()),
        'BEGIN:VALARM', 'ACTION:DISPLAY', 'DESCRIPTION:' + text('Apply soon: ' + now.title), 'TRIGGER:-P3D', 'END:VALARM',
        'END:VEVENT', 'END:VCALENDAR', ''].join('\r\n');
      const a = el('a');
      a.href = URL.createObjectURL(new Blob([file], { type: 'text/calendar' }));
      a.download = 'apply-by-' + ymd(day) + '.ics';
      a.click();
      setTimeout(() => URL.revokeObjectURL(a.href), 1000);
      note('Open the downloaded file to add the date to your calendar.');
    };

    /* A link that opens this program directly */
    const address = () => `${location.origin}${location.pathname}?program=${encodeURIComponent(now.id)}&for=${now.audience}`;
    link.onclick = async () => {
      let done = false;
      try { await navigator.clipboard.writeText(address()); done = true; } catch (e) {
        const t = el('textarea'); // older browsers, or a site without https
        t.value = address();
        tools.append(t); t.select();
        try { done = document.execCommand('copy'); } catch (e2) { /* shown below */ }
        t.remove(); link.focus();
      }
      note(done ? 'Link copied. You can paste it in a message.' : address());
    };
    const ask = new URLSearchParams(location.search);
    if (ask.get('program')) window.addEventListener('load', () => {
      const id = ask.get('program'), group = state[ask.get('for')];
      const p = (group && group.all.find(x => String(x.id) === id)) || programs.get(id);
      if (p) openModal(p); else note('That program is not open anymore.');
      window.history.replaceState(null, '', location.pathname + location.hash);
    });
  }

  /* ---------- Chosen filters above the list; press one to remove it ---------- */
  if (ready && typeof renderPrograms === 'function') {
    const type = $('#typeFilter');
    const bars = {};
    Object.entries(state).forEach(([aud, s]) => {
      const box = document.getElementById(s.listContainer);
      if (!box) return;
      bars[aud] = el('div', 'chosen');
      bars[aud].hidden = true;
      box.before(bars[aud]);
    });
    const draw = aud => {
      const bar = bars[aud];
      if (!bar) return;
      const hadFocus = bar.contains(document.activeElement), items = [];
      const add = (text, off) => items.push([text, off]);
      if (input && input.value.trim()) add('“' + input.value.trim() + '”', () => { input.value = ''; applySearch(); });
      if (type && type.value) add(type.value, () => { type.value = ''; applySearch(); });
      const country = document.getElementById(COUNTRY_FILTER[aud]);
      const changed = n => n.dispatchEvent(new Event('change', { bubbles: true }));
      if (country && country.value) add(country.value, () => { country.value = ''; changed(country); });
      $$(`input[type=checkbox][data-audience="${aud}"]:checked`).forEach(c => add(c.value, () => { c.checked = false; changed(c); }));
      bar.replaceChildren(...items.map(([text, off]) => {
        const b = el('button', '', text + ' ');
        const x = el('span', '', '✕'); x.setAttribute('aria-hidden', 'true');
        b.append(x);
        b.setAttribute('aria-label', 'Remove filter ' + text);
        b.onclick = off;
        return b;
      }));
      bar.hidden = !items.length;
      if (hadFocus) ($('button', bar) || $('.audience-tab[aria-selected="true"]'))?.focus({ preventScroll: true });
    };
    const base = renderPrograms;
    window.renderPrograms = function (aud, page) {
      base(aud, page);
      draw(aud);
      const box = document.getElementById(state[aud].listContainer);
      if (!calm && box && box.animate) box.animate([{ opacity: .35 }, { opacity: 1 }], 220);
    };
  }

  /* ---------- 2. Saved programs (kept in this browser only) ---------- */
  if (ready && programs.size) {
    const KEY = 'psu-saved-programs';
    let saved = [];
    try { saved = JSON.parse(localStorage.getItem(KEY)) || []; } catch (e) { /* storage is blocked: works until the page closes */ }
    saved = Array.isArray(saved) ? saved.map(String).filter(id => programs.has(id)) : [];

    const HEART = '<svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linejoin="round" aria-hidden="true"><path d="M12 20.5 4 12.7a5.2 5.2 0 0 1 7.4-7.3l.6.6.6-.6a5.2 5.2 0 0 1 7.4 7.3z"/></svg>';
    const pill = el('button', 'saved-pill');
    pill.innerHTML = HEART + '<span>Saved</span><b></b>';
    pill.setAttribute('aria-expanded', 'false');
    pill.setAttribute('aria-controls', 'savedPanel');
    const panel = el('div', 'saved-panel');
    panel.id = 'savedPanel';
    panel.setAttribute('role', 'region');
    panel.setAttribute('aria-label', 'Saved programs');
    panel.hidden = true;
    document.body.append(pill, panel);

    const openPanel = on => { panel.hidden = !on; pill.setAttribute('aria-expanded', String(on)); };
    const paintButton = b => {
      const on = saved.includes(b.dataset.save);
      b.setAttribute('aria-pressed', String(on));
      $('span', b).textContent = on ? 'Saved' : 'Save';
    };
    const paint = () => {
      $$('.save-btn').forEach(paintButton);
      pill.hidden = !saved.length;
      $('b', pill).textContent = saved.length;
      if (!saved.length) openPanel(false);
      panel.textContent = '';
      panel.append(el('h2', '', 'Saved programs'));
      saved.forEach(id => {
        const p = programs.get(id), row = el('div', 'saved-row'), open = el('button', 'saved-open'), del = el('button', 'saved-del', '✕');
        open.append(el('strong', '', p.title), el('span', '', p.institution + (p.deadline ? ', apply by ' + p.deadline : '')));
        open.onclick = () => { openPanel(false); openModal(p); };
        del.setAttribute('aria-label', 'Remove ' + p.title);
        del.onclick = () => { toggle(id); (panel.hidden ? $('.audience-tab') : $('.saved-del', panel))?.focus({ preventScroll: true }); };
        row.append(open, del);
        panel.append(row);
      });
      if (saved.length > 1) {
        const cmp = el('button', 'btn-solid saved-compare', 'Compare ' + saved.length + ' programs');
        cmp.onclick = () => { openPanel(false); compare(); };
        panel.append(cmp);
      }
      panel.append(el('p', '', 'This list is kept only in this browser.'));
    };
    const toggle = id => {
      saved = saved.includes(id) ? saved.filter(x => x !== id) : [...saved, id];
      try { localStorage.setItem(KEY, JSON.stringify(saved)); } catch (e) { /* see above */ }
      paint();
    };
    /* Saved programs side by side */
    const table = el('dialog', 'compare');
    table.setAttribute('aria-label', 'Compare saved programs');
    document.body.appendChild(table);
    table.addEventListener('click', e => { if (e.target === table) table.close(); });
    const compare = () => {
      const list = saved.map(id => programs.get(id));
      const rows = [
        ['Partner', p => p.institution], ['Country', p => p.country], ['Open to', p => p.eligible],
        ['Type', p => p.typeLabel], ['Apply by', p => p.deadline], ['Program dates', p => dateRange(p.startDate, p.endDate)],
        ['Duration', p => p.duration], ['Requirements', p => p.requirements.map(r => r.name).join(', ')]
      ];
      const t = el('table'), head = el('tr'), body = el('tbody'), thead = el('thead');
      head.append(el('td'));
      list.forEach(p => { const th = el('th', '', p.title); th.scope = 'col'; head.append(th); });
      thead.append(head);
      rows.forEach(([name, get]) => {
        const values = list.map(p => get(p) || 'Not posted yet'), tr = el('tr', new Set(values).size > 1 ? 'is-different' : '');
        const th = el('th', '', name); th.scope = 'row';
        tr.append(th, ...values.map(v => el('td', '', v)));
        body.append(tr);
      });
      const last = el('tr'); last.append(el('td'));
      list.forEach(p => {
        const td = el('td'), b = el('button', 'btn-solid', 'View details');
        b.onclick = () => { table.close(); openModal(p); };
        td.append(b); last.append(td);
      });
      body.append(last); t.append(thead, body);
      const top = el('div', 'compare-top'), x = el('button', 'modal-close', '✕'), wrap = el('div', 'compare-scroll');
      x.setAttribute('aria-label', 'Close');
      x.onclick = () => table.close();
      top.append(el('h2', '', 'Compare programs'), x);
      wrap.tabIndex = 0;
      wrap.append(t);
      table.replaceChildren(top, wrap);
      table.showModal();
    };
    pill.onclick = () => openPanel(panel.hidden);
    document.addEventListener('click', e => {
      if (!panel.hidden && document.contains(e.target) && !e.target.closest('.saved-panel,.saved-pill,.save-btn')) openPanel(false);
    });
    document.addEventListener('keydown', e => { if (e.key === 'Escape' && !panel.hidden) { openPanel(false); pill.focus(); } });

    /* A Save button on every card, also after filtering or changing page */
    const addButtons = box => $$('.program-card[data-id]', box).forEach(card => {
      if ($('.save-btn', card)) return;
      const b = el('button', 'save-btn');
      b.innerHTML = HEART + '<span></span>';
      b.dataset.save = card.dataset.id;
      const title = programs.get(card.dataset.id)?.title;
      b.setAttribute('aria-label', 'Save ' + (title || 'program'));
      b.onclick = e => {
        e.stopPropagation();
        toggle(b.dataset.save);
        if (saved.includes(b.dataset.save)) pill.animate?.(calm ? [] : [{ transform: 'scale(1)' }, { transform: 'scale(1.12)' }, { transform: 'scale(1)' }], 280);
      };
      $('.card-cta', card).before(b);
      paintButton(b);
    });
    Object.values(state).forEach(s => {
      const box = document.getElementById(s.listContainer);
      if (!box) return;
      addButtons(box);
      new MutationObserver(() => addButtons(box)).observe(box, { childList: true });
    });

    /* The same Save button inside the program window */
    const tools = $('.modal-tools');
    if (tools) {
      const b = el('button', 'save-btn');
      b.innerHTML = HEART + '<span></span>';
      b.onclick = () => toggle(b.dataset.save);
      tools.prepend(b);
      const base = openModal;
      window.openModal = function (p) { b.dataset.save = String(p.id); b.setAttribute('aria-label', 'Save ' + p.title); paintButton(b); base(p); };
    }
    paint();
  }

  /* ---------- 3. Photo viewer ---------- */
  const photos = $$('.photo-card a');
  if (photos.length && window.HTMLDialogElement) {
    const box = el('dialog', 'viewer');
    box.setAttribute('aria-label', 'Photo viewer');
    const img = el('img'), cap = el('p'), x = el('button', 'viewer-close', '✕'), prev = el('button', 'viewer-prev', '‹'), next = el('button', 'viewer-next', '›');
    x.setAttribute('aria-label', 'Close');
    prev.setAttribute('aria-label', 'Previous photo');
    next.setAttribute('aria-label', 'Next photo');
    cap.setAttribute('aria-live', 'polite');
    box.append(img, cap, x, prev, next);
    document.body.appendChild(box);
    prev.hidden = next.hidden = photos.length < 2;
    let at = 0, startX = null;
    const show = i => {
      at = (i + photos.length) % photos.length;
      const small = $('img', photos[at]), info = $('figcaption', photos[at].parentElement);
      img.src = photos[at].href;
      img.alt = small ? small.alt : '';
      const words = info ? $$('time,span', info).map(n => n.textContent.trim()).filter(Boolean).join(', ') : '';
      cap.textContent = [words, photos.length > 1 ? `Photo ${at + 1} of ${photos.length}` : ''].filter(Boolean).join('. ');
    };
    photos.forEach((a, i) => a.addEventListener('click', e => {
      if (e.ctrlKey || e.metaKey || e.shiftKey) return; // still opens in a new tab
      e.preventDefault(); show(i); box.showModal();
    }));
    x.onclick = () => box.close();
    prev.onclick = () => show(at - 1);
    next.onclick = () => show(at + 1);
    box.addEventListener('click', e => { if (e.target === box) box.close(); });
    box.addEventListener('keydown', e => {
      if (photos.length < 2) return;
      if (e.key === 'ArrowLeft') show(at - 1);
      if (e.key === 'ArrowRight') show(at + 1);
    });
    box.addEventListener('touchstart', e => { startX = e.touches[0].clientX; }, { passive: true });
    box.addEventListener('touchend', e => {
      const d = e.changedTouches[0].clientX - startX;
      if (photos.length > 1 && Math.abs(d) > 50) show(at + (d < 0 ? 1 : -1));
    });
  }

  /* ---------- 5. The lion follows the mouse a little ---------- */
  const hero = $('.hero'), lion = $('.hero-lion');
  if (hero && lion && !calm && window.matchMedia('(hover: hover) and (pointer: fine)').matches) {
    hero.addEventListener('pointermove', e => {
      const r = hero.getBoundingClientRect();
      lion.style.setProperty('--lx', ((e.clientX - r.left) / r.width - .5) * 36 + 'px');
      lion.style.setProperty('--ly', ((e.clientY - r.top) / r.height - .5) * 22 + 'px');
    });
    hero.addEventListener('pointerleave', () => { lion.style.setProperty('--lx', '0px'); lion.style.setProperty('--ly', '0px'); });
  }

  /* ---------- 6. Blue line under the menu shows how far you have read ---------- */
  const nav = $('#navWrapper');
  if (nav) {
    const read = () => {
      const all = document.documentElement.scrollHeight - window.innerHeight;
      nav.style.setProperty('--read', all > 0 ? Math.min(1, window.scrollY / all) : 0);
    };
    window.addEventListener('scroll', read, { passive: true });
    window.addEventListener('resize', read);
    read();
  }

  /* ---------- 7. Cards move while you scroll ----------
     Off for visitors who turned off animations; every card is then simply there. */
  if (!calm && 'IntersectionObserver' in window && Element.prototype.animate) {
    /* a) Cards rise into place, one after the other, the first time they come into view.
          To add or remove a kind of card, change this list. */
    const CARDS = '.program-card,.how-step,.announce-card,.institutions-grid > .institution-card,.photo-card,.about-card,' +
                  '.office-contact,.office-person,.history-timeline li,.faq-item,.cta-inner';
    const waiting = new Set($$(CARDS).filter(c => c.getBoundingClientRect().top > window.innerHeight * .9 || !c.offsetParent));
    waiting.forEach(c => c.classList.add('is-waiting'));
    const rise = (card, turn) => {
      waiting.delete(card);
      seen.unobserve(card);
      card.animate(
        [{ opacity: 0, transform: 'perspective(900px) translateY(56px) rotateX(-16deg) scale(.96)' }, { opacity: 1, transform: 'none' }],
        { duration: 620, delay: Math.min(turn, 6) * 90, easing: 'cubic-bezier(.2,.8,.3,1)', fill: 'backwards' });
      card.classList.remove('is-waiting'); // the animation keeps it hidden until its turn
    };
    const seen = new IntersectionObserver(entries => {
      let turn = 0;
      entries.forEach(en => {
        const past = en.boundingClientRect.bottom < 0 && en.boundingClientRect.height > 0;
        if (en.isIntersecting) rise(en.target, turn++);
        else if (past) { waiting.delete(en.target); seen.unobserve(en.target); en.target.classList.remove('is-waiting'); } // jumped past it
      });
    }, { rootMargin: '0px 0px -8% 0px', threshold: .08 });
    waiting.forEach(c => seen.observe(c));
    window.addEventListener('beforeprint', () => waiting.forEach(c => c.classList.remove('is-waiting')));

    /* b) The search card leans back and the globe and lion move slower than the page;
       c) the history line fills up, and each dot turns yellow when you reach it. */
    const timeline = $('.history-timeline');
    let asked = false;
    const move = () => {
      asked = false;
      if (hero) {
        const y = Math.max(0, window.scrollY), h = hero.offsetHeight;
        if (y <= h + 100) {
          hero.style.setProperty('--sy', Math.round(y) + 'px');
          hero.style.setProperty('--lean', Math.min(1, y / h).toFixed(3));
        }
      }
      if (timeline) {
        const r = timeline.getBoundingClientRect(), at = window.innerHeight * .72 - r.top;
        timeline.style.setProperty('--fill', Math.max(0, Math.min(1, at / r.height)).toFixed(3));
        $$('li', timeline).forEach(li => li.classList.toggle('is-ahead', li.offsetTop + 14 > at));
      }
    };
    const ask = () => { if (!asked) { asked = true; requestAnimationFrame(move); } };
    window.addEventListener('scroll', ask, { passive: true });
    window.addEventListener('resize', ask);
    const evBox = $('#historyScroll');
    if (evBox) { evBox.addEventListener('scroll', ask, { passive: true }); evBox.parentElement.addEventListener('click', ask); }
    move();
  }

  /* ---------- 8. Cards follow the cursor ----------
     The card tilts toward the mouse and a soft light moves under it. Only with a real mouse,
     and off for visitors who turned off animations. Colours and light: .card-light in the CSS. */
  if (!calm && window.matchMedia('(hover: hover) and (pointer: fine)').matches) {
    const HOVER = '.program-card,.announce-card,.institution-card,.photo-card,.about-card,.office-contact,.office-person,.faq-item,.hero-card';
    const MAX_TILT = 7; // degrees, for a small card; big cards tilt less
    let on = null, last = null, waitingFrame = false;
    const leave = () => {
      if (!on) return;
      on.classList.remove('is-followed');
      on.style.setProperty('--tx', '0deg');
      on.style.setProperty('--ty', '0deg');
      on = null;
    };
    const follow = () => {
      waitingFrame = false;
      if (!on || !last) return;
      const r = on.getBoundingClientRect();
      const x = Math.max(0, Math.min(1, (last.clientX - r.left) / r.width)), y = Math.max(0, Math.min(1, (last.clientY - r.top) / r.height));
      const tilt = Math.min(MAX_TILT, 1900 / Math.max(r.width, r.height));
      on.style.setProperty('--tx', ((.5 - y) * 2 * tilt).toFixed(2) + 'deg');
      on.style.setProperty('--ty', ((x - .5) * 2 * tilt).toFixed(2) + 'deg');
      on.style.setProperty('--sx', ((.5 - x) * 18).toFixed(1) + 'px'); // the shadow falls away from the mouse
      on.style.setProperty('--mx', (x * 100).toFixed(1) + '%');
      on.style.setProperty('--my', (y * 100).toFixed(1) + '%');
    };
    document.addEventListener('pointermove', e => {
      if (e.pointerType === 'touch') return;
      const card = e.target.closest ? e.target.closest(HOVER) : null;
      if (card !== on) {
        leave();
        if (card) {
          on = card;
          if (!card.querySelector(':scope > .card-light')) {
            const light = el('span', 'card-light');
            light.setAttribute('aria-hidden', 'true');
            card.append(light);
          }
          card.classList.add('is-followed');
        }
      }
      last = e;
      if (on && !waitingFrame) { waitingFrame = true; requestAnimationFrame(follow); }
    }, { passive: true });
    document.documentElement.addEventListener('pointerleave', leave);
    window.addEventListener('blur', leave);
  }
})();
