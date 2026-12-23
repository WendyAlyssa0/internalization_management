/* Script for public/website.php */
  /* ---------- Interactive touches (counting numbers, quick search, parallax, tilt, ripples, progress) ---------- */
  (function () {
    const reduce = window.matchMedia('(prefers-reduced-motion: reduce)').matches;
    const finePointer = window.matchMedia('(hover: hover) and (pointer: fine)').matches;

    // 1. Banner numbers count up
    document.querySelectorAll('#overview .stat-value').forEach(el => {
      const end = parseInt(el.textContent, 10);
      if (!end || reduce) return;
      const start = performance.now(), dur = 1200;
      el.textContent = '0';
      (function tick(now) {
        const t = Math.min(1, (now - start) / dur);
        el.textContent = Math.round(end * (1 - Math.pow(1 - t, 3)));
        if (t < 1) requestAnimationFrame(tick);
      })(start);
    });

    // 2. Quick-search chips fill the search box and search
    document.querySelectorAll('.quick-chip').forEach(btn => btn.addEventListener('click', () => {
      const input = document.getElementById('searchInput');
      const already = btn.classList.contains('is-on');
      document.querySelectorAll('.quick-chip').forEach(b => b.classList.remove('is-on'));
      input.value = already ? '' : btn.dataset.q;
      if (!already) btn.classList.add('is-on');
      applySearch();
      if (!already) { const p = document.getElementById('programs'); if (p) p.scrollIntoView({ behavior: reduce ? 'auto' : 'smooth' }); }
    }));

    // 3. Reading progress bar under the menu
    const nav = document.getElementById('navWrapper');
    if (nav) {
      const bar = document.createElement('div');
      bar.className = 'psu-progress';
      nav.appendChild(bar);
      const upd = () => {
        const h = document.documentElement.scrollHeight - innerHeight;
        bar.style.transform = 'scaleX(' + (h > 0 ? Math.min(1, scrollY / h) : 0) + ')';
      };
      addEventListener('scroll', upd, { passive: true }); addEventListener('resize', upd); upd();
    }

    // 4. Banner: light follows the mouse, rings shift a little
    const hero = document.getElementById('overview');
    if (hero && finePointer && !reduce) {
      const spot = document.createElement('div');
      spot.className = 'hero-spot';
      hero.prepend(spot);
      hero.addEventListener('pointermove', e => {
        const r = hero.getBoundingClientRect();
        const x = (e.clientX - r.left) / r.width, y = (e.clientY - r.top) / r.height;
        hero.style.setProperty('--sx', (x * 100) + '%');
        hero.style.setProperty('--sy', (y * 100) + '%');
        hero.style.setProperty('--mx', (x - .5).toFixed(3));
        hero.style.setProperty('--my', (y - .5).toFixed(3));
        hero.classList.add('is-pointer');
      });
      hero.addEventListener('pointerleave', () => hero.classList.remove('is-pointer'));
    }

    // 5. Cards tilt toward the mouse, with a glare
    if (finePointer && !reduce) {
      const SEL = '.program-card, .institution-card, .about-grid .about-card, .office-person';
      document.addEventListener('pointermove', e => {
        const card = e.target.closest(SEL);
        document.querySelectorAll('.is-tilting').forEach(c => { if (c !== card) resetTilt(c); });
        if (!card) return;
        const r = card.getBoundingClientRect();
        const x = (e.clientX - r.left) / r.width, y = (e.clientY - r.top) / r.height;
        const max = card.classList.contains('program-card') || card.classList.contains('about-card') ? 4 : 9;
        card.classList.add('is-tilting');
        card.style.transform = `perspective(900px) rotateX(${((.5 - y) * max).toFixed(2)}deg) rotateY(${((x - .5) * max).toFixed(2)}deg) translateY(-4px)`;
        card.style.setProperty('--gx', (x * 100) + '%');
        card.style.setProperty('--gy', (y * 100) + '%');
        if (!card.querySelector(':scope > .tilt-glare')) {
          const g = document.createElement('span'); g.className = 'tilt-glare'; g.setAttribute('aria-hidden', 'true'); card.appendChild(g);
        }
      }, { passive: true });
      function resetTilt(c) { c.classList.remove('is-tilting'); c.style.transform = ''; }
      document.addEventListener('pointerleave', () => document.querySelectorAll('.is-tilting').forEach(resetTilt));
    }

    // 6. Click ripples
    if (!reduce) {
      document.addEventListener('pointerdown', e => {
        const b = e.target.closest('.btn-solid, .btn-outline, .search-btn, .cta-btn, .card-cta, .audience-tab, .apply-btn, .quick-chip, .page-btn, .clear-btn');
        if (!b) return;
        const r = b.getBoundingClientRect(), size = Math.max(r.width, r.height) * 2;
        const s = document.createElement('span');
        s.className = 'psu-ripple';
        s.style.cssText = `width:${size}px;height:${size}px;left:${e.clientX - r.left - size / 2}px;top:${e.clientY - r.top - size / 2}px`;
        b.appendChild(s);
        setTimeout(() => s.remove(), 650);
      });
    }

    // 7. Program cards pop in one by one after every filter, search, sort or page change
    if (!reduce && typeof renderPrograms === 'function') {
      const base = renderPrograms;
      renderPrograms = function (audience, page) {
        base(audience, page);
        const box = document.getElementById(state[audience].listContainer);
        if (box) box.querySelectorAll('.program-card').forEach((c, i) => {
          c.classList.remove('pop-in'); void c.offsetWidth;
          c.style.animationDelay = (i * 70) + 'ms';
          c.classList.add('pop-in');
        });
      };
    }
  })();
