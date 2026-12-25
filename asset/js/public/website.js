/* PSU Internationalization Portal — UX enhancement layer.
   Load AFTER the page's inline script (just before </body>).
   Everything degrades gracefully if an expected element is missing. */
(function () {
  'use strict';
  const $ = (s, r = document) => r.querySelector(s);
  const $$ = (s, r = document) => Array.from(r.querySelectorAll(s));
  const reduceMotion = window.matchMedia('(prefers-reduced-motion: reduce)').matches;
  const hasState = typeof state !== 'undefined';

  const AUDIENCES = [
    { key: 'student',      id: 'studentPrograms',     label: 'Students',      icon: 'cap' },
    { key: 'faculty',      id: 'facultyPrograms',     label: 'Faculty',       icon: 'teacher' },
    { key: 'non-teaching', id: 'nonTeachingPrograms', label: 'Non-teaching',  icon: 'staff' }
  ];

  /* ---------- Toast ---------- */
  const toast = document.createElement('div');
  toast.className = 'ux-toast';
  toast.setAttribute('role', 'status');
  document.body.appendChild(toast);
  let toastTimer;
  function showToast(msg) {
    toast.textContent = msg;
    toast.classList.add('show');
    clearTimeout(toastTimer);
    toastTimer = setTimeout(() => toast.classList.remove('show'), 3200);
  }

  const searchInput = $('#searchInput');
  if (searchInput) {
    searchInput.placeholder = 'Search a program or country';
    searchInput.setAttribute('aria-label', 'Search programs');
  }
  const typeFilter = $('#typeFilter');
  if (typeFilter) typeFilter.setAttribute('aria-label', 'Program type');

  /* ---------- Audience quick-pick chips ---------- */
  const searchContainer = $('.search-container');
  if (searchContainer) {
    const chips = document.createElement('div');
    chips.className = 'audience-chips';
    chips.innerHTML = '<div class="chips-label">Show programs for</div>' + AUDIENCES.map(a => {
      const n = hasState && state[a.key] ? state[a.key].all.length : '';
      return `<a class="audience-chip" href="#${a.id}">${typeof ic === 'function' ? ic(a.icon) : ''}${a.label}${n !== '' ? `<span class="chip-count">${n}</span>` : ''}</a>`;
    }).join('');
    searchContainer.after(chips);

    const summary = document.createElement('div');
    summary.className = 'search-summary';
    summary.id = 'searchSummary';
    summary.hidden = true;
    summary.setAttribute('aria-live', 'polite');
    chips.after(summary);
  }

  /* ---------- Quick search by country ("Try:" buttons) ---------- */
  $$('.quick-chip').forEach(btn => btn.addEventListener('click', () => {
    const on = !btn.classList.contains('is-on');
    $$('.quick-chip').forEach(b => b.classList.remove('is-on'));
    btn.classList.toggle('is-on', on);
    searchInput.value = on ? btn.dataset.q : '';
    window.applySearch();
    if (on) $('#programs')?.scrollIntoView({ behavior: reduceMotion ? 'auto' : 'smooth' });
  }));
  if (searchInput) searchInput.addEventListener('input', () => $$('.quick-chip').forEach(b => b.classList.remove('is-on')));

  /* ---------- Search: summary, scroll to results, keep sort ---------- */
  function searchIsActive() {
    return !!((searchInput && searchInput.value.trim()) || (typeFilter && typeFilter.value));
  }
  function updateSummary() {
    const box = $('#searchSummary');
    if (!box || !hasState) return;
    if (!searchIsActive()) { box.hidden = true; return; }
    const counts = AUDIENCES.map(a => ({ ...a, n: state[a.key].filtered.length }));
    const total = counts.reduce((t, c) => t + c.n, 0);
    box.hidden = false;
    if (!total) {
      box.innerHTML = 'No programs match your search. <button type="button" id="summaryClear">Clear search</button>';
    } else {
      box.innerHTML = `<strong>${total}</strong> match${total === 1 ? 'es' : ''}:` +
        counts.filter(c => c.n).map(c => `<a href="#${c.id}">${c.label} (${c.n})</a>`).join('') +
        '<button type="button" id="summaryClear">Clear</button>';
    }
    const clr = $('#summaryClear');
    if (clr) clr.onclick = () => {
      searchInput.value = ''; typeFilter.value = '';
      window.applySearch();
      box.hidden = true;
    };
  }
  function scrollToFirstResult() {
    if (!hasState || !searchIsActive()) return;
    const first = AUDIENCES.find(a => state[a.key].filtered.length);
    if (!first) { showToast('No programs matched your search.'); return; }
    const el = document.getElementById(first.id);
    if (el) el.scrollIntoView({ behavior: reduceMotion ? 'auto' : 'smooth', block: 'start' });
  }

  if (hasState && typeof window.applySearchToAudience === 'function') {
    const origAudience = window.applySearchToAudience;
    window.applySearchToAudience = function (audience) {
      origAudience(audience);
      // The page re-renders in database order after filtering; re-apply the chosen sort
      const sel = $('#' + state[audience].sortSelect);
      if (sel) sel.dispatchEvent(new Event('change'));
    };
    const origSearch = window.applySearch;
    window.applySearch = function () { origSearch(); updateSummary(); };
  }
  const searchBtn = $('.search-btn');
  if (searchBtn) searchBtn.addEventListener('click', () => setTimeout(scrollToFirstResult, 30));
  if (searchInput) searchInput.addEventListener('keydown', e => { if (e.key === 'Enter') setTimeout(scrollToFirstResult, 30); });

  // Default sort says "Deadline (Soonest)" — actually apply it on load
  if (hasState) AUDIENCES.forEach(a => {
    const sel = $('#' + state[a.key].sortSelect);
    if (sel) sel.dispatchEvent(new Event('change'));
  });

  /* ---------- Card accessibility + empty-state "clear filters" ---------- */
  function enhanceList(container, audience) {
    $$('.program-card', container).forEach(c => {
      if (c.hasAttribute('tabindex')) return;
      c.tabIndex = 0;
      c.setAttribute('role', 'button');
      const t = $('.card-title', c);
      if (t) c.setAttribute('aria-label', 'View details: ' + t.textContent);
    });
    $$('.card-institution', container).forEach(a => { a.tabIndex = 0; a.setAttribute('role', 'link'); });
    const empty = $('.programs-empty', container);
    if (empty && !$('.empty-clear', empty)) {
      const b = document.createElement('button');
      b.type = 'button';
      b.className = 'empty-clear';
      b.textContent = 'Clear all filters';
      b.onclick = () => window.clearFilters(audience);
      empty.appendChild(b);
    }
  }
  if (hasState) AUDIENCES.forEach(a => {
    const c = document.getElementById(state[a.key].listContainer);
    if (!c) return;
    enhanceList(c, a.key);
    new MutationObserver(() => enhanceList(c, a.key)).observe(c, { childList: true });
  });
  document.addEventListener('keydown', e => {
    if (e.key !== 'Enter' && e.key !== ' ') return;
    const t = e.target;
    if (t.matches && (t.matches('.program-card') || t.matches('.card-institution'))) {
      e.preventDefault();
      t.click();
    }
  });

  /* ---------- Mobile filter toggle ---------- */
  $$('.page-body').forEach(body => {
    const sidebar = $('.sidebar', body);
    if (!sidebar) return;
    const btn = document.createElement('button');
    btn.type = 'button';
    btn.className = 'filters-toggle';
    btn.setAttribute('aria-expanded', 'false');
    btn.innerHTML = '<span>Filters</span><span class="filters-badge" hidden>0</span>';
    body.prepend(btn);
    const badge = $('.filters-badge', btn);
    function refresh() {
      const n = $$('input:checked', sidebar).length + $$('select', sidebar).filter(s => s.value).length;
      badge.textContent = n; badge.hidden = !n;
    }
    btn.addEventListener('click', () => {
      const open = body.classList.toggle('sidebar-open');
      btn.setAttribute('aria-expanded', String(open));
    });
    sidebar.addEventListener('change', refresh);
    $('.clear-btn', sidebar)?.addEventListener('click', () => setTimeout(refresh, 0));
  });

  /* ---------- Modal accessibility: roles, focus, trap, restore ---------- */
  const dialogs = [
    { overlay: '#modalOverlay', box: '#modalBox', close: '.modal-close', label: '#modalTitle' },
    { overlay: '#profileOverlay', box: '#profilePanel', close: '.profile-close', label: '#profileName' }
  ];
  let lastFocus = null;
  dialogs.forEach(d => {
    const overlay = $(d.overlay), box = $(d.box);
    if (!overlay || !box) return;
    box.setAttribute('role', 'dialog');
    box.setAttribute('aria-modal', 'true');
    box.setAttribute('aria-labelledby', d.label.slice(1));
    $(d.close, box)?.setAttribute('aria-label', 'Close');
    let wasOpen = false;
    new MutationObserver(() => {
      const open = overlay.classList.contains('open');
      if (open && !wasOpen) {
        if (!lastFocus || !overlay.contains(lastFocus)) lastFocus = document.activeElement;
        setTimeout(() => $(d.close, box)?.focus(), 30);
      } else if (!open && wasOpen) {
        const anyOpen = dialogs.some(x => $(x.overlay)?.classList.contains('open'));
        if (!anyOpen && lastFocus && document.contains(lastFocus)) lastFocus.focus();
      }
      wasOpen = open;
    }).observe(overlay, { attributes: true, attributeFilter: ['class'] });
  });
  document.addEventListener('keydown', e => {
    if (e.key !== 'Tab') return;
    const open = dialogs.map(d => $(d.overlay)).find(o => o && o.classList.contains('open'));
    if (!open) return;
    const f = $$('a[href],button:not([disabled]),input,select,[tabindex]:not([tabindex="-1"])', open).filter(x => x.offsetParent !== null);
    if (!f.length) return;
    const first = f[0], last = f[f.length - 1];
    if (e.shiftKey && document.activeElement === first) { e.preventDefault(); last.focus(); }
    else if (!e.shiftKey && document.activeElement === last) { e.preventDefault(); first.focus(); }
  });
  // Remember what opened a dialog (cards use click handlers, so capture on click)
  document.addEventListener('click', e => { if (e.target.closest('.program-card,.institution-profile-btn,.profile-program-item,.card-institution')) lastFocus = e.target.closest('.program-card,.institution-profile-btn,.card-institution') || lastFocus; }, true);
  $('#modalInstitution')?.setAttribute('role', 'link');
  $('#modalInstitution')?.setAttribute('tabindex', '0');

  /* ---------- Menu ---------- */
  const toggle = $('#navToggle'), links = $('#navLinks'), navBox = $('#navWrapper');
  if (toggle && links && navBox) {
    /* Phone: open, close, and the small menus inside */
    const shade = document.createElement('div');
    shade.className = 'nav-shade';
    navBox.append(shade);
    const sync = () => {
      const open = links.classList.contains('open');
      toggle.setAttribute('aria-expanded', String(open));
      toggle.setAttribute('aria-label', open ? 'Close menu' : 'Menu');
      navBox.classList.toggle('is-open', open);
      document.documentElement.classList.toggle('menu-open', open); // the page behind stays still
    };
    const close = () => { links.classList.remove('open'); };
    new MutationObserver(sync).observe(links, { attributes: true, attributeFilter: ['class'] });
    sync();
    shade.addEventListener('click', close);
    document.addEventListener('keydown', e => {
      if (e.key === 'Escape' && links.classList.contains('open')) { close(); toggle.focus(); }
    });
    window.matchMedia('(min-width: 1121px)').addEventListener('change', close);
    $$('.nav-more', links).forEach(btn => btn.addEventListener('click', () => {
      const li = btn.parentElement, open = !li.classList.contains('is-open');
      $$('.nav-dropdown.is-open', links).forEach(x => { x.classList.remove('is-open'); $('.nav-more', x).setAttribute('aria-expanded', 'false'); });
      li.classList.toggle('is-open', open);
      btn.setAttribute('aria-expanded', String(open));
    }));

    /* Computer: a yellow line slides to the link under the mouse, then back to the current section */
    const ink = document.createElement('li');
    ink.className = 'nav-ink';
    ink.setAttribute('aria-hidden', 'true');
    links.append(ink);
    const tops = $$(':scope > li > .nav-link', links);
    let over = null;
    const slide = () => {
      const a = over || tops.find(x => x.classList.contains('active'));
      if (!a || !a.offsetWidth) { ink.style.opacity = 0; return; }
      ink.style.opacity = 1;
      ink.style.width = a.offsetWidth - 26 + 'px';
      ink.style.transform = `translateX(${a.parentElement.offsetLeft + 13}px)`;
    };
    tops.forEach(a => {
      a.parentElement.addEventListener('pointerenter', () => { over = a; slide(); });
      a.parentElement.addEventListener('pointerleave', () => { over = null; slide(); });
      new MutationObserver(slide).observe(a, { attributes: true, attributeFilter: ['class'] });
    });
    window.addEventListener('resize', slide);
    if (document.fonts && document.fonts.ready) document.fonts.ready.then(slide);
    slide();

    /* A soft shadow once the page is scrolled */
    const lift = () => navBox.classList.toggle('is-lifted', window.scrollY > 12);
    window.addEventListener('scroll', lift, { passive: true });
    lift();
  }

  /* ---------- Long history text: show the start, open the rest on request ---------- */
  // History timeline: show the first 4 events; the button opens the rest in a scrolling box
  const evBox = $('#historyScroll');
  const events = evBox ? Array.from(evBox.querySelectorAll('li')) : [];
  const EVENTS_SHOWN = 4;
  if (events.length > EVENTS_SHOWN + 1) {
    const evBtn = document.createElement('button');
    evBtn.type = 'button';
    evBtn.className = 'history-events-btn';
    evBtn.setAttribute('aria-controls', 'historyScroll');
    const showEvents = open => {
      events.forEach((li, i) => { li.hidden = !open && i >= EVENTS_SHOWN; });
      evBox.classList.toggle('is-open', open);
      evBox.scrollTop = 0;
      if (open) evBox.setAttribute('tabindex', '0'); else evBox.removeAttribute('tabindex'); // keyboard scrolling
      evBtn.setAttribute('aria-expanded', String(open));
      evBtn.textContent = open ? 'Show fewer events' : 'Show all ' + events.length + ' events';
    };
    evBtn.addEventListener('click', () => {
      const open = evBtn.getAttribute('aria-expanded') !== 'true';
      showEvents(open);
      if (!open) evBox.parentElement.scrollIntoView({ block: 'nearest' });
    });
    evBox.after(evBtn);
    showEvents(false);
  }

  const history = $('#historyText');
  if (history && history.scrollHeight > 340) {
    history.classList.add('is-short');
    const more = document.createElement('button');
    more.type = 'button';
    more.className = 'announce-more';
    more.textContent = 'Read the full history';
    more.setAttribute('aria-expanded', 'false');
    more.setAttribute('aria-controls', 'historyText');
    more.onclick = () => {
      const short = history.classList.toggle('is-short');
      more.textContent = short ? 'Read the full history' : 'Show less';
      more.setAttribute('aria-expanded', String(!short));
    };
    history.after(more);
  }

  /* ---------- Back to top ---------- */
  const top = document.createElement('button');
  top.type = 'button';
  top.className = 'to-top';
  top.setAttribute('aria-label', 'Back to top');
  top.textContent = '↑';
  top.onclick = () => window.scrollTo({ top: 0, behavior: reduceMotion ? 'auto' : 'smooth' });
  document.body.appendChild(top);
  window.addEventListener('scroll', () => top.classList.toggle('show', window.scrollY > 700), { passive: true });

})();